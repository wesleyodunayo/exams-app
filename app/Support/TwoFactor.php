<?php

namespace App\Support;

use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Time-based one-time codes (RFC 6238: 6 digits, 30 seconds, SHA-1), as authenticator apps make them,
 * and one-use recovery codes. A code is accepted once only, and up to 30 seconds early or late.
 */
final class TwoFactor
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private const PERIOD = 30;

    public const RECOVERY_CODE_COUNT = 8;

    /** A new secret: 20 random bytes, in base 32 as authenticator apps expect. */
    public static function newSecret(): string
    {
        return self::base32(random_bytes(20));
    }

    /** The code an authenticator app shows for this secret at this time step. */
    public static function codeAt(string $secret, int $timeStep): string
    {
        $hash = hash_hmac('sha1', pack('J', $timeStep), self::fromBase32($secret), true);
        $offset = ord($hash[19]) & 0x0F;
        $number = ((ord($hash[$offset]) & 0x7F) << 24) | (ord($hash[$offset + 1]) << 16) | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);

        return str_pad((string) ($number % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    /** Whether the code is right now, give or take one step, and has not been used before by this account. */
    public static function verify(User $user, string $secret, string $code): bool
    {
        $code = preg_replace('/\s+/', '', $code);

        if (! preg_match('/^\d{6}$/', (string) $code)) {
            return false;
        }

        $now = intdiv(time(), self::PERIOD);

        foreach ([$now - 1, $now, $now + 1] as $step) {
            if (hash_equals(self::codeAt($secret, $step), $code)) {
                // Seen once, refused again: someone watching over a shoulder cannot reuse it
                return Cache::add("staff-2fa-used:{$user->getKey()}:{$step}", true, self::PERIOD * 3);
            }
        }

        return false;
    }

    /**
     * New recovery codes: the plain codes, to show once, and their hashes, to keep.
     *
     * @return array{codes: list<string>, hashes: list<string>}
     */
    public static function newRecoveryCodes(): array
    {
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODE_COUNT; $i++) {
            $codes[] = Str::lower(Str::random(5).'-'.Str::random(5));
        }

        return ['codes' => $codes, 'hashes' => array_map(fn (string $code) => Hash::make($code), $codes)];
    }

    /** Uses up a recovery code if it is one of the account's; each works once. */
    public static function useRecoveryCode(User $user, string $code): bool
    {
        $code = Str::lower(trim($code));
        $hashes = (array) $user->two_factor_recovery_codes;

        foreach ($hashes as $index => $hash) {
            if (Hash::check($code, $hash)) {
                unset($hashes[$index]);
                $user->forceFill(['two_factor_recovery_codes' => array_values($hashes)])->save();

                return true;
            }
        }

        return false;
    }

    /** The otpauth:// link an authenticator app reads from the QR code. */
    public static function uri(User $user, string $secret): string
    {
        $issuer = rawurlencode(str_replace(':', ' ', Branding::current()->name()));
        $account = $user->email;

        return "otpauth://totp/{$issuer}:".rawurlencode($account)."?secret={$secret}&issuer={$issuer}&algorithm=SHA1&digits=6&period=".self::PERIOD;
    }

    /** The QR code of that link, as SVG to put straight into the page. */
    public static function qrSvg(string $uri): string
    {
        $svg = (new Writer(new ImageRenderer(new RendererStyle(200, 1), new SvgImageBackEnd)))->writeString($uri);

        // Drop the XML declaration so it can sit inside HTML
        return trim((string) preg_replace('/^<\?xml[^>]*\?>/', '', $svg));
    }

    private static function base32(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0'))];
        }

        return $out;
    }

    private static function fromBase32(string $secret): string
    {
        $bits = '';
        foreach (str_split(strtoupper(rtrim($secret, '='))) as $char) {
            $position = strpos(self::ALPHABET, $char);
            if ($position !== false) {
                $bits .= str_pad(decbin($position), 5, '0', STR_PAD_LEFT);
            }
        }

        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }

        return $out;
    }
}
