<?php

namespace App\Services\Devices;

use App\Models\GatePass;
use Illuminate\Support\Facades\Log;

class OutDoorLog
{
    /**
     * @param  array<string, mixed>  $context
     */
    public static function write(string $message, array $context = []): void
    {
        if (app()->runningUnitTests()) {
            return;
        }

        $payload = array_merge([
            'timestamp' => now()->timezone('Asia/Kolkata')->toIso8601String(),
            'employee_id' => null,
            'device_id' => null,
            'gate_pass_id' => null,
            'authorization_status' => null,
            'trigger_source' => 'scheduler',
            'previous_access' => null,
            'new_access' => null,
            'device_response' => null,
            'failure_reason' => null,
            'retry_status' => null,
        ], $context);

        try {
            Log::channel('outdoors')->info($message, $payload);
        } catch (\Throwable $exception) {
            Log::warning('OUT door log failed', [
                'message' => $message,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    public static function currentPassId(int $employeeId): ?int
    {
        $id = GatePass::query()
            ->where('employee_id', $employeeId)
            ->whereIn('status', [GatePass::STATUS_APPROVED, GatePass::STATUS_EXPIRED])
            ->orderByDesc('id')
            ->value('id');

        return $id ? (int) $id : null;
    }
}
