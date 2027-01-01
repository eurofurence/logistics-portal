<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class FailedLoginWarning extends Notification implements ShouldQueue
{
    use Queueable;

    public readonly string $occurredAt;

    public function __construct(
        public readonly int $attempts,
        public readonly bool $locked,
        public readonly ?string $ip,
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
            ->subject(__($this->locked ? 'login-security.locked_subject' : 'login-security.failed_subject'))
            ->line(__('login-security.failed_intro'))
            ->line(__('login-security.time', ['time' => $this->occurredAt]))
            ->line(__('login-security.attempts', ['attempts' => $this->attempts]));

        if ($this->ip !== null) {
            $mail->line(__('login-security.ip', ['ip' => $this->ip]));
        }

        return $mail->line(__($this->locked ? 'login-security.locked_advice' : 'login-security.failed_advice'));
    }
}
