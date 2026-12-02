<?php

declare(strict_types=1);

namespace CorePanel\Support\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class OperationalMailNotification extends Notification
{
    /** @param array<string, mixed> $payload */
    public function __construct(private array $payload) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject($this->payload['title'])
            ->greeting($this->payload['title'])->line($this->payload['message']);
        if ($this->payload['level'] === 'error') {
            $mail->error();
        }
        if ($this->payload['url'] !== null) {
            $mail->action(__('core-panel::notifications.open'), $this->payload['url']);
        }

        return $mail;
    }
}
