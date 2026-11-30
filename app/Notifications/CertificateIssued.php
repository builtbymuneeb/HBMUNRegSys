<?php

namespace App\Notifications;

use App\Models\Certificate;
use App\Support\CertificateRenderer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class CertificateIssued extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Certificate $certificate) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $certificate = $this->certificate->load('template');
        $template = $certificate->template;

        $message = (new MailMessage)
            ->subject($template->emailSubject())
            ->greeting("Dear {$certificate->name},");

        foreach (preg_split('/\R{2,}/', trim($template->emailBody())) as $paragraph) {
            $message->line($paragraph);
        }

        return $message
            ->action('Open my dashboard', route('dashboard'))
            ->line('Please let us know by replying to this email if anything on your certificate needs correcting.')
            ->attachData(app(CertificateRenderer::class)->pdf($certificate), $certificate->fileName(), ['mime' => 'application/pdf']);
    }
}
