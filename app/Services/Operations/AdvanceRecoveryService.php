<?php

namespace App\Services\Operations;

use App\Models\Advance;
use App\Models\AdvanceRecovery;
use App\Models\AdvanceRecoveryEvent;
use App\Models\Employee;
use App\Models\SalarySheet;
use App\Models\SalarySheetLine;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AdvanceRecoveryService
{
    /**
     * Planned or posted recovery rows for one person on one sheet.
     *
     * @return list<array<string, mixed>>
     */
    public function rowsForSheet(?SalarySheet $sheet, Employee $employee, Carbon $from, Carbon $to, float $payable): array
    {
        if (! $sheet) {
            return [];
        }

        if (! $sheet->isPending()) {
            return $this->postedRows($sheet, $employee);
        }

        return $this->plan($employee, (int) $sheet->id, $to, $payable);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    public function persistPlan(SalarySheet $sheet, SalarySheetLine $line, array $rows, ?int $userId = null): void
    {
        $keep = [];
        foreach ($rows as $row) {
            $advanceId = (int) ($row['advance_id'] ?? 0);
            if ($advanceId <= 0) {
                continue;
            }
            $keep[] = $advanceId;
            $recovery = AdvanceRecovery::query()->firstOrNew([
                'advance_id' => $advanceId,
                'salary_sheet_id' => $sheet->id,
            ]);
            $wasNew = ! $recovery->exists;
            $recovery->fill([
                'salary_sheet_line_id' => $line->id,
                'employee_id' => $line->employee_id,
                'opening_balance' => $row['opening'],
                'default_amount' => $row['default_amount'],
                'amount' => $row['amount'],
                'closing_balance' => $row['remaining'],
                'reason' => $row['reason'] ?? $recovery->reason,
                'status' => 'planned',
            ]);
            $recovery->save();
            if ($wasNew) {
                $this->event($recovery, 'planned', null, (float) $recovery->amount, null, $userId);
            }
        }

        AdvanceRecovery::query()
            ->where('salary_sheet_id', $sheet->id)
            ->where('employee_id', $line->employee_id)
            ->where('status', 'planned')
            ->when($keep !== [], fn ($query) => $query->whereNotIn('advance_id', $keep))
            ->when($keep === [], fn ($query) => $query)
            ->get()
            ->each(function (AdvanceRecovery $recovery) use ($userId): void {
                $this->event($recovery, 'cancelled', (float) $recovery->amount, null, 'Removed from this pending sheet.', $userId);
                $recovery->update(['status' => 'cancelled', 'amount' => 0, 'closing_balance' => $recovery->opening_balance]);
            });
    }

    /**
     * Bring one pending sheet line's advance plan up to date without recounting the whole sheet.
     */
    public function replanLine(SalarySheet $sheet, SalarySheetLine $line, ?int $userId = null): void
    {
        $line->loadMissing('employee');
        if (! $sheet->isPending() || ! $line->employee) {
            return;
        }

        $breakdown = is_array($line->breakdown) ? $line->breakdown : [];
        $payable = round((float) $line->earned + (float) ($breakdown['overtime_pay'] ?? 0), 2);
        $rows = $this->plan($line->employee, (int) $sheet->id, Carbon::parse($sheet->ends_on)->startOfDay(), $payable);
        $total = round(array_sum(array_column($rows, 'amount')), 2);
        $before = collect((array) ($breakdown['advances'] ?? []))->map(fn ($row) => [(int) ($row['advance_id'] ?? 0), round((float) ($row['amount'] ?? 0), 2), round((float) ($row['remaining'] ?? 0), 2)])->values()->all();
        $after = collect($rows)->map(fn ($row) => [(int) ($row['advance_id'] ?? 0), round((float) ($row['amount'] ?? 0), 2), round((float) ($row['remaining'] ?? 0), 2)])->values()->all();
        if ($before === $after && abs($total - (float) $line->advance) < 0.001) {
            return;
        }

        $this->persistPlan($sheet, $line, $rows, $userId);
        $this->syncLine($line->fresh());
    }

    public function replanEmployee(int $employeeId, ?int $userId = null): void
    {
        SalarySheetLine::query()
            ->where('employee_id', $employeeId)
            ->whereHas('sheet', fn ($query) => $query->where('status', 'pending'))
            ->with(['sheet', 'employee'])
            ->get()
            ->sortBy(fn (SalarySheetLine $line) => $line->sheet->ends_on->toDateString().sprintf('%012d', $line->salary_sheet_id))
            ->each(fn (SalarySheetLine $line) => $this->replanLine($line->sheet, $line, $userId));
    }

    public function change(SalarySheet $sheet, SalarySheetLine $line, Advance $advance, float $amount, ?string $reason, int $userId): AdvanceRecovery
    {
        return DB::transaction(function () use ($sheet, $line, $advance, $amount, $reason, $userId) {
            abort_unless($sheet->isPending(), 422, 'This salary request is already decided.');
            $lockedAdvance = Advance::query()->whereKey($advance->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $lockedAdvance->employee_id === (int) $line->employee_id, 404);
            abort_unless($lockedAdvance->status === 'active', 422, 'Only an approved advance can be recovered.');

            $recovery = AdvanceRecovery::query()
                ->where('advance_id', $lockedAdvance->id)
                ->where('salary_sheet_id', $sheet->id)
                ->lockForUpdate()
                ->first();
            abort_unless($recovery && $recovery->status === 'planned', 422, 'This advance is not on the pending sheet.');

            $available = $this->available($lockedAdvance, (int) $sheet->id);
            $amount = round($amount, 2);
            if ($amount < 0) {
                throw ValidationException::withMessages(['amount' => 'Deduction cannot be negative.']);
            }
            if ($amount - $available > 0.001) {
                throw ValidationException::withMessages(['amount' => 'Deduction cannot be more than the outstanding advance.']);
            }

            $default = round((float) $recovery->default_amount, 2);
            $reason = trim((string) $reason);
            if ($amount + 0.001 < $default && strlen($reason) < 3) {
                throw ValidationException::withMessages(['reason' => 'A reason is required when the deduction is reduced or skipped.']);
            }

            $old = round((float) $recovery->amount, 2);
            $recovery->update([
                'salary_sheet_line_id' => $line->id,
                'opening_balance' => $available,
                'amount' => $amount,
                'closing_balance' => round(max(0, $available - $amount), 2),
                'reason' => $amount + 0.001 < $default ? $reason : ($reason !== '' ? $reason : $recovery->reason),
                'edited_by' => $userId,
            ]);
            $this->event($recovery, 'edited', $old, $amount, $recovery->reason, $userId);
            $this->syncLine($line->fresh());

            return $recovery->fresh();
        });
    }

    public function postSheet(SalarySheet $sheet, ?int $userId): void
    {
        DB::transaction(function () use ($sheet, $userId): void {
            $recoveries = AdvanceRecovery::query()
                ->where('salary_sheet_id', $sheet->id)
                ->where('status', 'planned')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($recoveries as $recovery) {
                $advance = Advance::query()->whereKey($recovery->advance_id)->lockForUpdate()->first();
                if (! $advance || $advance->status !== 'active') {
                    $recovery->update(['status' => 'cancelled']);

                    continue;
                }
                $take = round(min((float) $recovery->amount, (float) $advance->balance), 2);
                $advance->balance = round(max(0, (float) $advance->balance - $take), 2);
                if ((float) $advance->balance <= 0) {
                    $advance->balance = 0;
                    $advance->status = 'completed';
                }
                $advance->save();
                $recovery->update([
                    'amount' => $take,
                    'closing_balance' => (float) $advance->balance,
                    'status' => 'posted',
                    'approved_by' => $userId,
                    'posted_at' => now(),
                ]);
                $this->event($recovery, 'posted', $take, $take, $recovery->reason, $userId, $userId);
                if ($advance->status === 'completed') {
                    $this->event($recovery, 'completed', (float) $advance->amount, 0, null, $userId, $userId);
                }
            }
        });
    }

    public function cancelSheet(SalarySheet $sheet, ?int $userId = null): void
    {
        AdvanceRecovery::query()
            ->where('salary_sheet_id', $sheet->id)
            ->where('status', 'planned')
            ->get()
            ->each(function (AdvanceRecovery $recovery) use ($userId): void {
                $this->event($recovery, 'cancelled', (float) $recovery->amount, null, 'Salary sheet closed without posting.', $userId);
                $recovery->update(['status' => 'cancelled']);
            });
    }

    public function available(Advance $advance, ?int $exceptSheetId = null): float
    {
        $reserved = (float) AdvanceRecovery::query()
            ->where('advance_id', $advance->id)
            ->where('status', 'planned')
            ->when($exceptSheetId, fn ($query) => $query->where('salary_sheet_id', '!=', $exceptSheetId))
            ->sum('amount');

        return round(max(0, (float) $advance->balance - $reserved), 2);
    }

    public function hasPendingRecovery(Advance $advance): bool
    {
        return AdvanceRecovery::query()
            ->where('advance_id', $advance->id)
            ->where('status', 'planned')
            ->where('amount', '>', 0)
            ->exists();
    }

    /**
     * @return array<string, mixed>
     */
    public function historyFor(Employee $employee): array
    {
        $advances = Advance::query()
            ->where('employee_id', $employee->id)
            ->with(['author.employee:id,user_id,employee_code', 'decider.employee:id,user_id,employee_code', 'recoveries.sheet', 'recoveries.editor', 'recoveries.approver', 'events.changer', 'events.approver', 'events.sheet'])
            ->orderBy('id')
            ->get();

        return $this->summarizeHistory($advances);
    }

    /**
     * Batch-load advance history summaries for a collection of employees (used by `/salary-sheets/{sheet}`).
     *
     * @param  \Illuminate\Support\Collection<int, int>  $employeeIds
     * @return array<int, array<string, mixed>>
     */
    public function historiesForEmployees(\Illuminate\Support\Collection $employeeIds): array
    {
        $ids = $employeeIds->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();
        if ($ids === []) {
            return [];
        }

        $grouped = Advance::query()
            ->whereIn('employee_id', $ids)
            ->with([
                'author:id,name',
                'author.employee:id,user_id,employee_code',
                'decider:id,name',
                'decider.employee:id,user_id,employee_code',
                'recoveries.sheet:id,title,starts_on,ends_on,status',
                'recoveries.editor:id,name',
                'recoveries.approver:id,name',
                'events.changer:id,name',
                'events.approver:id,name',
                'events.sheet:id,title',
            ])
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            ->get()
            ->groupBy('employee_id');

        $out = [];
        foreach ($ids as $id) {
            $out[$id] = $this->summarizeHistory($grouped->get($id) ?? collect());
        }

        return $out;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Advance>  $advances
     * @return array<string, mixed>
     */
    private function summarizeHistory(\Illuminate\Support\Collection $advances): array
    {
        $received = round((float) $advances->whereIn('status', ['active', 'completed', 'closed'])->sum('amount'), 2);
        $outstanding = round((float) $advances->where('status', 'active')->sum('balance'), 2);
        $recovered = round($received - $outstanding - (float) $advances->where('status', 'closed')->sum('balance'), 2);

        return [
            'advances' => $advances,
            'received' => $received,
            'recovered' => max(0, $recovered),
            'outstanding' => $outstanding,
            'taken' => $advances->whereIn('status', ['pending', 'active', 'completed', 'closed', 'rejected'])->count(),
            'completed' => $advances->where('status', 'completed')->count(),
        ];
    }

    public function recordAdvanceEvent(Advance $advance, string $event, ?int $userId, ?string $reason = null): void
    {
        AdvanceRecoveryEvent::query()->create([
            'advance_id' => $advance->id,
            'employee_id' => $advance->employee_id,
            'event' => $event,
            'old_amount' => null,
            'new_amount' => $advance->amount,
            'reason' => $reason,
            'changed_by' => $userId,
            'created_at' => now(),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function plan(Employee $employee, int $sheetId, Carbon $to, float $payable): array
    {
        $advances = Advance::query()
            ->where('employee_id', $employee->id)
            ->where('status', 'active')
            ->whereDate('starts_on', '<=', $to->toDateString())
            ->orderBy('id')
            ->get();

        $left = round(max(0, $payable), 2);
        $rows = [];
        foreach ($advances as $advance) {
            $available = $this->available($advance, $sheetId);
            if ($available <= 0 && ! AdvanceRecovery::query()->where('advance_id', $advance->id)->where('salary_sheet_id', $sheetId)->where('status', 'planned')->exists()) {
                continue;
            }
            $default = round(min($available, $left), 2);
            $existing = AdvanceRecovery::query()
                ->where('advance_id', $advance->id)
                ->where('salary_sheet_id', $sheetId)
                ->where('status', 'planned')
                ->first();
            $touched = $existing && (
                $existing->edited_by
                || filled($existing->reason)
                || abs((float) $existing->amount - (float) $existing->default_amount) > 0.001
            );
            $amount = $touched ? round(min((float) $existing->amount, $available), 2) : $default;
            $left = round(max(0, $left - $default), 2);
            $rows[] = $this->row($advance, $available, $default, $amount, $existing?->reason, $existing?->id);
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function postedRows(SalarySheet $sheet, Employee $employee): array
    {
        return AdvanceRecovery::query()
            ->where('salary_sheet_id', $sheet->id)
            ->where('employee_id', $employee->id)
            ->where('status', 'posted')
            ->with('advance')
            ->orderBy('id')
            ->get()
            ->map(function (AdvanceRecovery $recovery) {
                $advance = $recovery->advance;

                return $this->row(
                    $advance,
                    (float) $recovery->opening_balance,
                    (float) $recovery->default_amount,
                    (float) $recovery->amount,
                    $recovery->reason,
                    $recovery->id,
                    (float) $recovery->closing_balance,
                );
            })
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function row(?Advance $advance, float $opening, float $default, float $amount, ?string $reason, ?int $recoveryId, ?float $remaining = null): array
    {
        $remaining ??= round(max(0, $opening - $amount), 2);

        return [
            'advance_id' => $advance?->id,
            'recovery_id' => $recoveryId,
            'name' => 'Advance · '.($advance?->title ?: 'Advance'),
            'title' => $advance?->title,
            'opening' => round($opening, 2),
            'default_amount' => round($default, 2),
            'amount' => round($amount, 2),
            'remaining' => round($remaining, 2),
            'reason' => $reason,
            'starts_on' => $advance?->starts_on?->toDateString(),
        ];
    }

    private function syncLine(SalarySheetLine $line): void
    {
        $rows = AdvanceRecovery::query()
            ->where('salary_sheet_line_id', $line->id)
            ->where('status', 'planned')
            ->with('advance')
            ->orderBy('id')
            ->get()
            ->map(fn (AdvanceRecovery $recovery) => $this->row(
                $recovery->advance,
                (float) $recovery->opening_balance,
                (float) $recovery->default_amount,
                (float) $recovery->amount,
                $recovery->reason,
                $recovery->id,
                (float) $recovery->closing_balance,
            ))
            ->all();

        $advanceTotal = round(array_sum(array_column($rows, 'amount')), 2);
        $breakdown = is_array($line->breakdown) ? $line->breakdown : [];
        $overtime = (float) ($breakdown['overtime_pay'] ?? 0);
        $computed = round((float) $line->earned - (float) $line->deductions - $advanceTotal + $overtime, 2);
        $breakdown['advances'] = $rows;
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
            'advance' => $advanceTotal,
            'net' => $net,
            'breakdown' => $breakdown,
        ]);
    }

    private function event(AdvanceRecovery $recovery, string $event, ?float $old, ?float $new, ?string $reason, ?int $userId, ?int $approvedBy = null): void
    {
        AdvanceRecoveryEvent::query()->create([
            'advance_id' => $recovery->advance_id,
            'advance_recovery_id' => $recovery->id,
            'salary_sheet_id' => $recovery->salary_sheet_id,
            'employee_id' => $recovery->employee_id,
            'event' => $event,
            'old_amount' => $old,
            'new_amount' => $new,
            'reason' => $reason,
            'changed_by' => $userId,
            'approved_by' => $approvedBy,
            'created_at' => now(),
        ]);
    }
}
