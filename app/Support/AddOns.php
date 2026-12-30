<?php

namespace App\Support;

use App\Enums\AddOn;

/** The extras: question analytics, webcam snapshots, sound clips and practice tests. This organisation has them all. */
class AddOns
{
    public static function has(AddOn $addOn): bool
    {
        return true;
    }
}
