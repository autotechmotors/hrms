<?php

namespace App\Services\Operations;

use App\Models\Employee;
use App\Models\SalarySheet;
use App\Models\SalarySheetLine;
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
     */
    public function make(int $companyId, ?int $departmentId, array $employeeIds, string $start, string $end, ?int $userId, ?string $title = null, array $piecePay = []): SalarySheet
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

        return DB::transaction(function () use ($companyId, $departmentId, $employees, $from, $to, $userId, $title, $piecePay) {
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
                $payload = $this->line($sheet, $employee, $from, $to, $piecePay[(int) $employee->id] ?? null);
                $line = SalarySheetLine::query()->create($payload);
                $this->recoveries->persistPlan($sheet, $line, $payload['breakdown']['advances'] ?? [], $userId);
            }

            return $sheet->load('lines');
        });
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
    private function line(SalarySheet $sheet, Employee $employee, Carbon $from, Carbon $to, ?array $pieceInput = null, ?array $existingBreakdown = null): array
    {
        $isPiece = $employee->isPieceSalary();
        $pay = $this->pay->range($employee, $from, $to, $isPiece);
        $payable = $isPiece
            ? round((float) ($pieceInput['amount'] ?? 0), 2)
            : round((float) $pay['earned'] + (float) $pay['overtime_pay'], 2);
        $advances = $this->recoveries->rowsForSheet($sheet, $employee, $from, $to, $payable);
        $advanceTotal = round(array_sum(array_column($advances, 'amount')), 2);

        if ($isPiece) {
            $earned = round((float) ($pieceInput['amount'] ?? 0), 2);
            $computedNet = round($earned - $advanceTotal, 2);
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
            $adjust = $existingBreakdown['net_adjustment'] ?? null;
            if (is_array($adjust) && ($adjust['reason'] ?? '') !== '' && isset($adjust['to'])) {
                $net = round((float) $adjust['to'], 2);
                $adjust['from'] = $computedNet;
                $adjust['delta'] = round($net - $computedNet, 2);
                $breakdown['net_adjustment'] = $adjust;
            }

            return [
                'salary_sheet_id' => $sheet->id,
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
        $net = round($earned - $deductions - $advanceTotal + $overtimePay, 2);

        return [
            'salary_sheet_id' => $sheet->id,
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
