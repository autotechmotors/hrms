<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class OutDoorAuthorizationRequested
{
    use Dispatchable, SerializesModels;

    /**
     * @param  list<int>  $employeeIds
     */
    public function __construct(
        public array $employeeIds,
        public bool $force = false,
        public string $trigger = 'realtime',
    ) {}
}
