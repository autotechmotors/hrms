<?php

namespace App\Services\Operations;

use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeSalary;
use App\Models\PaymentBatch;
use App\Models\PaymentBatchLine;
use App\Models\SalarySheet;
use App\Models\SalarySheetLine;
use App\Models\User;
use App\Support\AmountInWords;
use App\Support\BankName;
use App\Support\PayAccess;
use App\Support\SalarySheetMoney;
use App\Support\SalarySlipRatio;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class SalarySlipBuilder
{
    /**
     * @return Collection<int, Department>
     */
    public function departments(User $user): Collection
    {
        if (PayAccess::selfSalary($user)) {
            $ownId = PayAccess::ownEmployeeId($user);
            if (! $ownId) {
                return collect();
            }
            $deptId = Employee::query()->whereKey($ownId)->value('department_id');

            return $deptId
                ? Department::query()->whereKey($deptId)->get(['id', 'name', 'code'])
                : collect();
        }

        return Department::query()
            ->visibleTo($user)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'code']);
    }

    /**
     * @return Collection<int, Employee>
     */
    public function peoplePicker(User $user, array $filters): Collection
    {
        $selfOnly = PayAccess::selfSalary($user);
        $departmentId = (int) ($filters['department_id'] ?? 0);
        $includeBlocked = (bool) ($filters['include_blocked'] ?? false);
        $search = trim((string) ($filters['q'] ?? ''));
        $mode = ($filters['mode'] ?? 'single') === 'multi' ? 'multi' : 'single';
        $sourceMode = (string) ($filters['source_mode'] ?? 'auto');

        $query = Employee::query()
            ->with(['department', 'role', 'employeeType', 'currentSalary', 'activeBankAccount']);

        if ($selfOnly) {
            $ownId = PayAccess::ownEmployeeId($user) ?: 0;
            $query->whereKey($ownId);
        } else {
            $query->visibleTo($user);
            if (! $includeBlocked) {
                $query->where('is_blocked', false);
            }
            if ($departmentId > 0) {
                $query->where('department_id', $departmentId);
            }
            if ($search !== '') {
                $query->search($search);
            }
        }

        $people = $query
            ->orderBy('employee_code')
            ->get([
                'employees.id',
                'employees.company_id',
                'employees.department_id',
                'employees.role_id',
                'employees.employee_type_id',
                'employees.employee_code',
                'employees.first_name',
                'employees.middle_name',
                'employees.last_name',
                'employees.gender',
                'employees.joining_date',
                'employees.salary_type',
                'employees.is_blocked',
            ]);

        if ($people->isEmpty()) {
            return $people;
        }

        $months = $this->resolveMonths($filters, $mode);
        $employeeIds = $people->pluck('id')->map(fn ($id) => (int) $id)->all();
        [$sheetMap, $salaryMap] = $this->loadMonthSources($employeeIds, $months);

        $showBank = $this->showsBank($user);
        foreach ($people as $person) {
            $eid = (int) $person->id;
            $status = $this->summarizePersonSource($person, $months, $sheetMap[$eid] ?? [], $salaryMap[$eid] ?? collect(), $sourceMode);
            $person->setAttribute('slip_source', $status);
            $person->setAttribute('slip_bank', $showBank ? $this->bankDetails($person) : null);
        }

        return $people;
    }

    /**
     * Build normalized single-month or multi-month slip structures for the chosen employees.
     *
     * @param  array<string, mixed>  $input
     * @return array{
     *     mode: string,
     *     months: list<string>,
     *     letterhead: bool,
     *     slips: list<array<string, mixed>>,
     *     stats: array{total: int, from_sheets: int, from_master: int, net_total: float}
     * }
     */
    public function buildSlips(User $user, array $input): array
    {
        $mode = ($input['mode'] ?? 'single') === 'multi' ? 'multi' : 'single';
        $letterhead = array_key_exists('letterhead', $input) ? (bool) $input['letterhead'] : true;
        $rawSourceMode = (string) ($input['source_mode'] ?? 'auto');
        $sourceMode = in_array($rawSourceMode, ['auto', 'approved_only', 'sheets_only'], true)
            ? $rawSourceMode
            : 'auto';
        $rawPaymentMode = (string) ($input['payment_mode'] ?? 'auto');
        $paymentOverride = in_array($rawPaymentMode, ['auto', 'transfer', 'cash', 'cheque'], true)
            ? $rawPaymentMode
            : 'auto';

        $months = $this->resolveMonths($input, $mode);
        $employees = $this->resolveSelectedEmployees($user, $input);

        if ($employees->isEmpty()) {
            return [
                'mode' => $mode,
                'months' => $months,
                'letterhead' => $letterhead,
                'slips' => [],
                'stats' => ['total' => 0, 'from_sheets' => 0, 'from_master' => 0, 'net_total' => 0.0],
            ];
        }

        $employeeIds = $employees->pluck('id')->map(fn ($id) => (int) $id)->all();
        [$sheetMap, $salaryMap, $batchMap] = $this->loadMonthSources($employeeIds, $months, true);

        $overrides = is_array($input['overrides'] ?? null) ? $input['overrides'] : [];
        $applyOverrides = $employees->count() === 1 ? $overrides : [];

        $slips = [];
        $fromSheets = 0;
        $fromMaster = 0;
        $netTotal = 0.0;
        $noData = 0;
        $noBank = 0;
        $showBank = $this->showsBank($user);

        foreach ($employees as $employee) {
            if ($mode === 'single') {
                $slip = $this->buildSingleSlip(
                    $employee,
                    $months[0],
                    $sheetMap[(int) $employee->id] ?? [],
                    $salaryMap[(int) $employee->id] ?? collect(),
                    $batchMap,
                    $sourceMode,
                    $paymentOverride,
                    $input,
                    $applyOverrides,
                );
                if (in_array($slip['source'], ['approved', 'pending'], true)) {
                    $fromSheets++;
                } elseif ($slip['source'] === 'master') {
                    $fromMaster++;
                }
                if ($slip['source'] === 'none' && (int) $slip['earnings']['gross'] === 0) {
                    $noData++;
                }
                if (! $showBank) {
                    $slip['payment'] = array_merge($slip['payment'], $this->bankDetails($employee, false));
                }
                $netTotal += (float) $slip['net_payable'];
                $slips[] = $slip;
            } else {
                $slip = $this->buildMultiSlip(
                    $employee,
                    $months,
                    $sheetMap[(int) $employee->id] ?? [],
                    $salaryMap[(int) $employee->id] ?? collect(),
                    $batchMap,
                    $sourceMode,
                    $paymentOverride,
                    $input,
                    $applyOverrides,
                );
                $hasSheet = collect($slip['rows'])->contains(fn (array $row) => in_array($row['source'], ['approved', 'pending'], true));
                $hasMaster = collect($slip['rows'])->contains(fn (array $row) => $row['source'] === 'master');
                if ($hasSheet) {
                    $fromSheets++;
                } elseif ($hasMaster) {
                    $fromMaster++;
                }
                if (collect($slip['rows'])->contains(fn (array $row) => $row['source'] === 'none')) {
                    $noData++;
                }
                $netTotal += (float) $slip['total_amount'];
                $slips[] = $slip;
            }
            if ($showBank && ! $this->bankReady($employee)) {
                $noBank++;
            }
        }

        return [
            'mode' => $mode,
            'months' => $months,
            'letterhead' => $letterhead,
            'slips' => $slips,
            'stats' => [
                'total' => count($slips),
                'from_sheets' => $fromSheets,
                'from_master' => $fromMaster,
                'net_total' => round($netTotal, 2),
                'no_data' => $noData,
                'no_bank' => $noBank,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<string>
     */
    public function resolveMonths(array $input, string $mode): array
    {
        if ($mode === 'single') {
            $ym = $this->normalizeYm($input['month'] ?? null) ?? now()->format('Y-m');

            return [$ym];
        }

        $toYm = $this->normalizeYm($input['to_month'] ?? null) ?? now()->format('Y-m');
        $fromYm = $this->normalizeYm($input['from_month'] ?? null)
            ?? self::ym($toYm)->subMonthsNoOverflow(11)->format('Y-m');

        $start = self::ym($fromYm)->startOfMonth();
        $end = self::ym($toYm)->startOfMonth();
        if ($end->lt($start)) {
            [$start, $end] = [$end, $start];
        }

        $months = [];
        $cursor = $start->copy();
        while ($cursor->lte($end) && count($months) < 24) {
            $months[] = $cursor->format('Y-m');
            $cursor->addMonthNoOverflow();
        }

        return $months !== [] ? $months : [now()->format('Y-m')];
    }

    private function normalizeYm(mixed $value): ?string
    {
        $text = trim((string) $value);
        if (preg_match('/^(\d{4})-(\d{2})$/', $text, $match) && (int) $match[2] >= 1 && (int) $match[2] <= 12) {
            return $text;
        }

        return null;
    }

    /** First day of a Y-m month, whatever today's date is. */
    public static function ym(string $ym): Carbon
    {
        return Carbon::createFromFormat('!Y-m-d', $ym.'-01')->startOfDay();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return Collection<int, Employee>
     */
    private function resolveSelectedEmployees(User $user, array $input): Collection
    {
        $selfOnly = PayAccess::selfSalary($user);
        $includeBlocked = (bool) ($input['include_blocked'] ?? false);
        $departmentId = (int) ($input['department_id'] ?? 0);
        $ids = collect((array) ($input['employee_ids'] ?? []))
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        $query = Employee::query()
            ->with([
                'company',
                'department',
                'role',
                'employeeType',
                'activeBankAccount',
                'customValues.field',
                'user.roles',
            ]);

        if ($selfOnly) {
            $ownId = PayAccess::ownEmployeeId($user) ?: 0;
            if ($ids !== [] && ! in_array($ownId, $ids, true)) {
                return collect();
            }
            $query->whereKey($ownId);
        } else {
            $query->visibleTo($user);
            if (! $includeBlocked) {
                $query->where('is_blocked', false);
            }
            if ($ids !== []) {
                $query->whereIn('employees.id', $ids);
            } elseif ($departmentId > 0) {
                $query->where('employees.department_id', $departmentId);
            } else {
                return collect();
            }
        }

        return $query->orderBy('employees.employee_code')->get();
    }

    /**
     * @param  list<int>  $employeeIds
     * @param  list<string>  $months
     * @return array{0: array<int, array<string, list<SalarySheetLine>>>, 1: array<int, Collection<int, EmployeeSalary>>, 2?: array<string, PaymentBatchLine>}
     */
    private function loadMonthSources(array $employeeIds, array $months, bool $withBatches = false): array
    {
        if ($employeeIds === [] || $months === []) {
            return $withBatches ? [[], [], []] : [[], []];
        }

        $firstMonth = self::ym($months[0])->startOfMonth();
        $lastMonth = self::ym($months[count($months) - 1])->endOfMonth();

        $lines = SalarySheetLine::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereHas('sheet', function ($query) use ($firstMonth, $lastMonth): void {
                $query->whereIn('status', ['approved', 'pending'])
                    ->whereDate('starts_on', '<=', $lastMonth->toDateString())
                    ->whereDate('ends_on', '>=', $firstMonth->toDateString());
            })
            ->with(['sheet.decider'])
            ->orderByDesc('salary_sheet_id')
            ->get();

        $sheetMap = [];
        $sheetIds = [];
        $wanted = array_flip($months);
        foreach ($lines as $line) {
            $sheet = $line->sheet;
            if (! $sheet) {
                continue;
            }
            $sheetIds[(int) $sheet->id] = true;
            $eid = (int) $line->employee_id;
            $ym = $this->sheetMonth($sheet);
            if (isset($wanted[$ym])) {
                $sheetMap[$eid][$ym][] = $line;
            }
        }

        $salaries = EmployeeSalary::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('effective_from', '<=', $lastMonth->toDateString())
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->get()
            ->groupBy('employee_id');

        $salaryMap = [];
        foreach ($employeeIds as $id) {
            $salaryMap[$id] = $salaries->get($id, collect());
        }

        if (! $withBatches) {
            return [$sheetMap, $salaryMap];
        }

        $batchMap = [];
        if ($sheetIds !== []) {
            $batches = PaymentBatch::query()
                ->where(fn ($query) => $query
                    ->whereIn('salary_sheet_id', array_keys($sheetIds))
                    ->orWhereNotNull('salary_sheet_ids'))
                ->whereHas('lines', fn ($query) => $query->whereIn('employee_id', $employeeIds))
                ->with(['lines' => fn ($query) => $query->whereIn('employee_id', $employeeIds)])
                ->orderByDesc('id')
                ->get();

            // Key by sheet_id|employee_id for O(1) lookup. A batch may carry several sheets.
            foreach ($batches as $batch) {
                $covered = array_values(array_filter($batch->resolvedSheetIds(), fn (int $id) => isset($sheetIds[$id])));
                foreach ($batch->lines as $batchLine) {
                    foreach ($covered as $sheetId) {
                        $key = $sheetId.'|'.(int) $batchLine->employee_id;
                        if (! isset($batchMap[$key])) {
                            $batchLine->setRelation('batch', $batch);
                            $batchMap[$key] = $batchLine;
                        }
                    }
                }
            }
        }

        return [$sheetMap, $salaryMap, $batchMap];
    }

    /**
     * @param  array<string, list<SalarySheetLine>>  $employeeSheets
     * @param  Collection<int, EmployeeSalary>  $employeeSalaries
     */
    private function summarizePersonSource(Employee $employee, array $months, array $employeeSheets, Collection $employeeSalaries, string $sourceMode): string
    {
        $hasApproved = false;
        $hasPending = false;
        $hasMaster = false;

        foreach ($months as $ym) {
            $lines = $this->pickSheetLines($employeeSheets[$ym] ?? [], $sourceMode);
            if ($lines !== []) {
                if ($this->linesSource($lines) === 'approved') {
                    $hasApproved = true;
                } else {
                    $hasPending = true;
                }

                continue;
            }
            if ($sourceMode === 'auto' && $this->masterSalaryFor($employee, $employeeSalaries, $ym) > 0) {
                $hasMaster = true;
            }
        }

        if ($hasApproved) {
            return 'approved';
        }
        if ($hasPending) {
            return 'pending';
        }
        if ($hasMaster) {
            return 'master';
        }

        return 'none';
    }

    /** The month most of a sheet falls in. */
    private function sheetMonth(SalarySheet $sheet): string
    {
        $start = $sheet->starts_on->copy()->startOfDay();
        $end = $sheet->ends_on->copy()->startOfDay();
        $days = max(0, (int) $start->diffInDays($end));

        return $start->addDays(intdiv($days, 2))->format('Y-m');
    }

    /**
     * Every sheet of the month that does not overlap another, such as two half-month sheets.
     * Approved and newer sheets win an overlap.
     *
     * @param  list<SalarySheetLine>  $lines
     * @return list<SalarySheetLine>
     */
    private function pickSheetLines(array $lines, string $sourceMode): array
    {
        $candidates = array_values(array_filter($lines, fn (SalarySheetLine $line) => $line->sheet
            && ($sourceMode !== 'approved_only' || $line->sheet->status === 'approved')));
        usort($candidates, fn (SalarySheetLine $a, SalarySheetLine $b) => [(int) ($b->sheet->status === 'approved'), (int) $b->salary_sheet_id]
            <=> [(int) ($a->sheet->status === 'approved'), (int) $a->salary_sheet_id]);

        $picked = [];
        foreach ($candidates as $line) {
            foreach ($picked as $taken) {
                if ($line->sheet->starts_on->lte($taken->sheet->ends_on) && $line->sheet->ends_on->gte($taken->sheet->starts_on)) {
                    continue 2;
                }
            }
            $picked[] = $line;
        }

        usort($picked, fn (SalarySheetLine $a, SalarySheetLine $b) => $a->sheet->starts_on <=> $b->sheet->starts_on);

        return $picked;
    }

    /**
     * @param  list<SalarySheetLine>  $lines
     */
    private function linesSource(array $lines): string
    {
        foreach ($lines as $line) {
            if ($line->sheet?->status !== 'approved') {
                return 'pending';
            }
        }

        return 'approved';
    }

    /**
     * @param  list<SalarySheetLine>  $lines
     * @param  array<string, PaymentBatchLine>  $batchMap
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    private function linesDates(array $lines, array $batchMap): array
    {
        $batchDate = null;
        $decidedDate = null;
        foreach ($lines as $line) {
            $decided = $line->sheet?->decided_at;
            if ($decided && (! $decidedDate || $decided->gt($decidedDate))) {
                $decidedDate = $decided->copy();
            }
            $batchLine = $batchMap[(int) $line->salary_sheet_id.'|'.(int) $line->employee_id] ?? null;
            $batch = $batchLine?->batch?->scheduled_on;
            if ($batch && (! $batchDate || $batch->gt($batchDate))) {
                $batchDate = $batch->copy();
            }
        }

        return [$batchDate, $decidedDate];
    }

    /**
     * @param  Collection<int, EmployeeSalary>  $salaries
     */
    private function masterSalaryFor(Employee $employee, Collection $salaries, string $ym): float
    {
        if ($employee->isPieceSalary()) {
            return 0.0;
        }

        $monthEnd = self::ym($ym)->endOfMonth();
        if ($employee->joining_date && $monthEnd->lt($employee->joining_date->copy()->startOfDay())) {
            return 0.0;
        }

        $matched = $salaries->first(fn (EmployeeSalary $row) => $row->effective_from && $row->effective_from->lte($monthEnd));

        return $matched ? (float) $matched->gross_monthly : 0.0;
    }

    /**
     * @param  array<string, list<SalarySheetLine>>  $employeeSheets
     * @param  Collection<int, EmployeeSalary>  $employeeSalaries
     * @param  array<string, PaymentBatchLine>  $batchMap
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildSingleSlip(
        Employee $employee,
        string $ym,
        array $employeeSheets,
        Collection $employeeSalaries,
        array $batchMap,
        string $sourceMode,
        string $paymentOverride,
        array $input,
        array $overrides,
    ): array {
        $monthStart = self::ym($ym)->startOfMonth();
        $monthEnd = $monthStart->copy()->endOfMonth();
        $lines = $this->pickSheetLines($employeeSheets[$ym] ?? [], $sourceMode);
        $source = 'none';

        $gross = 0;
        $pf = 0;
        $tds = 0;
        $otherDeduction = 0;
        $reimb1 = 0;
        $reimb2 = 0;
        $paidDays = 0.0;
        $lopDays = 0.0;
        $attendedMinutes = 0;
        $otMinutes = 0;
        $lateMinutes = 0;
        $advance = 0;
        $advanceLeft = [];
        $batchDate = null;
        $decidedDate = null;

        if ($lines !== []) {
            $source = $this->linesSource($lines);
            [$batchDate, $decidedDate] = $this->linesDates($lines, $batchMap);

            foreach ($lines as $line) {
                $breakdown = is_array($line->breakdown) ? $line->breakdown : [];
                $adv = max(0, SalarySheetMoney::up($line->advance));
                $extraDed = max(0, SalarySheetMoney::up($line->deductions));
                $lineDed = $adv + $extraDed;

                foreach ((array) ($breakdown['deductions'] ?? []) as $item) {
                    $name = strtoupper(trim((string) ($item['name'] ?? '')));
                    $amt = min($extraDed, max(0, SalarySheetMoney::up($item['amount'] ?? 0)));
                    if (str_contains($name, 'PF')) {
                        $pf += $amt;
                        $extraDed -= $amt;
                    } elseif (str_contains($name, 'TDS')) {
                        $tds += $amt;
                        $extraDed -= $amt;
                    }
                }

                // Gross follows the saved net, so Net on the slip equals the sheet's net rupee for rupee.
                $sheetNet = SalarySheetMoney::up($line->net);
                $lineGross = $sheetNet + $lineDed;
                $cut = (float) ($breakdown['computed_net'] ?? $line->net) - (float) $line->net;
                if ($cut >= 1) {
                    $adjusted = (int) round($cut);
                    $lineGross += $adjusted;
                    $extraDed += $adjusted;
                }

                $gross += max(0, $lineGross);
                $advance += $adv;
                $otherDeduction += $extraDed;

                foreach ((array) ($breakdown['advances'] ?? []) as $row) {
                    $id = (int) ($row['advance_id'] ?? 0);
                    if ($id > 0) {
                        $advanceLeft[$id] = (float) ($row['remaining'] ?? 0);
                    }
                }

                [$paid, $lop] = $this->countPaidAndLopDays($line);
                $paidDays += $paid;
                $lopDays += $lop;
                $attendedMinutes += (int) $line->attended_minutes;
                $otMinutes += (int) $line->ot_minutes;
                $lateMinutes += (int) $line->late_minutes;
            }
        } elseif ($sourceMode === 'auto') {
            $master = $this->masterSalaryFor($employee, $employeeSalaries, $ym);
            if ($master > 0) {
                $source = 'master';
                $gross = max(0, SalarySheetMoney::up($master));
                $paidDays = (float) $monthStart->daysInMonth;
                $lopDays = 0.0;
            }
        }

        if (isset($overrides['gross']) && is_numeric($overrides['gross'])) {
            $gross = $this->overrideInt($overrides, 'gross', $gross);
        }
        [$basic, $allowances, $otherBenefits] = SalarySlipRatio::split($gross);

        // Apply optional single-employee overrides from inline editor.
        if ($overrides !== []) {
            $advance = $this->overrideInt($overrides, 'advance', $advance);
            $basic = $this->overrideInt($overrides, 'basic', $basic);
            $allowances = $this->overrideInt($overrides, 'allowances', $allowances);
            $otherBenefits = $this->overrideInt($overrides, 'other_benefits', $otherBenefits);
            $pf = $this->overrideInt($overrides, 'pf', $pf);
            $tds = $this->overrideInt($overrides, 'tds', $tds);
            $otherDeduction = $this->overrideInt($overrides, 'other_deduction', $otherDeduction);
            $reimb1 = $this->overrideInt($overrides, 'reimb1', $reimb1);
            $reimb2 = $this->overrideInt($overrides, 'reimb2', $reimb2);
            if (isset($overrides['paid_days']) && is_numeric($overrides['paid_days'])) {
                $paidDays = max(0, round((float) $overrides['paid_days'], 1));
            }
            if (isset($overrides['lop_days']) && is_numeric($overrides['lop_days'])) {
                $lopDays = max(0, round((float) $overrides['lop_days'], 1));
            }
        }

        $grossEarnings = $basic + $allowances + $otherBenefits;
        $totalDeductions = $pf + $tds + $advance + $otherDeduction;
        $totalReimbursements = $reimb1 + $reimb2;
        $netPayable = max(0, $grossEarnings - $totalDeductions + $totalReimbursements);

        $defaultPayDate = $batchDate ?? $decidedDate ?? $monthEnd->copy()->addMonthNoOverflow()->day(5);
        $payDateInput = trim((string) ($overrides['pay_date'] ?? ($input['pay_date'] ?? '')));
        $payDateCarbon = $this->parseDateSafe($payDateInput) ?? $defaultPayDate;

        $mode = $this->resolvePayMode($employee, $paymentOverride);
        $bankAmt = $mode === 'CASH' ? 0 : $netPayable;
        $cashAmt = $mode === 'CASH' ? $netPayable : 0;

        if ($overrides !== [] && (isset($overrides['bank_amount']) || isset($overrides['cash_amount']))) {
            if (isset($overrides['bank_amount']) && is_numeric($overrides['bank_amount'])) {
                $bankAmt = max(0, (int) round((float) $overrides['bank_amount']));
            }
            if (isset($overrides['cash_amount']) && is_numeric($overrides['cash_amount'])) {
                $cashAmt = max(0, (int) round((float) $overrides['cash_amount']));
            }
        }

        $designation = $this->resolveDesignation($employee, $overrides['designation'] ?? ($input['designation'] ?? null));
        $pfNumber = $this->resolveCustomCode($employee, ['PF', 'PF_NO', 'PF_NUMBER'], $overrides['pf_number'] ?? null) ?: '-';
        $uanNumber = $this->resolveCustomCode($employee, ['UAN', 'UAN_NO', 'UAN_NUMBER'], $overrides['uan_number'] ?? null) ?: '-';

        return [
            'kind' => 'single',
            'source' => $source,
            'employee' => [
                'id' => (int) $employee->id,
                'code' => (string) $employee->employee_code,
                'name' => strtoupper((string) $employee->full_name),
                'raw_name' => (string) $employee->full_name,
                'designation' => strtoupper($designation),
                'department' => (string) ($employee->department?->name ?? '—'),
                'joining_short' => $employee->joining_date ? strtoupper($employee->joining_date->format('M - y')) : '—',
                'joining_full' => $employee->joining_date ? $employee->joining_date->format('d M Y') : '—',
                'salary_type' => $employee->salaryTypeLabel(),
                'pf_number' => $pfNumber,
                'uan_number' => $uanNumber,
            ],
            'period' => [
                'ym' => $ym,
                'label' => strtoupper($monthStart->format('M-Y')),
                'pay_date' => $payDateCarbon->format('d-m-y'),
                'pay_date_iso' => $payDateCarbon->toDateString(),
                'paid_days' => $this->formatDayCount($paidDays),
                'lop_days' => $this->formatDayCount($lopDays),
            ],
            'earnings' => [
                'basic' => $basic,
                'allowances' => $allowances,
                'other_benefits' => $otherBenefits,
                'gross' => $grossEarnings,
            ],
            'deductions' => [
                'pf' => $pf,
                'tds' => $tds,
                'advance' => $advance,
                'advance_left' => $advance > 0 && $advanceLeft !== [] ? max(0, SalarySheetMoney::up(array_sum($advanceLeft))) : null,
                'other' => $otherDeduction,
                'total' => $totalDeductions,
            ],
            'reimbursements' => [
                'r1' => $reimb1,
                'r2' => $reimb2,
                'total' => $totalReimbursements,
            ],
            'payment' => [
                'mode' => $mode,
                'bank' => $bankAmt,
                'cash' => $cashAmt,
            ] + $this->bankDetails($employee),
            'net_payable' => $netPayable,
            'net_words' => AmountInWords::rupees($netPayable),
            'meta' => [
                'attended_hours' => SalarySheetMoney::hours($attendedMinutes),
                'ot_minutes' => $otMinutes,
                'late_minutes' => $lateMinutes,
                'advance' => $advance,
                'sheets' => count($lines),
            ],
        ];
    }

    /**
     * @param  list<string>  $months
     * @param  array<string, list<SalarySheetLine>>  $employeeSheets
     * @param  Collection<int, EmployeeSalary>  $employeeSalaries
     * @param  array<string, PaymentBatchLine>  $batchMap
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildMultiSlip(
        Employee $employee,
        array $months,
        array $employeeSheets,
        Collection $employeeSalaries,
        array $batchMap,
        string $sourceMode,
        string $paymentOverride,
        array $input,
        array $overrides,
    ): array {
        $issueInput = trim((string) ($overrides['issue_date'] ?? ($input['issue_date'] ?? '')));
        $issueDate = $this->parseDateSafe($issueInput) ?? now();

        $designation = $this->resolveDesignation($employee, $overrides['designation'] ?? ($input['designation'] ?? null));
        $durationText = trim((string) ($overrides['duration_text'] ?? ($input['duration_text'] ?? '')));
        if ($durationText === '') {
            $span = count($months);
            $durationText = 'Last '.$span.' '.($span === 1 ? 'Month' : 'Months');
        }

        $rowOverrides = is_array($overrides['rows'] ?? null) ? $overrides['rows'] : [];
        $rows = [];
        $totalAmount = 0;
        $sr = 1;

        foreach ($months as $ym) {
            $monthStart = self::ym($ym)->startOfMonth();
            $monthEnd = $monthStart->copy()->endOfMonth();
            $lines = $this->pickSheetLines($employeeSheets[$ym] ?? [], $sourceMode);
            $source = 'none';
            $amount = 0;
            $batchDate = null;
            $decidedDate = null;

            if ($lines !== []) {
                $source = $this->linesSource($lines);
                [$batchDate, $decidedDate] = $this->linesDates($lines, $batchMap);
                $amount = max(0, array_sum(array_map(fn (SalarySheetLine $line) => SalarySheetMoney::up($line->net), $lines)));
            } elseif ($sourceMode === 'auto') {
                $master = $this->masterSalaryFor($employee, $employeeSalaries, $ym);
                if ($master > 0) {
                    $source = 'master';
                    $amount = max(0, SalarySheetMoney::up($master));
                }
            }

            $defaultPayDate = $batchDate ?? $decidedDate ?? $monthEnd->copy()->addMonthNoOverflow()->day(5);
            $mode = $this->resolvePayMode($employee, $paymentOverride);

            $ov = $rowOverrides[$ym] ?? null;
            if (is_array($ov)) {
                if (isset($ov['amount']) && is_numeric($ov['amount'])) {
                    $amount = max(0, (int) round((float) $ov['amount']));
                    $source = 'manual';
                }
                if (! empty($ov['mode'])) {
                    $mode = strtoupper(trim((string) $ov['mode']));
                }
                if (! empty($ov['pay_date'])) {
                    $parsedPay = $this->parseDateSafe($ov['pay_date']);
                    if ($parsedPay) {
                        $defaultPayDate = $parsedPay;
                    }
                }
            }

            $totalAmount += $amount;
            $rows[] = [
                'sr' => $sr++,
                'ym' => $ym,
                'month' => $monthStart->format('F-Y'),
                'mode' => $mode,
                'pay_date' => $defaultPayDate->format('d/m/Y'),
                'pay_date_iso' => $defaultPayDate->toDateString(),
                'amount' => $amount,
                'source' => $source,
            ];
        }

        $salutation = strtolower((string) $employee->gender) === 'female' ? 'Ms.' : 'Mr.';
        $count = count($rows);
        $countWord = AmountInWords::monthCountWord($count);
        $startLabel = self::ym($months[0])->format('M-Y');
        $endLabel = self::ym($months[$count - 1])->format('M-Y');
        $sectionHeading = trim((string) ($overrides['section_heading'] ?? ''));
        if ($sectionHeading === '') {
            $sectionHeading = $count === 12
                ? '-: Last Twelve Month Salary Details:-'
                : '-: '.$countWord.' Month Salary Details ('.$startLabel.' to '.$endLabel.'):-';
        }

        return [
            'kind' => 'multi',
            'issue_date' => $issueDate->format('d/m/Y'),
            'issue_date_iso' => $issueDate->toDateString(),
            'heading' => 'To Whom It May Concern',
            'employee' => [
                'id' => (int) $employee->id,
                'code' => (string) $employee->employee_code,
                'name' => strtoupper((string) $employee->full_name),
                'salutation_name' => $salutation.' '.strtoupper((string) $employee->full_name),
                'designation' => strtoupper($designation),
                'department' => (string) ($employee->department?->name ?? '—'),
                'joining_full' => $employee->joining_date ? $employee->joining_date->format('d M Y') : '—',
                'salary_type' => $employee->salaryTypeLabel(),
            ],
            'duration_text' => $durationText,
            'body_text' => sprintf(
                'This is to Certify that %s is working in our firm as a post of %s during %s, the firm has Paid Salary by Details as given as below.',
                $salutation.' '.strtoupper((string) $employee->full_name),
                strtoupper($designation),
                $durationText,
            ),
            'section_heading' => $sectionHeading,
            'rows' => $rows,
            'total_amount' => $totalAmount,
            'sign_off' => 'Your Faithfully',
        ];
    }

    /**
     * @return array{0: float, 1: float}
     */
    private function countPaidAndLopDays(SalarySheetLine $line): array
    {
        $days = is_array($line->days) ? $line->days : [];
        if ($days === []) {
            $lop = round((float) $line->absence_days + (float) $line->unpaid_leave_days, 1);

            return [0.0, $lop];
        }

        $paid = 0.0;
        $lop = 0.0;
        foreach ($days as $cell) {
            $status = strtoupper((string) ($cell['status'] ?? ''));
            if (in_array($status, ['BJ', 'NS', ''], true)) {
                continue;
            }
            if ($status === 'A') {
                $lop += 1.0;
            } elseif ($status === 'L' && ! empty($cell['cut_rupees'])) {
                $lop += 1.0;
            } else {
                $paid += 1.0;
            }
        }

        if ($lop === 0.0) {
            $lop = round((float) $line->absence_days + (float) $line->unpaid_leave_days, 1);
        }

        return [round($paid, 1), round($lop, 1)];
    }

    private function formatDayCount(float $days): string
    {
        return abs($days - round($days)) < 0.01
            ? (string) (int) round($days)
            : number_format($days, 1);
    }

    private function resolvePayMode(Employee $employee, string $paymentOverride): string
    {
        if ($paymentOverride === 'transfer') {
            return 'TRANSFER';
        }
        if ($paymentOverride === 'cash') {
            return 'CASH';
        }
        if ($paymentOverride === 'cheque') {
            return 'CHEQUE';
        }

        return $this->bankReady($employee) ? 'TRANSFER' : 'CASH';
    }

    private function bankReady(Employee $employee): bool
    {
        return BankName::accountReady($employee->activeBankAccount);
    }

    /** The payout account prints only for someone allowed to see bank details. */
    private function showsBank(User $user): bool
    {
        return $user->hasAnyPermission(['employee_bank.view', 'employee_bank.create', 'employee_bank.edit', 'bank_accounts.view', 'bank_accounts.manage']);
    }

    /**
     * @return array{show_bank: bool, has_bank: bool, bank_name: string, ifsc: string, account_number: string, account_masked: string, beneficiary: string}
     */
    private function bankDetails(Employee $employee, bool $visible = true): array
    {
        $bank = $visible ? $employee->activeBankAccount : null;
        $number = $bank ? (string) $bank->account_number : '';

        return [
            'show_bank' => $visible,
            'has_bank' => $visible && $this->bankReady($employee),
            'bank_name' => $bank ? BankName::orFromIfsc($bank->bank_name, $bank->ifsc) : '',
            'ifsc' => strtoupper((string) ($bank?->ifsc ?? '')),
            'account_number' => $number,
            'account_masked' => $bank ? 'XXXXXX'.($bank->account_last4 ?: substr($number, -4)) : '',
            'beneficiary' => (string) ($bank?->beneficiary_name ?? ''),
        ];
    }

    private function resolveDesignation(Employee $employee, mixed $override): string
    {
        $text = trim((string) $override);
        if ($text !== '') {
            return $text;
        }

        $fromCustom = $this->resolveCustomCode($employee, ['DESIGNATION', 'POST', 'JOB_TITLE'], null);
        if ($fromCustom !== '') {
            return $fromCustom;
        }

        if ($employee->role?->name) {
            return (string) $employee->role->name;
        }

        $firstRole = $employee->user?->roles?->first()?->name;
        if ($firstRole) {
            return (string) $firstRole;
        }

        return (string) ($employee->employeeType?->name ?: 'WORKER');
    }

    /**
     * @param  list<string>  $codes
     */
    private function resolveCustomCode(Employee $employee, array $codes, mixed $override): string
    {
        $text = trim((string) $override);
        if ($text !== '') {
            return $text;
        }

        foreach ($employee->customValues as $value) {
            $code = strtoupper(trim((string) ($value->field?->code ?? '')));
            if ($code !== '' && in_array($code, $codes, true) && filled($value->value)) {
                return trim((string) $value->value);
            }
        }

        return '';
    }

    private function parseDateSafe(mixed $value): ?Carbon
    {
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }

        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'd-m-y'] as $format) {
            try {
                return Carbon::createFromFormat($format, $text)->startOfDay();
            } catch (\Throwable) {
            }
        }

        try {
            return Carbon::parse($text)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function overrideInt(array $overrides, string $key, int $default): int
    {
        if (isset($overrides[$key]) && is_numeric($overrides[$key])) {
            return max(0, (int) round((float) $overrides[$key]));
        }

        return $default;
    }
}
