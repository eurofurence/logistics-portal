<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\BrandLogoController;
use App\Http\Controllers\ClubMemberFileController;
use App\Http\Controllers\ClubMemberPortalController;
use App\Http\Controllers\ClubMemberSecurityController;
use App\Http\Controllers\OrderArticleImageController;
use App\Http\Controllers\PasskeyLoginController;
use App\Http\Controllers\PasskeyOptionsController;
use App\Http\Controllers\ProfileImageController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\PwaManifestController;
use App\Http\Controllers\SsoController;
use App\Http\Middleware\CheckWhitelist;
use App\Http\Middleware\EnsureClubMemberAccess;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\StartWebSession;
use App\Http\Middleware\UserIsLocked;
use App\Http\Middleware\VerifyCsrfToken;
use App\Models\ClubMemberToken;
use App\Services\PwaConfiguration;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::get('/pwa/manifest.json', PwaManifestController::class)->name('pwa.manifest');
Route::get('/pwa/icon-{size}.png', [PwaManifestController::class, 'icon'])
    ->whereIn('size', PwaConfiguration::ICON_SIZES)->name('pwa.icon');
Route::get('/branding/logo', BrandLogoController::class)->name('branding.logo');
Route::get('/branding/member-login-logo', [BrandLogoController::class, 'memberLogin'])
    ->withoutMiddleware([UserIsLocked::class, CheckWhitelist::class])->name('branding.member-login-logo');
Route::get('/users/{user}/profile-image', ProfileImageController::class)
    ->middleware('auth')->whereNumber('user')->name('users.profile-image');

Route::prefix('members')->name('member-portal.')
    ->withoutMiddleware([UserIsLocked::class, CheckWhitelist::class])
    ->controller(ClubMemberPortalController::class)->group(function (): void {
        Route::redirect('/', '/members/profile')->name('start');
        Route::post('locale', 'updateLocale')->name('locale.update');
        Route::get('login', 'showLogin')->name('login');
        Route::post('login', 'login')->middleware('throttle:member-portal-login')->block()->name('authenticate');
        Route::get('challenge', [ClubMemberSecurityController::class, 'showChallenge'])->name('challenge');
        Route::post('challenge', [ClubMemberSecurityController::class, 'challenge'])
            ->middleware('throttle:member-portal-challenge')->block()->name('challenge.verify');
        Route::post('passkey/options', [ClubMemberSecurityController::class, 'passkeyLoginOptions'])
            ->middleware('throttle:member-portal-token')->block()->name('passkey.options');
        Route::post('passkey/login', [ClubMemberSecurityController::class, 'passkeyLogin'])
            ->middleware('throttle:member-portal-token')->block()->name('passkey.login');
        Route::get('forgot-password', 'showForgotPassword')->name('forgot-password');
        Route::post('forgot-password', 'forgotPassword')->middleware('throttle:member-portal-reset')->name('request-reset');
        Route::get('register', 'showRegistration')->name('registration');
        Route::post('register/check', 'checkRegistration')->middleware('throttle:member-portal-token')->name('registration.check');
        Route::post('register', 'register')->middleware('throttle:member-portal-token')->name('registration.redeem');

        foreach ([
            ClubMemberToken::ACTIVATION => 'activate',
            ClubMemberToken::RESET => 'reset-password',
            ClubMemberToken::EMAIL_CHANGE => 'confirm-email',
        ] as $purpose => $path) {
            Route::get($path, 'showTokenForm')->defaults('purpose', $purpose)->name($purpose);
            Route::post($path, 'redeemToken')->defaults('purpose', $purpose)->name($purpose.'.redeem')->middleware('throttle:member-portal-token')->block();
        }

        Route::middleware(EnsureClubMemberAccess::class)->group(function (): void {
            Route::get('profile', 'showProfile')->name('profile');
            Route::patch('profile', 'updateProfile')->name('profile.update');
            Route::patch('profile/email', 'updateEmail')->middleware('throttle:member-portal-security')->name('email.update');
            Route::patch('profile/password', 'updatePassword')->middleware('throttle:member-portal-security')->name('password.update');
            Route::post('logout', 'logout')->block()->name('logout');

            Route::prefix('profile/security')->name('security.')->middleware('throttle:member-portal-authentication-settings')->group(function (): void {
                Route::post('passkeys/options', [ClubMemberSecurityController::class, 'passkeyRegistrationOptions'])->block()->name('passkeys.options');
                Route::post('passkeys', [ClubMemberSecurityController::class, 'storePasskey'])->block()->name('passkeys.store');
                Route::delete('passkeys/{passkey}', [ClubMemberSecurityController::class, 'destroyPasskey'])->whereNumber('passkey')->block()->name('passkeys.destroy');
                Route::post('authenticator/setup', [ClubMemberSecurityController::class, 'startAuthenticator'])->block()->name('authenticator.setup');
                Route::post('authenticator', [ClubMemberSecurityController::class, 'enableAuthenticator'])->block()->name('authenticator.enable');
                Route::delete('authenticator', [ClubMemberSecurityController::class, 'disableAuthenticator'])->block()->name('authenticator.disable');
            });
        });
    });

foreach ([
    'mitglieder' => 'start',
    'mitglieder/login' => 'login',
    'mitglieder/profil' => 'profile',
    'mitglieder/aktivieren' => ClubMemberToken::ACTIVATION,
    'mitglieder/passwort-vergessen' => 'forgot-password',
    'mitglieder/passwort-zuruecksetzen' => ClubMemberToken::RESET,
    'mitglieder/email-bestaetigen' => ClubMemberToken::EMAIL_CHANGE,
] as $path => $routeName) {
    Route::get($path, fn (): RedirectResponse => to_route('member-portal.'.$routeName))
        ->withoutMiddleware([UserIsLocked::class, CheckWhitelist::class]);
}

Route::middleware(['auth', UserIsLocked::class, CheckWhitelist::class, 'throttle:30,1'])
    ->prefix('push-subscriptions')->name('push-subscriptions.')->group(function (): void {
        Route::post('/', [PushSubscriptionController::class, 'store'])->name('store');
        Route::delete('/', [PushSubscriptionController::class, 'destroy'])->name('destroy');
    });

Route::prefix('passkeys')->middleware(['guest', 'throttle:10,1'])->group(function (): void {
    Route::get('authentication-options', PasskeyOptionsController::class)->name('passkeys.authentication_options');
    Route::post('authenticate', PasskeyLoginController::class)->name('passkeys.login');
});

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
| For Login: /app/oauth/identity
*/

Route::get('/club-members/{member}/files/{media}', ClubMemberFileController::class)
    ->middleware('auth')->whereNumber('member')->whereNumber('media')->name('club-members.files.download');

Route::get('/order-articles/{article}/image/{conversion?}', [OrderArticleImageController::class, 'current'])
    ->middleware('auth')->whereNumber('article')
    ->where('conversion', 'original|thumbnail')->name('order-articles.current-image');

Route::get('/order-articles/{article}/images/{media}/{conversion?}', OrderArticleImageController::class)
    ->middleware('auth')->whereNumber('article')->whereNumber('media')
    ->where('conversion', 'original|thumbnail')->name('order-articles.images');

Route::get('/bills/download-zip/{path}', function (string $path) {
    Log::info('BILL_DOWNLOAD: Route hit', [
        'path' => $path,
        'ip' => request()->ip(),
        'range' => request()->header('Range'),
    ]);

    // Check if link has already been used
    $cacheKey = 'zip_download_used:'.sha1(request()->fullUrl());
    $accessData = Cache::get($cacheKey);

    if ($accessData) {
        // Subsequent request: ONLY allow if it's a range request (for retries/browser behavior)
        if (! request()->header('Range') || $accessData['ip'] !== request()->ip() || now()->diffInMinutes($accessData['time']) > 15) {
            Log::warning('BILL_DOWNLOAD: Link already used or invalid retry', [
                'url' => request()->fullUrl(),
                'ip' => request()->ip(),
                'range' => request()->header('Range'),
            ]);
            abort(403, __('general.link_already_used'));
        }
    } else {
        // Mark as first used
        Cache::put($cacheKey, [
            'ip' => request()->ip(),
            'time' => now(),
        ], now()->addHours(12));
    }

    if (! Storage::disk('local')->exists($path)) {
        Log::error('BILL_DOWNLOAD: File not found', ['path' => $path, 'ip' => request()->ip()]);
        abort(404);
    }

    $fullPath = storage_path('app/'.$path);
    Log::info('BILL_DOWNLOAD: Streaming file', ['path' => $fullPath, 'ip' => request()->ip()]);

    return response()->file($fullPath, [
        'Content-Type' => 'application/zip',
        'Content-Disposition' => 'attachment; filename="'.basename($path).'"',
    ]);
})->name('bills.download-zip')->middleware('signed')->where('path', '.*');

Route::redirect('/', '/app/login')->middleware('guest')->name('start');

Route::prefix('auth')->name('auth.')->group(function (): void {
    Route::get('callback', [SsoController::class, 'legacyCallback'])->middleware('throttle:30,1')->block(30, 5)->name('login.callback');
    Route::post('logout', [AuthController::class, 'logout'])->middleware('auth')->name('logout');
    Route::get('frontchannel-logout', [AuthController::class, 'logoutCallback'])->name('logout.callback');
});

Route::get('/app/oauth/identity', [SsoController::class, 'legacyLogin'])
    ->middleware(['guest', 'throttle:30,1'])->block(30, 5)->name('sso.identity.login');

Route::prefix('auth/sso')->name('sso.')->middleware('throttle:30,1')->group(function (): void {
    Route::get('{provider}/login/{panel}', [SsoController::class, 'login'])
        ->middleware('guest')->block(30, 5)->name('login');
    Route::get('{provider}/link/{panel}', [SsoController::class, 'link'])
        ->middleware(['auth', 'signed'])->block(30, 5)->name('link');
    Route::get('{provider}/test', [SsoController::class, 'test'])
        ->middleware(['auth', 'signed'])->block(30, 5)->name('test');
    Route::get('{provider}/oidc', [SsoController::class, 'oidcCallback'])
        ->block(45, 5)->name('oidc.callback');
    Route::post('{provider}/saml', [SsoController::class, 'samlPost'])
        ->withoutMiddleware([VerifyCsrfToken::class, StartWebSession::class, ShareErrorsFromSession::class, HandleInertiaRequests::class, UserIsLocked::class, CheckWhitelist::class])
        ->name('saml.acs');
    Route::get('{provider}/saml', [SsoController::class, 'samlCallback'])
        ->block(30, 5)->name('saml.complete');
    Route::get('{provider}/saml/metadata', [SsoController::class, 'metadata'])->name('saml.metadata');
});

Route::fallback(fn (): RedirectResponse => redirect()->route('filament.app.auth.login'));

Route::redirect('/app/artisan', '/app')->name('filament.app.pages.artisan');
Route::redirect('/app/manage-login', '/app')->name('filament.app.pages.manage-login');
Route::redirect('/app/manage-theme', '/app')->name('filament.app.pages.manage-theme');
Route::redirect('/app/manage-general', '/app')->name('filament.app.pages.manage-general');
