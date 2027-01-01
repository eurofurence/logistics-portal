<?php

namespace App\Listeners;

use App\Models\User;
use App\Notifications\NewLoginWarning;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SendNewLoginWarning
{
    public function handle(Login $event): void
    {
        $user = $event->user;
        if (! $user instanceof User) {
            return;
        }

        $guard = Auth::guard($event->guard);
        $request = request();
        $device = $request->cookie('login_device');
        if (! is_string($device) || ! Str::isUuid($device)) {
            $device = (string) Str::uuid();
        }

        $ip = $request->ip();
        $deviceHash = hash_hmac('sha256', $device, config('app.key'));
        $ipHash = $ip === null ? null : hash_hmac('sha256', $ip, config('app.key'));

        $changes = DB::transaction(function () use ($user, $guard, $deviceHash, $ipHash): ?array {
            $account = User::query()->lockForUpdate()->find($user->getKey());
            if ($account === null || $account->locked) {
                if ($guard instanceof SessionGuard) {
                    $guard->logoutCurrentDevice();
                }

                abort(403, __('middleware.account_is_locked'));
            }

            if ($guard instanceof SessionGuard && ! $guard->viaRemember() && $account->failed_login_attempts > 0) {
                $account->failed_login_attempts = 0;
            }

            $knownDevices = $account->known_login_devices ?? [];
            $knownIps = $account->known_login_ips ?? [];
            $newDevice = ! in_array($deviceHash, $knownDevices, true);
            $newIp = $ipHash !== null && ! in_array($ipHash, $knownIps, true);
            if ($newDevice) {
                $account->known_login_devices = [...$knownDevices, $deviceHash];
            }
            if ($newIp) {
                $account->known_login_ips = [...$knownIps, $ipHash];
            }
            if ($account->isDirty()) {
                $account->save();
            }

            return $newDevice || $newIp ? ['newDevice' => $newDevice, 'newIp' => $newIp] : null;
        });

        Cookie::queue(cookie('login_device', $device, 60 * 24 * 365, secure: $request->isSecure(), sameSite: 'lax'));

        if ($changes !== null) {
            $warning = new NewLoginWarning($changes['newDevice'], $changes['newIp'], $ip, $request->userAgent());
            rescue(fn () => $user->notify($warning->locale(app()->getLocale())));
        }
    }
}
