<?php

namespace App\Support;

/**
 * Fixed earnings split printed on every salary slip.
 */
class SalarySlipRatio
{
    public const BASIC = 40;

    public const ALLOWANCES = 30;

    public const OTHER_BENEFITS = 30;

    /**
     * @return array{0: int, 1: int, 2: int} Basic, Allowances, Other Benefits. The three always add up to $gross.
     */
    public static function split(int $gross): array
    {
        $gross = max(0, $gross);
        $basic = (int) round($gross * self::BASIC / 100);
        $allowances = (int) round($gross * self::ALLOWANCES / 100);

        return [$basic, $allowances, $gross - $basic - $allowances];
    }

    public static function label(): string
    {
        return 'Basic '.self::BASIC.'% · Allowances '.self::ALLOWANCES.'% · Other Benefits '.self::OTHER_BENEFITS.'%';
    }
}
