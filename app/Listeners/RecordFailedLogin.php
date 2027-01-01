<?php

namespace App\Listeners;

use App\Models\User;
use App\Notifications\FailedLoginWarning;
use App\Settings\SecuritySettings;
use Illuminate\Auth\Events\Failed;
use Illuminate\Support\Facades\DB;
use Throwable;

class RecordFailedLogin
{
    /**
     * @throws Throwable
     */
    public function handle(Failed $event): void
    {
        if (! $event->user instanceof User) {
            return;
        }

        $lockoutThreshold = app(SecuritySettings::class)->failed_login_lockout_threshold;
        $account = DB::transaction(function () use ($event, $lockoutThreshold): ?User {
            $account = User::query()->lockForUpdate()->find($event->user->getKey());
            if ($account === null || $account->locked) {
                return null;
            }

            $account->failed_login_attempts = min($account->failed_login_attempts + 1, SecuritySettings::MAX_FAILED_LOGIN_ATTEMPTS);
            if ($lockoutThreshold > 0 && $account->failed_login_attempts >= $lockoutThreshold) {
                $account->locked = true;
            }
            $account->save();

            return $account;
        });

        if ($account !== null) {
            $warning = new FailedLoginWarning($account->failed_login_attempts, (bool) $account->locked, request()->ip());
            rescue(fn () => $account->notify($warning->locale(app()->getLocale())));
        }
    }
}
