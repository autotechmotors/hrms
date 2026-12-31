<?php

namespace App\Listeners;

use App\Events\OutDoorAuthorizationRequested;
use App\Models\Employee;
use App\Models\OutDoorSyncFailure;
use App\Services\Devices\FaceAccess;
use App\Services\Devices\OutDoorLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class SyncOutDoorAuthorization
{
    public function __construct(private readonly FaceAccess $faces) {}

    public function handle(OutDoorAuthorizationRequested $event): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $event->employeeIds))));
        $failed = 0;

        foreach ($ids as $id) {
            $employee = Employee::query()->with(['workHour', 'department.workHour'])->find($id);
            if (! $employee || $employee->is_blocked) {
                continue;
            }

            Cache::increment('out-door-rev.'.$employee->id);
            $previous = $employee->out_door_closed ? 'closed' : 'open';

            try {
                if ($event->force) {
                    $this->faces->syncNow($employee, null, $event->trigger);
                } else {
                    $this->faces->refreshShiftDoor($employee, $event->trigger);
                }
                $employee->refresh();
                OutDoorLog::write('OUT authorization synced', [
                    'employee_id' => $employee->id,
                    'gate_pass_id' => OutDoorLog::currentPassId((int) $employee->id),
                    'authorization_status' => $employee->out_door_closed ? 'closed' : 'open',
                    'trigger_source' => $event->trigger,
                    'previous_access' => $previous,
                    'new_access' => $employee->out_door_closed ? 'closed' : 'open',
                    'device_response' => 'ok',
                    'retry_status' => 'none',
                ]);
                $failed = 0;
            } catch (\Throwable $exception) {
                OutDoorLog::write('OUT authorization sync failed', [
                    'employee_id' => $employee->id,
                    'gate_pass_id' => OutDoorLog::currentPassId((int) $employee->id),
                    'authorization_status' => $previous,
                    'trigger_source' => $event->trigger,
                    'previous_access' => $previous,
                    'new_access' => $previous,
                    'device_response' => 'failed',
                    'failure_reason' => $exception->getMessage(),
                    'retry_status' => 'queued',
                ]);
                report($exception);
                $this->rememberFailure($employee, $event->trigger, $previous, $exception->getMessage());
                if (count($ids) === 1) {
                    throw $exception;
                }
                $failed++;
                if ($failed >= 5) {
                    break;
                }
            }
        }
    }

    private function rememberFailure(Employee $employee, string $trigger, string $previous, string $reason): void
    {
        if (! Schema::hasTable('out_door_sync_failures')) {
            return;
        }

        OutDoorSyncFailure::query()->updateOrCreate(
            ['employee_id' => $employee->id, 'device_id' => null],
            [
                'gate_pass_id' => OutDoorLog::currentPassId((int) $employee->id),
                'trigger_source' => $trigger,
                'previous_status' => $previous,
                'desired_status' => $this->faces->allowsFace($employee, now()->timezone('Asia/Kolkata')) ? 'open' : 'closed',
                'attempts' => 1,
                'failure_reason' => $reason,
                'next_retry_at' => now()->addMinute(),
            ],
        );
    }
}
