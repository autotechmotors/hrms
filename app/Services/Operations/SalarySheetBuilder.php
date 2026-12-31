<?php

namespace App\Services\Operations;

use App\Models\Advance;
use App\Models\AdvanceRecovery;
use App\Models\Employee;
use App\Models\SalarySheet;
use App\Models\SalarySheetLine;
use App\Support\PayrollMath;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class SalarySheetBuilder
{
    public function __construct(
        private readonly PayDayMath $pay,
        private readonly AdvanceRecoveryService $recoveries,
    ) {}

    /**
     * Freeze one sheet for the chosen people and dates.
     *
     * @param  list<int>  $employeeIds
     * @param  array<int, array{amount: float}>  $piecePay
     * @param  array<int, float>  $advanceOverrides
     */
    public function make(int $companyId, ?int $departmentId, array $employeeIds, string $start, string $end, ?int $userId, ?string $title = null, array $piecePay = [], array $advanceOverrides = []): SalarySheet
    {
        $from = Carbon::parse($start)->startOfDay();
        $to = Carbon::parse($end)->startOfDay();

        $employees = Employee::query()
            ->where('company_id', $companyId)
            ->whereIn('id', $employeeIds)
            ->whereIn('salary_type', [Employee::SALARY_HOURS, Employee::SALARY_PIECE])
            ->with(['department.workHour', 'employeeType', 'workHour', 'shiftSpans'])
            ->orderBy('employee_code')
            ->get();

        return DB::transaction(function () use ($companyId, $departmentId, $employees, $from, $to, $userId, $title, $piecePay, $advanceOverrides) {
            $sheet = SalarySheet::query()->create([
                'company_id' => $companyId,
                'department_id' => $departmentId,
                'created_by' => $userId,
                'title' => $title ?: 'Salary sheet',
                'starts_on' => $from->toDateString(),
                'ends_on' => $to->toDateString(),
                'status' => 'pending',
            ]);

            foreach ($employees as $employee) {
                $empId = (int) $employee->id;
                $override = array_key_exists($empId, $advanceOverrides) ? (float) $advanceOverrides[$empId] : null;
                $payload = $this->line($sheet, $employee, $from, $to, $piecePay[$empId] ?? null, null, $override);
                $line = SalarySheetLine::query()->create($payload);
                $this->recoveries->persistPlan($sheet, $line, $payload['breakdown']['advances'] ?? [], $userId);
            }

            return $sheet->load('lines');
        });
    }

    /**
     * Build an unsaved SalarySheet + SalarySheetLine pair for live single-employee preview modal
     * (`/salary-sheets/preview-employee`), matching `/salary-sheets/{sheet}` day grid & math.
     *
     * @param  array{amount: float}|null  $pieceInput
     * @return array{sheet: SalarySheet, line: SalarySheetLine, dates: list<string>, advance_partition: array<string, mixed>}
     */
    public function previewLine(Employee $employee, Carbon $from, Carbon $to, ?array $pieceInput = null, ?float $advanceOverride = null): array
    {
        $employee->loadMissing(['department.workHour', 'employeeType', 'workHour', 'shiftSpans']);
        $sheet = new SalarySheet([
            'company_id' => $employee->company_id,
            'department_id' => $employee->department_id,
            'title' => $employee->department?->name ?: 'Salary preview',
            'starts_on' => $from->toDateString(),
            'ends_on' => $to->toDateString(),
            'status' => 'preview',
        ]);

        $advances = Advance::query()
            ->where('employee_id', $employee->id)
            ->whereIn('status', ['active', 'completed', 'closed'])
            ->whereDate('starts_on', '<=', $to->toDateString())
            ->with([
                'author:id,name',
                'author.employee:id,user_id,employee_code',
                'decider:id,name',
                'decider.employee:id,user_id,employee_code',
                'recoveries' => fn ($query) => $query->where('status', 'posted')->with('sheet:id,title,starts_on,ends_on'),
            ])
            ->orderBy('starts_on')
            ->orderBy('id')
            ->get();

        $reserved = AdvanceRecovery::query()
            ->where('employee_id', $employee->id)
            ->where('status', 'planned')
            ->selectRaw('advance_id, SUM(amount) as reserved')
            ->groupBy('advance_id')
            ->pluck('reserved', 'advance_id')
            ->map(fn ($val) => round((float) $val, 2))
            ->all();

        $partition = PayrollMath::computeAdvancePartition($advances, $from, $to, $reserved);
        $cutAmount = $advanceOverride !== null
            ? round(min(max(0.0, $advanceOverride), $partition['total_pending']), 2)
            : PayrollMath::defaultPreviewDeduction($partition['total_pending']);

        $isPiece = $employee->isPieceSalary();
        $pay = $this->pay->range($employee, $from, $to, $isPiece);
        $plannedAdvances = PayrollMath::allocateDeductionAcrossAdvances($partition['items'], $cutAmount);

        $linePayload = $this->assembleLinePayload(null, $employee, $pay, $plannedAdvances, $pieceInput, null);
        $line = new SalarySheetLine($linePayload);
        $line->setRelation('employee', $employee);
        $line->setRelation('sheet', $sheet);

        $dates = [];
        $cursor = $from->copy();
        while ($cursor->lte($to)) {
            $dates[] = $cursor->toDateString();
            $cursor->addDay();
        }

        return [
            'sheet' => $sheet,
            'line' => $line,
            'dates' => $dates,
            'advance_partition' => $partition,
        ];
    }

    /**
     * Sync an existing single-employee pending sheet with optional piece amount & advance override
     * passed from clicking View on `/salary-sheets`.
     *
     * @param  array{amount: float}|null  $pieceInput
     */
    public function syncPendingSingleLine(SalarySheet $sheet, Employee $employee, ?array $pieceInput = null, ?float $advanceOverride = null, ?int $userId = null): SalarySheet
    {
        $line = $sheet->lines()->where('employee_id', $employee->id)->first();
        if (! $line) {
            return $this->refreshSheet($sheet);
        }

        $employee->loadMissing(['department.workHour', 'employeeType', 'workHour', 'shiftSpans']);
        $existing = is_array($line->breakdown) ? $line->breakdown : [];
        if (! empty($existing['advances_manual_on_sheet'])) {
            $advanceOverride = null;
        }
        if ($pieceInput === null && $employee->isPieceSalary()) {
            $pieceInput = ['amount' => (float) ($existing['piece_amount'] ?? $line->earned)];
        }

        $payload = $this->line(
            $sheet,
            $employee,
            Carbon::parse($sheet->starts_on)->startOfDay(),
            Carbon::parse($sheet->ends_on)->startOfDay(),
            $pieceInput,
            $existing,
            $advanceOverride,
            $line,
        );
        unset($payload['salary_sheet_id'], $payload['employee_id']);
        $line->update($payload);

        if ($sheet->isPending()) {
            $this->recoveries->persistPlan($sheet, $line->fresh(), $payload['breakdown']['advances'] ?? [], $userId);
        }

        return $sheet->fresh(['lines.employee.department', 'lines.employee.employeeType', 'department', 'company', 'author', 'decider']);
    }

    public function refreshLine(SalarySheetLine $line): SalarySheetLine
    {
        $line->loadMissing('sheet', 'employee');
        $sheet = $line->sheet;
        abort_unless($sheet && $line->employee, 404);
        $existing = is_array($line->breakdown) ? $line->breakdown : [];
        $pieceInput = $line->employee->isPieceSalary()
            ? [
                'amount' => (float) ($existing['piece_amount'] ?? $line->earned),
            ]
            : null;
        $payload = $this->line(
            $sheet,
            $line->employee,
            Carbon::parse($sheet->starts_on)->startOfDay(),
            Carbon::parse($sheet->ends_on)->startOfDay(),
            $pieceInput,
            $existing,
            null,
            $line,
        );
        unset($payload['salary_sheet_id'], $payload['employee_id']);
        $line->update($payload);
        if ($sheet->isPending()) {
            $this->recoveries->persistPlan($sheet, $line->fresh(), $payload['breakdown']['advances'] ?? []);
        }

        return $line->fresh();
    }

    public function refreshSheet(SalarySheet $sheet): SalarySheet
    {
        $sheet->loadMissing(['lines.employee.workHour', 'lines.employee.department.workHour', 'lines.employee.shiftSpans']);
        foreach ($sheet->lines as $line) {
            if ($line->employee) {
                $this->refreshLine($line);
            }
        }

        return $sheet->fresh(['lines.employee.department', 'lines.employee.employeeType', 'department', 'company', 'author', 'decider']);
    }

    /**
     * Approved sheets stay frozen. This only reports people whose live count no longer matches the saved line.
     *
     * @return array{people: int, names: list<string>}|null
     */
    public function approvedDrift(SalarySheet $sheet): ?array
    {
        if ($sheet->isPending() || $sheet->status !== 'approved') {
            return null;
        }

        $sheet->loadMissing(['lines.employee.workHour', 'lines.employee.department.workHour', 'lines.employee.shiftSpans']);
        $from = Carbon::parse($sheet->starts_on)->startOfDay();
        $to = Carbon::parse($sheet->ends_on)->startOfDay();
        $names = [];

        foreach ($sheet->lines as $line) {
            if (! $line->employee) {
                continue;
            }
            $existing = is_array($line->breakdown) ? $line->breakdown : [];
            $pieceInput = $line->employee->isPieceSalary()
                ? ['amount' => (float) ($existing['piece_amount'] ?? $line->earned)]
                : null;
            $fresh = $this->line($sheet, $line->employee, $from, $to, $pieceInput, $existing);
            $oldComputed = round((float) ($existing['computed_net'] ?? $line->net), 2);
            $newComputed = round((float) ($fresh['breakdown']['computed_net'] ?? $fresh['net']), 2);
            if (
                (int) $line->ot_minutes !== (int) $fresh['ot_minutes']
                || round((float) $line->earned, 2) !== round((float) $fresh['earned'], 2)
                || round((float) $line->monthly_salary, 2) !== round((float) $fresh['monthly_salary'], 2)
                || $oldComputed !== $newComputed
            ) {
                $names[] = $line->employee->full_name;
            }
        }

        if ($names === []) {
            return null;
        }

        return [
            'people' => count($names),
            'names' => array_slice($names, 0, 8),
        ];
    }

    /**
     * @param  array{amount: float}|null  $pieceInput
     * @param  array<string, mixed>|null  $existingBreakdown
     * @return array<string, mixed>
     */
    private function line(SalarySheet $sheet, Employee $employee, Carbon $from, Carbon $to, ?array $pieceInput = null, ?array $existingBreakdown = null, ?float $advanceOverride = null, ?SalarySheetLine $existingLine = null): array
    {
        $isPiece = $employee->isPieceSalary();
        $pay = $this->pay->range($employee, $from, $to, $isPiece);
        $payable = $isPiece
            ? round((float) ($pieceInput['amount'] ?? 0), 2)
            : round((float) $pay['earned'] + (float) $pay['overtime_pay'], 2);

        if ($advanceOverride !== null && $sheet->isPending()) {
            $activeAdvances = Advance::query()
                ->where('employee_id', $employee->id)
                ->whereIn('status', ['active', 'completed', 'closed'])
                ->whereDate('starts_on', '<=', $to->toDateString())
                ->orderBy('starts_on')
                ->orderBy('id')
                ->get();
            $reserved = AdvanceRecovery::query()
                ->where('employee_id', $employee->id)
                ->where('status', 'planned')
                ->where('salary_sheet_id', '!=', $sheet->id)
                ->selectRaw('advance_id, SUM(amount) as reserved')
                ->groupBy('advance_id')
                ->pluck('reserved', 'advance_id')
                ->map(fn ($v) => round((float) $v, 2))
                ->all();
            $partition = PayrollMath::computeAdvancePartition($activeAdvances, $from, $to, $reserved);
            $defaultCut = round(min($partition['total_pending'], max(0.0, $payable)), 2);
            $defaultRows = PayrollMath::allocateDeductionAcrossAdvances($partition['items'], $defaultCut);
            $defaultsById = collect($defaultRows)->keyBy('advance_id');

            $advances = PayrollMath::allocateDeductionAcrossAdvances(
                $partition['items'],
                round(min(max(0.0, $advanceOverride), $partition['total_pending']), 2),
            );
            foreach ($advances as $idx => $advRow) {
                $advId = (int) ($advRow['advance_id'] ?? 0);
                $trueDefault = isset($defaultsById[$advId])
                    ? round((float) $defaultsById[$advId]['amount'], 2)
                    : round((float) $advRow['amount'], 2);
                $advances[$idx]['default_amount'] = $trueDefault;
                $advances[$idx]['edited'] = abs((float) $advRow['amount'] - $trueDefault) > 0.001;
                $advances[$idx]['manual'] = true;
            }
        } else {
            $advances = $this->recoveries->rowsForSheet($sheet, $employee, $from, $to, $payable, $existingLine);
        }

        return $this->assembleLinePayload($sheet, $employee, $pay, $advances, $pieceInput, $existingBreakdown);
    }

    /**
     * Build one SalarySheetLine attributes array from computed PayDayMath + planned advance rows.
     *
     * @param  array<string, mixed>  $pay
     * @param  list<array<string, mixed>>  $advances
     * @param  array{amount: float}|null  $pieceInput
     * @param  array<string, mixed>|null  $existingBreakdown
     * @return array<string, mixed>
     */
    private function assembleLinePayload(?SalarySheet $sheet, Employee $employee, array $pay, array $advances, ?array $pieceInput = null, ?array $existingBreakdown = null): array
    {
        $isPiece = $employee->isPieceSalary();
        $advanceTotal = round(array_sum(array_column($advances, 'amount')), 2);

        if ($isPiece) {
            $earned = round((float) ($pieceInput['amount'] ?? 0), 2);
            $computedNet = PayrollMath::computeNetPay($earned, 0.0, $advanceTotal);
            $presentDays = collect($pay['days'])->filter(fn ($cell) => ($cell['status'] ?? '') === 'P')->count();
            $breakdown = [
                'salary_type' => Employee::SALARY_PIECE,
                'piece_amount' => $earned,
                'present_days' => $presentDays,
                'deductions' => [],
                'advances' => $advances,
                'cuts' => [],
                'cutoff' => 0.0,
                'overtime' => [],
                'overtime_pay' => 0.0,
                'computed_net' => $computedNet,
                'advance_review' => $computedNet < 0,
            ];
            $net = $computedNet;
            if (! empty($existingBreakdown['advances_manual_on_sheet'])) {
                $breakdown['advances_manual_on_sheet'] = true;
            }
            $adjust = $existingBreakdown['net_adjustment'] ?? null;
            if (is_array($adjust) && ($adjust['reason'] ?? '') !== '' && isset($adjust['to'])) {
                $net = round((float) $adjust['to'], 2);
                $adjust['from'] = $computedNet;
                $adjust['delta'] = round($net - $computedNet, 2);
                $breakdown['net_adjustment'] = $adjust;
            }

            return [
                'salary_sheet_id' => $sheet?->id,
                'employee_id' => $employee->id,
                'monthly_salary' => 0,
                'hours_per_day' => $pay['hours_per_day'],
                'hourly_rate' => 0,
                'attended_minutes' => $pay['attended_minutes'],
                'paid_minutes' => 0,
                'ot_minutes' => (int) $pay['overtime_minutes'],
                'late_minutes' => $pay['late_minutes'],
                'early_minutes' => $pay['early_minutes'],
                'break_minutes' => $pay['break_minutes'],
                'absence_days' => $pay['absence_days'],
                'paid_leave_days' => $pay['paid_leave_days'],
                'unpaid_leave_days' => $pay['unpaid_leave_days'],
                'earned' => $earned,
                'advance' => $advanceTotal,
                'deductions' => 0.0,
                'net' => $net,
                'days' => $pay['days'],
                'breakdown' => $breakdown,
            ];
        }

        $hoursPerDay = $pay['hours_per_day'];
        $monthly = $pay['monthly'];
        $earned = $pay['earned'];
        $days = $pay['days'];
        $attended = $pay['attended_minutes'];
        $paid = 0;
        $late = $pay['late_minutes'];
        $early = $pay['early_minutes'];
        $break = $pay['break_minutes'];
        $absence = $pay['absence_days'];
        $paidLeave = $pay['paid_leave_days'];
        $unpaidLeave = $pay['unpaid_leave_days'];
        $rate = $pay['day_pay'];
        $deductionLines = [];
        $deductions = 0.0;
        $overtimePay = round((float) $pay['overtime_pay'], 2);
        $net = PayrollMath::computeNetPay($earned, $overtimePay, $advanceTotal, $deductions);

        return [
            'salary_sheet_id' => $sheet?->id,
            'employee_id' => $employee->id,
            'monthly_salary' => $monthly,
            'hours_per_day' => $hoursPerDay,
            'hourly_rate' => round($rate, 4),
            'attended_minutes' => $attended,
            'paid_minutes' => $paid,
            'ot_minutes' => (int) $pay['overtime_minutes'],
            'late_minutes' => $late,
            'early_minutes' => $early,
            'break_minutes' => $break,
            'absence_days' => $absence,
            'paid_leave_days' => $paidLeave,
            'unpaid_leave_days' => $unpaidLeave,
            'earned' => $earned,
            'advance' => $advanceTotal,
            'deductions' => $deductions,
            'net' => $net,
            'days' => $days,
            'breakdown' => [
                'salary_type' => Employee::SALARY_HOURS,
                'deductions' => $deductionLines,
                'advances' => $advances,
                'cuts' => $pay['cuts'],
                'cutoff' => $pay['cutoff'],
                'overtime' => $pay['overtime'],
                'overtime_pay' => $overtimePay,
                'computed_net' => $net,
                'advance_review' => $net < 0,
            ],
        ];
    }

    public function settleAdvances(SalarySheet $sheet, ?int $userId = null): void
    {
        $this->recoveries->postSheet($sheet, $userId);
    }
}
