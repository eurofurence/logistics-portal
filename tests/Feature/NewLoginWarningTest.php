<?php

use App\Filament\Pages\Auth\Login;
use App\Models\User;
use App\Models\Whitelist;
use App\Notifications\NewLoginWarning;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Laravel\Socialite\Socialite;
use Laravel\Socialite\Two\User as IdentityUser;
use Livewire\Livewire;

test('warns the account address after a successful password login', function () {
    Notification::fake();
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $user = User::factory()->create(['notification_email' => 'operations@example.test']);
    Whitelist::create(['email' => $user->email]);

    Livewire::test(Login::class)
        ->fillForm(['email' => $user->email, 'password' => 'password'], 'form')
        ->call('authenticate')
        ->assertHasNoErrors();

    $this->assertAuthenticatedAs($user);
    Notification::assertSentTo($user, NewLoginWarning::class, function (NewLoginWarning $warning, array $channels) use ($user): bool {
        return $channels === ['mail'] && $warning->newDevice && $warning->newIp
            && $user->routeNotificationFor('mail', $warning) === $user->email;
    });
});

test('does not warn after a rejected password login', function () {
    Notification::fake();
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $user = User::factory()->create();

    Livewire::test(Login::class)
        ->fillForm(['email' => $user->email, 'password' => 'wrong-password'], 'form')
        ->call('authenticate')
        ->assertHasErrors('data.email');

    $this->assertGuest();
    Notification::assertNotSentTo($user, NewLoginWarning::class);
});

test('checks for a new browser or IP only when an Identity login succeeds', function (bool $knownBrowser, bool $knownIp, bool $locked = false) {
    Notification::fake();
    config(['app.identity_mode' => true]);
    Route::middleware('web')->group(base_path('routes/web.php'));

    $browser = '00000000-0000-4000-8000-000000000001';
    $ip = '192.0.2.5';
    $user = User::factory()->create(['ex_id' => 'identity-user', 'locked' => $locked, 'failed_login_attempts' => $locked ? 4 : 2]);
    $user->forceFill([
        'known_login_devices' => $knownBrowser ? [hash_hmac('sha256', $browser, config('app.key'))] : null,
        'known_login_ips' => $knownIp ? [hash_hmac('sha256', $ip, config('app.key'))] : null,
    ])->save();
    Whitelist::create(['email' => $user->email]);
    Socialite::fake('identity', IdentityUser::fake([
        'sub' => $user->ex_id,
        'name' => $user->name,
        'email' => $user->email,
        'email_verified' => true,
        'groups' => [],
    ]));

    $response = $this->withServerVariables(['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => 'Test Browser'])
        ->withCookie('login_device', $browser)
        ->get('/auth/callback');

    if ($locked) {
        $response->assertForbidden();
        $this->assertGuest();
        expect($user->fresh()->failed_login_attempts)->toBe(4);
        Notification::assertNothingSent();

        return;
    }

    $response->assertRedirectToRoute('filament.app.pages.dashboard')->assertCookie('login_device', $browser);
    $this->assertAuthenticatedAs($user);
    $user->refresh();
    expect($user->known_login_devices)->toBe([hash_hmac('sha256', $browser, config('app.key'))])
        ->and($user->known_login_ips)->toBe([hash_hmac('sha256', $ip, config('app.key'))])
        ->and($user->failed_login_attempts)->toBe(0);

    if ($knownBrowser && $knownIp) {
        Notification::assertNothingSent();

        return;
    }

    Notification::assertSentTo($user, NewLoginWarning::class, fn (NewLoginWarning $warning): bool => $warning->newDevice === ! $knownBrowser
        && $warning->newIp === ! $knownIp && $warning->ip === $ip && $warning->userAgent === 'Test Browser');
})->with([
    'known browser and IP' => [true, true],
    'new browser' => [false, true],
    'new IP' => [true, false],
    'new browser and IP' => [false, false],
    'locked account' => [false, false, true],
]);
