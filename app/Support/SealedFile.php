<?php

namespace App\Support;

use Closure;
use Generator;
use RuntimeException;

/**
 * An encrypted file of JSON lines, used for backups and exam-hall packages. The lines are gzipped and
 * cut into 1 MB pieces that are each sealed with AES-256-GCM, with the key made from a password
 * (PBKDF2-SHA256). Each piece is bound to the file and its place, and the last is marked, so a file
 * that was cut short, reordered or tampered with is refused rather than half read.
 *
 * The first bytes (the "magic") say what kind of file it is, so one kind is never read as another.
 */
class SealedFile
{
    private const CHUNK_BYTES = 1048576;

    private const ITERATIONS = 300000;

    /**
     * Write a new sealed file to a temporary path and return the path. The callback is handed a
     * function that adds one line (an array, written as JSON).
     *
     * @param  Closure(Closure(array<string, mixed>): void): void  $write
     */
    public static function write(string $magic, string $password, Closure $write): string
    {
        $path = tempnam(sys_get_temp_dir(), 'sealed-');
        $out = fopen($path, 'wb');
        $salt = random_bytes(16);
        $key = self::key($password, $salt, self::ITERATIONS);
        fwrite($out, $magic.$salt.pack('N', self::ITERATIONS));

        $zip = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 9]);
        $pending = '';
        $index = 0;
        $flush = function (string $compressed, bool $last = false) use (&$pending, &$index, $out, $key, $salt, $magic) {
            $pending .= $compressed;

            // Full pieces go out as they fill; the last piece (whatever is left, even nothing) is marked
            while (strlen($pending) > self::CHUNK_BYTES || (! $last && strlen($pending) === self::CHUNK_BYTES)) {
                fwrite($out, self::seal(substr($pending, 0, self::CHUNK_BYTES), $key, $magic, $salt, $index++, false));
                $pending = substr($pending, self::CHUNK_BYTES);
            }

            if ($last) {
                fwrite($out, self::seal($pending, $key, $magic, $salt, $index++, true));
                $pending = '';
            }
        };

        try {
            $write(fn (array $data) => $flush(deflate_add($zip, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n", ZLIB_NO_FLUSH)));
            $flush(deflate_add($zip, '', ZLIB_FINISH), true);
        } catch (\Throwable $e) {
            fclose($out);
            @unlink($path);

            throw $e;
        }

        fclose($out);

        return $path;
    }

    /**
     * Each line of a sealed file, decrypted and decompressed as it is read.
     *
     * @param  array{not_ours: string, wrong_password: string, incomplete: string, unreadable: string}  $messages
     * @return Generator<int, array<string, mixed>>
     */
    public static function lines(string $path, string $magic, string $password, array $messages): Generator
    {
        $in = @fopen($path, 'rb');

        if (! $in) {
            throw new RuntimeException($messages['unreadable']);
        }

        try {
            if (fread($in, strlen($magic)) !== $magic) {
                throw new RuntimeException($messages['not_ours']);
            }

            $salt = (string) fread($in, 16);
            $iterations = unpack('N', (string) fread($in, 4))[1] ?? 0;

            if ($iterations < 100000 || $iterations > 10000000) {
                throw new RuntimeException($messages['not_ours']);
            }

            $key = self::key($password, $salt, $iterations);
            $unzip = inflate_init(ZLIB_ENCODING_GZIP);
            $buffer = '';
            $index = 0;
            $sawLast = false;

            while (! $sawLast && ($head = fread($in, 33)) !== false && strlen($head) === 33) {
                ['len' => $length, 'flag' => $flag] = unpack('Nlen/Cflag', substr($head, 0, 5));
                $nonce = substr($head, 5, 12);
                $tag = substr($head, 17, 16);
                $cipher = $length > 0 ? (string) fread($in, $length) : '';

                $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, self::aad($magic, $salt, $index++, $flag === 1));

                if ($plain === false) {
                    throw new RuntimeException($messages['wrong_password']);
                }

                $sawLast = $flag === 1;
                $buffer .= inflate_add($unzip, $plain, $sawLast ? ZLIB_FINISH : ZLIB_SYNC_FLUSH);

                while (($newline = strpos($buffer, "\n")) !== false) {
                    yield json_decode(substr($buffer, 0, $newline), true, 512, JSON_THROW_ON_ERROR);
                    $buffer = substr($buffer, $newline + 1);
                }
            }

            if (! $sawLast) {
                throw new RuntimeException($messages['incomplete']);
            }
        } finally {
            fclose($in);
        }
    }

    /** Text that is not valid UTF-8 (binary data) is kept as base64 so JSON can carry it. */
    public static function encodeRow(array $row): array
    {
        foreach ($row as $column => $value) {
            if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
                $row[$column] = ['__base64' => base64_encode($value)];
            }
        }

        return $row;
    }

    public static function decodeRow(array $row): array
    {
        foreach ($row as $column => $value) {
            if (is_array($value) && isset($value['__base64'])) {
                $row[$column] = base64_decode($value['__base64']);
            }
        }

        return $row;
    }

    private static function seal(string $plain, string $key, string $magic, string $salt, int $index, bool $final): string
    {
        $nonce = random_bytes(12);
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, self::aad($magic, $salt, $index, $final));

        return pack('NC', strlen($cipher), $final ? 1 : 0).$nonce.$tag.$cipher;
    }

    /** Binds each piece to its file and its place, so pieces cannot be reordered, swapped or dropped. */
    private static function aad(string $magic, string $salt, int $index, bool $final): string
    {
        return $magic.$salt.pack('NC', $index, $final ? 1 : 0);
    }

    private static function key(string $password, string $salt, int $iterations): string
    {
        return hash_pbkdf2('sha256', $password, $salt, $iterations, 32, true);
    }
}
