<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Tells a candidate that their request for a remark has been decided. It never contains the score or the note. */
class AppealDecidedMail extends Mailable
{
    public function __construct(public string $name, public string $reference, public string $examTitle, public string $url, public string $howTo) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your remark request has been decided: '.$this->reference);
    }

    public function content(): Content
    {
        return new Content(view: 'mail.appeal-decided');
    }
}
