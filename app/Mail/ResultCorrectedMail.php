<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Tells a candidate that their result was checked and updated after an answer key was corrected. No score in the email. */
class ResultCorrectedMail extends Mailable
{
    public function __construct(public string $name, public string $examTitle, public string $url, public string $howTo) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your result has been updated: '.$this->examTitle);
    }

    public function content(): Content
    {
        return new Content(view: 'mail.result-corrected');
    }
}
