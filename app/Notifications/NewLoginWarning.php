<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

class NewLoginWarning extends Notification implements ShouldQueue
{
    use Queueable;

    public readonly string $occurredAt;

    public function __construct(
        public readonly bool $newDevice,
        public readonly bool $newIp,
        public readonly ?string $ip,
        public readonly ?string $userAgent,
    ) {
        $this->occurredAt = now()->toIso8601String();
        $this->afterCommit();
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject(__('login-security.subject'))
            ->line(__('login-security.intro'))
            ->line(__('login-security.time', ['time' => $this->occurredAt]));

        if ($this->ip !== null) {
            $mail->line(__('login-security.ip', ['ip' => $this->ip]));
        }
        $browser = Str::limit(Str::squish(str_replace('`', '', $this->userAgent ?? '')), 250);
        if ($browser !== '') {
            $mail->line(__('login-security.browser', ['browser' => "`{$browser}`"]));
        }
        if ($this->newDevice) {
            $mail->line(__('login-security.new_device'));
        }
        if ($this->newIp) {
            $mail->line(__('login-security.new_ip'));
        }

        return $mail->line(__('login-security.advice'));
    }
}
