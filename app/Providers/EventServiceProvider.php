<?php

namespace App\Providers;

use App\Events\BillCreated;
use App\Events\BillStatusChanged;
use App\Listeners\RecordFailedLogin;
use App\Listeners\RemovePushSubscriptionOnLogout;
use App\Listeners\SendBillCreatedNotification;
use App\Listeners\SendBillStatusChangedNotification;
use App\Listeners\SendDatabaseNotificationPush;
use App\Listeners\SendNewLoginWarning;
use App\Listeners\UpdateLastLogin;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Listeners\SendEmailVerificationNotification;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Event;

class EventServiceProvider extends ServiceProvider
{
    /**
     * The event to listener mappings for the application.
     *
     * @var array<class-string, array<int, class-string>>
     */
    protected $listen = [
        NotificationSent::class => [SendDatabaseNotificationPush::class],
        Logout::class => [RemovePushSubscriptionOnLogout::class],
        Failed::class => [RecordFailedLogin::class],
        Login::class => [
            SendNewLoginWarning::class,
            UpdateLastLogin::class,
        ],
        Registered::class => [
            SendEmailVerificationNotification::class,
        ],
        BillCreated::class => [
            SendBillCreatedNotification::class,
        ],
        BillStatusChanged::class => [
            SendBillStatusChangedNotification::class,
        ],
    ];

    /**
     * Register any events for your application.
     */
    public function boot(): void
    {
        //
    }

    /**
     * Determine if events and listeners should be automatically discovered.
     */
    public function shouldDiscoverEvents(): bool
    {
        return false;
    }
}
