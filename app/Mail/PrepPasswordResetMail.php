<?php

namespace App\Mail;

use App\Support\Branding;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The link a practice test student follows to choose a new password. */
class PrepPasswordResetMail extends Mailable
{
    public function __construct(public string $name, public string $url, public int $minutes) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Choose a new password for '.Branding::current()->name().' practice tests');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.prep-password-reset');
    }
}
