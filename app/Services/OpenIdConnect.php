<?php

namespace App\Services;

use App\Models\SsoProvider;
use DomainException;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use UnexpectedValueException;

class OpenIdConnect
{
    /** @return array{url: string, nonce: string, verifier: string, metadata: array} */
    public function start(SsoProvider $provider, string $state, bool $freshLogin): array
    {
        $configuration = $provider->configuration;

        if (! filled($configuration['client_id'] ?? null) || ! filled($configuration['client_secret'] ?? null)) {
            throw new SsoException('configuration');
        }

        $discoveryUrl = $configuration['discovery_url'] ?? '';
        $metadata = $this->request($discoveryUrl, 'discovery');
        $issuer = $metadata['issuer'] ?? '';
        $this->host($issuer, 'discovery');

        if (rtrim($issuer, '/').'/.well-known/openid-configuration' !== $discoveryUrl) {
            throw new SsoException('discovery');
        }

        foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $endpoint) {
            $this->host($metadata[$endpoint] ?? null, 'discovery');
        }

        $nonce = Str::random(48);
        $verifier = Str::random(64);
        $scopes = $provider->isIdentity() ? 'openid profile email groups groups.read' : 'openid profile email';
        $parameters = [
            'client_id' => $configuration['client_id'],
            'redirect_uri' => $provider->callbackUrl(),
            'response_type' => 'code',
            'scope' => $scopes,
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ];

        if ($freshLogin) {
            $parameters['prompt'] = 'login';
        }

        $authorizationUrl = $metadata['authorization_endpoint'];

        return [
            'url' => $authorizationUrl.(str_contains($authorizationUrl, '?') ? '&' : '?').http_build_query($parameters, '', '&', PHP_QUERY_RFC3986),
            'nonce' => $nonce,
            'verifier' => $verifier,
            'metadata' => $metadata,
        ];
    }

    /** @return array<string, mixed> */
    public function complete(SsoProvider $provider, array $flow, string $code): array
    {
        $metadata = $flow['metadata'];
        $configuration = $provider->configuration;
        $methods = $metadata['token_endpoint_auth_methods_supported'] ?? ['client_secret_basic'];
        $parameters = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $provider->callbackUrl(),
            'code_verifier' => $flow['verifier'],
        ];
        $basic = [];

        if ($provider->isIdentity() || (is_array($methods) && ! in_array('client_secret_basic', $methods, true) && in_array('client_secret_post', $methods, true))) {
            $parameters['client_id'] = $configuration['client_id'];
            $parameters['client_secret'] = $configuration['client_secret'];
        } elseif (is_array($methods) && in_array('client_secret_basic', $methods, true)) {
            $basic = [urlencode($configuration['client_id']), urlencode($configuration['client_secret'])];
        } else {
            throw new SsoException('token');
        }

        $tokens = $this->request($metadata['token_endpoint'], 'token', $parameters, $basic);
        $idToken = $tokens['id_token'] ?? null;
        $jwks = $this->request($metadata['jwks_uri'], 'signature');

        if (! is_string($idToken) || ! is_array($jwks['keys'] ?? null)) {
            throw new SsoException('signature');
        }

        $supportedAlgorithms = ['RS256', 'RS384', 'RS512', 'ES256', 'ES384', 'ES256K', 'EdDSA'];
        $keys = array_filter($jwks['keys'], fn (mixed $key): bool => is_array($key)
            && in_array($key['kty'] ?? null, ['RSA', 'EC', 'OKP'], true)
            && ($key['use'] ?? 'sig') === 'sig'
            && in_array($key['alg'] ?? 'RS256', $supportedAlgorithms, true));

        try {
            $claims = (array) JWT::decode($idToken, JWK::parseKeySet(['keys' => $keys], 'RS256'));
        } catch (UnexpectedValueException|InvalidArgumentException|DomainException|JsonException) {
            throw new SsoException('signature');
        }

        $audiences = (array) ($claims['aud'] ?? []);
        $clientId = $configuration['client_id'];

        if (($claims['iss'] ?? null) !== $metadata['issuer']
            || ! in_array($clientId, $audiences, true)
            || (($claims['azp'] ?? null) !== null && $claims['azp'] !== $clientId)
            || (count($audiences) > 1 && ($claims['azp'] ?? null) !== $clientId)
            || ! is_int($claims['exp'] ?? null)
            || ! is_int($claims['iat'] ?? null)
            || $claims['iat'] > time()
            || ($claims['nonce'] ?? null) !== $flow['nonce']
            || ! is_string($claims['sub'] ?? null) || $claims['sub'] === '' || strlen($claims['sub']) > 255) {
            throw new SsoException('claims');
        }

        $mapping = $provider->oidcProfileClaims();
        $emailClaim = $mapping['email'];
        $verificationClaim = $mapping['email_verified'];

        if ($verificationClaim === null) {
            throw new SsoException('email');
        }

        $profileClaims = [$mapping['external_id'], $mapping['name'], $mapping['avatar'], $mapping['groups']];
        $pictureFallback = $provider->isIdentity() && blank($configuration['avatar_attribute'] ?? null);

        if ($pictureFallback) {
            $profileClaims[] = 'picture';
        }

        $requiresUserInfo = $provider->isIdentity() || ! isset($claims[$emailClaim]) || ($claims[$verificationClaim] ?? null) !== true;
        $profile = null;

        if ($requiresUserInfo || array_diff($profileClaims, array_keys($claims)) !== []) {
            $userinfo = $metadata['userinfo_endpoint'] ?? null;

            if (is_string($userinfo) && is_string($tokens['access_token'] ?? null) && $tokens['access_token'] !== '') {
                try {
                    $profile = $this->request($userinfo, 'profile', bearer: $tokens['access_token']);
                } catch (SsoException $exception) {
                    if ($requiresUserInfo) {
                        throw $exception;
                    }
                }

                if ($profile !== null && ($profile['sub'] ?? null) !== $claims['sub']) {
                    throw new SsoException('profile');
                }
            }
        }

        $profile ??= [];
        $emailSource = $requiresUserInfo && array_key_exists($emailClaim, $profile) && array_key_exists($verificationClaim, $profile)
            ? $profile
            : $claims;

        if (($emailSource[$verificationClaim] ?? null) !== true) {
            throw new SsoException('email');
        }

        $profile = array_replace($claims, $profile);

        return [
            'sub' => $claims['sub'],
            'external_id' => $profile[$mapping['external_id']] ?? null,
            'email' => $emailSource[$emailClaim] ?? null,
            'email_verified' => true,
            'name' => $profile[$mapping['name']] ?? null,
            'avatar' => ProfileImageUrl::normalize($profile[$mapping['avatar']] ?? null)
                ?? ($pictureFallback ? ProfileImageUrl::normalize($profile['picture'] ?? null) : null),
            'groups' => $profile['groups'] ?? [],
            'mapped_groups' => $profile[$mapping['groups']] ?? [],
        ];
    }

    private function request(string $url, string $step, ?array $form = null, array $basic = [], ?string $bearer = null): array
    {
        $host = $this->host($url, $step);
        $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : $this->resolveHost($host);

        if ($addresses === [] || array_filter($addresses, fn (string $address): bool => ! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE))) {
            throw new SsoException($step);
        }

        $port = parse_url($url, PHP_URL_PORT) ?? 443;
        $address = $addresses[0];
        $resolve = str_contains($address, ':') ? '['.$address.']' : $address;
        $client = Http::acceptJson()->connectTimeout(4)->timeout(8)->withoutRedirecting()
            ->withOptions(['proxy' => '', 'curl' => [CURLOPT_RESOLVE => [$host.':'.$port.':'.$resolve]]]);
        $client = $basic ? $client->withBasicAuth(...$basic) : $client;
        $client = $bearer === null ? $client : $client->withToken($bearer);

        try {
            $response = $form === null ? $client->get($url) : $client->asForm()->post($url, $form);
        } catch (ConnectionException) {
            throw new SsoException($step);
        }

        if (! $response->successful() || ! is_array($payload = $response->json())) {
            throw new SsoException($step);
        }

        return $payload;
    }

    private function host(mixed $url, string $step): string
    {
        $parts = is_string($url) && filter_var($url, FILTER_VALIDATE_URL) ? parse_url($url) : false;

        if (($parts['scheme'] ?? '') !== 'https' || ! isset($parts['host'])
            || array_intersect(['user', 'pass', 'fragment'], array_keys($parts))) {
            throw new SsoException($step);
        }

        return trim($parts['host'], '[]');
    }

    /** @return list<string> */
    protected function resolveHost(string $host): array
    {
        $records = dns_get_record($host.'.', DNS_A | DNS_AAAA) ?: [];

        return array_values(array_filter(array_map(fn (array $record): ?string => $record['ip'] ?? $record['ipv6'] ?? null, $records)));
    }
}
