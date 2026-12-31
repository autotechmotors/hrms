<?php

namespace App\Console\Commands;

use App\Services\Devices\FaceAccess;
use App\Services\Devices\OutDoorLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class SyncFaceAccessCommand extends Command
{
    protected $signature = 'faces:sync';

    protected $description = 'Open OUT at Minutes before out before a pass or the shift end, and close it after';

    public function handle(FaceAccess $faces): int
    {
        if (function_exists('set_time_limit')) {
            set_time_limit(180);
        }

        $lock = Cache::lock('out-door-faces-sync-run', 180);
        if (! $lock->get()) {
            OutDoorLog::write('faces:sync skipped', [
                'trigger_source' => 'scheduler',
                'failure_reason' => 'Another OUT sync is still running.',
                'retry_status' => 'next-minute',
            ]);
            $this->info('Another OUT sync is still running.');

            return self::SUCCESS;
        }

        $started = microtime(true);
        OutDoorLog::write('faces:sync started', [
            'trigger_source' => 'scheduler',
            'retry_status' => 'running',
        ]);

        try {
            $count = $faces->syncOpen();
        } catch (\Throwable $exception) {
            OutDoorLog::write('faces:sync failed', [
                'trigger_source' => 'scheduler',
                'failure_reason' => $exception->getMessage(),
                'retry_status' => 'next-minute',
            ]);
            report($exception);
            $this->error($exception->getMessage());

            return self::FAILURE;
        } finally {
            $lock->release();
        }

        OutDoorLog::write('faces:sync finished', [
            'trigger_source' => 'scheduler',
            'authorization_status' => 'checked-'.$count,
            'device_response' => 'ok',
            'retry_status' => 'done',
            'seconds' => round(microtime(true) - $started, 2),
        ]);
        $this->info("Checked {$count} open attendance day(s).");

        return self::SUCCESS;
    }
}
