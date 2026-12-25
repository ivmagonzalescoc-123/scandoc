<?php

namespace App\Mail;

use App\Models\PendingRegistration;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class VerificationCode extends Mailable
{
    protected string $purpose = 'finish signing up';

    protected string $otherwise = 'If you didn’t sign up, ignore this email and no account is made.';

    public function __construct(public string $firstName, public string $code) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "{$this->code} is your ScanDoc code");
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.verification-code',
            text: 'mail.verification-code-text',
            with: [
                'minutes' => PendingRegistration::MINUTES,
                'purpose' => $this->purpose,
                'otherwise' => $this->otherwise,
            ],
        );
    }
}
