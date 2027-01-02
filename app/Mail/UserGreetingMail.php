<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class UserGreetingMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $user,
        public string $mailSubject,
        public string $messageBody,
        public ?string $ctaLabel = 'Open Koko Meet',
        public ?string $ctaUrl = null,
        public string $subtitle = '',
        public ?string $heading = null,
        public ?string $bodyHtml = null,
        public ?string $bodyText = null,
    ) {}

    public function envelope(): Envelope
    {
        $cleanSubject = trim(preg_replace('/[\r\n]+/', ' ', $this->mailSubject) ?? 'Koko Meet');

        return new Envelope(
            subject: $cleanSubject !== '' ? $cleanSubject : 'Koko Meet',
        );
    }

    public function content(): Content
    {
        $paragraphs = array_values(array_filter(
            array_map('trim', preg_split("/\r\n\r\n|\n\n|\r\r/", $this->messageBody) ?: []),
            fn (string $line) => $line !== ''
        ));

        $label = $this->ctaLabel !== null ? trim($this->ctaLabel) : '';
        $url = $this->ctaUrl !== null ? trim($this->ctaUrl) : '';

        return new Content(
            view: 'emails.user-greeting',
            text: 'emails.user-greeting-text',
            with: [
                'user' => $this->user,
                'headline' => ($this->heading !== null && trim($this->heading) !== '') ? trim($this->heading) : $this->mailSubject,
                'subtitle' => $this->subtitle,
                'paragraphs' => $paragraphs,
                'bodyHtml' => $this->bodyHtml,
                'bodyText' => $this->bodyText,
                'ctaLabel' => ($label !== '' && $url !== '') ? $label : null,
                'ctaUrl' => ($label !== '' && $url !== '') ? $url : null,
            ],
        );
    }
}
