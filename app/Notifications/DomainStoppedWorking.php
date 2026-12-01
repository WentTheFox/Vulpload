<?php

namespace App\Notifications;

use App\Models\Domain;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Sent once per outage, when a verified custom domain has failed enough consecutive probes to be flagged misconfigured. */
class DomainStoppedWorking extends Notification
{
    public function __construct(public readonly Domain $domain) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $host = $this->domain->host;
        $failing = collect($this->domain->last_check ?? [])->reject(fn ($c) => $c['ok'])->map(fn ($c) => "{$c['name']}: {$c['detail']}");

        $mail = (new MailMessage)
            ->subject(__('domains.mail-subject', ['host' => $host]))
            ->greeting(__('domains.mail-greeting', ['name' => $notifiable->name]))
            ->line(__('domains.mail-intro', ['host' => $host, 'count' => $this->domain->failed_checks]))
            ->line(__('domains.mail-effect'));

        foreach ($failing as $problem) {
            $mail->line('• '.$problem);
        }

        return $mail
            ->action(__('domains.mail-action'), url('/domains'))
            ->line(__('domains.mail-outro'));
    }
}
