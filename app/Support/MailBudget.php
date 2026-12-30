<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Counts the emails the system sends each day, so bulk notices can stop before the
 * email service's daily allowance runs out (Resend's free plan allows 100 a day).
 *
 * Days run midnight to midnight UTC, because that is when Resend resets its own count.
 * Every email counts, but only bulk notices (results are out, a result was corrected) are held back:
 * codes and single decision emails always go out, using the room the limit leaves.
 */
class MailBudget
{
    public static function today(): string
    {
        return now('UTC')->toDateString();
    }

    public static function sentToday(): int
    {
        return (int) DB::table('mail_daily_counts')->where('day', self::today())->value('sent');
    }

    /** Called for every email that goes out. */
    public static function countOne(): void
    {
        DB::table('mail_daily_counts')->upsert(
            [['day' => self::today(), 'sent' => 1, 'created_at' => now(), 'updated_at' => now()]],
            ['day'],
            // Named with its table: PostgreSQL finds a bare "sent" ambiguous here (the new row has one too)
            ['sent' => DB::raw('mail_daily_counts.sent + 1'), 'updated_at' => now()],
        );
    }

    /** The "Bulk emails per day" setting; null when there is no limit. */
    public static function noticeLimit(): ?int
    {
        $limit = Settings::int('mail.notice_daily_limit');

        return $limit > 0 ? $limit : null;
    }

    /** How many more bulk notices may go out today; null when there is no limit. */
    public static function noticesLeftToday(): ?int
    {
        $limit = self::noticeLimit();

        return $limit === null ? null : max(0, $limit - self::sentToday());
    }

    public static function canSendNotice(): bool
    {
        return self::noticesLeftToday() !== 0;
    }

    /** When the count starts again, in the site's own time zone. */
    public static function resetsAt(): CarbonInterface
    {
        return now('UTC')->addDay()->startOfDay()->setTimezone(config('app.timezone'));
    }

    /** "midnight UTC", plus the local time when the site runs on another time zone. */
    public static function resetsAtLabel(): string
    {
        $at = self::resetsAt();

        return $at->utcOffset() === 0 ? 'midnight UTC' : 'midnight UTC ('.$at->format('g:i a').' local time)';
    }
}
