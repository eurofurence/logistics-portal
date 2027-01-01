<?php

namespace App\Listeners;

use App\Models\User;
use App\Notifications\NewLoginWarning;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SendNewLoginWarning
{
    public function handle(Login $event): void
    {
        $user = $event->user;
        if (! $user instanceof User || $user->locked) {
            return;
        }

        $request = request();
        $device = $request->cookie('login_device');
        if (! is_string($device) || ! Str::isUuid($device)) {
            $device = (string) Str::uuid();
        }

        $ip = $request->ip();
        $deviceHash = hash_hmac('sha256', $device, config('app.key'));
        $ipHash = $ip === null ? null : hash_hmac('sha256', $ip, config('app.key'));

        $changes = DB::transaction(function () use ($user, $deviceHash, $ipHash): ?array {
            $account = User::query()->lockForUpdate()->find($user->getKey());
            if ($account === null || $account->locked) {
                return null;
            }

            $knownDevices = $account->known_login_devices ?? [];
            $knownIps = $account->known_login_ips ?? [];
            $newDevice = ! in_array($deviceHash, $knownDevices, true);
            $newIp = $ipHash !== null && ! in_array($ipHash, $knownIps, true);
            if (! $newDevice && ! $newIp) {
                return null;
            }

            if ($newDevice) {
                $account->known_login_devices = [...$knownDevices, $deviceHash];
            }
            if ($newIp) {
                $account->known_login_ips = [...$knownIps, $ipHash];
            }
            $account->save();

            return ['newDevice' => $newDevice, 'newIp' => $newIp];
        });

        Cookie::queue(cookie('login_device', $device, 60 * 24 * 365, secure: $request->isSecure(), sameSite: 'lax'));

        if ($changes !== null) {
            $warning = new NewLoginWarning($changes['newDevice'], $changes['newIp'], $ip, $request->userAgent());
            rescue(fn () => $user->notify($warning->locale(app()->getLocale())));
        }
    }
}
