<?php declare(strict_types=1);

namespace App\Support;

/**
 * One place to ask "is the system allowed to send email right now?"
 * Controlled by the "mail.enabled" system setting (0 = off, 1 = on).
 */
class MailGate
{
    public static function enabled(): bool
    {
        return Settings::int('mail.enabled') === 1;
    }
}
