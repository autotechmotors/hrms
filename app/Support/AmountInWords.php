<?php

namespace App\Support;

/**
 * Indian numbering system helpers for payslip totals and multi-month headings.
 */
class AmountInWords
{
    private const ONES = [
        0 => '', 1 => 'one', 2 => 'two', 3 => 'three', 4 => 'four',
        5 => 'five', 6 => 'six', 7 => 'seven', 8 => 'eight', 9 => 'nine',
        10 => 'ten', 11 => 'eleven', 12 => 'twelve', 13 => 'thirteen', 14 => 'fourteen',
        15 => 'fifteen', 16 => 'sixteen', 17 => 'seventeen', 18 => 'eighteen', 19 => 'nineteen',
    ];

    private const TENS = [
        2 => 'twenty', 3 => 'thirty', 4 => 'forty', 5 => 'fifty',
        6 => 'sixty', 7 => 'seventy', 8 => 'eighty', 9 => 'ninety',
    ];

    public static function rupees(int|float|string|null $amount): string
    {
        $rounded = (int) round(max(0, (float) $amount));
        if ($rounded === 0) {
            return 'Zero Rupees Only';
        }

        $words = trim(self::indianWords($rounded));
        $first = mb_strtoupper(mb_substr($words, 0, 1)).mb_substr($words, 1);

        return $first.' Rupees Only';
    }

    public static function monthCountWord(int $count): string
    {
        if ($count > 0 && $count < 20 && isset(self::ONES[$count])) {
            return ucfirst(self::ONES[$count]);
        }

        $words = trim(self::indianWords(max(1, $count)));

        return ucfirst($words);
    }

    private static function indianWords(int $number): string
    {
        if ($number === 0) {
            return '';
        }

        $parts = [];

        $crore = intdiv($number, 10000000);
        $number %= 10000000;
        if ($crore > 0) {
            $parts[] = self::indianWords($crore).' crore';
        }

        $lakh = intdiv($number, 100000);
        $number %= 100000;
        if ($lakh > 0) {
            $parts[] = self::twoDigits($lakh).' lakh';
        }

        $thousand = intdiv($number, 1000);
        $number %= 1000;
        if ($thousand > 0) {
            $parts[] = self::twoDigits($thousand).' thousand';
        }

        $hundred = intdiv($number, 100);
        $rest = $number % 100;
        if ($hundred > 0) {
            $parts[] = self::ONES[$hundred].' hundred';
        }

        if ($rest > 0) {
            $tail = self::twoDigits($rest);
            if ($parts !== [] && $hundred === 0) {
                $tail = trim(implode(', ', $parts)).', '.$tail;

                return $tail;
            }
            if ($hundred > 0 && $thousand > 0) {
                // Keep "Thirty nine thousand, eight hundred twenty five" rhythm clean.
                $head = array_slice($parts, 0, -1);
                $hundredPart = $parts[count($parts) - 1];

                return ($head !== [] ? implode(', ', $head).', ' : '').$hundredPart.' '.$tail;
            }
            $parts[] = $tail;
        }

        return implode(', ', $parts);
    }

    private static function twoDigits(int $n): string
    {
        if ($n < 20) {
            return self::ONES[$n] ?? '';
        }

        $ten = intdiv($n, 10);
        $unit = $n % 10;

        return trim(self::TENS[$ten].($unit > 0 ? ' '.self::ONES[$unit] : ''));
    }
}
