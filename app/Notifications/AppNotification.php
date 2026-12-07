<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AppNotification extends Notification
{
    public function __construct(public array $payload, public bool $mail = false) {}

    public function via(object $notifiable): array
    {
        return $this->mail ? ['database', 'mail'] : ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return $this->payload;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(strip_tags($this->payload['title'] ?? 'FlowSpace'))
            ->line(strip_tags($this->payload['body'] ?? ''))
            ->action('Open FlowSpace', rtrim(config('app.frontend_url', config('app.url')), '/').'/'.ltrim($this->payload['link'] ?? '', '/'));
    }
}
