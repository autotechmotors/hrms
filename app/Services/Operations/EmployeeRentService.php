<?php

namespace App\Services\Operations;

use App\Models\Employee;
use App\Models\EmployeeRent;
use App\Models\SalarySheet;
use App\Models\SalarySheetLine;
use App\Models\SalarySheetRent;
use App\Support\PayrollMath;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Month-wise Employee Rent Allowance ledger, revision scheduling, and payroll settlement.
 *
 * Business rules:
 * - Configured per employee (both Hours-based and Piece-based) by effective calendar month (`YYYY-MM`).
 * - Revisions apply strictly from their `effective_month` forward while historical months preserve prior rates.
 * - Independent of IN/OUT attendance punches: any unpaid months accumulate automatically as pending
 *   arrears so if an employee is absent for months and returns later, all unpaid months' rent accrue cleanly.
 * - Settled month-by-month in `salary_sheet_rents` on approval so semi-monthly cycles (e.g. 01–15 & 16–31)
 *   never pay the same calendar month's rent twice, and deletions/rejections restore unpaid months cleanly.
 */
class EmployeeRentService
{
    public const MAX_MONTH_SCAN = 120;

    public static function normalizeMonth(mixed $value): ?string
    {
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }
        if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $text, $match)) {
            return $match[1].'-'.$match[2];
        }
        try {
            return Carbon::parse($text)->format('Y-m');
        } catch (\Throwable) {
            return null;
        }
    }

    public static function monthLabel(string $ym): string
    {
        if (preg_match('/^\d{4}-\d{2}$/', $ym)) {
            return Carbon::createFromFormat('!Y-m', $ym)->format('M Y');
        }

        return $ym;
    }

    /**
     * Save a new monthly rent revision from `YYYY-MM` onward.
     */
    public function saveRevision(Employee $employee, float $monthlyAmount, string $effectiveMonth, ?string $note = null, ?int $userId = null): EmployeeRent
    {
        $ym = self::normalizeMonth($effectiveMonth);
        if ($ym === null) {
            throw ValidationException::withMessages(['effective_month' => 'Choose a valid effective month (YYYY-MM).']);
        }
        $amount = round(max(0.0, $monthlyAmount), 2);
        $cleanNote = trim((string) $note);

        $revision = EmployeeRent::query()->create([
            'employee_id' => $employee->id,
            'monthly_amount' => $amount,
            'effective_month' => $ym,
            'effective_from' => $ym.'-01',
            'note' => $cleanNote !== '' ? $cleanNote : null,
            'created_by' => $userId,
        ]);

        $employee->unsetRelation('rents');
        $employee->unsetRelation('currentRent');

        return $revision;
    }

    /**
     * Resolve the configured monthly rent rate on a specific calendar month (`YYYY-MM`).
     *
     * @param  Collection<int, EmployeeRent>  $revisionsSortedAsc
     */
    public function rateForMonth(Collection $revisionsSortedAsc, string $ym): float
    {
        $matched = null;
        foreach ($revisionsSortedAsc as $rev) {
            if ((string) $rev->effective_month <= $ym) {
                $matched = $rev;
            }
        }

        return $matched ? round((float) $matched->monthly_amount, 2) : 0.0;
    }

    /**
     * Batch-compute month-by-month pending/arrears/settled rent summary for all given employees
     * up through the month containing `$throughDate`.
     *
     * @param  Collection<int, Employee>  $employees
     * @return array<int, array{
     *     current_month: string,
     *     current_rate: float,
     *     current_month_pending: float,
     *     arrears_pending: float,
     *     total_pending: float,
     *     pending_count: int,
     *     items: list<array<string, mixed>>,
     *     all_months: list<array<string, mixed>>
     * }>
     */
    public function partitionForEmployees(Collection $employees, CarbonInterface $throughDate, ?int $ignoreSheetId = null, ?CarbonInterface $replacingFrom = null): array
    {
        if ($employees->isEmpty()) {
            return [];
        }

        $targetMonth = Carbon::parse($throughDate)->timezone('Asia/Kolkata')->format('Y-m');
        $employeeIds = $employees->pluck('id')->map(fn ($id) => (int) $id)->unique()->values()->all();

        $revisionsByEmp = EmployeeRent::query()
            ->whereIn('employee_id', $employeeIds)
            ->orderBy('effective_month')
            ->orderBy('id')
            ->get()
            ->groupBy('employee_id');

        $settlementsByEmp = SalarySheetRent::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereIn('status', ['posted', 'planned'])
            ->with('sheet:id,title,starts_on,ends_on,status')
            ->orderBy('rent_month')
            ->orderBy('id')
            ->get()
            ->groupBy('employee_id');

        $out = [];
        foreach ($employees as $employee) {
            $empId = (int) $employee->id;
            $revisions = ($revisionsByEmp->get($empId) ?? collect())
                ->sortBy([
                    ['effective_month', 'asc'],
                    ['id', 'asc'],
                ])
                ->values();

            $settlements = ($settlementsByEmp->get($empId) ?? collect())
                ->filter(fn (SalarySheetRent $row) => $row->sheet && $row->sheet->status !== 'rejected');

            if ($revisions->isEmpty() && $settlements->isEmpty()) {
                $out[$empId] = $this->emptyPartition($targetMonth);

                continue;
            }

            $upperMonth = $targetMonth;
            if ($employee->employmentStatus?->is_exit && $employee->latestExit?->exit_date) {
                $exitMonth = $employee->latestExit->exit_date->format('Y-m');
                if ($exitMonth < $upperMonth) {
                    $upperMonth = $exitMonth;
                }
            }

            $currentRate = $this->rateForMonth($revisions, $upperMonth);

            $earliestRev = $revisions->first()?->effective_month;
            $earliestSettle = $settlements->min('rent_month');
            $startMonth = collect([$earliestRev, $earliestSettle])->filter()->min();
            if (! $startMonth || $startMonth > $upperMonth) {
                $out[$empId] = $this->emptyPartition($upperMonth, $currentRate);

                continue;
            }

            $postedByMonth = [];
            $plannedByMonth = [];
            $historyByMonth = [];
            foreach ($settlements as $row) {
                $ym = (string) $row->rent_month;
                if ($ignoreSheetId !== null && (int) $row->salary_sheet_id === $ignoreSheetId) {
                    continue;
                }
                // Later drafts may carry this month's rent as arrears. Only posted payments
                // are final across months. Bulk confirmation also replaces overlapping drafts.
                if ($row->status === 'planned' && $row->sheet->isPending()) {
                    if ($row->sheet->starts_on->format('Y-m') > $targetMonth
                        || ($replacingFrom && $row->sheet->starts_on->lte($throughDate) && $row->sheet->ends_on->gte($replacingFrom))) {
                        continue;
                    }
                }
                if ($row->status === 'posted') {
                    $postedByMonth[$ym] = round(($postedByMonth[$ym] ?? 0.0) + (float) $row->amount, 2);
                    $historyByMonth[$ym][] = [
                        'sheet_id' => (int) $row->salary_sheet_id,
                        'sheet_title' => (string) ($row->sheet?->title ?? 'Salary sheet'),
                        'period' => $row->sheet
                            ? $row->sheet->starts_on->format('d M').' – '.$row->sheet->ends_on->format('d M Y')
                            : ($row->posted_at?->format('d M Y') ?? '—'),
                        'amount' => round((float) $row->amount, 2),
                        'status' => 'posted',
                    ];
                } elseif ($row->status === 'planned') {
                    $plannedByMonth[$ym] = round(($plannedByMonth[$ym] ?? 0.0) + (float) $row->amount, 2);
                }
            }

            $months = $this->enumerateMonths($startMonth, $upperMonth);
            $items = [];
            $allMonths = [];
            $totalPending = 0.0;
            $currentMonthPending = 0.0;
            $arrearsPending = 0.0;

            foreach ($months as $ym) {
                $rate = $this->rateForMonth($revisions, $ym);
                $posted = round((float) ($postedByMonth[$ym] ?? 0.0), 2);
                $planned = round((float) ($plannedByMonth[$ym] ?? 0.0), 2);
                $remaining = round(max(0.0, $rate - $posted - $planned), 2);

                if ($rate <= 0.001 && $posted <= 0.001 && $planned <= 0.001) {
                    continue;
                }

                $status = match (true) {
                    $rate > 0 && $remaining <= 0.001 && $posted >= $rate - 0.001 => 'paid',
                    $rate > 0 && $remaining <= 0.001 && $planned > 0 => 'reserved',
                    $posted > 0 && $remaining > 0.001 => 'partial',
                    $remaining > 0.001 => 'pending',
                    default => 'paid',
                };

                $entry = [
                    'month' => $ym,
                    'label' => self::monthLabel($ym),
                    'rate' => $rate,
                    'posted' => $posted,
                    'planned' => $planned,
                    'remaining' => $remaining,
                    'scope' => $ym === $upperMonth ? 'current' : 'arrears',
                    'status' => $status,
                    'history' => $historyByMonth[$ym] ?? [],
                ];

                $allMonths[] = $entry;
                if ($remaining > 0.001) {
                    $items[] = $entry;
                    $totalPending = round($totalPending + $remaining, 2);
                    if ($ym === $upperMonth) {
                        $currentMonthPending = round($currentMonthPending + $remaining, 2);
                    } else {
                        $arrearsPending = round($arrearsPending + $remaining, 2);
                    }
                }
            }

            $out[$empId] = [
                'current_month' => $upperMonth,
                'current_rate' => $currentRate,
                'current_month_pending' => $currentMonthPending,
                'arrears_pending' => $arrearsPending,
                'total_pending' => $totalPending,
                'pending_count' => count($items),
                'items' => $items,
                'all_months' => array_reverse($allMonths),
            ];
        }

        return $out;
    }

    /**
     * Allocate a chosen total rent payout amount chronologically across unpaid pending months.
     *
     * @param  list<array<string, mixed>>  $items  From partitionForEmployees()[empId]['items']
     * @return list<array<string, mixed>>
     */
    public function allocateRentAcrossMonths(array $items, float $targetRent): array
    {
        $left = round(max(0.0, $targetRent), 2);
        if ($left <= 0.001) {
            return [];
        }

        $planned = [];
        foreach ($items as $item) {
            if ($left <= 0.001) {
                break;
            }
            $remaining = round((float) ($item['remaining'] ?? 0.0), 2);
            if ($remaining <= 0.001) {
                continue;
            }
            $take = round(min($remaining, $left), 2);
            $left = round(max(0.0, $left - $take), 2);

            $planned[] = [
                'rent_month' => (string) $item['month'],
                'month_label' => (string) ($item['label'] ?? self::monthLabel((string) $item['month'])),
                'monthly_rate' => round((float) ($item['rate'] ?? $remaining), 2),
                'posted_before' => round((float) ($item['posted'] ?? 0.0), 2),
                'amount' => $take,
                'remaining_after' => round(max(0.0, $remaining - $take), 2),
                'scope' => (string) ($item['scope'] ?? 'current'),
            ];
        }

        return $planned;
    }

    /**
     * Resolve planned or posted rent rows for one sheet + employee.
     *
     * @return list<array<string, mixed>>
     */
    public function rowsForSheet(?SalarySheet $sheet, Employee $employee, Carbon $to, ?float $overrideAmount = null): array
    {
        if (! $sheet) {
            return [];
        }

        if ($sheet->exists && ! $sheet->isPending()) {
            return SalarySheetRent::query()
                ->where('salary_sheet_id', $sheet->id)
                ->where('employee_id', $employee->id)
                ->where('status', 'posted')
                ->orderBy('rent_month')
                ->get()
                ->map(fn (SalarySheetRent $row): array => [
                    'rent_month' => (string) $row->rent_month,
                    'month_label' => self::monthLabel((string) $row->rent_month),
                    'monthly_rate' => round((float) $row->monthly_rate, 2),
                    'amount' => round((float) $row->amount, 2),
                ])
                ->all();
        }

        $sheetId = $sheet->exists ? (int) $sheet->id : null;
        $partition = $this->partitionForEmployees(collect([$employee]), $to, $sheetId)[(int) $employee->id]
            ?? $this->emptyPartition($to->format('Y-m'));

        $target = $overrideAmount !== null
            ? round(min(max(0.0, $overrideAmount), $partition['total_pending']), 2)
            : $partition['total_pending'];

        return $this->allocateRentAcrossMonths($partition['items'], $target);
    }

    /**
     * Persist planned rent rows on a pending sheet line inside a DB transaction.
     *
     * @param  list<array<string, mixed>>  $rentRows
     */
    public function persistPlan(SalarySheet $sheet, SalarySheetLine $line, array $rentRows): void
    {
        DB::transaction(function () use ($sheet, $line, $rentRows): void {
            $lockedSheet = SalarySheet::query()->whereKey($sheet->id)->lockForUpdate()->first();
            if (! $lockedSheet || ! $lockedSheet->isPending()) {
                return;
            }

            SalarySheetRent::query()
                ->where('salary_sheet_id', $lockedSheet->id)
                ->where('employee_id', $line->employee_id)
                ->where('status', 'planned')
                ->lockForUpdate()
                ->delete();

            $this->rebalanceLaterPlans($lockedSheet, $line, $rentRows);

            foreach ($rentRows as $row) {
                $amount = round((float) ($row['amount'] ?? 0.0), 2);
                $ym = (string) ($row['rent_month'] ?? '');
                if ($ym === '' || $amount <= 0.001) {
                    continue;
                }
                SalarySheetRent::query()->create([
                    'salary_sheet_id' => $lockedSheet->id,
                    'salary_sheet_line_id' => $line->id,
                    'employee_id' => $line->employee_id,
                    'rent_month' => $ym,
                    'monthly_rate' => round((float) ($row['monthly_rate'] ?? $amount), 2),
                    'amount' => $amount,
                    'status' => 'planned',
                ]);
            }
        });
    }

    /**
     * Earlier sheets take priority over arrears in later pending months.
     * Keep any unclaimed balance on the later sheet, including partial payments.
     */
    private function rebalanceLaterPlans(SalarySheet $sheet, SalarySheetLine $line, array $rentRows): void
    {
        $capacity = array_column($rentRows, 'remaining_after', 'rent_month');
        if (! $capacity) {
            return;
        }

        $nextMonth = $sheet->ends_on->copy()->startOfMonth()->addMonth()->toDateString();
        $later = SalarySheetRent::query()
            ->where('employee_id', $line->employee_id)
            ->where('status', 'planned')
            ->whereIn('rent_month', array_keys($capacity))
            ->whereHas('sheet', fn ($q) => $q->where('status', 'pending')
                ->where('company_id', $sheet->company_id)->where('starts_on', '>=', $nextMonth))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $changed = [];
        foreach ($later as $plan) {
            $month = $plan->rent_month;
            $keep = min((float) $plan->amount, $capacity[$month]);
            $capacity[$month] = round($capacity[$month] - $keep, 2);
            if ($keep < (float) $plan->amount) {
                $plan->update(['amount' => $keep, 'status' => $keep > 0 ? 'planned' : 'cancelled']);
                $changed[$plan->salary_sheet_line_id] = true;
            }
        }

        foreach (SalarySheetLine::whereKey(array_keys($changed))->lockForUpdate()->get() as $affected) {
            $this->syncLineTotal($affected, 'planned');
        }
    }

    /**
     * Finalize planned rent settlements upon sheet approval while preventing duplicate
     * settlement of any calendar month under concurrent requests.
     */
    public function postSheet(SalarySheet $sheet, ?int $userId): void
    {
        DB::transaction(function () use ($sheet, $userId): void {
            SalarySheet::query()->whereKey($sheet->id)->lockForUpdate()->first();

            $planned = SalarySheetRent::query()
                ->where('salary_sheet_id', $sheet->id)
                ->where('status', 'planned')
                ->orderBy('employee_id')
                ->orderBy('rent_month')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($planned->isEmpty()) {
                return;
            }

            $empIds = $planned->pluck('employee_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            $revisionsByEmp = EmployeeRent::query()
                ->whereIn('employee_id', $empIds)
                ->orderBy('effective_month')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->groupBy('employee_id');

            $postedByEmpMonth = SalarySheetRent::query()
                ->whereIn('employee_id', $empIds)
                ->where('status', 'posted')
                ->where('salary_sheet_id', '!=', $sheet->id)
                ->lockForUpdate()
                ->get()
                ->groupBy(fn (SalarySheetRent $row) => $row->employee_id.'|'.$row->rent_month)
                ->map(fn (Collection $rows) => round((float) $rows->sum('amount'), 2))
                ->all();

            $touchedLines = [];
            foreach ($planned as $row) {
                $empId = (int) $row->employee_id;
                $ym = (string) $row->rent_month;
                $revisions = ($revisionsByEmp->get($empId) ?? collect())
                    ->sortBy([['effective_month', 'asc'], ['id', 'asc']])
                    ->values();
                $entitled = $this->rateForMonth($revisions, $ym);
                $alreadyPosted = (float) ($postedByEmpMonth[$empId.'|'.$ym] ?? 0.0);
                $available = round(max(0.0, $entitled - $alreadyPosted), 2);
                $requested = round(max(0.0, (float) $row->amount), 2);
                $take = round(min($requested, $available), 2);

                if ($take <= 0.001) {
                    $row->update(['amount' => 0, 'status' => 'cancelled']);
                    if ($row->salary_sheet_line_id) {
                        $touchedLines[(int) $row->salary_sheet_line_id] = true;
                    }

                    continue;
                }

                $postedByEmpMonth[$empId.'|'.$ym] = round($alreadyPosted + $take, 2);
                $row->update([
                    'monthly_rate' => $entitled,
                    'amount' => $take,
                    'status' => 'posted',
                    'approved_by' => $userId,
                    'posted_at' => now(),
                ]);

                if (abs($take - $requested) > 0.001 && $row->salary_sheet_line_id) {
                    $touchedLines[(int) $row->salary_sheet_line_id] = true;
                }
            }

            foreach (array_keys($touchedLines) as $lineId) {
                $line = SalarySheetLine::query()->whereKey($lineId)->lockForUpdate()->first();
                if ($line) {
                    $this->syncLineTotal($line, 'posted');
                }
            }
        });
    }

    /**
     * Adjust the total rent payout on a single pending sheet line and persist the allocation.
     */
    public function changeLineRent(SalarySheet $sheet, SalarySheetLine $line, float $amount): SalarySheetLine
    {
        return DB::transaction(function () use ($sheet, $line, $amount): SalarySheetLine {
            $lockedSheet = SalarySheet::query()->whereKey($sheet->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedSheet->isPending(), 422, 'This salary request is already decided.');

            $lockedLine = SalarySheetLine::query()->whereKey($line->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $lockedLine->salary_sheet_id === (int) $lockedSheet->id, 404);
            $lockedLine->loadMissing('employee');
            abort_unless($lockedLine->employee !== null, 404);

            $partition = $this->partitionForEmployees(
                collect([$lockedLine->employee]),
                Carbon::parse($lockedSheet->ends_on)->startOfDay(),
                (int) $lockedSheet->id,
            )[(int) $lockedLine->employee_id] ?? $this->emptyPartition($lockedSheet->ends_on->format('Y-m'));

            $max = round((float) $partition['total_pending'], 2);
            $rounded = round($amount, 2);
            if ($rounded < 0) {
                throw ValidationException::withMessages(['amount' => 'Rent amount cannot be negative.']);
            }
            if ($rounded - $max > 0.001) {
                throw ValidationException::withMessages(['amount' => 'Rent cannot exceed pending unpaid rent (₹'.number_format($max, 2).').']);
            }

            $rows = $this->allocateRentAcrossMonths($partition['items'], $rounded);
            $this->persistPlan($lockedSheet, $lockedLine, $rows);

            $breakdown = is_array($lockedLine->breakdown) ? $lockedLine->breakdown : [];
            $breakdown['rents'] = $rows;
            $breakdown['rent_amount'] = round(array_sum(array_column($rows, 'amount')), 2);
            $breakdown['rent_manual_on_sheet'] = true;
            $lockedLine->breakdown = $breakdown;
            $lockedLine->save();

            return $this->syncLineTotal($lockedLine->fresh(), 'planned');
        });
    }

    public function cancelSheet(SalarySheet $sheet): void
    {
        SalarySheetRent::query()
            ->where('salary_sheet_id', $sheet->id)
            ->where('status', 'planned')
            ->update(['status' => 'cancelled', 'amount' => 0]);
    }

    public function reverseSheet(SalarySheet $sheet): void
    {
        SalarySheetRent::query()
            ->where('salary_sheet_id', $sheet->id)
            ->delete();
    }

    public function reverseLine(SalarySheet $sheet, SalarySheetLine $line): void
    {
        SalarySheetRent::query()
            ->where('salary_sheet_id', $sheet->id)
            ->where('employee_id', $line->employee_id)
            ->delete();
    }

    /**
     * Full rent schedule + monthly ledger summary for employee detail/edit UI.
     *
     * @return array{
     *     current: ?EmployeeRent,
     *     upcoming: ?EmployeeRent,
     *     history: Collection<int, EmployeeRent>,
     *     partition: array<string, mixed>,
     *     total_paid: float
     * }
     */
    public function historySummary(Employee $employee, ?CarbonInterface $asOf = null): array
    {
        $asOf = $asOf ?? now('Asia/Kolkata');
        $currentYm = Carbon::parse($asOf)->format('Y-m');

        $history = EmployeeRent::query()
            ->where('employee_id', $employee->id)
            ->with('creator:id,name')
            ->orderByDesc('effective_month')
            ->orderByDesc('id')
            ->get();

        $current = $history->first(fn (EmployeeRent $row) => (string) $row->effective_month <= $currentYm);
        $upcomingRows = $history->filter(fn (EmployeeRent $row) => (string) $row->effective_month > $currentYm);
        $nextMonth = $upcomingRows->min('effective_month');
        $upcoming = $nextMonth
            ? $upcomingRows->first(fn (EmployeeRent $row) => (string) $row->effective_month === $nextMonth)
            : null;
        $partition = $this->partitionForEmployees(collect([$employee]), $asOf)[(int) $employee->id]
            ?? $this->emptyPartition($currentYm);

        $totalPaid = round((float) collect($partition['all_months'])->sum('posted'), 2);

        return [
            'current' => $current,
            'upcoming' => $upcoming,
            'history' => $history,
            'partition' => $partition,
            'total_paid' => $totalPaid,
        ];
    }

    private function syncLineTotal(SalarySheetLine $line, string $status): SalarySheetLine
    {
        $rows = SalarySheetRent::query()
            ->where('salary_sheet_id', $line->salary_sheet_id)
            ->where('employee_id', $line->employee_id)
            ->where('status', $status)
            ->orderBy('rent_month')
            ->get()
            ->map(fn (SalarySheetRent $row): array => [
                'rent_month' => (string) $row->rent_month,
                'month_label' => self::monthLabel((string) $row->rent_month),
                'monthly_rate' => round((float) $row->monthly_rate, 2),
                'amount' => round((float) $row->amount, 2),
            ])
            ->all();

        $rentTotal = round(array_sum(array_column($rows, 'amount')), 2);
        $breakdown = is_array($line->breakdown) ? $line->breakdown : [];
        $otPay = (float) ($breakdown['overtime_pay'] ?? 0);
        $computed = PayrollMath::computeNetPay(
            (float) $line->earned,
            $otPay,
            (float) $line->advance,
            (float) $line->deductions,
            $rentTotal,
        );
        $breakdown['rents'] = $rows;
        $breakdown['rent_amount'] = $rentTotal;
        $breakdown['computed_net'] = $computed;
        $breakdown['advance_review'] = $computed < 0;

        $net = $computed;
        $adjust = $breakdown['net_adjustment'] ?? null;
        if (is_array($adjust) && ($adjust['reason'] ?? '') !== '' && isset($adjust['to'])) {
            $net = round((float) $adjust['to'], 2);
            $adjust['from'] = $computed;
            $adjust['delta'] = round($net - $computed, 2);
            $breakdown['net_adjustment'] = $adjust;
        }

        $line->update([
            'rent' => $rentTotal,
            'net' => $net,
            'breakdown' => $breakdown,
        ]);

        return $line->fresh();
    }

    /**
     * @return list<string>
     */
    private function enumerateMonths(string $startYm, string $endYm): array
    {
        $cursor = Carbon::createFromFormat('!Y-m', $startYm)->startOfMonth();
        $end = Carbon::createFromFormat('!Y-m', $endYm)->startOfMonth();
        $list = [];
        $steps = 0;

        while ($cursor->lte($end) && $steps < self::MAX_MONTH_SCAN) {
            $list[] = $cursor->format('Y-m');
            $cursor->addMonthNoOverflow();
            $steps++;
        }

        return $list;
    }

    /**
     * @return array{
     *     current_month: string,
     *     current_rate: float,
     *     current_month_pending: float,
     *     arrears_pending: float,
     *     total_pending: float,
     *     pending_count: int,
     *     items: list<array<string, mixed>>,
     *     all_months: list<array<string, mixed>>
     * }
     */
    private function emptyPartition(string $ym, float $rate = 0.0): array
    {
        return [
            'current_month' => $ym,
            'current_rate' => $rate,
            'current_month_pending' => 0.0,
            'arrears_pending' => 0.0,
            'total_pending' => 0.0,
            'pending_count' => 0,
            'items' => [],
            'all_months' => [],
        ];
    }
}
