<?php

namespace App\Console;

use App\Services\ApplicationTime;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\ScheduleMonitor\Models\MonitoredScheduledTaskLogItem;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        $schedule->command('schedule-monitor:sync')->everyFifteenMinutes();
        $schedule->command('files:delete-old')->hourly();
        $schedule->command('events:send-order-notifications')->everyMinute()->withoutOverlapping();
        $schedule->command('orders:send-approval-reminders')
            ->dailyAt('08:00')
            ->timezone(ApplicationTime::timezone())
            ->withoutOverlapping();
        $schedule->command('bills:send-payment-reminders')
            ->dailyAt('08:00')
            ->timezone(ApplicationTime::timezone())
            ->withoutOverlapping();
        $schedule->command('model:prune', ['--model' => MonitoredScheduledTaskLogItem::class])->daily();
        $schedule->call(fn (): int => DB::table('club_member_invitations')->where('expires_at', '<=', now())->delete())
            ->name('prune-club-member-invitations')->daily();

        if (config('app.backup_schedule_active')) {
            // Log::info('Running backup schedule...');
            $schedule->command('backup:with-s3')->daily();
            $schedule->command('backup:clean')->daily();
        }
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }

    protected function scheduleTimezone(): string
    {
        return ApplicationTime::timezone();
    }

    protected $commands = [
        // ..
    ];

    protected function bootstrappers()
    {
        return array_merge(
            parent::bootstrappers(),
        );
    }
}
