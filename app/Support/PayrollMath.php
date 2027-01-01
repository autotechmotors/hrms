<?php

namespace App\Support;

use App\Models\Advance;
use App\Models\AdvanceRecovery;
use App\Models\SalarySheetLine;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Shared pure calculation and formatting helpers for live salary preview,
 * net salary math (including overtime & negative carryover), advance date-range
 * partitioning, and creator/approver attribution.
 *
 * Keeping these formulas centralized guarantees that the live preview table
 * on `/salary-sheets`, the single-employee attendance detail modal, and saved
 * salary sheets produce identical numbers.
 */
class PayrollMath
{
    /**
     * Format total minutes as a compact human-readable duration (e.g., `12h 30m`, `45m`, `0m`).
     */
    public static function formatDuration(int $minutes): string
    {
        $minutes = max(0, $minutes);
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        if ($hours > 0 && $rest > 0) {
            return sprintf('%dh %02dm', $hours, $rest);
        }
        if ($hours > 0) {
            return $hours.'h';
        }

        return $rest.'m';
    }

    /**
     * Build a consistent identity summary (Name, linked Employee ID or User #ID, and formatted datetime)
     * for displaying who requested or approved/decided an advance.
     *
     * @return array{id: int, name: string, code: string, at: string, date: string}|null
     */
    public static function actorSummary(?User $user, ?CarbonInterface $at): ?array
    {
        if (! $user && ! $at) {
            return null;
        }

        $empCode = trim((string) ($user?->employee?->employee_code ?? ''));
        $idCode = $empCode !== '' ? $empCode : ($user ? 'UID-'.$user->id : '—');
        $displayAt = $at?->copy()->timezone('Asia/Kolkata');

        return [
            'id' => (int) ($user?->id ?? 0),
            'name' => (string) ($user?->name ?? 'System'),
            'code' => $idCode,
            'at' => $displayAt ? $displayAt->format('d M Y, h:i A') : '—',
            'date' => $displayAt ? $displayAt->format('d M Y') : '—',
        ];
    }

    /**
     * Partition an employee's approved advances across a selected payroll date range [$from, $to]:
     *
     * 1. **Selected Date Range Advances** (`starts_on` between $from and $to):
     *    - `period_taken`: total principal taken within the chosen dates (e.g., Dec 5 ₹5,000 + Dec 15 ₹2,000 = ₹7,000).
     *    - `period_pending`: unpaid active balance still recoverable from those in-range advances.
     *
     * 2. **Previous Carryover Pending** (`starts_on < $from` and `status = 'active'`):
     *    - Unpaid balance carried forward from earlier months/cycles (e.g., Nov 5 ₹5,000 with ₹2,000 already
     *      deducted leaves ₹3,000 pending carryover into December).
     *
     * 3. **Total Open Pending (`total_pending`)**:
     *    - `period_pending + carryover_pending`: total available balance recoverable up to `$to`.
     *    - Excludes amounts already reserved on other open `pending` salary sheets so rupees are not double-counted.
     *
     * @param  Collection<int, Advance>  $advances
     * @param  array<int, float>  $reservedByAdvanceId  Map of [advance_id => reserved planned amount]
     * @return array{
     *     period_taken: float,
     *     period_pending: float,
     *     carryover_pending: float,
     *     total_pending: float,
     *     range_count: int,
     *     carryover_count: int,
     *     items: list<array<string, mixed>>
     * }
     */
    public static function computeAdvancePartition(
        Collection $advances,
        CarbonInterface $from,
        CarbonInterface $to,
        array $reservedByAdvanceId = [],
    ): array {
        $fromDate = $from->toDateString();
        $toDate = $to->toDateString();

        $periodTaken = 0.0;
        $periodPending = 0.0;
        $carryoverPending = 0.0;
        $rangeCount = 0;
        $carryoverCount = 0;
        $items = [];

        $relevant = $advances
            ->filter(fn (Advance $advance): bool => $advance->status === 'active' && (float) $advance->balance > 0.001)
            ->sortBy([
                ['starts_on', 'asc'],
                ['id', 'asc'],
            ])
            ->values();

        foreach ($relevant as $advance) {
            $givenDate = $advance->starts_on?->toDateString() ?? $fromDate;
            $inRange = $givenDate >= $fromDate && $givenDate <= $toDate;

            $principal = round((float) $advance->amount, 2);
            $rawBalance = round((float) $advance->balance, 2);
            $reserved = round((float) ($reservedByAdvanceId[(int) $advance->id] ?? 0.0), 2);
            $available = round(max(0.0, $rawBalance - $reserved), 2);
            $recovered = round(max(0.0, $principal - $rawBalance), 2);

            if ($available <= 0.0 && $rawBalance <= 0.0) {
                continue;
            }

            if ($inRange) {
                $rangeCount++;
                $periodTaken = round($periodTaken + $principal, 2);
                $periodPending = round($periodPending + $available, 2);
                $scope = 'range';
            } else {
                $carryoverCount++;
                $carryoverPending = round($carryoverPending + $available, 2);
                $scope = $givenDate > $toDate ? 'open' : 'carryover';
            }

            $creator = self::actorSummary($advance->author, $advance->created_at);
            $approver = $advance->decided_at ? self::actorSummary($advance->decider, $advance->decided_at) : null;

            $postedHistory = $advance->recoveries
                ->where('status', 'posted')
                ->sortBy('id')
                ->map(fn (AdvanceRecovery $recovery): array => [
                    'sheet_title' => (string) ($recovery->sheet?->title ?? 'Salary sheet'),
                    'period' => $recovery->sheet
                        ? $recovery->sheet->starts_on->format('d M').' – '.$recovery->sheet->ends_on->format('d M Y')
                        : ($recovery->posted_at?->format('d M Y') ?? '—'),
                    'amount' => round((float) $recovery->amount, 2),
                    'closing' => round((float) $recovery->closing_balance, 2),
                ])
                ->values()
                ->all();

            $items[] = [
                'id' => (int) $advance->id,
                'title' => (string) ($advance->title ?: 'Advance'),
                'date' => $givenDate,
                'date_label' => $advance->starts_on?->format('d M Y') ?? $givenDate,
                'scope' => $scope,
                'status' => (string) $advance->status,
                'amount' => $principal,
                'recovered' => $recovered,
                'reserved' => $reserved,
                'remaining' => $available,
                'created_by_name' => $creator['name'] ?? 'System',
                'created_by_code' => $creator['code'] ?? '—',
                'created_at_label' => $creator['at'] ?? '—',
                'approved_by_name' => $approver['name'] ?? '—',
                'approved_by_code' => $approver['code'] ?? '—',
                'approved_at_label' => $approver['at'] ?? '—',
                'posted_history' => $postedHistory,
            ];
        }

        $totalPending = round($periodPending + $carryoverPending, 2);

        return [
            'period_taken' => $periodTaken,
            'period_pending' => $periodPending,
            'carryover_pending' => $carryoverPending,
            'total_pending' => $totalPending,
            'range_count' => $rangeCount,
            'carryover_count' => $carryoverCount,
            'items' => $items,
        ];
    }

    /**
     * Default deduction for the live preview table cuts the full open pending advance
     * (previous carryover pending + selected-range pending) so carried-over balances
     * such as Nov 5 remaining ₹3,000 deduct automatically by default and negative net
     * pay is surfaced immediately when advance exceeds payable salary.
     */
    public static function defaultPreviewDeduction(float $totalPending): float
    {
        return round(max(0.0, $totalPending), 2);
    }

    /**
     * Resolve effective advance deduction when a saved table draft exists.
     * Preserves prior draft deduction edits on older advances while automatically
     * adding any advances approved AFTER the draft was last saved (`edited_at`).
     *
     * @param  Collection<int, Advance>  $advances
     */
    public static function resolveDraftDeduction(
        Collection $advances,
        ?float $savedDraftDeduction,
        ?CarbonInterface $draftEditedAt,
        float $totalPending,
        float $defaultDeduction,
    ): float {
        if ($savedDraftDeduction === null) {
            return $defaultDeduction;
        }

        $baseDraft = round(max(0.0, $savedDraftDeduction), 2);
        $newlyApproved = 0.0;
        if ($draftEditedAt) {
            $newlyApproved = round((float) $advances
                ->filter(function (Advance $advance) use ($draftEditedAt): bool {
                    if ($advance->status !== 'active' || (float) $advance->balance <= 0.001) {
                        return false;
                    }
                    $approvedAt = $advance->decided_at ?? $advance->created_at;

                    return $approvedAt !== null && $approvedAt->gt($draftEditedAt);
                })
                ->sum(fn (Advance $advance) => round((float) $advance->balance, 2)), 2);
        }

        return round(min(max(0.0, $totalPending), $baseDraft + $newlyApproved), 2);
    }

    /**
     * Distribute a chosen single deduction amount chronologically across open active advances.
     *
     * @param  list<array<string, mixed>>  $items  From computeAdvancePartition()['items']
     * @return list<array<string, mixed>>
     */
    public static function allocateDeductionAcrossAdvances(array $items, float $targetDeduction): array
    {
        $left = round(max(0.0, $targetDeduction), 2);
        $planned = [];

        foreach ($items as $item) {
            $available = round((float) ($item['remaining'] ?? 0.0), 2);
            if ($available <= 0.0 || ($item['status'] ?? '') !== 'active') {
                continue;
            }
            $take = round(min($available, $left), 2);
            $left = round(max(0.0, $left - $take), 2);

            $planned[] = [
                'advance_id' => $item['id'],
                'name' => 'Advance · '.($item['title'] ?: 'Advance'),
                'title' => $item['title'],
                'opening' => $available,
                'default_amount' => $available,
                'amount' => $take,
                'remaining' => round(max(0.0, $available - $take), 2),
                'reason' => null,
                'starts_on' => $item['date'],
            ];
        }

        return $planned;
    }

    /**
     * Core net salary equation used consistently across preview rows, View modal, and totals:
     *   Net Pay = Base/Earned Salary + Overtime Pay + Rent - Advance Deduction - Other Deductions
     *
     * Negative values are intentionally preserved (not clamped at zero) when advance deduction
     * exceeds earned + overtime + rent pay.
     */
    public static function computeNetPay(
        float $baseSalary,
        float $overtimePay,
        float $advanceDeduction,
        float $otherDeductions = 0.0,
        float $rentPay = 0.0,
    ): float {
        return round($baseSalary + $overtimePay + $rentPay - $advanceDeduction - $otherDeductions, 2);
    }

    /**
     * Format currency with explicit `+` (positive/zero) or `-` (negative) sign for Net Pay display.
     *
     * @return array{is_negative: bool, sign: string, formatted: string, plain: string}
     */
    public static function formatSignedRupees(float $amount): array
    {
        $rounded = round($amount, 2);
        if (abs($rounded) < 0.005) {
            $rounded = 0.0;
        }
        $negative = $rounded < 0;
        $sign = $negative ? '-' : '+';
        $abs = number_format(abs($rounded), 2);

        return [
            'is_negative' => $negative,
            'sign' => $sign,
            'formatted' => $sign.'₹'.$abs,
            'plain' => '₹'.$abs,
        ];
    }

    /**
     * Summarize attendance counts, worked duration, overtime, and cutoff from a saved SalarySheetLine
     * so employee self-view cards and detail sheets display consistent figures.
     *
     * @return array{
     *     present: int,
     *     absent: float,
     *     paid_leave: float,
     *     unpaid_leave: float,
     *     total_leave: float,
     *     worked_minutes: int,
     *     worked_label: string,
     *     ot_minutes: int,
     *     ot_label: string,
     *     ot_pay: float,
     *     cutoff: float
     * }
     */
    public static function lineAttendanceCounts(SalarySheetLine $line): array
    {
        $days = is_array($line->days) ? $line->days : [];
        $present = 0;
        foreach ($days as $cell) {
            if (($cell['status'] ?? '') === 'P') {
                $present++;
            }
        }

        $paidLeave = round((float) $line->paid_leave_days, 1);
        $unpaidLeave = round((float) $line->unpaid_leave_days, 1);
        $workedMinutes = max(0, (int) $line->attended_minutes);
        $otMinutes = max(0, (int) $line->ot_minutes);

        return [
            'present' => $present,
            'absent' => round((float) $line->absence_days, 1),
            'paid_leave' => $paidLeave,
            'unpaid_leave' => $unpaidLeave,
            'total_leave' => round($paidLeave + $unpaidLeave, 1),
            'worked_minutes' => $workedMinutes,
            'worked_label' => self::formatDuration($workedMinutes),
            'ot_minutes' => $otMinutes,
            'ot_label' => self::formatDuration($otMinutes),
            'ot_pay' => round((float) ($line->breakdown['overtime_pay'] ?? 0), 2),
            'cutoff' => round((float) ($line->breakdown['cutoff'] ?? 0), 2),
        ];
    }
}
