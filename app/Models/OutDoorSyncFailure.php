<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OutDoorSyncFailure extends Model
{
    protected $fillable = [
        'employee_id',
        'device_id',
        'gate_pass_id',
        'trigger_source',
        'previous_status',
        'desired_status',
        'attempts',
        'failure_reason',
        'next_retry_at',
    ];

    protected function casts(): array
    {
        return [
            'next_retry_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
