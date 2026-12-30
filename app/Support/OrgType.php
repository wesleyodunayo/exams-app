<?php

namespace App\Support;

use Illuminate\Support\Facades\Lang;

/** The words used on screen for the people who sit the exams, and the page captions in lang/en/captions.php. */
class OrgType
{
    /** Who sits the exams. */
    public static function people(bool $plural = true): string
    {
        return $plural ? 'candidates' : 'candidate';
    }

    /** One person who sits the exams. */
    public static function person(): string
    {
        return self::people(false);
    }

    /** The same with its article. */
    public static function aPerson(): string
    {
        return 'a '.self::person();
    }

    /** Fills ":People", ":people" and ":person" in fixed text, such as a constant that cannot call this class. */
    public static function fill(string $text): string
    {
        return strtr($text, [':People' => ucfirst(self::people()), ':people' => self::people(), ':person' => self::person()]);
    }

    /** What a person from a list is known by. */
    public static function idWord(): string
    {
        return 'candidate ID';
    }

    /**
     * A caption from lang/en/captions.php, with ":people" and ":person" filled in.
     *
     * @param  array<string, string|int|float>  $replace
     */
    public static function caption(string $key, array $replace = []): string
    {
        return Lang::get('captions.'.$key, $replace + ['people' => self::people(), 'person' => self::person()]);
    }
}
