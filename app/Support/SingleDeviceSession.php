<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

class SingleDeviceSession
{
    public const SESSION_KEY = 'single_device_session_token';

    public static function token(Request $request): string
    {
        $token = $request->session()->get(self::SESSION_KEY);

        if (! is_string($token) || $token === '') {
            $token = Str::random(64);
            $request->session()->put(self::SESSION_KEY, $token);
        }

        return $token;
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }
}
