<?php

namespace App\Listeners;

use App\Events\OutDoorAuthorizationRequested;
use App\Models\Employee;
use App\Services\Devices\FaceAccess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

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

            try {
                if ($event->force) {
                    $this->faces->syncNow($employee);
                } else {
                    $this->faces->refreshShiftDoor($employee);
                }
                $failed = 0;
            } catch (\Throwable $exception) {
                Log::warning('OUT authorization sync failed', [
                    'employee_id' => $employee->id,
                    'employee_code' => $employee->employee_code,
                    'error' => $exception->getMessage(),
                ]);
                report($exception);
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
}
