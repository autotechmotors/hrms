<?php

namespace App\Services\Operations;

use App\Models\Employee;
use App\Models\GatePass;
use App\Models\GatePassSetting;
use App\Models\User;
use App\Notifications\GatePassNotice;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GatePassService
{
    public function __construct(protected GatePassAccess $access) {}

    public function create(User $actor, array $data, Employee $forEmployee): GatePass
    {
        $settings = GatePassSetting::forCompany((int) $forEmployee->company_id);
        $self = $actor->employee;
        $isSelf = $self && (int) $self->id === (int) $forEmployee->id;
        $early = ! empty($data['is_early_leave']);

        $this->assertCanCreate($actor, $self, $forEmployee, $isSelf, $settings);
        if (! $early && (int) $data['duration_minutes'] > $settings->max_duration_minutes) {
            throw ValidationException::withMessages(['duration_minutes' => 'Duration exceeds the maximum allowed limit.']);
        }

        $this->expireDue();

        $auto = $this->shouldAutoApprove($actor, $self, $forEmployee, $isSelf, $settings);

        $pass = DB::transaction(function () use ($actor, $forEmployee, $data, $auto, $early, $settings) {
            Employee::query()->whereKey($forEmployee->id)->lockForUpdate()->first();
            $this->assertNoDuplicate($forEmployee, $settings);

            return GatePass::query()->create([
                'company_id' => $forEmployee->company_id,
                'number' => GatePass::generateNumber(),
                'employee_id' => $forEmployee->id,
                'created_by' => $actor->id,
                'date' => $data['date'],
                'out_time' => $data['out_time'],
                'duration_minutes' => (int) $data['duration_minutes'],
                'is_early_leave' => $early,
                'work_type' => $data['work_type'] === GatePass::WORK_OFFICE ? GatePass::WORK_OFFICE : GatePass::WORK_PERSONAL,
                // The choice counts only when the pass is approved right away. A pending pass is decided in the Approve box.
                'no_cutoff' => $auto && $data['work_type'] !== GatePass::WORK_OFFICE && ! empty($data['no_cutoff']),
                'reason' => $data['reason'],
                'status' => $auto ? GatePass::STATUS_APPROVED : GatePass::STATUS_PENDING,
                'decided_by' => $auto ? $actor->id : null,
                'decided_at' => $auto ? now() : null,
                'expires_at' => GatePass::calculateExpiresAt($data['date'], $data['out_time'], (int) $data['duration_minutes']),
                'machine_status' => 'none',
                'machine_note' => $auto ? null : 'Waiting for parent approval. OUT machine stays closed.',
            ]);
        });

        if ($auto) {
            $this->access->grant($pass);
            $this->notify($pass->fresh(), 'approved');
        } else {
            app(\App\Services\GatePass\OutDoorAuthorizationService::class)->syncEmployee($forEmployee, true);
            $this->notify($pass, 'requested');
        }

        return $pass->fresh(['employee.department', 'decider', 'creator']);
    }

    public function willAutoApprove(User $actor, Employee $for): bool
    {
        $self = $actor->employee;
        $isSelf = $self && (int) $self->id === (int) $for->id;

        return $this->shouldAutoApprove($actor, $self, $for, $isSelf, GatePassSetting::forCompany((int) $for->company_id));
    }

    /**
     * Parent approves. For personal work $noCutoff = true keeps the working hours, false (default) cuts them.
     */
    public function approve(GatePass $pass, User $actor, bool $noCutoff = false): GatePass
    {
        $this->assertCanApprove($pass, $actor);
        DB::transaction(function () use ($pass, $actor, $noCutoff): void {
            $pass->update([
                'no_cutoff' => ! $pass->isOfficeWork() && $noCutoff,
                'status' => GatePass::STATUS_APPROVED,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decision_note' => null,
                'expires_at' => $pass->expiresAtFromOut(),
            ]);
        });

        $pass = $this->access->grant($pass->fresh(['employee.department', 'decider']));
        $this->notify($pass, 'approved');

        return $pass;
    }

    /**
     * Change the cutoff choice after approval. Only the parent or admin who may decide for this employee.
     */
    public function setCutoff(GatePass $pass, User $actor, bool $noCutoff): GatePass
    {
        if (! $pass->employee || ! $actor->canDecideGatePassFor($pass->employee)) {
            throw ValidationException::withMessages(['status' => 'You are not authorized to perform this action.']);
        }
        if ($pass->isPending() || $pass->isRejected()) {
            throw ValidationException::withMessages(['status' => 'Set the cutoff in the Approve box. Rejected passes have no cutoff.']);
        }
        if ($pass->isOfficeWork()) {
            throw ValidationException::withMessages(['status' => 'Office work never cuts working hours.']);
        }

        $pass->update(['no_cutoff' => $noCutoff]);
        app(AttendanceCalculator::class)->recalculate($pass->employee, $pass->date->copy()->timezone('Asia/Kolkata'));

        return $pass->fresh(['employee.department', 'decider']);
    }

    /**
     * Bulk update `no_cutoff` across eligible approved/expired personal gate passes and recalculate attendance once per employee-day.
     *
     * @param  \Illuminate\Support\Collection<int, GatePass>  $passes
     * @return array{updated: int, skipped: int}
     */
    public function bulkSetCutoff(\Illuminate\Support\Collection $passes, User $actor, bool $noCutoff): array
    {
        $eligible = collect();
        $skipped = 0;

        foreach ($passes as $pass) {
            if (
                ! $pass->employee
                || ! $actor->canDecideGatePassFor($pass->employee)
                || $pass->isOfficeWork()
                || ! in_array($pass->status, [GatePass::STATUS_APPROVED, GatePass::STATUS_EXPIRED], true)
            ) {
                $skipped++;

                continue;
            }
            $eligible->push($pass);
        }

        if ($eligible->isEmpty()) {
            return ['updated' => 0, 'skipped' => $skipped];
        }

        $ids = $eligible->pluck('id')->all();
        DB::transaction(function () use ($ids, $noCutoff): void {
            GatePass::query()->whereIn('id', $ids)->update(['no_cutoff' => $noCutoff]);
        });

        $uniqueDays = [];
        foreach ($eligible as $pass) {
            if (! $pass->employee || ! $pass->date) {
                continue;
            }
            $key = $pass->employee_id.'|'.$pass->date->toDateString();
            $uniqueDays[$key] ??= [$pass->employee, $pass->date->copy()->timezone('Asia/Kolkata')];
        }

        $calculator = app(AttendanceCalculator::class);
        foreach ($uniqueDays as [$employee, $day]) {
            $calculator->recalculate($employee, $day);
        }

        return ['updated' => count($ids), 'skipped' => $skipped];
    }

    public function reject(GatePass $pass, User $actor, ?string $note = null): GatePass
    {
        $this->assertCanReject($pass, $actor);
        $note = trim((string) $note);
        if ($note === '') {
            throw ValidationException::withMessages(['decision_note' => 'Add a reject reason. The employee is notified and the OUT machine stays closed.']);
        }

        DB::transaction(function () use ($pass, $actor, $note): void {
            $pass->update([
                'status' => GatePass::STATUS_REJECTED,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decision_note' => $note,
                'machine_status' => 'revoked',
                'machine_note' => 'Rejected. OUT machine was not opened. '.$note,
            ]);
        });

        $pass = $this->access->revoke($pass->fresh(['employee.department', 'decider']), 'Rejected. OUT machine was not opened. '.$note);
        $this->notify($pass, 'rejected');

        return $pass;
    }

    public function update(User $actor, GatePass $pass, array $data): GatePass
    {
        if (! $actor->canEditGatePass($pass)) {
            abort(403);
        }

        $early = ! empty($data['is_early_leave']);
        $settings = GatePassSetting::forCompany((int) $pass->company_id);
        if (! $early && (int) $data['duration_minutes'] > $settings->max_duration_minutes) {
            throw ValidationException::withMessages(['duration_minutes' => 'Duration exceeds the maximum allowed limit.']);
        }

        $minutes = (int) $data['duration_minutes'];
        $wasApproved = $pass->isApproved();
        DB::transaction(function () use ($pass, $data, $minutes, $early): void {
            $pass->update([
                'out_time' => $data['out_time'],
                'duration_minutes' => $minutes,
                'is_early_leave' => $early,
                'work_type' => $data['work_type'] === GatePass::WORK_OFFICE ? GatePass::WORK_OFFICE : GatePass::WORK_PERSONAL,
                'no_cutoff' => $data['work_type'] !== GatePass::WORK_OFFICE && $pass->no_cutoff,
                'reason' => $data['reason'],
                'expires_at' => GatePass::calculateExpiresAt($pass->date->toDateString(), $data['out_time'], $minutes),
            ]);
        });

        $pass = $pass->fresh(['employee.department', 'decider', 'creator']);
        if ($wasApproved) {
            if ($pass->expires_at?->lte(now())) {
                $pass->update(['status' => GatePass::STATUS_EXPIRED]);
                $this->access->revoke($pass->fresh(), 'Edited. The pass time is over. OUT machine access removed.');
            } else {
                $this->access->grant($pass);
            }
            if ($pass->employee) {
                app(AttendanceCalculator::class)->recalculate($pass->employee, $pass->date->copy()->timezone('Asia/Kolkata'));
            }
        } elseif ($pass->employee) {
            app(\App\Services\GatePass\OutDoorAuthorizationService::class)->syncEmployee($pass->employee, true);
        }

        return $pass->fresh(['employee.department', 'decider', 'creator']);
    }

    public function cancel(User $actor, GatePass $pass, ?string $note = null): GatePass
    {
        if (! $actor->canCancelGatePass($pass)) {
            abort(403);
        }

        $note = trim((string) $note);
        DB::transaction(function () use ($pass, $actor, $note): void {
            $pass->update([
                'status' => GatePass::STATUS_CANCELLED,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decision_note' => $note !== '' ? $note : 'Cancelled.',
                'machine_status' => 'revoked',
                'machine_note' => 'Cancelled. OUT machine access removed.',
            ]);
        });

        $pass = $this->access->revoke($pass->fresh(['employee.department', 'decider']), 'Cancelled. OUT machine access removed.');
        if ($pass->employee) {
            app(AttendanceCalculator::class)->recalculate($pass->employee, $pass->date->copy()->timezone('Asia/Kolkata'));
        }
        $this->notify($pass, 'cancelled');

        return $pass;
    }

    public function delete(User $actor, GatePass $pass): void
    {
        if (! $actor->canDeleteGatePass($pass)) {
            abort(403);
        }

        $employee = $pass->employee;
        $date = $pass->date?->copy();
        $shouldRevoke = $pass->isApproved() || $pass->isActive() || $pass->machine_status === 'ready' || $pass->machine_status === 'queued';

        DB::transaction(function () use ($pass): void {
            $pass->delete();
        });

        if ($shouldRevoke) {
            $this->access->revoke($pass, 'Deleted. OUT machine access removed.');
        }
        if ($employee) {
            app(\App\Services\GatePass\OutDoorAuthorizationService::class)->syncEmployee($employee->fresh(), true);
            if ($date) {
                app(AttendanceCalculator::class)->recalculate($employee, $date->timezone('Asia/Kolkata'));
            }
        }
    }

    /**
     * A request can only be made for today. One nobody decided is closed after its day,
     * otherwise it keeps blocking every new request from that person.
     */
    protected function closeUndecided(): void
    {
        GatePass::query()
            ->pending()
            ->whereDate('date', '<', now()->toDateString())
            ->where('expires_at', '<=', now())
            ->update([
                'status' => GatePass::STATUS_REJECTED,
                'decision_note' => 'Not decided on the day. Closed automatically.',
                'machine_status' => 'revoked',
                'machine_note' => 'Not decided on the day. OUT machine was not opened.',
            ]);
    }

    public function expireDue(): int
    {
        $this->closeUndecided();

        $due = GatePass::query()
            ->with(['employee.department', 'employee.manager', 'decider'])
            ->where('status', GatePass::STATUS_APPROVED)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->get();

        foreach ($due as $pass) {
            $stillOut = $pass->isOpenOuting();
            $pass->update(['status' => GatePass::STATUS_EXPIRED]);
            $this->access->revoke(
                $pass->fresh(),
                $stillOut
                    ? 'Expired while still out. Clock-in starts when they return. No return today counts as half-day early leave.'
                    : 'Expired. OUT machine access removed.'
            );
            $fresh = $pass->fresh(['employee.department', 'employee.manager', 'decider']);
            $this->notify($fresh, 'expired');
            if ($stillOut) {
                $this->notify($fresh, 'still_out');
            }
            if ($fresh->employee) {
                app(AttendanceCalculator::class)->recalculate($fresh->employee, $fresh->date->copy()->timezone('Asia/Kolkata'));
            }
        }

        return $due->count();
    }

    protected function shouldAutoApprove(User $actor, ?Employee $self, Employee $for, bool $isSelf, GatePassSetting $settings): bool
    {
        if ($isSelf && $self?->isSupervisor()) {
            return false;
        }
        if ($isSelf && $self?->isChild()) {
            return ! $settings->require_parent_approval;
        }

        return ($self && $self->manages($for)) || $actor->isGatePassAdmin();
    }

    protected function assertCanCreate(User $actor, ?Employee $self, Employee $for, bool $isSelf, GatePassSetting $settings): void
    {
        if ($isSelf && $self?->isChild() && ! $settings->allow_self_apply) {
            throw ValidationException::withMessages(['date' => 'Self Gate Pass applications are currently disabled.']);
        }

        if (! $isSelf && ! $actor->isGatePassAdmin() && ! ($self && $self->manages($for))) {
            throw ValidationException::withMessages(['employee_id' => 'You are not authorized to create a Gate Pass for this employee.']);
        }
    }

    protected function assertNoDuplicate(Employee $employee, GatePassSetting $settings): void
    {
        $blocking = GatePass::query()
            ->forEmployees([$employee->id])
            ->where(function ($query): void {
                $query->pending()->orWhere(fn ($active) => $active->active());
            })
            ->exists();

        if ($blocking) {
            throw ValidationException::withMessages([
                'date' => 'You already have an active or pending Gate Pass. Please wait until it is completed, cancelled or rejected.',
            ]);
        }
    }

    protected function assertCanApprove(GatePass $pass, User $actor): void
    {
        $pass->loadMissing('employee');
        $this->assertPendingDecision($pass, $pass->employee !== null && $actor->canApproveGatePassFor($pass->employee));
    }

    protected function assertCanReject(GatePass $pass, User $actor): void
    {
        $pass->loadMissing('employee');
        $this->assertPendingDecision($pass, $pass->employee !== null && $actor->canRejectGatePassFor($pass->employee));
    }

    protected function assertPendingDecision(GatePass $pass, bool $allowed): void
    {
        if (! $pass->isPending()) {
            throw ValidationException::withMessages(['status' => 'Only pending Gate Passes can be decided.']);
        }

        if (! $pass->employee || ! $allowed) {
            throw ValidationException::withMessages(['status' => 'You are not authorized to perform this action.']);
        }
    }

    protected function notify(GatePass $pass, string $event): void
    {
        $recipients = match ($event) {
            'requested' => $this->requestRecipients($pass),
            'still_out' => $this->requestRecipients($pass)->push($pass->employee?->user)->filter(),
            default => collect([$pass->employee?->user])->filter(),
        };

        $recipients->unique('id')->each(fn (User $user) => $user->notify(new GatePassNotice($pass, $event)));
    }

    protected function requestRecipients(GatePass $pass)
    {
        $employee = $pass->employee;
        $ancestors = $employee?->ancestorChain()->map->user->filter() ?? collect();

        return $ancestors->isNotEmpty()
            ? $ancestors
            : User::query()->where('is_active', true)->whereHas('roles', fn ($query) => $query->whereIn('slug', ['super-admin', 'hr-admin']))->get();
    }
}
