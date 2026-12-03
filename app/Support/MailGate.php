<?php declare(strict_types=1);

namespace App\Support;

use App\Models\Setting;

class MailGate
{
    public static function enabled(): bool
    {
        // Replace Setting::get(...) with however your app reads a system setting.
        return (bool) Setting::get('mail.enabled', 0);
    }
}
