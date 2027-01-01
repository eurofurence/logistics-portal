<?php

namespace App\Listeners;

use App\Models\User;
use App\Notifications\FailedLoginWarning;
use Illuminate\Auth\Events\Failed;
use Illuminate\Support\Facades\DB;
use Throwable;

class RecordFailedLogin
{
    private const int LOCK_THRESHOLD = 4;

    /**
     * @throws Throwable
     */
    public function handle(Failed $event): void
    {
        if (! $event->user instanceof User) {
            return;
        }

        $account = DB::transaction(function () use ($event): ?User {
            $account = User::query()->lockForUpdate()->find($event->user->getKey());
            if ($account === null || $account->locked) {
                return null;
            }

            $account->failed_login_attempts++;
            if ($account->failed_login_attempts >= self::LOCK_THRESHOLD) {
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
