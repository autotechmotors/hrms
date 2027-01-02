<?php

namespace App\Support;

use App\Models\SalarySheetLine;
use Carbon\Carbon;

/**
 * Shared display helpers for the salary sheet screen, Excel and PDF.
 * Rupees are rounded up to a whole rupee, the same way as the day grid.
 */
class SalarySheetMoney
{
    public static function round(float|int|string|null $value): int
    {
        return PayrollMath::roundRupees($value);
    }

    public static function up(float|int|string|null $value): int
    {
        return self::round($value);
    }

    public static function rupees(float|int|string|null $value): string
    {
        return '₹'.number_format(self::round($value));
    }

    public static function hours(int $minutes): string
    {
        return number_format($minutes / 60, 2).' h';
    }

    public static function clock(mixed $value): string
    {
        $text = trim((string) $value);
        if ($text === '') {
            return '—';
        }
        if (preg_match('/^\d{1,2}:\d{2}/', $text)) {
            return Carbon::createFromFormat('H:i', substr($text, 0, 5))->format('h:i A');
        }

        return $text;
    }

    /**
     * Day / Night words for a date header. A part with no minutes is "-".
     *
     * @param  array<string, mixed>  $cell
     */
    public static function dayNight(array $cell): ?array
    {
        $day = (int) ($cell['day_min'] ?? 0);
        $night = (int) ($cell['night_min'] ?? 0);
        if ($day <= 0 && $night <= 0) {
            return null;
        }

        return [$day > 0 ? 'Day' : '-', $night > 0 ? 'Night' : '-'];
    }

    /**
     * Pay summary rows: label, hours text (or null), amount (or null).
     *
     * @return list<array{0: string, 1: ?string, 2: ?int}>
     */
    public static function summaryRows(SalarySheetLine $line, bool $isPiece): array
    {
        $hours = fn (int $minutes): string => self::hours($minutes);
        if ($isPiece) {
            $rows = [
                ['Pay type', 'Piece based', null],
                ['Total Attended', $hours((int) $line->attended_minutes), null],
                ['Overtime', $hours((int) $line->ot_minutes), self::up($line->breakdown['overtime_pay'] ?? 0)],
                ['Late', $hours((int) $line->late_minutes), null],
                ['Early leave', $hours((int) $line->early_minutes), null],
                ['Break', $hours((int) $line->break_minutes), null],
                ['Paid leave', number_format((float) $line->paid_leave_days, 1), null],
                ['Unpaid leave', number_format((float) $line->unpaid_leave_days, 1), null],
                ['Absence', number_format((float) $line->absence_days, 1), null],
                ['Piece salary / Earned', null, self::up($line->earned)],
            ];
            if ((float) $line->rent > 0) {
                $rows[] = ['Monthly rent', null, self::up($line->rent)];
            }
            $rows[] = ['Advance', null, self::up($line->advance)];
            $rows[] = ['Deductions', null, self::up($line->deductions)];
            $rows[] = ['Counted net', null, self::up($line->breakdown['computed_net'] ?? $line->net)];
            $rows[] = ['Net pay', null, self::up($line->net)];

            return $rows;
        }

        $rows = [
            ['Total Attended', $hours((int) $line->attended_minutes), null],
            ['Paid hours', $hours((int) $line->paid_minutes), null],
            ['Overtime', $hours((int) $line->ot_minutes), self::up($line->breakdown['overtime_pay'] ?? 0)],
            ['Late', $hours((int) $line->late_minutes), null],
            ['Early leave', $hours((int) $line->early_minutes), null],
            ['Break', $hours((int) $line->break_minutes), null],
            ['Paid leave', number_format((float) $line->paid_leave_days, 1), null],
            ['Unpaid leave', number_format((float) $line->unpaid_leave_days, 1), null],
            ['Absence', number_format((float) $line->absence_days, 1), null],
            ['Monthly Salary', null, self::up($line->monthly_salary)],
            ['Hours / Per day', number_format((float) $line->hours_per_day, 2), null],
            ['Per Day pay', null, self::up($line->hourly_rate)],
            ['Total Salary cutoff', null, self::up($line->breakdown['cutoff'] ?? 0)],
            ['Earned', null, self::up($line->earned)],
        ];
        if ((float) $line->rent > 0) {
            $rows[] = ['Monthly rent', null, self::up($line->rent)];
        }
        $rows[] = ['Advance', null, self::up($line->advance)];
        $rows[] = ['Deductions', null, self::up($line->deductions)];
        $rows[] = ['Counted net', null, self::up($line->breakdown['computed_net'] ?? $line->net)];
        $rows[] = ['Net pay', null, self::up($line->net)];

        return $rows;
    }

    /**
     * Extra day-grid rows that match the screen (sessions, day pay, cutoff, OT, net).
     *
     * @param  array<string, array<string, mixed>>  $days
     * @param  list<string>  $dates
     * @return list<array{key: string, label: string, cells: list<string>}>
     */
    public static function moneyGridRows(array $days, array $dates, bool $withMoney): array
    {
        $rows = [
            ['key' => 'sessions', 'label' => 'Sessions (in – out)'],
        ];
        if ($withMoney) {
            $rows = array_merge($rows, [
                ['key' => 'day_pay', 'label' => 'Day pay ₹'],
                ['key' => 'cut_rupees', 'label' => 'Cutoff ₹'],
                ['key' => 'ot_rupees', 'label' => 'OT ₹'],
                ['key' => 'net', 'label' => 'Net ₹'],
            ]);
        }

        return array_map(function (array $row) use ($days, $dates): array {
            $cells = [];
            foreach ($dates as $date) {
                $cell = $days[$date] ?? [];
                $cells[] = match ($row['key']) {
                    'sessions' => self::sessionCell($cell),
                    'day_pay' => self::payCell($cell),
                    'cut_rupees' => self::signedCell($cell, 'cut_rupees', '−'),
                    'ot_rupees' => self::signedCell($cell, 'ot_rupees', '+'),
                    'net' => self::netCell($cell),
                    default => '—',
                };
            }

            return ['key' => $row['key'], 'label' => $row['label'], 'cells' => $cells];
        }, $rows);
    }

    /**
     * @param  array<string, mixed>  $cell
     */
    private static function sessionCell(array $cell): string
    {
        $items = (array) ($cell['session_items'] ?? []);
        if ($items !== []) {
            return implode("\n", array_map(fn ($item) => (string) ($item['minutes_label'] ?? ''), $items));
        }
        $lines = (array) ($cell['sessions'] ?? []);

        return $lines === [] ? '—' : implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $cell
     */
    private static function payCell(array $cell): string
    {
        if (! array_key_exists('day_pay', $cell)) {
            return '—';
        }
        $pay = self::up($cell['day_pay'] ?? 0);

        return $pay > 0 ? self::rupees($pay) : '—';
    }

    /**
     * @param  array<string, mixed>  $cell
     */
    private static function signedCell(array $cell, string $key, string $sign): string
    {
        if (! array_key_exists('day_pay', $cell)) {
            return '—';
        }
        $value = self::up($cell[$key] ?? 0);

        return $value > 0 ? $sign.self::rupees($value) : '—';
    }

    /**
     * @param  array<string, mixed>  $cell
     */
    private static function netCell(array $cell): string
    {
        if (! array_key_exists('day_pay', $cell)) {
            return '—';
        }
        $afterCut = array_key_exists('net', $cell)
            ? PayrollMath::decStr($cell['net'])
            : PayrollMath::decSub($cell['day_pay'] ?? 0, $cell['cut_rupees'] ?? 0);
        $rawNet = PayrollMath::decAdd($afterCut, $cell['ot_rupees'] ?? 0);
        $net = self::round($rawNet);

        return $net !== 0 ? self::rupees($rawNet) : '—';
    }
}
