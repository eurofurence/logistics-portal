<?php

use Spatie\Backup\BackupDestination\BackupDestination;
use Spatie\Backup\Events\CleanupHasFailed;
use Spatie\Backup\Events\CleanupWasSuccessful;
use Spatie\Backup\Notifications\Notifications\CleanupHasFailedNotification;
use Spatie\Backup\Notifications\Notifications\CleanupWasSuccessfulNotification;
use Tests\TestCase;

uses(TestCase::class);

it('routes cleanup notifications according to the configured Discord webhook', function (string $webhook, array $successChannels, array $failureChannels) {
    $key = 'BACKUP_DISCORD_NOTIFICATION_WEBHOOK';
    $previousWebhook = $_SERVER[$key] ?? null;
    $_SERVER[$key] = $webhook;

    try {
        config(['backup' => require config_path('backup.php')]);
    } finally {
        if ($previousWebhook === null) {
            unset($_SERVER[$key]);
        } else {
            $_SERVER[$key] = $previousWebhook;
        }
    }

    $successNotification = new CleanupWasSuccessfulNotification(new CleanupWasSuccessful(new BackupDestination(null, 'test', 'local')));
    $failureNotification = new CleanupHasFailedNotification(new CleanupHasFailed(new RuntimeException('Cleanup failed')));

    expect($successNotification->via())->toBe($successChannels);
    expect($failureNotification->via())->toBe($failureChannels);
})->with([
    'empty webhook' => ['', [], ['mail']],
    'relative webhook' => ['/api/webhooks/example', [], ['mail']],
    'non-HTTP webhook' => ['ftp://example.test/webhooks/example', [], ['mail']],
    'HTTPS webhook' => ['https://discord.com/api/webhooks/example', ['discord'], ['mail', 'discord']],
]);
