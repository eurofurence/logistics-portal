<?php

use App\Actions\FindClubMemberPasskey;
use App\Filament\Admin\Pages\ManageLogin;
use App\Filament\Admin\Pages\ManageTheme;
use App\Filament\App\Resources\ClubMembers\Pages\EditClubMember;
use App\Filament\App\Resources\ClubMembers\Pages\ListClubMembers;
use App\Filament\App\Resources\ClubMembers\Pages\ViewClubMember;
use App\Filament\App\Resources\ClubMembers\RelationManagers\ChangesRelationManager;
use App\Filament\Pages\Auth\Login;
use App\Http\Middleware\StartWebSession;
use App\Http\Middleware\VerifyCsrfToken;
use App\Jobs\SendBulkClubMemberPortalAccess;
use App\Mail\ClubMemberPortalLink;
use App\Models\ClubMember;
use App\Models\ClubMemberAccount;
use App\Models\ClubMemberChange;
use App\Models\ClubMemberPasskey;
use App\Models\ClubMemberToken;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Notifications\ClubMemberProfileChanged;
use App\Services\ClubMemberPortal;
use App\Services\ClubMemberRegistration;
use App\Settings\LoginSettings;
use App\Settings\ThemeSettings;
use Filament\Actions\Testing\TestAction;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Livewire\Livewire;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('app'));
    LoginSettings::fake(['whitelist_active' => false]);
    $this->withoutVite();
});

test('the app sign-in links to the member portal before and after a rejected club account sign-in', function (): void {
    $account = ClubMemberAccount::factory()->create();
    $link = 'href="'.route('member-portal.login').'"';

    Livewire::test(Login::class)
        ->assertSee(__('member-portal.staff_login_hint'))
        ->assertSeeHtml($link)
        ->fillForm(['email' => $account->member->email, 'password' => 'member-password-test'])
        ->call('authenticate')
        ->assertHasErrors('data.email')
        ->assertSee(__('member-portal.staff_login_hint'))
        ->assertSeeHtml($link);

    $this->assertGuest('web');
    $this->assertGuest(ClubMemberAccount::GUARD);
});

test('an admin can turn off the member sign-in hint on both sign-in pages', function (): void {
    expect(app(LoginSettings::class)->member_portal_login_hint)->toBeTrue();
    $admin = User::factory()->create();
    $admin->givePermissionTo(
        Permission::findOrCreate('access-adminpanel', 'web'),
        Permission::findOrCreate('access-login-settings', 'web'),
    );
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs($admin);

    Livewire::test(ManageLogin::class)->fillForm(['member_portal_login_hint' => false])
        ->call('save')->assertHasNoFormErrors();
    expect(app(LoginSettings::class)->refresh()->member_portal_login_hint)->toBeFalse();

    Auth::guard('web')->logout();
    foreach (['app', 'admin'] as $panel) {
        Filament::setCurrentPanel(Filament::getPanel($panel));
        Livewire::test(Login::class)->assertDontSee(__('member-portal.staff_login_link'));
    }
});

function memberPortalStaff(array $permissions = ['view-any', 'view', 'update']): User
{
    $user = User::factory()->create();

    foreach ($permissions as $permission) {
        $user->givePermissionTo(Permission::findOrCreate($permission.'-ClubMember', 'web'));
    }

    return $user;
}

function lastMemberPortalLink(string $purpose): string
{
    $mail = Mail::sent(ClubMemberPortalLink::class, fn (ClubMemberPortalLink $mail): bool => $mail->purpose === $purpose)->last();

    return Str::after($mail->url, '#token=');
}

test('bulk portal invitations activate new accounts and resend details for existing accounts', function (): void {
    Queue::fake([SendBulkClubMemberPortalAccess::class]);
    Mail::fake();
    $this->actingAs(memberPortalStaff(['view-any', 'view', 'bulk-send-portal-invitation']));
    $new = ClubMember::factory()->create();
    $existing = ClubMemberAccount::factory()->create()->member;
    $departed = ClubMember::factory()->create(['left_at' => '2020-12-31']);

    Livewire::test(ListClubMembers::class)->selectTableRecords([$new, $existing, $departed])
        ->callAction(TestAction::make('bulkSendPortalInvitation')->table()->bulk())
        ->assertNotified(trans_choice('member-portal.bulk_access_queued', 2));

    Queue::pushed(SendBulkClubMemberPortalAccess::class)->each(fn (SendBulkClubMemberPortalAccess $job) => app()->call([$job, 'handle']));

    Mail::assertSentCount(2);
    Mail::assertSent(ClubMemberPortalLink::class, fn (ClubMemberPortalLink $mail): bool => $mail->purpose === 'activation' && $mail->hasTo($new->email));
    Mail::assertSent(ClubMemberPortalLink::class, fn (ClubMemberPortalLink $mail): bool => $mail->purpose === 'access' && $mail->hasTo($existing->email));
    expect($departed->portalAccount()->exists())->toBeFalse();
});

test('bulk reset invalidates an existing login and skips members whose access is not activated', function (): void {
    Queue::fake([SendBulkClubMemberPortalAccess::class]);
    Mail::fake();
    $this->actingAs(memberPortalStaff(['view-any', 'view', 'bulk-reset-portal-access']));
    $active = ClubMemberAccount::factory()->create()->refresh();
    $pending = ClubMemberAccount::factory()->awaitingActivation()->create();
    $previousVersion = $active->session_version;

    Livewire::test(ListClubMembers::class)->selectTableRecords([$active->member, $pending->member])
        ->callAction(TestAction::make('bulkResetPortalAccess')->table()->bulk())
        ->assertNotified(trans_choice('member-portal.bulk_access_queued', 1));

    $job = Queue::pushed(SendBulkClubMemberPortalAccess::class)->sole();
    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);

    Mail::assertSentCount(1);
    Mail::assertSent(ClubMemberPortalLink::class, fn (ClubMemberPortalLink $mail): bool => $mail->purpose === 'activation' && $mail->hasTo($active->member->email));
    expect($active->refresh()->password)->toBeNull()
        ->and($active->session_version)->toBe($previousVersion + 1);
});

test('portal bulk actions require their own permission', function (string $actionName, string $otherBulkPermission): void {
    Queue::fake([SendBulkClubMemberPortalAccess::class]);
    $this->actingAs(memberPortalStaff(['view-any', 'view', 'send-portal-invitation', $otherBulkPermission]));
    $member = ClubMemberAccount::factory()->create()->member;
    $action = TestAction::make($actionName)->table()->bulk();

    Livewire::test(ListClubMembers::class)->selectTableRecords([$member])
        ->assertActionHidden($action)->mountAction($action)->assertActionNotMounted();

    Queue::assertNotPushed(SendBulkClubMemberPortalAccess::class);
})->with([
    'send' => ['bulkSendPortalInvitation', 'bulk-reset-portal-access'],
    'reset' => ['bulkResetPortalAccess', 'bulk-send-portal-invitation'],
]);

test('queued portal access is skipped if the recipient or staff permission changes', function (string $change): void {
    Mail::fake();
    $staff = memberPortalStaff(['view-any', 'view', 'bulk-send-portal-invitation']);
    $member = ClubMember::factory()->create();
    $job = new SendBulkClubMemberPortalAccess($member->id, $staff->id, $member->email, null);

    if ($change === 'email') {
        $member->update(['email' => 'changed@example.com']);
    } else {
        $staff->revokePermissionTo('bulk-send-portal-invitation-ClubMember');
    }
    $job->handle(app(ClubMemberPortal::class));

    Mail::assertNothingSent();
    expect($member->portalAccount()->exists())->toBeFalse();
})->with(['email', 'permission']);

test('members confirm authenticator setup and can sign in using a single-use recovery code', function (): void {
    $account = ClubMemberAccount::factory()->create();
    $credentials = ['login_id' => $account->member->sona_name, 'password' => 'member-password-test'];
    $this->post(route('member-portal.authenticate'), $credentials)->assertRedirect(route('member-portal.profile'));

    $this->postJson(route('member-portal.security.authenticator.setup'))
        ->assertUnprocessable()->assertJsonValidationErrors('current_password');

    $setup = $this->postJson(route('member-portal.security.authenticator.setup'), ['current_password' => 'member-password-test'])
        ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json();
    expect($setup['qr'])->toStartWith('data:image/');
    expect($account->refresh()->getAppAuthenticationSecret())->toBeNull();
    $code = AppAuthentication::make()->getCurrentCode($account, $setup['secret']);
    $codes = $this->postJson(route('member-portal.security.authenticator.enable'), ['code' => $code])->assertOk()->json('codes');
    expect($codes)->not->toBeEmpty();
    expect($account->refresh()->getAppAuthenticationSecret())->toBe($setup['secret']);
    expect($account->getRawOriginal('app_authentication_secret'))->not->toBe($setup['secret']);
    expect($account->getAppAuthenticationRecoveryCodes())->not->toContain($codes[0]);

    $this->post(route('member-portal.logout'));
    $this->post(route('member-portal.authenticate'), $credentials)->assertRedirect(route('member-portal.challenge'));
    $this->assertGuest(ClubMemberAccount::GUARD);
    $this->get(route('member-portal.profile'))->assertRedirect(route('member-portal.login'));
    $this->post(route('member-portal.challenge.verify'), ['code' => $codes[0]])->assertRedirect(route('member-portal.profile'));
    $this->assertAuthenticatedAs($account, ClubMemberAccount::GUARD);
    $this->deleteJson(route('member-portal.security.authenticator.disable'), ['current_password' => 'member-password-test'])
        ->assertUnprocessable()->assertJsonValidationErrors('code');

    $this->post(route('member-portal.logout'));
    $this->post(route('member-portal.authenticate'), $credentials)->assertRedirect(route('member-portal.challenge'));
    $this->post(route('member-portal.challenge.verify'), ['code' => $codes[0]])->assertSessionHasErrors('code');
    $this->assertGuest(ClubMemberAccount::GUARD);
});

test('a verified passkey still requires an enabled authenticator before granting member access', function (): void {
    $account = ClubMemberAccount::factory()->create();
    $authentication = AppAuthentication::make();
    $account->saveAppAuthenticationSecret($authentication->generateSecret());
    $passkey = ClubMemberPasskey::factory()->for($account, 'authenticatable')->create();
    $credential = '{"id":"test-credential"}';

    $this->postJson(route('member-portal.passkey.login'), ['credential' => $credential])->assertUnprocessable();
    $this->postJson(route('member-portal.passkey.options'))->assertOk()->assertJsonPath('userVerification', 'required');
    $this->mock(FindClubMemberPasskey::class)->shouldReceive('execute')->once()->andReturn($passkey);
    $this->postJson(route('member-portal.passkey.login'), ['credential' => $credential])
        ->assertOk()->assertJsonPath('redirect', route('member-portal.challenge'));
    $this->assertGuest(ClubMemberAccount::GUARD);
    $this->postJson(route('member-portal.passkey.login'), ['credential' => $credential])->assertUnprocessable();

    $this->post(route('member-portal.challenge.verify'), ['code' => $authentication->getCurrentCode($account)])
        ->assertRedirect(route('member-portal.profile'));
    $this->assertAuthenticatedAs($account, ClubMemberAccount::GUARD);
});

test('passkey setup requires the current password and removal is limited to the member’s own credentials', function (): void {
    $account = ClubMemberAccount::factory()->create();
    $ownPasskey = ClubMemberPasskey::factory()->for($account, 'authenticatable')->create();
    expect($ownPasskey->refresh()->credential_id)->toBe(ClubMemberPasskey::encodeCredentialId($ownPasskey->data->publicKeyCredentialId));
    $otherAccount = ClubMemberAccount::factory()->create();
    $otherPasskey = ClubMemberPasskey::factory()->for($otherAccount, 'authenticatable')->create();
    $this->post(route('member-portal.authenticate'), [
        'login_id' => $account->member->sona_name,
        'password' => 'member-password-test',
    ])->assertRedirect(route('member-portal.profile'));

    $options = route('member-portal.security.passkeys.options');
    $this->postJson($options, ['current_password' => 'incorrect'])->assertUnprocessable()->assertJsonValidationErrors('current_password');
    $this->postJson($options, ['current_password' => 'member-password-test'])->assertOk()
        ->assertJsonPath('user.name', $account->member->sona_name)
        ->assertJsonPath('timeout', 60_000)
        ->assertJsonPath('authenticatorSelection.userVerification', 'required');
    $this->postJson(route('member-portal.security.passkeys.store'), ['name' => 'Invalid', 'credential' => '{}'])
        ->assertUnprocessable()->assertJsonValidationErrors('credential');
    $this->deleteJson(route('member-portal.security.passkeys.destroy', $otherPasskey), ['current_password' => 'member-password-test'])
        ->assertNotFound();
    $this->deleteJson(route('member-portal.security.passkeys.destroy', $ownPasskey))
        ->assertUnprocessable()->assertJsonValidationErrors('current_password');
    $this->assertModelExists($ownPasskey);
    $this->deleteJson(route('member-portal.security.passkeys.destroy', $ownPasskey), ['current_password' => 'member-password-test'])
        ->assertOk();
    $this->assertModelMissing($ownPasskey);
    $this->assertModelExists($otherPasskey);
});

test('member language selection persists across portal pages and validates supported languages', function (): void {
    $previousLocale = app()->getLocale();
    $this->post(route('member-portal.locale.update'), ['locale' => 'de'])->assertOk()->assertJson(['locale' => 'de']);
    $this->get(route('member-portal.login'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('locale', 'de')->where('ui.access.login.title', 'Anmelden'));
    expect(app()->getLocale())->toBe($previousLocale);
    $this->get(route('member-portal.forgot-password'))->assertInertia(fn (AssertableInertia $page) => $page->where('locale', 'de'));
    $this->postJson(route('member-portal.locale.update'), ['locale' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('locale');
    $this->post(route('member-portal.locale.update'), ['locale' => 'en'])->assertOk();
    $this->get(route('member-portal.login'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('locale', 'en')->where('ui.access.login.title', 'Sign in'));
});

test('the panel and member portal can be used in parallel in the same browser', function (): void {
    app()->instance(VerifyCsrfToken::class, new class(app(), app('encrypter')) extends VerifyCsrfToken
    {
        protected function runningUnitTests(): bool
        {
            return false;
        }
    });

    $staff = memberPortalStaff(['view-any', 'view']);
    $account = ClubMemberAccount::factory()->create();
    $panelCookie = config('session.cookie');
    $memberCookie = $panelCookie.StartWebSession::MEMBER_COOKIE_SUFFIX;
    $panelUrl = route('filament.app.resources.club-members.index');
    $newRequest = function (): void {
        $this->flushSession();
        Auth::forgetGuards();
    };

    $panel = $this->withSession([Auth::guard('web')->getName() => $staff->id])->get($panelUrl)->assertOk();
    $this->withUnencryptedCookie($panelCookie, $panel->getCookie($panelCookie, false)->getValue());

    $newRequest();
    $this->get('/mitglieder/login')->assertRedirect('/members/login');
    $newRequest();
    $this->get('/members/profile')->assertRedirect('/members/login');
    $newRequest();
    $login = $this->get('/members/login')->assertInertia(fn (AssertableInertia $page) => $page->component('ClubMembers/Access')->where('mode', 'login'))
        ->assertCookieMissing($panelCookie)->assertCookieMissing('XSRF-TOKEN');
    $this->withUnencryptedCookie($memberCookie, $login->getCookie($memberCookie, false)->getValue());
    expect($login->getCookie($memberCookie, false)->getPath())->toBe('/members')
        ->and($login->getCookie('MEMBER-XSRF-TOKEN', false)->getPath())->toBe('/members');

    $credentials = ['login_id' => $account->member->sona_name, 'password' => 'member-password-test'];
    $newRequest();
    $this->post('/members/login', $credentials, ['X-XSRF-TOKEN' => $panel->getCookie('XSRF-TOKEN', false)->getValue()])
        ->assertStatus(419);
    $newRequest();
    $memberLogin = $this->post('/members/login', $credentials, ['X-XSRF-TOKEN' => $login->getCookie('MEMBER-XSRF-TOKEN', false)->getValue()])
        ->assertRedirect('/members/profile')->assertCookieMissing($panelCookie);
    $this->withUnencryptedCookie($memberCookie, $memberLogin->getCookie($memberCookie, false)->getValue());

    $newRequest();
    $this->get($panelUrl)->assertOk();
    $newRequest();
    $this->post(route('filament.app.auth.logout'))->assertRedirect()->assertCookieMissing($memberCookie);
    $newRequest();
    $this->get('/members/profile')->assertInertia(fn (AssertableInertia $page) => $page->component('ClubMembers/Profile')->where('loginId', $account->member->sona_name));
    $newRequest();
    $this->get($panelUrl)->assertRedirect();
});

test('the member list sends invitations and only the latest link can register a new member', function (): void {
    $this->travelTo(now()->parse('2026-03-28 12:34', 'UTC'));
    Mail::fake();
    $staff = memberPortalStaff(['view-any', 'view', 'create', 'send-portal-invitation']);
    $this->actingAs($staff);

    $list = Livewire::test(ListClubMembers::class)->assertActionVisible('inviteNewMember')
        ->assertActionVisible('pendingInvitations')
        ->assertDontSee(__('members.invite_pending'));
    $list->callAction('inviteNewMember', ['email' => 'New.Member@example.com'])->assertNotified()
        ->assertDontSee('New.Member@example.com')->assertDontSee(__('members.invite_pending'));
    $list->mountAction('pendingInvitations')->assertActionMounted('pendingInvitations')
        ->assertMountedActionModalSee(['ID#1', 'New.Member@example.com', '28.03.2026 13:34', __('members.invite_pending')])
        ->unmountAction();
    $obsolete = lastMemberPortalLink('registration');
    $this->travelTo(now()->parse('2026-03-29 12:50', 'UTC'));
    $list->callAction('inviteNewMember', ['email' => 'new.member@example.com'])->assertNotified();
    $list->mountAction('pendingInvitations')
        ->assertMountedActionModalSee(['new.member@example.com', '29.03.2026 14:50'])
        ->assertMountedActionModalDontSee(['ID#2', '28.03.2026 13:34'])
        ->unmountAction();
    $secret = lastMemberPortalLink('registration');

    $this->assertDatabaseCount('club_members', 0);
    $this->assertDatabaseCount('club_member_invitations', 1);
    $this->get(route('member-portal.registration'))->assertInertia(fn (AssertableInertia $page) => $page
        ->component('ClubMembers/Access')->where('mode', 'registration')->missing('auth'));

    $check = route('member-portal.registration.check');
    $this->postJson($check, ['token' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('token');
    $this->postJson($check, ['token' => $obsolete])->assertUnprocessable()->assertJsonValidationErrors('token');
    $this->postJson($check, ['token' => $secret])->assertNoContent();

    $registration = route('member-portal.registration.redeem');
    $profile = [
        'sona_name' => 'Silver Fox',
        'first_name' => 'Alex',
        'city' => 'Berlin',
        'birth_date' => '29.02.2000',
        'email' => 'different@example.com',
        'joined_at' => '2000-01-01',
        'password' => 'new-member-password',
        'password_confirmation' => 'new-member-password',
    ];

    $this->post($registration, ['token' => $obsolete, ...$profile])->assertSessionHasErrors('token');
    $this->post($registration, ['token' => $secret, ...$profile, 'password_confirmation' => 'wrong'])->assertSessionHasErrors('password');
    $this->post($registration, ['token' => $secret, ...$profile, 'birth_date' => '31.02.2000'])->assertSessionHasErrors('birth_date');
    $this->assertDatabaseCount('club_members', 0);

    $this->post($registration, ['token' => $secret, ...$profile])->assertRedirect(route('member-portal.login'));
    $member = ClubMember::query()->sole();
    expect($member->email)->toBe('new.member@example.com')
        ->and($member->first_name)->toBe('Alex')
        ->and($member->city)->toBe('Berlin')
        ->and($member->birth_date?->toDateString())->toBe('2000-02-29')
        ->and($member->canUsePortal())->toBeTrue();

    $this->postJson($check, ['token' => $secret])->assertUnprocessable()->assertJsonValidationErrors('token');
    $this->post($registration, ['token' => $secret, ...$profile])->assertSessionHasErrors('token');
    $entry = $member->changes()->sole();
    expect($entry->field)->toBe(ClubMemberChange::PORTAL_REGISTERED)
        ->and($entry->changed_by_member)->toBeTrue()
        ->and($entry->staff_id)->toBeNull();
    $this->assertDatabaseCount('club_member_invitations', 0);
    Mail::assertSentCount(3);
    Mail::assertSent(ClubMemberPortalLink::class, fn (ClubMemberPortalLink $mail): bool => $mail->purpose === 'registration-confirmed'
        && $mail->hasTo('new.member@example.com'));

    $this->post(route('member-portal.authenticate'), ['login_id' => 'Silver Fox', 'password' => $profile['password']])
        ->assertRedirect(route('member-portal.profile'));
    $this->assertAuthenticatedAs($member->portalAccount, ClubMemberAccount::GUARD);
    $this->get(route('member-portal.profile'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('profile.birth_date', '2000-02-29'));

    $this->actingAs($staff, 'web');
    Livewire::test(ListClubMembers::class)->assertCanSeeTableRecords([$member])
        ->mountAction('pendingInvitations')->assertMountedActionModalSee(__('members.no_pending_invitations'));
});

test('a rejected confirmation email preserves the registration and logs the SMTP code', function (): void {
    Mail::fake();
    Log::spy();
    $this->actingAs(memberPortalStaff(['view-any', 'view', 'create', 'send-portal-invitation']));
    Livewire::test(ListClubMembers::class)->callAction('inviteNewMember', ['email' => 'new@example.com'])->assertNotified();
    $secret = lastMemberPortalLink('registration');

    Mail::shouldReceive('to')->once()->with('new@example.com')
        ->andThrow(new UnexpectedResponseException('Test SMTP rejection', 550));

    $this->post(route('member-portal.registration.redeem'), [
        'token' => $secret,
        'sona_name' => 'New Fox',
        'password' => 'new-member-password',
        'password_confirmation' => 'new-member-password',
    ])->assertRedirect(route('member-portal.login'))
        ->assertSessionHas('member_portal_status', __('member-portal.registration_confirmation_failed'));

    $this->assertDatabaseCount('club_member_accounts', 1);
    $this->assertDatabaseCount('club_member_invitations', 0);
    Log::shouldHaveReceived('warning')->once()->with('Club member registration email delivery failed', [
        'purpose' => 'registration-confirmed',
        'exception' => UnexpectedResponseException::class,
        'smtp_code' => 550,
    ]);
});

test('creating members and sending portal invitations both require permission to invite from the member list', function (string $permission): void {
    Mail::fake();
    $this->actingAs(memberPortalStaff(['view-any', 'view', $permission]));

    Livewire::test(ListClubMembers::class)->assertActionHidden('inviteNewMember');

    Mail::assertNothingSent();
    $this->assertDatabaseCount('club_member_invitations', 0);
})->with(['create', 'send-portal-invitation']);

test('staff can revoke one pending invitation after confirming and its registration link stops working', function (): void {
    Mail::fake();
    $staff = memberPortalStaff(['view-any', 'view', 'create', 'send-portal-invitation']);
    $this->actingAs($staff);
    $registration = app(ClubMemberRegistration::class);
    $registration->invite('revoke@example.com', $staff);
    $revokedLink = lastMemberPortalLink('registration');
    $registration->invite('keep@example.com', $staff);
    $otherLink = lastMemberPortalLink('registration');
    $invitation = collect($registration->pendingInvitations($staff))->firstWhere('email', 'revoke@example.com');
    $action = TestAction::make('revokeInvitation')->arguments(['email' => $invitation['email'], 'version' => $invitation['version']]);

    $component = Livewire::test(ListClubMembers::class)->mountAction('pendingInvitations')
        ->assertMountedActionModalSee([__('members.revoke_invitation'), $invitation['version']])
        ->mountAction($action)->assertActionMounted(['pendingInvitations', $action])
        ->assertMountedActionModalSee(__('members.revoke_invitation_description', ['email' => $invitation['email']]));
    $this->assertDatabaseCount('club_member_invitations', 2);

    $component->callMountedAction()->assertNotified(__('members.invitation_revoked'))
        ->assertActionMounted('pendingInvitations')
        ->assertMountedActionModalSee('keep@example.com')->assertMountedActionModalDontSee('revoke@example.com');

    $check = route('member-portal.registration.check');
    $this->postJson($check, ['token' => $revokedLink])->assertUnprocessable()->assertJsonValidationErrors('token');
    $this->post(route('member-portal.registration.redeem'), [
        'token' => $revokedLink,
        'sona_name' => 'New Fox',
        'password' => 'new-member-password',
        'password_confirmation' => 'new-member-password',
    ])->assertSessionHasErrors('token');
    $this->postJson($check, ['token' => $otherLink])->assertNoContent();
    $this->assertDatabaseCount('club_members', 0);
    Mail::assertSentCount(2);
});

test('revoking an outdated invitation keeps the replacement link active even after a resend in the same second', function (): void {
    Mail::fake();
    $this->freezeTime();
    $staff = memberPortalStaff(['view-any', 'view', 'create', 'send-portal-invitation']);
    $this->actingAs($staff);
    $registration = app(ClubMemberRegistration::class);
    $registration->invite('resend@example.com', $staff);
    [$original] = $registration->pendingInvitations($staff);
    $action = TestAction::make('revokeInvitation')->arguments(['email' => $original['email'], 'version' => $original['version']]);
    $component = Livewire::test(ListClubMembers::class)->mountAction(['pendingInvitations', $action]);
    $registration->invite('resend@example.com', $staff);

    $component->callMountedAction()->assertNotified(__('members.invitation_no_longer_current'))
        ->assertActionMounted('pendingInvitations')->assertMountedActionModalSee('resend@example.com');

    $this->assertDatabaseCount('club_member_invitations', 1);
    $this->postJson(route('member-portal.registration.check'), ['token' => lastMemberPortalLink('registration')])->assertNoContent();
});

test('revoking an invitation requires permission to manage pending invitations', function (): void {
    Mail::fake();
    $staff = memberPortalStaff(['view-any', 'view', 'create', 'send-portal-invitation']);
    $registration = app(ClubMemberRegistration::class);
    $registration->invite('pending@example.com', $staff);
    [$invitation] = $registration->pendingInvitations($staff);
    $viewer = memberPortalStaff(['view-any', 'view', 'create']);

    expect(fn () => $registration->revokeInvitation($invitation['email'], $invitation['version'], $viewer))
        ->toThrow(AuthorizationException::class);

    $this->assertDatabaseCount('club_member_invitations', 1);
});

test('an invitation cannot register a duplicate sona name or be redeemed after expiry', function (): void {
    Mail::fake();
    $this->freezeTime();
    ClubMember::factory()->create(['sona_name' => 'Silver Fox']);
    $inviter = memberPortalStaff(['view-any', 'view', 'create', 'send-portal-invitation']);
    $this->actingAs($inviter);
    Livewire::test(ListClubMembers::class)->callAction('inviteNewMember', ['email' => 'new@example.com'])->assertNotified();

    $registration = route('member-portal.registration.redeem');
    $data = [
        'token' => lastMemberPortalLink('registration'),
        'sona_name' => 'silver fox',
        'password' => 'new-member-password',
        'password_confirmation' => 'new-member-password',
    ];
    $this->post($registration, $data)->assertSessionHasErrors('sona_name');

    $this->actingAs(memberPortalStaff(['view-any', 'view']));
    Livewire::test(ListClubMembers::class)->assertActionHidden('pendingInvitations')
        ->mountAction('pendingInvitations')->assertActionNotMounted('pendingInvitations')
        ->assertDontSee('new@example.com');

    $this->travel(48)->hours();
    $this->actingAs($inviter);
    Livewire::test(ListClubMembers::class)->mountAction('pendingInvitations')
        ->assertMountedActionModalSee(__('members.no_pending_invitations'))
        ->assertMountedActionModalDontSee('new@example.com');

    $this->postJson(route('member-portal.registration.check'), ['token' => $data['token']])
        ->assertUnprocessable()->assertJsonValidationErrors('token');
    $this->post($registration, [...$data, 'sona_name' => 'New Fox'])->assertSessionHasErrors('token');
    $this->assertDatabaseCount('club_members', 1);
    Mail::assertSentCount(1);
});

test('a failed resend leaves the last delivered registration link usable and reports matching deleted members', function (?string $deletedMemberEmail, ?string $hint): void {
    $mail = Mail::fake();
    if ($deletedMemberEmail !== null) {
        ClubMember::factory()->create(['email' => $deletedMemberEmail, 'deleted_at' => now()]);
    }
    $this->actingAs(memberPortalStaff(['view-any', 'view', 'create', 'send-portal-invitation']));
    $list = Livewire::test(ListClubMembers::class);
    $list->callAction('inviteNewMember', ['email' => 'new@example.com'])->assertNotified();
    $secret = lastMemberPortalLink('registration');

    Mail::shouldReceive('to')->once()->with('new@example.com')->andThrow(new RuntimeException('Mail delivery failed'));
    $notification = FilamentNotification::make()->title(__('members.mail_failed'))->danger();
    if ($hint !== null) {
        $notification->body(__($hint));
    }
    $list->callAction('inviteNewMember', ['email' => 'new@example.com'])->assertNotified($notification);

    Mail::swap($mail);
    $this->post(route('member-portal.registration.redeem'), [
        'token' => $secret,
        'sona_name' => 'New Fox',
        'password' => 'new-member-password',
        'password_confirmation' => 'new-member-password',
    ])->assertRedirect(route('member-portal.login'));

    Mail::assertSentCount(2);
    expect(ClubMember::query()->count())->toBe(1);
})->with([
    'no deleted member' => [null, null],
    'different address in the recycle bin' => ['other@example.com', null],
    'matching address in the recycle bin' => ['NEW@example.com', 'member-portal.invitation_deleted_member_hint'],
]);

test('staff can invite two distinct accounts with the same address and only the latest link activates a member', function (): void {
    Mail::fake();
    $staff = memberPortalStaff(['view-any', 'view', 'send-portal-invitation']);
    $members = ClubMember::factory()->count(2)->create(['email' => 'shared@example.com']);
    $this->actingAs($staff);

    $invite = fn (ClubMember $member) => Livewire::test(ViewClubMember::class, ['record' => $member->id])
        ->callAction('sendPortalInvitation')->assertNotified();

    $invite($members[0]);
    $obsolete = lastMemberPortalLink(ClubMemberToken::ACTIVATION);
    $invite($members[1]);
    $invite($members[0]);
    $secret = lastMemberPortalLink(ClubMemberToken::ACTIVATION);
    $account = $members[0]->portalAccount()->firstOrFail();

    Mail::assertSentCount(3);
    Mail::assertSent(ClubMemberPortalLink::class, fn (ClubMemberPortalLink $mail): bool => $mail->hasTo('shared@example.com')
        && $mail->loginId === $members[1]->sona_name);
    expect($account->password)->toBeNull()
        ->and($account->tokens()->sole()->digest)->toBe(hash('sha256', $secret));

    $newPassword = ['password' => 'my-new-member-password', 'password_confirmation' => 'my-new-member-password'];
    $this->get(route('member-portal.activation'))->assertInertia(fn (AssertableInertia $page) => $page->component('ClubMembers/Access')->where('mode', 'activation')->missing('auth'));
    $this->post(route('member-portal.activation.redeem'), ['token' => $obsolete, ...$newPassword])->assertSessionHasErrors('token');
    $this->assertGuest(ClubMemberAccount::GUARD);
    $this->post(route('member-portal.activation.redeem'), ['token' => $secret, ...$newPassword])->assertRedirect();
    $this->assertAuthenticatedAs($account, ClubMemberAccount::GUARD);
    $this->assertAuthenticatedAs($staff, 'web');
    expect(Hash::check($newPassword['password'], $account->refresh()->password))->toBeTrue();
    $this->post(route('member-portal.activation.redeem'), ['token' => $secret, ...$newPassword])->assertSessionHasErrors('token');
    $entries = $members[0]->changes()->orderBy('id')->get();
    expect($entries->pluck('field')->all())->toBe([
        ClubMemberChange::PORTAL_ACCOUNT_CREATED, ClubMemberChange::PORTAL_ACTIVATION_SENT,
        ClubMemberChange::PORTAL_ACTIVATION_SENT, ClubMemberChange::PORTAL_ACTIVATED,
    ])->and($entries->pluck('staff_id')->all())->toBe([$staff->id, $staff->id, $staff->id, null])
        ->and($entries->pluck('changed_by_member')->all())->toBe([false, false, false, true]);
    $this->post(route('member-portal.logout'))->assertRedirect();
    $this->assertGuest(ClubMemberAccount::GUARD);
    $this->assertAuthenticatedAs($staff, 'web');
});

test('staff can resend login details and reset an activated member account', function (): void {
    Mail::fake();
    $staff = memberPortalStaff(['view-any', 'view', 'send-portal-invitation', 'view-history']);
    $account = ClubMemberAccount::factory()->create();
    $member = $account->member;
    $previousPassword = $account->password;
    $previousVersion = $account->fresh()->session_version;
    $this->actingAs($staff);

    Livewire::test(ViewClubMember::class, ['record' => $member->id])
        ->callAction('sendPortalInvitation')->assertNotified();
    Mail::assertSent(ClubMemberPortalLink::class, fn (ClubMemberPortalLink $mail): bool => $mail->purpose === 'access'
        && $mail->loginId === $member->sona_name && $mail->url === route('member-portal.login') && $mail->hasTo($member->email));
    expect($account->fresh()->password)->toBe($previousPassword)
        ->and($account->fresh()->session_version)->toBe($previousVersion);

    $this->actingAs(memberPortalStaff(['view-any', 'view']));
    Livewire::test(ViewClubMember::class, ['record' => $member->id])
        ->assertActionHidden('resetPortalAccess')
        ->mountAction('resetPortalAccess')->assertActionNotMounted('resetPortalAccess');
    expect($account->fresh()->password)->toBe($previousPassword);
    $this->actingAs($staff);
    Livewire::test(ViewClubMember::class, ['record' => $member->id])
        ->callAction('resetPortalAccess')->assertNotified();
    expect($account->fresh()->password)->toBeNull()
        ->and($account->fresh()->session_version)->toBe($previousVersion + 1);
    $this->post(route('member-portal.authenticate'), ['login_id' => $member->sona_name, 'password' => 'member-password-test'])
        ->assertSessionHasErrors('login_id');
    $this->post(route('member-portal.activation.redeem'), [
        'token' => lastMemberPortalLink(ClubMemberToken::ACTIVATION),
        'password' => 'replacement-member-password',
        'password_confirmation' => 'replacement-member-password',
    ])->assertRedirect();
    expect(Hash::check('replacement-member-password', $account->fresh()->password))->toBeTrue();
    $entries = $member->changes()->orderBy('id')->get();
    expect($entries->pluck('field')->all())->toBe([
        ClubMemberChange::PORTAL_ACCESS_SENT, ClubMemberChange::PORTAL_ACCESS_RESET, ClubMemberChange::PORTAL_ACTIVATED,
    ])->and($entries->pluck('staff_id')->all())->toBe([$staff->id, $staff->id, null]);
    expect($entries->first()->previous_value)->toBeNull()
        ->and($entries->first()->new_value)->toBeNull();
    Livewire::test(ChangesRelationManager::class, ['ownerRecord' => $member, 'pageClass' => ViewClubMember::class])
        ->assertCanSeeTableRecords($entries)->assertSee(__('members.portal_access_sent'));
});

test('a failed access email preserves the existing member access without creating a history entry', function (string $action): void {
    $staff = memberPortalStaff(['view-any', 'view', 'send-portal-invitation']);
    $account = ClubMemberAccount::factory()->create();
    $password = $account->password;
    $version = $account->fresh()->session_version;
    $this->actingAs($staff);
    Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('Mailer unavailable'));

    Livewire::test(ViewClubMember::class, ['record' => $account->club_member_id])
        ->callAction($action)->assertNotified();
    expect($account->fresh()->password)->toBe($password)
        ->and($account->fresh()->session_version)->toBe($version);
    $this->assertDatabaseCount('club_member_tokens', 0);
    $this->assertDatabaseCount('club_member_changes', 0);
})->with(['login details' => 'sendPortalInvitation', 'reset link' => 'resetPortalAccess']);

test('a failed activation email records the portal account creation without recording a send', function (): void {
    $staff = memberPortalStaff(['view-any', 'view', 'send-portal-invitation']);
    $member = ClubMember::factory()->create();
    $this->actingAs($staff);
    Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('Mailer unavailable'));

    Livewire::test(ViewClubMember::class, ['record' => $member->id])
        ->callAction('sendPortalInvitation')->assertNotified(FilamentNotification::make()->title(__('members.mail_failed'))->danger());

    expect($member->portalAccount()->exists())->toBeTrue();
    $entry = $member->changes()->sole();
    expect($entry->field)->toBe(ClubMemberChange::PORTAL_ACCOUNT_CREATED)
        ->and($entry->staff_id)->toBe($staff->id);
});

test('login follows the current sona name and rejects ambiguous names', function (): void {
    $account = ClubMemberAccount::factory()->create();
    $member = $account->member;
    $oldName = $member->sona_name;
    $member->update(['sona_name' => 'Silver Fox']);

    $this->post(route('member-portal.authenticate'), ['login_id' => $oldName, 'password' => 'member-password-test'])
        ->assertSessionHasErrors('login_id');
    $this->post(route('member-portal.authenticate'), ['login_id' => '  SILVER FOX  ', 'password' => 'member-password-test'])
        ->assertRedirect(route('member-portal.profile'));
    $this->post(route('member-portal.logout'));

    ClubMemberAccount::factory()->for(ClubMember::factory()->create(['sona_name' => 'silver fox']), 'member')->create();
    $this->post(route('member-portal.authenticate'), ['login_id' => 'Silver Fox', 'password' => 'member-password-test'])
        ->assertSessionHasErrors('login_id');
});

test('password reset ignores deleted members with the same sona name', function (): void {
    Mail::fake();
    $deleted = ClubMemberAccount::factory()->for(ClubMember::factory()->create(['sona_name' => 'Silver Fox']), 'member')->create();
    $active = ClubMemberAccount::factory()->for(ClubMember::factory()->create(['sona_name' => 'silver fox']), 'member')->create();
    $deleted->member->delete();

    $this->post(route('member-portal.request-reset'), ['login_id' => '  SILVER FOX  '])
        ->assertRedirect(route('member-portal.forgot-password'))->assertSessionHasNoErrors();

    Mail::assertSent(ClubMemberPortalLink::class, fn (ClubMemberPortalLink $mail): bool => $mail->purpose === ClubMemberToken::RESET
        && $mail->hasTo($active->member->email));
    Mail::assertSentCount(1);
    expect($active->tokens()->sole()->purpose)->toBe(ClubMemberToken::RESET)
        ->and($deleted->tokens()->exists())->toBeFalse();
});

test('password reset asks for the account email when active sona names match', function (): void {
    Mail::fake();
    $first = ClubMemberAccount::factory()->for(ClubMember::factory()->create(['sona_name' => 'Silver Fox']), 'member')->create();
    $second = ClubMemberAccount::factory()->for(ClubMember::factory()->create([
        'sona_name' => 'silver fox', 'email' => 'second@example.com',
    ]), 'member')->create();
    $url = route('member-portal.request-reset');
    $form = route('member-portal.forgot-password');
    $name = ['login_id' => 'Silver Fox'];

    $this->from($form)->post($url, $name)
        ->assertRedirect($form)->assertSessionHasErrors(['email' => __('member-portal.reset_email_required')]);
    $this->get($form)->assertInertia(fn (AssertableInertia $page) => $page
        ->component('ClubMembers/Access')->where('errors.email', __('member-portal.reset_email_required')));
    Mail::assertNothingSent();
    $this->assertDatabaseCount('club_member_tokens', 0);

    $this->post($url, [...$name, 'email' => 'unrelated@example.com'])
        ->assertRedirect($form)->assertSessionHas('member_portal_status', __('member-portal.reset_requested'));
    Mail::assertNothingSent();
    $this->assertDatabaseCount('club_member_tokens', 0);

    $this->post($url, [...$name, 'email' => 'SECOND@example.com'])
        ->assertRedirect($form)->assertSessionHasNoErrors();

    Mail::assertSent(ClubMemberPortalLink::class, fn (ClubMemberPortalLink $mail): bool => $mail->purpose === ClubMemberToken::RESET
        && $mail->hasTo('second@example.com'));
    Mail::assertSentCount(1);
    expect($second->tokens()->sole()->purpose)->toBe(ClubMemberToken::RESET)
        ->and($first->tokens()->exists())->toBeFalse();
});

test('invitation permission and active membership control the Filament action', function (): void {
    Mail::fake();
    $staff = memberPortalStaff(['view-any', 'view']);
    $member = ClubMember::factory()->create();
    $this->actingAs($staff);

    Livewire::test(ViewClubMember::class, ['record' => $member->id])->assertActionHidden('sendPortalInvitation')
        ->mountAction('sendPortalInvitation')->assertActionNotMounted('sendPortalInvitation');
    $staff->givePermissionTo(Permission::findOrCreate('send-portal-invitation-ClubMember', 'web'));

    foreach ([['joined_at' => null], ['left_at' => today()->subDay()->toDateString()], ['joined_at' => today()->addDays(2)->toDateString()]] as $dates) {
        $inactive = ClubMember::factory()->create($dates);
        Livewire::test(ViewClubMember::class, ['record' => $inactive->id])->assertActionHidden('sendPortalInvitation')
            ->mountAction('sendPortalInvitation')->assertActionNotMounted('sendPortalInvitation');
    }

    Mail::assertNothingSent();
    $this->assertDatabaseCount('club_member_accounts', 0);
});

test('a member can edit only their own profile and managers receive one notification over both channels', function (): void {
    Notification::fake();
    $direct = memberPortalStaff();
    $role = Role::findOrCreate('Membership staff', 'web');
    $role->syncPermissions(['view-any-ClubMember', 'view-ClubMember', 'update-ClubMember']);
    $viaRole = User::factory()->create()->assignRole($role)->givePermissionTo('update-ClubMember');
    $master = User::factory()->create()->assignRole(Role::findOrCreate('Master', 'web'));
    $viewer = memberPortalStaff(['view-any', 'view']);
    $locked = memberPortalStaff();
    $locked->update(['locked' => true]);
    $account = ClubMemberAccount::factory()->create();
    $member = $account->member;
    $other = ClubMember::factory()->create(['first_name' => 'Other member']);

    $this->get('/members')->assertRedirect('/members/profile');
    $this->get('/members/profile')->assertRedirect('/members/login');
    $this->post(route('member-portal.authenticate'), ['login_id' => strtoupper($account->member->sona_name), 'password' => 'member-password-test'])
        ->assertRedirect(route('member-portal.profile'));
    $this->assertGuest('web');
    $this->get(route('member-portal.profile'))->assertInertia(fn (AssertableInertia $page) => $page->component('ClubMembers/Profile')
        ->where('profile.first_name', $member->first_name)->missing('profile.comment')->missing('auth'));

    $this->patch(route('member-portal.profile.update'), [
        'id' => $other->id,
        'first_name' => 'Updated first',
        'city' => 'Updated city',
        'left_at' => '2024-01-01',
        'comment' => 'Injected',
        'email' => 'unverified@example.com',
    ])->assertRedirect(route('member-portal.profile'))->assertSessionHasNoErrors();

    expect($member->fresh()->only(['first_name', 'city', 'left_at', 'comment', 'email']))
        ->toBe(['first_name' => 'Updated first', 'city' => 'Updated city', 'left_at' => null, 'comment' => null, 'email' => $member->email])
        ->and($other->fresh()->first_name)->toBe('Other member');
    $change = $member->changes()->where('field', 'first_name')->sole();
    expect($change->previous_value)->toBe($member->first_name)
        ->and($change->new_value)->toBe('Updated first')
        ->and($change->getRawOriginal('new_value'))->not->toBe('Updated first');

    foreach ([$direct, $viaRole, $master] as $recipient) {
        Notification::assertSentTo($recipient, ClubMemberProfileChanged::class, function (ClubMemberProfileChanged $notice, array $channels) use ($member, $recipient): bool {
            expect($notice->toMail($recipient)->subject)->toContain($member->sona_name);

            return $notice->memberId === $member->id && $notice->fields === ['first_name', 'city'] && $channels === ['database', 'mail'];
        });
    }

    Notification::assertNotSentTo([$viewer, $locked], ClubMemberProfileChanged::class);
    Notification::assertCount(3);
    $this->patch(route('member-portal.profile.update'), ['first_name' => 'Updated first'])->assertSessionHasNoErrors();
    Notification::assertCount(3);
    expect($member->changes()->count())->toBe(2);
});

test('the confirmed address change creates history and invalidates outstanding reset links', function (): void {
    Mail::fake();
    Notification::fake();
    $staff = memberPortalStaff();
    $account = ClubMemberAccount::factory()->create();
    $member = $account->member;
    $oldEmail = $member->email;
    $this->post(route('member-portal.authenticate'), ['login_id' => $account->member->sona_name, 'password' => 'member-password-test']);
    $this->post(route('member-portal.request-reset'), ['login_id' => $account->member->sona_name])->assertRedirect(route('member-portal.forgot-password'));
    $resetToken = lastMemberPortalLink(ClubMemberToken::RESET);
    Mail::assertSent(ClubMemberPortalLink::class, fn (ClubMemberPortalLink $mail): bool => $mail->purpose === ClubMemberToken::RESET && $mail->hasTo($oldEmail));

    $this->patch(route('member-portal.email.update'), ['email' => 'pending@example.com', 'current_password' => 'wrong'])
        ->assertSessionHasErrors('current_password');
    $this->patch(route('member-portal.email.update'), ['email' => 'pending@example.com', 'current_password' => 'member-password-test'])
        ->assertSessionHasNoErrors();
    $obsolete = lastMemberPortalLink(ClubMemberToken::EMAIL_CHANGE);
    $this->patch(route('member-portal.email.update'), ['email' => 'confirmed@example.com', 'current_password' => 'member-password-test'])
        ->assertSessionHasNoErrors();
    $latest = lastMemberPortalLink(ClubMemberToken::EMAIL_CHANGE);
    Mail::assertSent(ClubMemberPortalLink::class, fn (ClubMemberPortalLink $mail): bool => $mail->purpose === ClubMemberToken::EMAIL_CHANGE && $mail->hasTo('confirmed@example.com'));
    expect($member->fresh()->email)->toBe($oldEmail);
    Notification::assertNothingSent();
    $this->get(route('member-portal.email-change'))->assertSuccessful();
    $this->post(route('member-portal.email-change.redeem'), ['token' => $obsolete])->assertSessionHasErrors('token');
    $this->post(route('member-portal.email-change.redeem'), ['token' => $latest])->assertRedirect(route('member-portal.profile'));
    expect($member->fresh()->email)->toBe('confirmed@example.com')
        ->and($member->changes()->sole()->previous_value)->toBe($oldEmail);
    Notification::assertSentTo($staff, ClubMemberProfileChanged::class);
    $this->post(route('member-portal.reset.redeem'), [
        'token' => $resetToken, 'password' => 'new-reset-password', 'password_confirmation' => 'new-reset-password',
    ])->assertSessionHasErrors('token');
});

test('password changes and resets validate credentials and revoke older member sessions', function (): void {
    Mail::fake();
    Notification::fake();
    memberPortalStaff();
    $account = ClubMemberAccount::factory()->create();
    $this->post(route('member-portal.authenticate'), ['login_id' => $account->member->sona_name, 'password' => 'member-password-test']);
    $oldVersion = $account->session_version ?? $account->fresh()->session_version;
    $this->patch(route('member-portal.password.update'), [
        'current_password' => 'wrong', 'password' => 'new-member-password', 'password_confirmation' => 'new-member-password',
    ])->assertSessionHasErrors('current_password');
    $this->patch(route('member-portal.password.update'), [
        'current_password' => 'member-password-test', 'password' => 'new-member-password', 'password_confirmation' => 'different-password',
    ])->assertSessionHasErrors('password');
    $this->patch(route('member-portal.password.update'), [
        'current_password' => 'member-password-test', 'password' => 'new-member-password', 'password_confirmation' => 'new-member-password',
    ])->assertSessionHasNoErrors();
    Auth::forgetGuards();
    $this->get(route('member-portal.profile'))->assertSuccessful();
    $this->withSession([ClubMemberAccount::SESSION_VERSION => $oldVersion]);
    $this->get(route('member-portal.profile'))->assertRedirect(route('member-portal.login'));

    $this->post(route('member-portal.request-reset'), ['login_id' => $account->member->sona_name]);
    $expired = lastMemberPortalLink(ClubMemberToken::RESET);
    $this->travel(61)->minutes();
    $password = ['password' => 'new-reset-password', 'password_confirmation' => 'new-reset-password'];
    $this->post(route('member-portal.reset.redeem'), ['token' => $expired, ...$password])->assertSessionHasErrors('token');
    $this->post(route('member-portal.request-reset'), ['login_id' => $account->member->sona_name]);
    $secret = lastMemberPortalLink(ClubMemberToken::RESET);
    $this->post(route('member-portal.reset.redeem'), ['token' => $secret, ...$password])->assertRedirect(route('member-portal.login'));
    $this->post(route('member-portal.reset.redeem'), ['token' => $secret, ...$password])->assertSessionHasErrors('token');
    $this->post(route('member-portal.authenticate'), ['login_id' => $account->member->sona_name, 'password' => 'new-member-password'])->assertSessionHasErrors('login_id');
    $this->post(route('member-portal.authenticate'), ['login_id' => $account->member->sona_name, 'password' => $password['password']])->assertRedirect(route('member-portal.profile'));
    Notification::assertNothingSent();
    $this->assertDatabaseCount('club_member_changes', 0);
});

test('a departed member loses their existing session at the start of the departure day', function (): void {
    $this->travelTo(now()->parse('2026-11-22 23:55', 'Europe/Berlin'));
    $member = ClubMember::factory()->create(['left_at' => '2026-11-23']);
    $account = ClubMemberAccount::factory()->for($member, 'member')->create();
    $credentials = ['login_id' => $account->member->sona_name, 'password' => 'member-password-test'];
    $this->post(route('member-portal.authenticate'), $credentials)->assertRedirect(route('member-portal.profile'));

    $this->travel(6)->minutes();
    Auth::forgetGuards();
    $this->get(route('member-portal.profile'))->assertRedirect(route('member-portal.login'));
    $this->post(route('member-portal.authenticate'), $credentials)->assertSessionHasErrors('login_id');
});

test('staff edits appear in the restricted history without triggering a member notification', function (): void {
    Notification::fake();
    $staff = memberPortalStaff(['view-any', 'view', 'update', 'view-history']);
    $viewer = memberPortalStaff(['view-any', 'view']);
    $member = ClubMember::factory()->create();
    $this->actingAs($staff);

    Livewire::test(EditClubMember::class, ['record' => $member->id])
        ->assertSchemaComponentVisible('member-history')
        ->fillForm(['comment' => 'New internal comment'])->call('save')->assertHasNoFormErrors();
    $change = $member->changes()->sole();
    expect($change->field)->toBe('comment')->and($change->staff->is($staff))->toBeTrue();
    Livewire::test(ViewClubMember::class, ['record' => $member->id])->assertSchemaComponentVisible('member-history');
    Livewire::test(ChangesRelationManager::class, ['ownerRecord' => $member, 'pageClass' => ViewClubMember::class])
        ->call('$refresh')->assertCanSeeTableRecords([$change])->assertSee('New internal comment');
    Notification::assertNothingSent();

    $this->actingAs($viewer);
    Livewire::test(ViewClubMember::class, ['record' => $member->id])->assertSchemaComponentHidden('member-history');
    Livewire::test(ChangesRelationManager::class, ['ownerRecord' => $member, 'pageClass' => ViewClubMember::class])->assertForbidden();
});

test('a rolled back change never sends a notification and the panel payload links to the protected record', function (): void {
    $staff = memberPortalStaff();
    $account = ClubMemberAccount::factory()->create();
    $notice = new ClubMemberProfileChanged($account->club_member_id, ['first_name']);
    $staff->notifyNow($notice, ['database']);
    $payload = $staff->notifications()->sole()->data;
    expect($payload['format'])->toBe('filament')
        ->and($payload['actions'][0]['url'])->toBe(route('filament.app.resources.club-members.view', ['record' => $account->club_member_id]))
        ->and($payload['body'])->not->toContain($account->member->first_name);
    $staff->revokePermissionTo('update-ClubMember');
    expect($notice->shouldSend($staff, 'mail'))->toBeFalse();
    $staff->givePermissionTo('update-ClubMember');

    Notification::fake();
    $this->post(route('member-portal.authenticate'), ['login_id' => $account->member->sona_name, 'password' => 'member-password-test']);
    DB::beginTransaction();
    try {
        $this->patch(route('member-portal.profile.update'), ['first_name' => 'Rolled back'])->assertSessionHasNoErrors();
        Notification::assertNothingSent();
    } finally {
        DB::rollBack();
    }

    Notification::assertNothingSent();
    $this->assertDatabaseCount('club_member_changes', 0);
});

test('theming can save and clear a separate member login logo', function (): void {
    config(['filesystems.default' => 'site-assets']);
    Storage::fake('site-assets');
    $disk = Storage::disk('site-assets');
    $disk->put('site_logo/site.png', UploadedFile::fake()->image('site.png')->get());
    $settings = app(ThemeSettings::class);
    $settings->logo = 'site_logo/site.png';
    $settings->save();
    $admin = User::factory()->create()->givePermissionTo(['access-adminpanel', 'access-theme-settings']);
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(ManageTheme::class)
        ->fillForm(['member_login_logo' => UploadedFile::fake()->image('member.webp')])
        ->call('save')->assertHasNoFormErrors();
    $settings->refresh();
    expect($settings->member_login_logo)->toStartWith('member_login_logo/');
    $this->get(route('branding.member-login-logo'))->assertSuccessful()->assertStreamedContent($disk->get($settings->member_login_logo));

    Livewire::test(ManageTheme::class)->fillForm(['member_login_logo' => null])->call('save')->assertHasNoFormErrors();
    expect($settings->refresh()->member_login_logo)->toBeNull();
    $this->get(route('branding.member-login-logo'))->assertStreamedContent($disk->get('site_logo/site.png'));
    $disk->delete('site_logo/site.png');
    $this->get(route('branding.member-login-logo'))->assertSuccessful();
});
