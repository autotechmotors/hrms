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
    public function rowsForSheet(?SalarySheet $sheet, Employee $employee, Carbon $from, Carbon $to, float $payable, ?SalarySheetLine $line = null): array
    {
        if (! $sheet) {
            return [];
        }

        if (! $sheet->isPending()) {
            return $this->postedRows($sheet, $employee);
        }

        return $this->plan($employee, (int) $sheet->id, $to, $payable, $line);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    public function persistPlan(SalarySheet $sheet, SalarySheetLine $line, array $rows, ?int $userId = null): void
    {
        DB::transaction(function () use ($sheet, $line, $rows, $userId): void {
            $lockedSheet = SalarySheet::query()->whereKey($sheet->id)->lockForUpdate()->first();
            if (! $lockedSheet || ! $lockedSheet->isPending()) {
                return;
            }

            $advanceIds = collect($rows)
                ->map(fn ($row) => (int) ($row['advance_id'] ?? 0))
                ->filter(fn ($id) => $id > 0)
                ->unique()
                ->sort()
                ->values()
                ->all();

            if ($advanceIds !== []) {
                Advance::query()->whereIn('id', $advanceIds)->orderBy('id')->lockForUpdate()->get();
            }

            $keep = [];
            foreach ($rows as $row) {
                $advanceId = (int) ($row['advance_id'] ?? 0);
                if ($advanceId <= 0) {
                    continue;
                }
                $keep[] = $advanceId;
                $recovery = AdvanceRecovery::query()
                    ->where('advance_id', $advanceId)
                    ->where('salary_sheet_id', $lockedSheet->id)
                    ->lockForUpdate()
                    ->first() ?? new AdvanceRecovery([
                        'advance_id' => $advanceId,
                        'salary_sheet_id' => $lockedSheet->id,
                    ]);

                if ($recovery->exists && $recovery->status === 'posted') {
                    continue;
                }

                $wasNew = ! $recovery->exists;
                $editedBy = $recovery->edited_by;
                if (! empty($row['edited']) && $userId) {
                    $editedBy = $editedBy ?: $userId;
                }

                $recovery->fill([
                    'salary_sheet_line_id' => $line->id,
                    'employee_id' => $line->employee_id,
                    'opening_balance' => $row['opening'],
                    'default_amount' => $row['default_amount'],
                    'amount' => $row['amount'],
                    'closing_balance' => $row['remaining'],
                    'reason' => $row['reason'] ?? $recovery->reason,
                    'edited_by' => $editedBy,
                    'status' => 'planned',
                ]);
                $recovery->save();
                if ($wasNew) {
                    $this->event($recovery, 'planned', null, (float) $recovery->amount, null, $userId);
                }
            }

            AdvanceRecovery::query()
                ->where('salary_sheet_id', $lockedSheet->id)
                ->where('employee_id', $line->employee_id)
                ->where('status', 'planned')
                ->when($keep !== [], fn ($query) => $query->whereNotIn('advance_id', $keep))
                ->lockForUpdate()
                ->get()
                ->each(function (AdvanceRecovery $recovery) use ($userId): void {
                    $this->event($recovery, 'cancelled', (float) $recovery->amount, null, 'Removed from this pending sheet.', $userId);
                    $recovery->update(['status' => 'cancelled', 'amount' => 0, 'closing_balance' => $recovery->opening_balance]);
                });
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
        $rows = $this->plan($line->employee, (int) $sheet->id, Carbon::parse($sheet->ends_on)->startOfDay(), $payable, $line);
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
            $lockedSheet = SalarySheet::query()->whereKey($sheet->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedSheet->isPending(), 422, 'This salary request is already decided.');
            $lockedAdvance = Advance::query()->whereKey($advance->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $lockedAdvance->employee_id === (int) $line->employee_id, 404);
            abort_unless($lockedAdvance->status === 'active', 422, 'Only an approved advance can be recovered.');

            $recovery = AdvanceRecovery::query()
                ->where('advance_id', $lockedAdvance->id)
                ->where('salary_sheet_id', $lockedSheet->id)
                ->lockForUpdate()
                ->first();
            abort_unless($recovery && $recovery->status === 'planned', 422, 'This advance is not on the pending sheet.');

            $available = $this->available($lockedAdvance, (int) $lockedSheet->id);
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
            $this->syncLine($line->fresh(), true);

            return $recovery->fresh();
        });
    }

    public function postSheet(SalarySheet $sheet, ?int $userId): void
    {
        DB::transaction(function () use ($sheet, $userId): void {
            SalarySheet::query()->whereKey($sheet->id)->lockForUpdate()->first();

            $recoveries = AdvanceRecovery::query()
                ->where('salary_sheet_id', $sheet->id)
                ->where('status', 'planned')
                ->orderBy('advance_id')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $touchedLines = [];
            foreach ($recoveries as $recovery) {
                if ($recovery->status !== 'planned') {
                    continue;
                }

                $advance = Advance::query()->whereKey($recovery->advance_id)->lockForUpdate()->first();
                if (! $advance || $advance->status !== 'active') {
                    $recovery->update(['status' => 'cancelled']);

                    continue;
                }

                $postedElsewhere = round((float) AdvanceRecovery::query()
                    ->where('advance_id', $advance->id)
                    ->where('status', 'posted')
                    ->where('salary_sheet_id', '!=', $sheet->id)
                    ->lockForUpdate()
                    ->sum('amount'), 2);
                $ledgerAvailable = round(max(0.0, (float) $advance->amount - $postedElsewhere), 2);
                $beforeBalance = round(min((float) $advance->balance, $ledgerAvailable), 2);

                $plannedAmount = round(max(0.0, (float) $recovery->amount), 2);
                $take = round(min($plannedAmount, $beforeBalance), 2);
                $afterBalance = round(max(0.0, $beforeBalance - $take), 2);

                $advance->balance = $afterBalance;
                if ($afterBalance <= 0.001) {
                    $advance->balance = 0;
                    $advance->status = 'completed';
                }
                $advance->save();

                $recovery->update([
                    'opening_balance' => $beforeBalance,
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

                if (abs($take - $plannedAmount) > 0.001 && $recovery->salary_sheet_line_id) {
                    $touchedLines[(int) $recovery->salary_sheet_line_id] = true;
                }
            }

            foreach (array_keys($touchedLines) as $lineId) {
                $line = SalarySheetLine::query()->whereKey($lineId)->lockForUpdate()->first();
                if ($line) {
                    $this->syncLineStatus($line, 'posted');
                }
            }
        });
    }

    /**
     * Cancel planned recoveries AND reverse posted recoveries when deleting an entire sheet
     * so advance balances remain consistent with finalized transactions.
     */
    public function reverseSheet(SalarySheet $sheet, ?int $userId = null): void
    {
        DB::transaction(function () use ($sheet, $userId): void {
            $lockedSheet = SalarySheet::query()->whereKey($sheet->id)->lockForUpdate()->first();
            if (! $lockedSheet) {
                return;
            }

            $recoveries = AdvanceRecovery::query()
                ->where('salary_sheet_id', $lockedSheet->id)
                ->orderBy('advance_id')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($recoveries as $recovery) {
                if ($recovery->status === 'planned') {
                    $this->event($recovery, 'cancelled', (float) $recovery->amount, null, 'Salary sheet deleted without posting.', $userId);
                    $recovery->update(['status' => 'cancelled']);

                    continue;
                }

                if ($recovery->status === 'posted') {
                    $advance = Advance::query()->whereKey($recovery->advance_id)->lockForUpdate()->first();
                    $recovery->delete();
                    if ($advance) {
                        $oldBalance = round((float) $advance->balance, 2);
                        $remainingPosted = round((float) AdvanceRecovery::query()
                            ->where('advance_id', $advance->id)
                            ->where('status', 'posted')
                            ->lockForUpdate()
                            ->sum('amount'), 2);
                        $restored = round(min(
                            (float) $advance->amount,
                            max(0.0, min($oldBalance + (float) $recovery->amount, (float) $advance->amount - $remainingPosted))
                        ), 2);
                        $advance->balance = $restored;
                        if ($advance->status === 'completed' && $restored > 0.001) {
                            $advance->status = 'active';
                        }
                        $advance->save();

                        AdvanceRecoveryEvent::query()->create([
                            'advance_id' => $advance->id,
                            'salary_sheet_id' => $lockedSheet->id,
                            'employee_id' => $recovery->employee_id,
                            'event' => 'reversed',
                            'old_amount' => $oldBalance,
                            'new_amount' => $restored,
                            'reason' => 'Reversed when salary sheet “'.$lockedSheet->title.'” was deleted.',
                            'changed_by' => $userId,
                            'created_at' => now(),
                        ]);
                    }
                }
            }
        });
    }

    public function cancelSheet(SalarySheet $sheet, ?int $userId = null): void
    {
        DB::transaction(function () use ($sheet, $userId): void {
            AdvanceRecovery::query()
                ->where('salary_sheet_id', $sheet->id)
                ->where('status', 'planned')
                ->lockForUpdate()
                ->get()
                ->each(function (AdvanceRecovery $recovery) use ($userId): void {
                    $this->event($recovery, 'cancelled', (float) $recovery->amount, null, 'Salary sheet closed without posting.', $userId);
                    $recovery->update(['status' => 'cancelled']);
                });
        });
    }

    public function available(Advance $advance, ?int $exceptSheetId = null): float
    {
        $posted = round((float) AdvanceRecovery::query()
            ->where('advance_id', $advance->id)
            ->where('status', 'posted')
            ->sum('amount'), 2);

        return round(min((float) $advance->balance, max(0.0, (float) $advance->amount - $posted)), 2);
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
        $received = \App\Support\PayrollMath::roundHalfUp((float) $advances->whereIn('status', ['active', 'completed', 'closed'])->sum('amount'), 2);
        $outstanding = \App\Support\PayrollMath::roundHalfUp((float) $advances->where('status', 'active')->sum('balance'), 2);
        $recovered = \App\Support\PayrollMath::roundHalfUp(
            \App\Support\PayrollMath::decSub(
                \App\Support\PayrollMath::decSub($received, $outstanding),
                (float) $advances->where('status', 'closed')->sum('balance')
            ),
            2
        );
        $advanceIds = $advances->pluck('id')->filter()->all();
        $planned = $advanceIds !== []
            ? \App\Support\PayrollMath::roundHalfUp((float) AdvanceRecovery::query()
                ->whereIn('advance_id', $advanceIds)
                ->where('status', 'planned')
                ->whereHas('sheet', fn ($query) => $query->where('status', 'pending'))
                ->sum('amount'), 2)
            : 0.0;

        return [
            'advances' => $advances,
            'received' => $received,
            'recovered' => max(0.0, $recovered),
            'planned' => max(0.0, $planned),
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
    private function plan(Employee $employee, int $sheetId, Carbon $to, float $payable, ?SalarySheetLine $line = null): array
    {
        // Include every active advance with open balance (even later-dated ones when running earlier cycle).
        $advances = Advance::query()
            ->where('employee_id', $employee->id)
            ->where('status', 'active')
            ->where('balance', '>', 0)
            ->orderBy('id')
            ->get();

        $existingRecoveries = AdvanceRecovery::query()
            ->where('salary_sheet_id', $sheetId)
            ->where('status', 'planned')
            ->whereIn('advance_id', $advances->pluck('id')->all() ?: [0])
            ->get()
            ->keyBy('advance_id');

        $manualInLine = collect((array) (is_array($line?->breakdown) ? ($line->breakdown['advances'] ?? []) : []))
            ->keyBy('advance_id');

        $left = round(max(0, $payable), 2);
        $rows = [];
        foreach ($advances as $advance) {
            $existing = $existingRecoveries->get($advance->id);
            $available = $this->available($advance, $sheetId);
            if ($available <= 0 && ! $existing) {
                continue;
            }
            $default = round(min($available, $left), 2);
            $lineMeta = $manualInLine->get($advance->id);
            $touched = $existing && (
                $existing->edited_by
                || filled($existing->reason)
                || ! empty($lineMeta['manual'])
                || abs((float) $existing->amount - (float) $existing->default_amount) > 0.001
            );
            $amount = $touched ? round(min((float) $existing->amount, $available), 2) : $default;
            $left = round(max(0, $left - $default), 2);
            $row = $this->row(
                $advance,
                $available,
                $touched ? (float) $existing->default_amount : $default,
                $amount,
                $existing?->reason,
                $existing?->id,
            );
            $row['edited'] = (bool) ($touched && ($existing?->edited_by || abs($amount - $default) > 0.001));
            $row['manual'] = (bool) ($touched || ! empty($lineMeta['manual']));
            $rows[] = $row;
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

    private function syncLine(SalarySheetLine $line, bool $manualOnSheet = false): void
    {
        $this->syncLineStatus($line, 'planned', $manualOnSheet);
    }

    private function syncLineStatus(SalarySheetLine $line, string $status, bool $manualOnSheet = false): void
    {
        $rows = AdvanceRecovery::query()
            ->where('salary_sheet_line_id', $line->id)
            ->where('status', $status)
            ->with('advance')
            ->orderBy('id')
            ->get()
            ->map(function (AdvanceRecovery $recovery) use ($manualOnSheet) {
                $row = $this->row(
                    $recovery->advance,
                    (float) $recovery->opening_balance,
                    (float) $recovery->default_amount,
                    (float) $recovery->amount,
                    $recovery->reason,
                    $recovery->id,
                    (float) $recovery->closing_balance,
                );
                if ($manualOnSheet || $recovery->edited_by || abs((float) $recovery->amount - (float) $recovery->default_amount) > 0.001) {
                    $row['manual'] = true;
                }

                return $row;
            })
            ->all();

        $advanceTotal = round(array_sum(array_column($rows, 'amount')), 2);
        $breakdown = is_array($line->breakdown) ? $line->breakdown : [];
        $overtime = (float) ($breakdown['overtime_pay'] ?? 0);
        $computed = \App\Support\PayrollMath::computeNetPay(
            (float) $line->earned,
            $overtime,
            $advanceTotal,
            (float) $line->deductions,
            (float) $line->rent,
        );
        $breakdown['advances'] = $rows;
        if ($manualOnSheet) {
            $breakdown['advances_manual_on_sheet'] = true;
        }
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
