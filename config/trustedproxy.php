<?php

$trustedProxies = env('TRUSTED_PROXIES');

return [
    'proxies' => filled($trustedProxies) ? array_values(array_filter(
        array_map(trim(...), explode(',', (string) $trustedProxies)),
        fn (string $proxy): bool => filter_var(explode('/', $proxy, 2)[0], FILTER_VALIDATE_IP) !== false,
    )) : null,
];
