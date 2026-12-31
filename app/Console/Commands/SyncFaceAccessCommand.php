<?php

namespace App\Console\Commands;

use App\Services\Devices\FaceAccess;
use Illuminate\Console\Command;

class SyncFaceAccessCommand extends Command
{
    protected $signature = 'faces:sync';

    protected $description = 'Open OUT at Minutes before out before a pass or the shift end, and close it after';

    public function handle(FaceAccess $faces): int
    {
        $count = $faces->syncOpen();
        $this->info("Checked {$count} open attendance day(s).");

        return self::SUCCESS;
    }
}
