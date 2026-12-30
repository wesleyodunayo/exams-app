<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Throwable;

/**
 * The organisation's own name, colour and logo, shown on its sign-in pages, exam screen and result
 * slips in place of ExamSphere, and who signs its printed results, with their signature and the seal. The
 * signature and seal go only into PDFs, inside the file: they are never given a web address. Kept in the settings table under brand.* keys; whatever is not
 * set falls back to ExamSphere.
 */
class Branding
{
    public const NAME = 'brand.name';

    public const COLOUR = 'brand.colour';

    /** The ExamSphere green, used until an organisation picks its own colour. The same as --color-blue-700 in app.css. */
    public const STANDARD_COLOUR = '#0b5a3e';

    public const LOGO = 'brand.logo';

    public const SIGNER_NAME = 'brand.signer_name';

    public const SIGNER_TITLE = 'brand.signer_title';

    public const SIGNATURE = 'brand.signature';

    public const SEAL = 'brand.seal';

    private const KEYS = [self::NAME, self::COLOUR, self::LOGO, self::SIGNER_NAME, self::SIGNER_TITLE, self::SIGNATURE, self::SEAL];

    /** Folder of the organisation's uploads that holds the logo */
    private const FOLDER = 'branding';

    /** How much of the colour each shade keeps, mixed with white (lighter) or black (darker). The colour itself is 700. */
    private const LIGHTER = [50 => 0.08, 100 => 0.18, 200 => 0.34, 300 => 0.52, 400 => 0.70, 500 => 0.84, 600 => 0.93];

    private const DARKER = [800 => 0.82, 900 => 0.66, 950 => 0.46];

    /** @var array<string, string>|null */
    private ?array $stored = null;

    public static function current(): self
    {
        return app(self::class);
    }

    /** The name to show: the organisation's own, or ExamSphere. */
    public function name(): string
    {
        return $this->value(self::NAME) ?? (string) config('app.name');
    }

    public function hasOwnName(): bool
    {
        return $this->value(self::NAME) !== null;
    }

    /** The main colour as #rrggbb, or null for the standard one. */
    public function colour(): ?string
    {
        return $this->value(self::COLOUR);
    }

    public function hasLogo(): bool
    {
        return $this->value(self::LOGO) !== null;
    }

    /** Where the logo is shown from: the organisation's own, or the ExamSphere emblem. */
    public function logoUrl(): string
    {
        $path = $this->value(self::LOGO);

        // The file name changes with every upload, so browsers may keep each one for good
        return $path === null ? asset('brand/examsphere-tile.png') : route('branding.logo', ['v' => pathinfo($path, PATHINFO_FILENAME)]);
    }

    public function logoPath(): ?string
    {
        return $this->value(self::LOGO);
    }

    /**
     * The logo as a data: address, for PDFs, which are made without fetching anything. Null when it
     * cannot be shown there: a WebP logo, or a file that has gone missing.
     */
    public function logoDataUri(): ?string
    {
        $path = $this->logoPath();

        if ($path === null) {
            $bytes = @file_get_contents(public_path('brand/examsphere-tile.png'));

            return $bytes ? 'data:image/png;base64,'.base64_encode($bytes) : null;
        }

        return self::dataUri($path);
    }

    /** The name printed under the signature, or null to leave it out. */
    public function signerName(): ?string
    {
        return $this->value(self::SIGNER_NAME);
    }

    public function hasOwnSignerTitle(): bool
    {
        return $this->value(self::SIGNER_TITLE) !== null;
    }

    /** Who signs, for example Registrar or Principal: the organisation's own words, or the usual ones for its kind. */
    public function signerTitle(): string
    {
        return $this->value(self::SIGNER_TITLE) ?? OrgType::caption('signer_title');
    }

    public function hasSignature(): bool
    {
        return $this->value(self::SIGNATURE) !== null;
    }

    public function hasSeal(): bool
    {
        return $this->value(self::SEAL) !== null;
    }

    /**
     * Everything a printed result needs to be signed: the signer's name and title, and the signature
     * and seal as data: addresses (null when not uploaded).
     *
     * @return array{name: ?string, title: string, signature: ?string, seal: ?string}
     */
    public function signing(): array
    {
        return [
            'name' => $this->signerName(),
            'title' => $this->signerTitle(),
            'signature' => ($path = $this->value(self::SIGNATURE)) ? self::dataUri($path) : null,
            'seal' => ($path = $this->value(self::SEAL)) ? self::dataUri($path) : null,
        ];
    }

    /** CSS that turns the app's main colour scale into the organisation's colour, or '' for the standard. */
    public function themeCss(): string
    {
        $colour = $this->colour();

        if ($colour === null) {
            return '';
        }

        $shades = [700 => $colour];
        foreach (self::LIGHTER as $shade => $keep) {
            $shades[$shade] = self::mix($colour, '#ffffff', $keep);
        }
        foreach (self::DARKER as $shade => $keep) {
            $shades[$shade] = self::mix($colour, '#000000', $keep);
        }
        ksort($shades);

        return ':root{'.collect($shades)->map(fn (string $hex, int $shade) => "--color-blue-{$shade}:{$hex}")->implode(';').'}';
    }

    /**
     * Save the name and colour (null puts the standard back), and the logo when one is given or removed.
     *
     * @return list<string> what changed, in words
     */
    public function save(?string $name, ?string $colour, ?UploadedFile $logo, bool $removeLogo, ?User $by): array
    {
        $changes = [];

        foreach ([self::NAME => [$name, 'name'], self::COLOUR => [$colour === null ? null : strtolower($colour), 'colour']] as $key => [$new, $what]) {
            $new = $new === null || trim($new) === '' ? null : trim($new);

            if ($new !== $this->value($key)) {
                $this->store($key, $new, $by);
                $changes[] = $new === null ? "Put back the standard {$what}" : "Changed the {$what} to {$new}";
            }
        }

        $change = $this->replaceFile(self::LOGO, $logo, $removeLogo, $by);
        if ($change !== null) {
            $changes[] = $change === 'uploaded' ? 'Uploaded a new logo' : 'Removed the logo';
        }

        return $changes;
    }

    /**
     * Save who signs, and the signature and seal when one is given or removed.
     *
     * @return list<string> what changed, in words
     */
    public function saveSigning(?string $name, ?string $title, ?UploadedFile $signature, bool $removeSignature, ?UploadedFile $seal, bool $removeSeal, ?User $by): array
    {
        $changes = [];

        foreach ([self::SIGNER_NAME => [$name, 'name of the signer'], self::SIGNER_TITLE => [$title, 'title of the signer']] as $key => [$new, $what]) {
            $new = $new === null || trim($new) === '' ? null : trim($new);

            if ($new !== $this->value($key)) {
                $this->store($key, $new, $by);
                $changes[] = $new === null ? "Cleared the {$what}" : "Changed the {$what} to {$new}";
            }
        }

        foreach ([self::SIGNATURE => [$signature, $removeSignature, 'signature'], self::SEAL => [$seal, $removeSeal, 'seal']] as $key => [$file, $remove, $what]) {
            $change = $this->replaceFile($key, $file, $remove, $by);
            if ($change !== null) {
                $changes[] = $change === 'uploaded' ? "Uploaded a new {$what}" : "Removed the {$what}";
            }
        }

        return $changes;
    }

    /** Whether white text stays readable on the colour (WCAG AA for normal text: a contrast of 4.5 or more). */
    public static function readableWithWhiteText(string $hex): bool
    {
        return 1.05 / (self::luminance($hex) + 0.05) >= 4.5;
    }

    private static function luminance(string $hex): float
    {
        [$r, $g, $b] = array_map(function (int $channel): float {
            $c = $channel / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, self::rgb($hex));

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    /** @return array{int, int, int} */
    private static function rgb(string $hex): array
    {
        return array_map('hexdec', str_split(ltrim($hex, '#'), 2));
    }

    private static function mix(string $hex, string $with, float $keep): string
    {
        $a = self::rgb($hex);
        $b = self::rgb($with);

        return '#'.implode('', array_map(fn (int $i) => sprintf('%02x', (int) round($a[$i] * $keep + $b[$i] * (1 - $keep))), [0, 1, 2]));
    }

    /** Puts a new file in place of the old one, or removes it. Returns 'uploaded', 'removed' or null for no change. */
    private function replaceFile(string $key, ?UploadedFile $file, bool $remove, ?User $by): ?string
    {
        $old = $this->value($key);
        $change = null;

        if ($file !== null) {
            $this->store($key, DocumentStorage::disk()->putFileAs(self::FOLDER, $file, Str::random(20).'.'.$file->extension()), $by);
            $change = 'uploaded';
        } elseif ($remove && $old !== null) {
            $this->store($key, null, $by);
            $change = 'removed';
        }

        if ($old !== null && $old !== $this->value($key)) {
            DocumentStorage::disk()->delete($old);
        }

        return $change;
    }

    /** A stored PNG or JPG picture as a data: address, or null for another kind or a missing file. */
    private static function dataUri(string $path): ?string
    {
        $type = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg'][strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? null;
        $bytes = $type && DocumentStorage::disk()->exists($path) ? DocumentStorage::disk()->get($path) : null;

        return $bytes ? 'data:'.$type.';base64,'.base64_encode($bytes) : null;
    }

    private function value(string $key): ?string
    {
        return $this->stored()[$key] ?? null;
    }

    private function store(string $key, ?string $value, ?User $by): void
    {
        if ($value === null) {
            Setting::where('key', $key)->delete();
        } else {
            Setting::updateOrCreate(['key' => $key], ['value' => $value, 'updated_by' => $by?->id]);
        }

        $this->stored = null;
    }

    /** @return array<string, string> */
    private function stored(): array
    {
        if ($this->stored === null) {
            $this->stored = [];

            try {
                $this->stored = Setting::whereIn('key', self::KEYS)->pluck('value', 'key')->all();
            } catch (Throwable) {
                // before the table exists, or with the database down (an error page), ExamSphere is shown
            }
        }

        return $this->stored;
    }
}
