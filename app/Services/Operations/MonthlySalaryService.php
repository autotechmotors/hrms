<?php

namespace App\Services\Operations;

use App\Models\Advance;
use App\Models\AdvanceRecovery;
use App\Models\AdvanceRecoveryEvent;
use App\Models\CompanyBankAccount;
use App\Models\Employee;
use App\Models\PaymentBatch;
use App\Models\PaymentBatchLine;
use App\Models\SalarySheet;
use App\Models\SalarySheetLine;
use App\Models\User;
use App\Support\PayrollMath;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Month-wise approved salary register, date-overlap protection for half-month
 * payroll cycles, Kotak / Payout exports by month, and Super Admin record removal.
 */
class MonthlySalaryService
{
    public function __construct(
        private readonly KotakBankExporter $kotakExporter,
        private readonly SalarySheetExporter $sheetExporter,
    ) {}

    /**
     * Find active approved salary sheets overlapping [$start, $end] for any of the given employee IDs.
     * Used both in live preview (`.sg-people-wrap`) and strict Confirm & Approve validation.
     *
     * @param  list<int>  $employeeIds
     * @return array<int, array{
     *     sheet_id: int,
     *     title: string,
     *     starts_on: string,
     *     ends_on: string,
     *     label: string,
     *     net: float,
     *     employee_name: string,
     *     employee_code: string
     * }>
     */
    public function approvedOverlapsForEmployees(int $companyId, array $employeeIds, CarbonInterface $start, CarbonInterface $end): array
    {
        if ($employeeIds === []) {
            return [];
        }

        $fromDate = $start->toDateString();
        $toDate = $end->toDateString();

        $lines = SalarySheetLine::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereHas('sheet', fn (Builder $query) => $query
                ->where('company_id', $companyId)
                ->where('status', 'approved')
                ->whereDate('starts_on', '<=', $toDate)
                ->whereDate('ends_on', '>=', $fromDate))
            ->with([
                'sheet:id,title,starts_on,ends_on',
                'employee:id,employee_code,first_name,middle_name,last_name',
            ])
            ->orderByDesc('id')
            ->get(['id', 'salary_sheet_id', 'employee_id', 'net']);

        $overlaps = [];
        foreach ($lines as $line) {
            $empId = (int) $line->employee_id;
            if (array_key_exists($empId, $overlaps) || ! $line->sheet) {
                continue;
            }
            $s = $line->sheet->starts_on;
            $e = $line->sheet->ends_on;
            $overlaps[$empId] = [
                'sheet_id' => (int) $line->sheet->id,
                'title' => (string) $line->sheet->title,
                'starts_on' => $s->toDateString(),
                'ends_on' => $e->toDateString(),
                'label' => $s->format('d M').' – '.$e->format('d M Y'),
                'net' => round((float) $line->net, 2),
                'employee_name' => (string) ($line->employee?->full_name ?? ''),
                'employee_code' => (string) ($line->employee?->employee_code ?? ''),
            ];
        }

        return $overlaps;
    }

    /**
     * Build the month-wise approved summary rows (strictly excluding future months).
     * Active working month displays dates up to today and reflects live approvals immediately.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function summaryRows(User $user, int $companyId, string $search = ''): Collection
    {
        $today = now()->timezone('Asia/Kolkata')->startOfDay();
        $currentMonth = $today->format('Y-m');
        $monthEndLimit = $today->copy()->endOfMonth()->toDateString();

        $activeCount = $this->salaryEmployeesQuery($user, $companyId)
            ->where('is_blocked', false)
            ->whereHas('employmentStatus', fn (Builder $query) => $query
                ->where('is_exit', false)
                ->where('is_active', true))
            ->where(function (Builder $query): void {
                $query->whereNull('user_id')
                    ->orWhereHas('user', fn (Builder $u) => $u->where('is_active', true));
            })
            ->count();

        $visibleIds = $this->salaryEmployeesQuery($user, $companyId)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $query = SalarySheet::query()
            ->where('company_id', $companyId)
            ->where('status', 'approved')
            ->whereDate('starts_on', '<=', $monthEndLimit)
            ->whereHas('lines')
            ->with([
                'lines' => function ($lines) use ($visibleIds, $search): void {
                    $lines->whereIn('employee_id', $visibleIds ?: [0]);
                    if ($search !== '') {
                        $lines->whereHas('employee', fn (Builder $emp) => $emp->search($search));
                    }
                    $lines->select(['id', 'salary_sheet_id', 'employee_id', 'earned', 'advance', 'net']);
                },
            ])
            ->orderByDesc('starts_on')
            ->orderByDesc('id');

        if ($search !== '') {
            $query->where(function (Builder $inner) use ($search, $visibleIds): void {
                $inner->where('title', 'like', '%'.$search.'%')
                    ->orWhereHas('lines', fn (Builder $lines) => $lines
                        ->whereIn('employee_id', $visibleIds ?: [0])
                        ->whereHas('employee', fn (Builder $emp) => $emp->search($search)));
            });
        }

        $sheets = $query->get(['id', 'company_id', 'title', 'starts_on', 'ends_on', 'status']);

        $byMonth = [];
        foreach ($sheets as $sheet) {
            $monthKey = $sheet->starts_on->format('Y-m');
            if ($monthKey > $currentMonth) {
                continue;
            }
            if ($sheet->lines->isEmpty()) {
                continue;
            }

            if (! isset($byMonth[$monthKey])) {
                $monthStart = Carbon::createFromFormat('!Y-m', $monthKey)->startOfMonth();
                $isCurrent = $monthKey === $currentMonth;
                $displayEnd = $isCurrent ? $today->copy() : $monthStart->copy()->endOfMonth();

                $byMonth[$monthKey] = [
                    'month' => $monthKey,
                    'label' => $monthStart->format('F Y'),
                    'days_in_month' => (int) $monthStart->daysInMonth,
                    'is_current_month' => $isCurrent,
                    'dates_label' => $monthStart->format('d M').' – '.$displayEnd->format('d M Y'),
                    'active_count' => $activeCount,
                    'employee_ids' => [],
                    'sheet_ids' => [],
                    'total_advance' => 0.0,
                    'total_net' => 0.0,
                ];
            }

            $byMonth[$monthKey]['sheet_ids'][$sheet->id] = true;
            foreach ($sheet->lines as $line) {
                $byMonth[$monthKey]['employee_ids'][(int) $line->employee_id] = true;
                $byMonth[$monthKey]['total_advance'] = round($byMonth[$monthKey]['total_advance'] + (float) $line->advance, 2);
                $byMonth[$monthKey]['total_net'] = round($byMonth[$monthKey]['total_net'] + (float) $line->net, 2);
            }
        }

        krsort($byMonth);

        return collect(array_values($byMonth))->map(function (array $row): array {
            $row['approved_people_count'] = count($row['employee_ids']);
            $row['sheets_count'] = count($row['sheet_ids']);
            unset($row['employee_ids'], $row['sheet_ids']);

            return $row;
        });
    }

    /**
     * Guard month token (`YYYY-MM`) and verify it is not a future month.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public function parseMonth(string $month): array
    {
        abort_unless(preg_match('/^\d{4}-\d{2}$/', $month) === 1, 404);
        $currentMonth = now()->timezone('Asia/Kolkata')->format('Y-m');
        abort_if($month > $currentMonth, 404);

        $start = Carbon::createFromFormat('Y-m-d', $month.'-01')->startOfDay();
        $end = $start->copy()->endOfMonth()->startOfDay();

        return [$start, $end];
    }

    /**
     * Approved sheet lines belonging to a given month, filtered optionally by department and employee.
     *
     * @return Collection<int, SalarySheetLine>
     */
    public function monthLines(User $user, int $companyId, string $month, ?int $departmentId = null, ?int $employeeId = null): Collection
    {
        [$start, $end] = $this->parseMonth($month);

        $visibleIds = $this->salaryEmployeesQuery($user, $companyId)
            ->when($departmentId, fn (Builder $query) => $query->where('department_id', $departmentId))
            ->when($employeeId, fn (Builder $query) => $query->whereKey($employeeId))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($visibleIds === []) {
            return collect();
        }

        return SalarySheetLine::query()
            ->whereIn('employee_id', $visibleIds)
            ->whereHas('sheet', fn (Builder $query) => $query
                ->where('company_id', $companyId)
                ->where('status', 'approved')
                ->whereDate('starts_on', '>=', $start->toDateString())
                ->whereDate('starts_on', '<=', $end->toDateString()))
            ->with([
                'sheet:id,company_id,department_id,title,starts_on,ends_on,status,decided_at',
                'employee:id,company_id,department_id,employee_code,first_name,middle_name,last_name,salary_type',
                'employee.department:id,name',
                'employee.activeBankAccount',
            ])
            ->get()
            ->sortBy([
                fn (SalarySheetLine $line) => (string) ($line->employee?->employee_code ?? ''),
                fn (SalarySheetLine $line) => $line->sheet?->starts_on?->toDateString() ?? '',
                fn (SalarySheetLine $line) => (int) $line->id,
            ])
            ->values();
    }

    /**
     * Build Department -> Employee filter options for the Monthly View popup.
     *
     * @return array{departments: list<array{id: int, name: string}>, employees: list<array{id: int, label: string, department_id: int}>}
     */
    public function monthFilterOptions(User $user, int $companyId, string $month, ?int $departmentId = null): array
    {
        $allMonthLines = $this->monthLines($user, $companyId, $month);

        $departments = $allMonthLines
            ->map(fn (SalarySheetLine $line) => $line->employee?->department)
            ->filter()
            ->unique('id')
            ->sortBy('name')
            ->map(fn ($dept): array => ['id' => (int) $dept->id, 'name' => (string) $dept->name])
            ->values()
            ->all();

        $employees = $allMonthLines
            ->filter(fn (SalarySheetLine $line) => ! $departmentId || (int) ($line->employee?->department_id ?? 0) === $departmentId)
            ->map(fn (SalarySheetLine $line) => $line->employee)
            ->filter()
            ->unique('id')
            ->sortBy('employee_code')
            ->map(fn (Employee $emp): array => [
                'id' => (int) $emp->id,
                'label' => $emp->employee_code.' · '.$emp->full_name,
                'department_id' => (int) $emp->department_id,
            ])
            ->values()
            ->all();

        return [
            'departments' => $departments,
            'employees' => $employees,
        ];
    }

    /**
     * Aggregate positive-net payouts per employee for a month into Kotak or Payout Excel workbooks.
     */
    public function exportMonth(User $user, int $companyId, string $month, string $format)
    {
        $lines = $this->monthLines($user, $companyId, $month);
        [$monthStart, $monthEnd] = $this->parseMonth($month);

        // Sum net pay per employee cleanly so multi-cycle (1–15 + 16–30) payouts combine into 1 row per employee.
        $aggregated = $lines
            ->groupBy('employee_id')
            ->map(function (Collection $empLines): ?SalarySheetLine {
                $first = $empLines->first();
                if (! $first || ! $first->employee) {
                    return null;
                }
                $totalNet = round((float) $empLines->sum('net'), 2);
                if ($totalNet <= 0) {
                    return null;
                }
                $clone = clone $first;
                $clone->net = $totalNet;

                return $clone;
            })
            ->filter()
            ->sortBy(fn (SalarySheetLine $line) => (string) ($line->employee?->employee_code ?? ''))
            ->values();

        if ($format === 'payout') {
            return $this->sheetExporter->payoutExcelFromLines(
                $aggregated,
                'payout-'.$month.'.xlsx',
            );
        }

        $account = CompanyBankAccount::query()
            ->where('company_id', $companyId)
            ->orderByDesc('is_primary')
            ->orderBy('id')
            ->first();

        $batch = new PaymentBatch([
            'company_id' => $companyId,
            'scheduled_on' => now(),
        ]);
        $batch->setRelation('account', $account);

        $batchLines = $aggregated->map(function (SalarySheetLine $line): PaymentBatchLine {
            $batchLine = new PaymentBatchLine([
                'employee_id' => $line->employee_id,
                'amount' => round((float) $line->net, 2),
                'account_last4' => $line->employee?->activeBankAccount?->account_last4,
            ]);
            $batchLine->setRelation('employee', $line->employee);

            return $batchLine;
        });
        $batch->setRelation('lines', $batchLines);

        $monthSheet = new SalarySheet([
            'starts_on' => $monthStart->toDateString(),
            'ends_on' => $monthEnd->toDateString(),
        ]);
        $sheets = collect([$monthSheet]);

        $book = $format === KotakBankExporter::FORMAT_KOTAK
            ? $this->kotakExporter->kotakToKotak($batch, $sheets)
            : $this->kotakExporter->kotakToOther($batch);

        $stamp = now()->format('d-m-y');
        $filename = $format === KotakBankExporter::FORMAT_KOTAK
            ? $stamp.'_'.$month.'_KOTAK_TO_KOTAK.xlsx'
            : $stamp.'_'.$month.'_KOTAK_TO_OTHER.xlsx';

        return response()->streamDownload(function () use ($book): void {
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Super Admin only: remove one wrongly-generated approved salary line from a month,
     * restoring any posted advance deductions back onto the open advances so it can be regenerated.
     */
    public function deleteApprovedMonthLine(User $user, int $companyId, string $month, SalarySheetLine $line): void
    {
        abort_unless($user->isSuperAdmin(), 403);
        [$start, $end] = $this->parseMonth($month);

        DB::transaction(function () use ($user, $companyId, $start, $end, $line): void {
            $lockedLine = SalarySheetLine::query()->whereKey($line->id)->lockForUpdate()->firstOrFail();
            $sheet = SalarySheet::query()->whereKey($lockedLine->salary_sheet_id)->lockForUpdate()->firstOrFail();

            abort_unless((int) $sheet->company_id === $companyId, 404);
            abort_unless($sheet->status === 'approved', 422, 'Only approved salary records can be removed here.');
            abort_unless(
                $sheet->starts_on->toDateString() >= $start->toDateString()
                && $sheet->starts_on->toDateString() <= $end->toDateString(),
                404,
            );

            // Reverse posted advance recoveries so remaining advance balance returns cleanly for regeneration.
            $recoveries = AdvanceRecovery::query()
                ->where('salary_sheet_id', $sheet->id)
                ->where('employee_id', $lockedLine->employee_id)
                ->where(function (Builder $query) use ($lockedLine): void {
                    $query->where('salary_sheet_line_id', $lockedLine->id)
                        ->orWhereNull('salary_sheet_line_id');
                })
                ->lockForUpdate()
                ->get();

            foreach ($recoveries as $recovery) {
                if ($recovery->status === 'posted') {
                    $advance = Advance::query()->whereKey($recovery->advance_id)->lockForUpdate()->first();
                    if ($advance) {
                        $oldBalance = round((float) $advance->balance, 2);
                        $restored = round(min((float) $advance->amount, $oldBalance + (float) $recovery->amount), 2);
                        $advance->balance = $restored;
                        if ($advance->status === 'completed' && $restored > 0.001) {
                            $advance->status = 'active';
                        }
                        $advance->save();

                        AdvanceRecoveryEvent::query()->create([
                            'advance_id' => $advance->id,
                            'salary_sheet_id' => $sheet->id,
                            'employee_id' => $lockedLine->employee_id,
                            'event' => 'reversed',
                            'old_amount' => $oldBalance,
                            'new_amount' => $restored,
                            'reason' => 'Reversed when Super Admin deleted '.$sheet->starts_on->format('M Y').' salary record.',
                            'changed_by' => $user->id,
                            'created_at' => now(),
                        ]);
                    }
                }
                $recovery->delete();
            }

            app(EmployeeRentService::class)->reverseLine($sheet, $lockedLine);
            $lockedLine->delete();

            if (! $sheet->lines()->exists()) {
                $sheet->delete();
            }
        });
    }

    /**
     * Build compact metrics summary for the month View modal.
     *
     * @param  Collection<int, SalarySheetLine>  $lines
     * @return array{count: int, cycles: int, earned: float, ot_pay: float, advance: float, net: float}
     */
    public function summarizeLines(Collection $lines): array
    {
        $otPay = 0.0;
        foreach ($lines as $line) {
            $otPay += (float) ($line->breakdown['overtime_pay'] ?? 0);
        }

        return [
            'count' => $lines->pluck('employee_id')->unique()->count(),
            'cycles' => $lines->count(),
            'earned' => round((float) $lines->sum('earned'), 2),
            'rent' => round((float) $lines->sum('rent'), 2),
            'ot_pay' => round($otPay, 2),
            'advance' => round((float) $lines->sum('advance'), 2),
            'net' => round((float) $lines->sum('net'), 2),
        ];
    }

    /**
     * Owners, HR Admin, Head, Director, Accounts, and unscoped Payroll Admin view all company employees
     * in Salary sheets / Monthly Approved Payroll; subordinate parents see only their own reporting tree.
     *
     * @return Builder<Employee>
     */
    private function salaryEmployeesQuery(User $user, int $companyId): Builder
    {
        $query = Employee::query()->where('company_id', $companyId);
        if (! \App\Support\PayAccess::canSeeAllSalaryDepartments($user)) {
            $query->visibleTo($user);
        }

        return $query;
    }
}
