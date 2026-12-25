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

        foreach ($people as $person) {
            $eid = (int) $person->id;
            $status = $this->summarizePersonSource($person, $months, $sheetMap[$eid] ?? [], $salaryMap[$eid] ?? collect(), $sourceMode);
            $person->setAttribute('slip_source', $status);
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
                $netTotal += (float) $slip['total_amount'];
                $slips[] = $slip;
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
            ?? Carbon::createFromFormat('Y-m', $toYm)->subMonthsNoOverflow(11)->format('Y-m');

        $start = Carbon::createFromFormat('Y-m', $fromYm)->startOfMonth();
        $end = Carbon::createFromFormat('Y-m', $toYm)->startOfMonth();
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
        if (preg_match('/^\d{4}-\d{2}$/', $text)) {
            try {
                return Carbon::createFromFormat('Y-m', $text)->format('Y-m');
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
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
     * @return array{0: array<int, array<string, SalarySheetLine>>, 1: array<int, Collection<int, EmployeeSalary>>, 2?: array<string, PaymentBatchLine>}
     */
    private function loadMonthSources(array $employeeIds, array $months, bool $withBatches = false): array
    {
        if ($employeeIds === [] || $months === []) {
            return $withBatches ? [[], [], []] : [[], []];
        }

        $firstMonth = Carbon::createFromFormat('Y-m', $months[0])->startOfMonth();
        $lastMonth = Carbon::createFromFormat('Y-m', $months[count($months) - 1])->endOfMonth();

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
        foreach ($lines as $line) {
            $sheet = $line->sheet;
            if (! $sheet) {
                continue;
            }
            $sheetIds[(int) $sheet->id] = true;
            $eid = (int) $line->employee_id;
            $cursor = $sheet->starts_on->copy()->startOfMonth();
            $sheetEnd = $sheet->ends_on->copy()->startOfMonth();
            while ($cursor->lte($sheetEnd)) {
                $ym = $cursor->format('Y-m');
                if (in_array($ym, $months, true)) {
                    $existing = $sheetMap[$eid][$ym] ?? null;
                    if (! $existing || ($existing->sheet?->status !== 'approved' && $sheet->status === 'approved')) {
                        $sheetMap[$eid][$ym] = $line;
                    }
                }
                $cursor->addMonthNoOverflow();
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
                ->whereIn('salary_sheet_id', array_keys($sheetIds))
                ->with(['lines' => fn ($query) => $query->whereIn('employee_id', $employeeIds)])
                ->orderByDesc('id')
                ->get();

            // Key by sheet_id|employee_id for O(1) lookup.
            foreach ($batches as $batch) {
                foreach ($batch->lines as $batchLine) {
                    $key = (int) $batch->salary_sheet_id.'|'.(int) $batchLine->employee_id;
                    if (! isset($batchMap[$key])) {
                        $batchLine->setRelation('batch', $batch);
                        $batchMap[$key] = $batchLine;
                    }
                }
            }
        }

        return [$sheetMap, $salaryMap, $batchMap];
    }

    /**
     * @param  array<string, SalarySheetLine>  $employeeSheets
     * @param  Collection<int, EmployeeSalary>  $employeeSalaries
     */
    private function summarizePersonSource(Employee $employee, array $months, array $employeeSheets, Collection $employeeSalaries, string $sourceMode): string
    {
        $hasApproved = false;
        $hasPending = false;
        $hasMaster = false;

        foreach ($months as $ym) {
            $line = $this->pickSheetLine($employeeSheets[$ym] ?? null, $sourceMode);
            if ($line) {
                if ($line->sheet?->status === 'approved') {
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

    private function pickSheetLine(?SalarySheetLine $line, string $sourceMode): ?SalarySheetLine
    {
        if (! $line || ! $line->sheet) {
            return null;
        }
        if ($sourceMode === 'approved_only' && $line->sheet->status !== 'approved') {
            return null;
        }

        return $line;
    }

    /**
     * @param  Collection<int, EmployeeSalary>  $salaries
     */
    private function masterSalaryFor(Employee $employee, Collection $salaries, string $ym): float
    {
        if ($employee->isPieceSalary()) {
            return 0.0;
        }

        $monthEnd = Carbon::createFromFormat('Y-m', $ym)->endOfMonth();
        if ($employee->joining_date && $monthEnd->lt($employee->joining_date->copy()->startOfDay())) {
            return 0.0;
        }

        $matched = $salaries->first(fn (EmployeeSalary $row) => $row->effective_from && $row->effective_from->lte($monthEnd));

        return $matched ? (float) $matched->gross_monthly : 0.0;
    }

    /**
     * @param  array<string, SalarySheetLine>  $employeeSheets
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
        $monthStart = Carbon::createFromFormat('Y-m', $ym)->startOfMonth();
        $monthEnd = $monthStart->copy()->endOfMonth();
        $line = $this->pickSheetLine($employeeSheets[$ym] ?? null, $sourceMode);
        $source = 'none';

        $basic = 0;
        $allowances = 0;
        $otherBenefits = 0;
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
        $batchDate = null;
        $decidedDate = null;

        if ($line && $line->sheet) {
            $source = $line->sheet->status === 'approved' ? 'approved' : 'pending';
            $decidedDate = $line->sheet->decided_at?->copy();
            $batchLine = $batchMap[(int) $line->sheet->id.'|'.(int) $employee->id] ?? null;
            $batchDate = $batchLine?->batch?->scheduled_on?->copy();

            $breakdown = is_array($line->breakdown) ? $line->breakdown : [];
            $earned = SalarySheetMoney::up($line->earned);
            $otPay = SalarySheetMoney::up($breakdown['overtime_pay'] ?? 0);
            $adv = SalarySheetMoney::up($line->advance);
            $ded = SalarySheetMoney::up($line->deductions);

            $basic = $earned;
            $allowances = $otPay;

            $extraDed = $ded;
            foreach ((array) ($breakdown['deductions'] ?? []) as $item) {
                $name = strtoupper(trim((string) ($item['name'] ?? '')));
                $amt = SalarySheetMoney::up($item['amount'] ?? 0);
                if (str_contains($name, 'PF')) {
                    $pf += $amt;
                    $extraDed = max(0, $extraDed - $amt);
                } elseif (str_contains($name, 'TDS')) {
                    $tds += $amt;
                    $extraDed = max(0, $extraDed - $amt);
                }
            }
            $otherDeduction = $adv + $extraDed;

            // Keep Gross - Deductions mathematically locked to sheet line Net when Net was manually adjusted.
            $rawNet = ($basic + $allowances + $otherBenefits) - ($pf + $tds + $otherDeduction);
            $sheetNet = SalarySheetMoney::up($line->net);
            $delta = $sheetNet - $rawNet;
            if ($delta > 0) {
                $otherBenefits += $delta;
            } elseif ($delta < 0) {
                $otherDeduction += abs($delta);
            }

            [$paidDays, $lopDays] = $this->countPaidAndLopDays($line);
            $attendedMinutes = (int) $line->attended_minutes;
            $otMinutes = (int) $line->ot_minutes;
            $lateMinutes = (int) $line->late_minutes;
            $advance = $adv;
        } elseif ($sourceMode === 'auto') {
            $master = $this->masterSalaryFor($employee, $employeeSalaries, $ym);
            if ($master > 0) {
                $source = 'master';
                $basic = SalarySheetMoney::up($master);
                $paidDays = (float) $monthStart->daysInMonth;
                $lopDays = 0.0;
            }
        }

        // Apply optional single-employee overrides from inline editor.
        if ($overrides !== []) {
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
        $totalDeductions = $pf + $tds + $otherDeduction;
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

        $bank = $employee->activeBankAccount;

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
                'bank_name' => $bank ? BankName::orFromIfsc($bank->bank_name, $bank->ifsc) : '',
                'ifsc' => (string) ($bank?->ifsc ?? ''),
                'account_masked' => (string) ($bank?->masked_account ?? ''),
            ],
            'net_payable' => $netPayable,
            'net_words' => AmountInWords::rupees($netPayable),
            'meta' => [
                'attended_hours' => SalarySheetMoney::hours($attendedMinutes),
                'ot_minutes' => $otMinutes,
                'late_minutes' => $lateMinutes,
                'advance' => $advance,
            ],
        ];
    }

    /**
     * @param  list<string>  $months
     * @param  array<string, SalarySheetLine>  $employeeSheets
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
        $lastMonth = Carbon::createFromFormat('Y-m', $months[count($months) - 1])->endOfMonth();
        $durationText = trim((string) ($overrides['duration_text'] ?? ($input['duration_text'] ?? '')));
        if ($durationText === '') {
            $durationText = $this->tenureLabel($employee->joining_date, $lastMonth);
        }

        $rowOverrides = is_array($overrides['rows'] ?? null) ? $overrides['rows'] : [];
        $rows = [];
        $totalAmount = 0;
        $sr = 1;

        foreach ($months as $ym) {
            $monthStart = Carbon::createFromFormat('Y-m', $ym)->startOfMonth();
            $monthEnd = $monthStart->copy()->endOfMonth();
            $line = $this->pickSheetLine($employeeSheets[$ym] ?? null, $sourceMode);
            $source = 'none';
            $amount = 0;
            $batchDate = null;
            $decidedDate = null;

            if ($line && $line->sheet) {
                $source = $line->sheet->status === 'approved' ? 'approved' : 'pending';
                $amount = max(0, SalarySheetMoney::up($line->net));
                $decidedDate = $line->sheet->decided_at?->copy();
                $batchLine = $batchMap[(int) $line->sheet->id.'|'.(int) $employee->id] ?? null;
                $batchDate = $batchLine?->batch?->scheduled_on?->copy();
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
        $startLabel = Carbon::createFromFormat('Y-m', $months[0])->format('M-Y');
        $endLabel = Carbon::createFromFormat('Y-m', $months[$count - 1])->format('M-Y');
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

        $bank = $employee->activeBankAccount;

        return ($bank && filled($bank->account_number) && filled($bank->ifsc)) ? 'TRANSFER' : 'CASH';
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

    private function tenureLabel(?Carbon $joining, Carbon $until): string
    {
        if (! $joining) {
            return 'Last 1 Year';
        }
        if ($joining->gt($until)) {
            return 'Current Period';
        }

        $diff = $joining->diff($until);
        $years = (int) $diff->y;
        $months = (int) $diff->m;

        if ($years >= 1 && $months === 0) {
            return 'Last '.$years.' '.($years === 1 ? 'Year' : 'Years');
        }
        if ($years >= 1) {
            return 'Last '.$years.' '.($years === 1 ? 'Year' : 'Years').' '.$months.' '.($months === 1 ? 'Month' : 'Months');
        }

        $totalMonths = max(1, $months);

        return 'Last '.$totalMonths.' '.($totalMonths === 1 ? 'Month' : 'Months');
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
