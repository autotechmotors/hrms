<?php

namespace App\Services\Operations;

use App\Models\Advance;
use App\Models\Employee;
use App\Models\SalarySheetLine;
use App\Support\PayrollMath;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * High-performance preview data aggregator for `/salary-sheets`.
 *
 * Uses constant-query batch preloading (PayDayMath::rangesBatch + bulk Advance queries)
 * so departments with hundreds of active employees render smoothly without N+1 queries.
 */
class SalaryPreviewService
{
    public function __construct(
        private readonly PayDayMath $pay,
    ) {}

    /**
     * Attach computed payroll, overtime, attendance, advance partition, default deduction,
     * and net pay previews onto each employee in a single batch pass.
     *
     * @param  Collection<int, Employee>  $people
     * @return array{
     *     people: Collection<int, Employee>,
     *     hours_total: float,
     *     piece_total: float,
     *     hours_count: int,
     *     piece_count: int
     * }
     */
    public function enrich(Collection $people, ?CarbonInterface $from = null, ?CarbonInterface $to = null): array
    {
        if ($people->isEmpty()) {
            return [
                'people' => $people,
                'hours_total' => 0.0,
                'piece_total' => 0.0,
                'hours_count' => 0,
                'piece_count' => 0,
            ];
        }

        $start = $from ? Carbon::parse($from)->startOfDay() : now()->startOfMonth()->startOfDay();
        $end = $to ? Carbon::parse($to)->startOfDay() : now()->endOfMonth()->startOfDay();

        // 1. Batch compute PayDayMath day-by-day earned pay, overtime, and attendance for all listed employees.
        $payRanges = $this->pay->rangesBatch($people, $start, $end);

        // 2. Batch load all relevant advances, pending reservations, month-wise rent arrears, & overlapping approved periods.
        $employeeIds = $people->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        $companyId = (int) ($people->first()?->company_id ?? 0);
        $rentService = app(EmployeeRentService::class);
        $rentPartitions = $rentService->partitionForEmployees($people, $end, replacingFrom: $start);

        $approvedOverlaps = [];
        if ($companyId > 0) {
            $overlapLines = SalarySheetLine::query()
                ->whereIn('employee_id', $employeeIds)
                ->whereHas('sheet', fn (Builder $query) => $query
                    ->where('company_id', $companyId)
                    ->where('status', 'approved')
                    ->whereDate('starts_on', '<=', $end->toDateString())
                    ->whereDate('ends_on', '>=', $start->toDateString()))
                ->with('sheet:id,title,starts_on,ends_on')
                ->orderByDesc('id')
                ->get(['id', 'salary_sheet_id', 'employee_id', 'net']);

            foreach ($overlapLines as $line) {
                $empId = (int) $line->employee_id;
                if (isset($approvedOverlaps[$empId]) || ! $line->sheet) {
                    continue;
                }
                $approvedOverlaps[$empId] = [
                    'sheet_id' => (int) $line->sheet->id,
                    'starts_on' => $line->sheet->starts_on->toDateString(),
                    'ends_on' => $line->sheet->ends_on->toDateString(),
                    'label' => $line->sheet->starts_on->format('d M').' – '.$line->sheet->ends_on->format('d M Y'),
                    'net' => round((float) $line->net, 2),
                ];
            }
        }

        $advancesByEmployee = Advance::query()
            ->whereIn('employee_id', $employeeIds)
            ->where('status', 'active')
            ->where('balance', '>', 0)
            ->with([
                'author:id,name',
                'author.employee:id,user_id,employee_code',
                'decider:id,name',
                'decider.employee:id,user_id,employee_code',
                'recoveries' => fn ($query) => $query->where('status', 'posted')->with('sheet:id,title,starts_on,ends_on'),
            ])
            ->orderBy('starts_on')
            ->orderBy('id')
            ->get()
            ->groupBy('employee_id');

        $draftsByEmployee = collect();
        if ($companyId > 0) {
            $draftsByEmployee = \App\Models\SalarySheetDraft::query()
                ->where('company_id', $companyId)
                ->whereDate('starts_on', $start->toDateString())
                ->whereDate('ends_on', $end->toDateString())
                ->whereIn('employee_id', $employeeIds)
                ->with([
                    'editor:id,name',
                    'editor.employee:id,user_id,employee_code',
                    'events' => fn ($query) => $query->with([
                        'editor:id,name',
                        'editor.employee:id,user_id,employee_code',
                    ])->limit(10),
                ])
                ->get()
                ->keyBy('employee_id');
        }

        $hoursTotalDec = '0';
        $pieceTotalDec = '0';
        $hoursCount = 0;
        $pieceCount = 0;

        foreach ($people as $person) {
            $empId = (int) $person->id;
            $isPiece = $person->isPieceSalary();
            $pay = $payRanges[$empId] ?? null;

            $days = is_array($pay['days'] ?? null) ? $pay['days'] : [];
            $present = collect($days)->filter(fn ($cell) => ($cell['status'] ?? '') === 'P')->count();
            $attSummary = [
                'present' => $present,
                'absent' => (float) ($pay['absence_days'] ?? 0.0),
                'leave' => (float) (($pay['paid_leave_days'] ?? 0.0) + ($pay['unpaid_leave_days'] ?? 0.0)),
                'attended_minutes' => (int) ($pay['attended_minutes'] ?? 0),
                'ot_minutes' => (int) ($pay['overtime_minutes'] ?? 0),
            ];
            $person->setAttribute('attendance_summary', $attSummary);

            $monthly = PayrollMath::roundHalfUp((float) ($pay['monthly'] ?? ($person->currentSalary?->gross_monthly ?? 0)), 2);
            $baseSalary = $isPiece ? 0.0 : PayrollMath::roundHalfUp((float) ($pay['earned'] ?? 0.0), 2);
            $cutoff = $isPiece ? 0.0 : PayrollMath::roundHalfUp((float) ($pay['cutoff'] ?? 0.0), 2);
            $otMinutes = (int) ($pay['overtime_minutes'] ?? 0);
            $otPay = $isPiece ? 0.0 : PayrollMath::roundHalfUp((float) ($pay['overtime_pay'] ?? 0.0), 2);

            $empAdvances = $advancesByEmployee->get($empId) ?? collect();
            $advPartition = PayrollMath::computeAdvancePartition($empAdvances, $start, $end, []);
            $defaultDeduction = PayrollMath::defaultPreviewDeduction($advPartition['total_pending']);
            $draft = $draftsByEmployee->get($empId);
            $savedPieceAmount = ($isPiece && $draft && $draft->piece_amount !== null)
                ? round(max(0.0, (float) $draft->piece_amount), 2)
                : null;
            $activeDeduction = PayrollMath::resolveDraftDeduction(
                $empAdvances,
                $draft?->advance_deduction !== null ? (float) $draft->advance_deduction : null,
                $draft?->edited_at,
                (float) $advPartition['total_pending'],
                $defaultDeduction,
            );

            $draftEvents = $draft
                ? $draft->events->map(function ($event): array {
                    $actor = PayrollMath::actorSummary($event->editor, $event->created_at);

                    return [
                        'old_deduction' => $event->old_deduction !== null ? round((float) $event->old_deduction, 2) : null,
                        'new_deduction' => $event->new_deduction !== null ? round((float) $event->new_deduction, 2) : null,
                        'old_piece_amount' => $event->old_piece_amount !== null ? round((float) $event->old_piece_amount, 2) : null,
                        'new_piece_amount' => $event->new_piece_amount !== null ? round((float) $event->new_piece_amount, 2) : null,
                        'note' => (string) ($event->note ?? ''),
                        'editor_name' => $actor['name'],
                        'editor_code' => $actor['code'],
                        'edited_at_label' => $actor['at'],
                    ];
                })->values()->all()
                : [];
            $draftEditor = $draft && $draft->edited_at
                ? PayrollMath::actorSummary($draft->editor, $draft->edited_at)
                : null;

            $rentPartition = $rentPartitions[$empId] ?? [
                'current_month' => $end->format('Y-m'),
                'current_rate' => 0.0,
                'current_month_pending' => 0.0,
                'arrears_pending' => 0.0,
                'total_pending' => 0.0,
                'pending_count' => 0,
                'items' => [],
                'all_months' => [],
            ];
            $defaultRent = round((float) ($rentPartition['total_pending'] ?? 0.0), 2);
            $effectiveBase = $isPiece ? ($savedPieceAmount ?? 0.0) : $baseSalary;
            $netPay = PayrollMath::computeNetPay($effectiveBase, $otPay, $activeDeduction, 0.0, $defaultRent);

            $overlap = $approvedOverlaps[$empId] ?? null;

            $person->setAttribute('preview_pay', [
                'monthly_salary' => $monthly,
                'base_salary' => $baseSalary,
                'cutoff' => $cutoff,
                'overtime_minutes' => $otMinutes,
                'overtime_label' => PayrollMath::formatDuration($otMinutes),
                'overtime_pay' => $otPay,
                'advance' => $advPartition,
                'default_deduction' => $defaultDeduction,
                'active_deduction' => $activeDeduction,
                'saved_piece_amount' => $savedPieceAmount,
                'draft_saved' => $draft !== null,
                'draft_editor' => $draftEditor,
                'draft_events' => $draftEvents,
                'rent' => $rentPartition,
                'default_rent' => $defaultRent,
                'net_pay' => $netPay,
                'attendance' => $attSummary,
                'approved_overlap' => $overlap,
            ]);

            if ($isPiece) {
                $pieceCount++;
                if ((($savedPieceAmount !== null && $savedPieceAmount > 0) || $defaultRent > 0) && ! $overlap) {
                    $pieceTotalDec = PayrollMath::decAdd($pieceTotalDec, $netPay);
                }
            } elseif ($person->isHoursSalary()) {
                $hoursCount++;
                if (($monthly > 0 || $defaultRent > 0) && ! $overlap) {
                    $hoursTotalDec = PayrollMath::decAdd($hoursTotalDec, $netPay);
                }
            }
        }

        return [
            'people' => $people,
            'hours_total' => PayrollMath::roundHalfUp($hoursTotalDec, 2),
            'piece_total' => PayrollMath::roundHalfUp($pieceTotalDec, 2),
            'hours_count' => $hoursCount,
            'piece_count' => $pieceCount,
        ];
    }
}
