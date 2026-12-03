<?php

namespace App\Support;

use Illuminate\Http\Request;

class PageSize
{
    /** @var list<int> */
    public const CHOICES = [12, 24, 48, 96];

    public static function resolve(?Request $request = null, int $fallback = 12): int
    {
        $request = $request ?? request();
        $value = trim((string) $request->input('per_page', ''));
        if ($value === 'all') {
            return 5000;
        }
        $size = (int) ($value === '' ? $fallback : $value);

        return in_array($size, self::CHOICES, true) || $size === $fallback ? $size : $fallback;
    }
}
