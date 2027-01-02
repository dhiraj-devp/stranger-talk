<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class NewUserRegisteredMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $user,
        public string $source = 'google',
    ) {}

    public function envelope(): Envelope
    {
        $cleanName = trim(preg_replace('/[\r\n]+/', ' ', (string) $this->user->name) ?? 'New User');

        return new Envelope(
            subject: 'New Koko Meet registration: '.$cleanName,
        );
    }

    public function content(): Content
    {
        $created = $this->user->created_at ?? now();

        return new Content(
            view: 'emails.new-user-registered',
            text: 'emails.new-user-registered-text',
            with: [
                'user' => $this->user,
                'source' => ucfirst($this->source),
                'utcTime' => $created->copy()->utc()->format('Y-m-d H:i:s').' UTC',
                'istTime' => $created->copy()->setTimezone('Asia/Kolkata')->format('Y-m-d h:i A').' IST',
                'adminUrl' => route('admin.users.show', $this->user),
            ],
        );
    }
}
