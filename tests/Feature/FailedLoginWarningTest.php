<?php

use App\Filament\Pages\Auth\Login;
use App\Models\User;
use App\Notifications\FailedLoginWarning;
use App\Settings\SecuritySettings;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

test('renders the German security email in a single language', function (bool $locked, string $subject, string $instruction) {
    config(['mail.default' => 'array']);
    $user = User::factory()->make();
    $notification = new FailedLoginWarning(2, $locked, '192.0.2.10')->locale('de');

    Notification::sendNow($user, $notification);

    $email = Mail::mailer('array')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
    expect($email->getSubject())->toBe($subject);

    foreach ([$email->getHtmlBody(), $email->getTextBody()] as $body) {
        expect($body)->toContain('Hallo!', 'Viele Grüße,', 'Ein Anmeldeversuch für dein Konto im Logistics Portal ist fehlgeschlagen.', 'Aufeinanderfolgende Fehlversuche: 2', 'IP-Adresse: 192.0.2.10', $instruction)
            ->not->toContain('Hello!', 'Regards,', 'Consecutive failed attempts:');
    }
})->with([
    'failed sign-in' => [false, 'Sicherheitshinweis: Fehlgeschlagene Anmeldung am Logistics Portal', 'Wenn du dich nicht selbst anmelden wolltest'],
    'locked account' => [true, 'Sicherheitshinweis: Dein Konto im Logistics Portal wurde gesperrt', 'Dein Konto wurde nach wiederholten Fehlversuchen gesperrt.'],
]);

test(/**
 * @throws Exception
 */ /**
 * @throws Exception
 */ 'alerts the account holder on every failed password and locks only that account on the fourth', function () {
    Notification::fake();
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $user = User::factory()->create(['notification_email' => 'operations@example.test']);
    $other = User::factory()->create();
    $login = Livewire::test(Login::class)
        ->fillForm(['email' => $user->email, 'password' => 'wrong-password'], 'form');

    for ($attempt = 1; $attempt <= 4; $attempt++) {
        $login->call('authenticate')->assertHasErrors('data.email');
        $user->refresh();
        expect($user->failed_login_attempts)->toBe($attempt)
            ->and((bool) $user->locked)->toBe($attempt === 4);
        Notification::assertSentTo($user, FailedLoginWarning::class, fn (FailedLoginWarning $warning, array $channels): bool => $channels === ['mail']
            && $warning->attempts === $attempt && $warning->locked === ($attempt === 4)
            && $user->routeNotificationFor('mail', $warning) === $user->email);
    }

    $login->set('data.password', 'password')->call('authenticate')->assertHasErrors('data.email');
    $this->assertGuest();
    Notification::assertSentToTimes($user, FailedLoginWarning::class, 4);
    Notification::assertNotSentTo($other, FailedLoginWarning::class);
    expect($other->fresh()->failed_login_attempts)->toBe(0)->and((bool) $other->fresh()->locked)->toBeFalse();
});

test('does not send an alert for a sign-in with an unknown account address', function () {
    Notification::fake();
    Filament::setCurrentPanel(Filament::getPanel('app'));

    Livewire::test(Login::class)
        ->fillForm(['email' => 'unknown@example.test', 'password' => 'wrong-password'], 'form')
        ->call('authenticate')->assertHasErrors('data.email');

    $this->assertGuest();
    Notification::assertNothingSent();
});

test('applies the configured threshold while keeping alerts enabled', function (int $threshold, int $previousAttempts, int $attempts, bool $locked) {
    Notification::fake();
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $settings = app(SecuritySettings::class);
    $settings->failed_login_lockout_threshold = $threshold;
    $settings->save();
    $user = User::factory()->create(['failed_login_attempts' => $previousAttempts]);

    Livewire::test(Login::class)
        ->fillForm(['email' => $user->email, 'password' => 'wrong-password'], 'form')
        ->call('authenticate')->assertHasErrors('data.email');

    $user->refresh();
    expect($user->failed_login_attempts)->toBe($attempts)->and((bool) $user->locked)->toBe($locked);
    Notification::assertSentTo($user, FailedLoginWarning::class, fn (FailedLoginWarning $warning): bool => $warning->locked === $locked
        && $warning->attempts === $attempts);
})->with([
    'below the custom threshold' => [3, 1, 2, false],
    'at the custom threshold' => [3, 2, 3, true],
    'disabled at the default threshold' => [0, 3, 4, false],
    'disabled at the counter limit' => [0, 255, 255, false],
]);

test('starts the counter over when a locked account is unlocked', function () {
    Notification::fake();
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $user = User::factory()->create(['locked' => true, 'failed_login_attempts' => 4]);
    $user->update(['locked' => false]);

    Livewire::test(Login::class)
        ->fillForm(['email' => $user->email, 'password' => 'wrong-password'], 'form')
        ->call('authenticate')->assertHasErrors('data.email');

    $user->refresh();
    expect($user->failed_login_attempts)->toBe(1)->and((bool) $user->locked)->toBeFalse();
    Notification::assertSentToTimes($user, FailedLoginWarning::class, 1);
});
