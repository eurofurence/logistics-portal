<?php

namespace App\Services;

use App\Models\SsoProvider;
use OneLogin\Saml2\Auth;
use OneLogin\Saml2\Constants;
use OneLogin\Saml2\Error;
use OneLogin\Saml2\Response;
use OneLogin\Saml2\Settings;
use OneLogin\Saml2\Utils;
use OneLogin\Saml2\ValidationError;

class SamlAuthentication
{
    /** @return array{url: string, request_id: string} */
    public function start(SsoProvider $provider, string $state, bool $freshLogin): array
    {
        try {
            $auth = new Auth($this->settings($provider));
            $url = $auth->login($state, [], $freshLogin, false, true, blank($provider->configuration['subject_attribute'] ?? null));

            return ['url' => $url, 'request_id' => $auth->getLastRequestID()];
        } catch (Error|ValidationError) {
            throw new SsoException('configuration');
        } finally {
            Utils::setBaseURL(null);
        }
    }

    /** @return array<string, mixed> */
    public function complete(SsoProvider $provider, string $requestId, string $assertion): array
    {
        $callback = $provider->callbackUrl();
        $originalServer = $_SERVER;
        $_SERVER['REQUEST_URI'] = parse_url($callback, PHP_URL_PATH);
        unset($_SERVER['QUERY_STRING']);

        try {
            $response = new Response(new Settings($this->settings($provider)), $assertion);

            if (! $response->isValid($requestId) || ! in_array($provider->entityId(), $response->getAudiences(), true)
                || $response->document->documentElement->getAttribute('Destination') !== $callback
                || ! $this->confirmedSubject($response, $requestId, $callback)) {
                throw new SsoException('assertion');
            }

            $attributes = $response->getAttributes();
            $configuration = $provider->configuration;
            $subjectAttribute = $configuration['subject_attribute'] ?? null;
            $groupsAttribute = $configuration['groups_attribute'] ?? null;
            $subject = filled($subjectAttribute)
                ? $this->attribute($attributes, $subjectAttribute)
                : ($response->getNameIdFormat() === Constants::NAMEID_PERSISTENT ? $response->getNameId() : null);

            if (! is_string($subject) || $subject === '' || strlen($subject) > 1024) {
                throw new SsoException('profile');
            }

            return [
                'sub' => $subject,
                'external_id' => filled($configuration['external_id_attribute'] ?? null)
                    ? $this->attribute($attributes, $configuration['external_id_attribute'])
                    : $subject,
                'email' => $this->attribute($attributes, $configuration['email_attribute'] ?? null),
                'name' => $this->attribute($attributes, $configuration['name_attribute'] ?? null),
                'avatar' => $this->attribute($attributes, $configuration['avatar_attribute'] ?? null),
                'mapped_groups' => $groupsAttribute !== null ? ($attributes[$groupsAttribute] ?? []) : [],
                'email_verified' => false,
            ];
        } catch (Error|ValidationError) {
            throw new SsoException('assertion');
        } finally {
            $_SERVER = $originalServer;
            Utils::setBaseURL(null);
        }
    }

    public function metadata(SsoProvider $provider): string
    {
        try {
            return (new Settings($this->settings($provider), true))->getSPMetadata(ignoreValidUntil: true);
        } finally {
            Utils::setBaseURL(null);
        }
    }

    private function confirmedSubject(Response $response, string $requestId, string $callback): bool
    {
        $confirmations = Utils::query($response->document, '/samlp:Response/saml:Assertion/saml:Subject/saml:SubjectConfirmation');

        foreach ($confirmations as $confirmation) {
            $data = Utils::query($response->document, './saml:SubjectConfirmationData', $confirmation);

            if ($confirmation->getAttribute('Method') !== Constants::CM_BEARER || $data->length !== 1) {
                continue;
            }

            $confirmationData = $data->item(0);
            $expiry = $confirmationData->getAttribute('NotOnOrAfter');
            $notBefore = $confirmationData->getAttribute('NotBefore');

            if ($confirmationData->getAttribute('InResponseTo') === $requestId
                && $confirmationData->getAttribute('Recipient') === $callback
                && $expiry !== '' && Utils::parseSAML2Time($expiry) > time()
                && ($notBefore === '' || Utils::parseSAML2Time($notBefore) <= time())) {
                return true;
            }
        }

        return false;
    }

    private function attribute(array $attributes, ?string $name): ?string
    {
        $values = $attributes[$name] ?? [];

        return count($values) === 1 && is_string($values[0]) ? $values[0] : null;
    }

    private function settings(SsoProvider $provider): array
    {
        $configuration = $provider->configuration;
        $callback = $provider->callbackUrl();
        $origin = parse_url($callback, PHP_URL_SCHEME).'://'.parse_url($callback, PHP_URL_HOST);
        $port = parse_url($callback, PHP_URL_PORT);

        return [
            'strict' => true,
            'baseurl' => $origin.($port ? ':'.$port : ''),
            'sp' => [
                'entityId' => $provider->entityId(),
                'assertionConsumerService' => ['url' => $callback],
                'NameIDFormat' => Constants::NAMEID_PERSISTENT,
            ],
            'idp' => [
                'entityId' => $configuration['entity_id'] ?? '',
                'singleSignOnService' => ['url' => $configuration['login_url'] ?? ''],
                'x509cert' => $configuration['certificate'] ?? '',
            ],
            'security' => [
                'wantAssertionsSigned' => true,
                'wantXMLValidation' => true,
                'destinationStrictlyMatches' => true,
                'rejectUnsolicitedResponsesWithInResponseTo' => true,
                'rejectDeprecatedAlgorithm' => true,
                'wantNameId' => blank($configuration['subject_attribute'] ?? null),
            ],
        ];
    }
}
