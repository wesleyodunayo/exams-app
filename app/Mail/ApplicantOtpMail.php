<?php

namespace App\Mail;

use App\Support\Branding;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class ApplicantOtpMail extends Mailable
{
    public function __construct(public string $name, public string $code, public int $minutes) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your '.Branding::current()->name().' verification code');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.applicant-otp');
    }
}
