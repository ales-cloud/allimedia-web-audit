<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class ContactMail extends Mailable
{
    public function __construct(public readonly string $verificationUrl, public readonly string $purpose)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->purpose === 'erasure' ? 'Allimedia: potvrzení žádosti o výmaz' : 'Allimedia: ověřte e-mail pro report');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.contact');
    }
}
