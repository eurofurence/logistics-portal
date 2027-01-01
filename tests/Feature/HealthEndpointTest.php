<?php

use App\Settings\GeneralSettings;
use Illuminate\Support\Facades\URL;

test('serves the Kubernetes health probe directly over HTTP when URLs are forced to HTTPS', function (): void {
    URL::forceScheme('https');

    $this->get('http://localhost/up')
        ->assertOk()
        ->assertContent('OK')
        ->assertHeaderMissing('Location')
        ->assertCookieMissing(config('session.cookie'));

    $this->head('http://localhost/up')->assertOk()->assertHeaderMissing('Location');
});

test('answers the health probe when the database-backed locale settings are unavailable', function (): void {
    $this->app->bind(GeneralSettings::class, function (): never {
        throw new RuntimeException('Locale settings are unavailable.');
    });

    $this->get('/up')->assertOk()->assertContent('OK');
});
