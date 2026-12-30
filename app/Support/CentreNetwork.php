<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\ExamRegistration;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Keeps an exam to the exam centre's computers: candidates can sign in to it, and carry on with it, only
 * from the network addresses listed for their sitting, or else for the exam. Nothing is checked while the
 * organisation has the restriction switched off, or when no addresses are listed.
 */
class CentreNetwork
{
    public const SETTING = 'features.network_restriction';

    public const REFUSED = 'This exam can only be taken on the exam centre\'s computers. Please ask an invigilator.';

    public static function enabled(): bool
    {
        return Settings::on(self::SETTING);
    }

    /**
     * The addresses in force for a candidate: their sitting's own, else the exam's.
     *
     * @return list<string>
     */
    public static function rangesFor(ExamRegistration $registration): array
    {
        $registration->loadMissing('examSession', 'exam');

        return $registration->examSession?->allowed_networks ?: ($registration->exam?->allowed_networks ?: []);
    }

    public static function allows(ExamRegistration $registration, ?string $ip): bool
    {
        if (! self::enabled()) {
            return true;
        }

        $ranges = self::rangesFor($registration);

        return $ranges === [] || ($ip !== null && IpUtils::checkIp($ip, $ranges));
    }

    /**
     * Written to the audit log, so invigilators can see who tried from where. At most once every ten minutes for
     * each candidate and address: an exam page left open outside the centre asks every few seconds.
     */
    public static function recordRefusal(ExamRegistration $registration, ?string $ip, string $when): void
    {
        if (! Cache::add('network-refused:'.$registration->id.':'.$ip, true, now()->addMinutes(10))) {
            return;
        }

        $candidate = $registration->candidate;
        $label = $candidate?->file_number ?? $candidate?->application_number ?? ('#'.$registration->id);

        Audit::record('candidate.network_refused', 'candidates', "Refused {$when} from outside the exam centre's network · {$label} · {$ip}", [
            'actor' => null,
            'subject_type' => 'registration',
            'subject_id' => $registration->id,
            'subject_label' => $label,
            'exam_id' => $registration->exam_id,
            'meta' => ['ip' => $ip, 'when' => $when],
        ]);
    }

    /**
     * The addresses typed into a form, one per line (commas work too), without blanks or repeats.
     *
     * @return list<string>
     */
    public static function parse(?string $text): array
    {
        return array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,]+/', (string) $text) ?: []))));
    }

    /** For a form: one address per line. */
    public static function format(?array $ranges): string
    {
        return implode("\n", $ranges ?? []);
    }

    /**
     * The entries that are not an IP address or a range such as 192.168.10.0/24.
     *
     * @param  list<string>  $entries
     * @return list<string>
     */
    public static function invalid(array $entries): array
    {
        return array_values(array_filter($entries, function (string $entry): bool {
            [$address, $bits] = array_pad(explode('/', $entry, 2), 2, null);
            $max = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? 32 : (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? 128 : null);

            return $max === null || ($bits !== null && (! ctype_digit($bits) || (int) $bits > $max));
        }));
    }

    /**
     * A validation rule for a field holding addresses, one per line.
     *
     * @return list<mixed>
     */
    public static function rules(): array
    {
        return ['nullable', 'string', 'max:2000', function (string $attribute, mixed $value, \Closure $fail): void {
            if ($bad = self::invalid(self::parse((string) $value))) {
                $fail('These are not network addresses: '.implode(', ', array_slice($bad, 0, 5)).'. Write one per line, like 192.168.10.25 or 192.168.10.0/24.');
            }
        }];
    }
}
