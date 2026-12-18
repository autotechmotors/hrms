<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One IN to OUT visit. It belongs to the calendar date of its IN, even when the OUT is the next day.
 */
class AttendanceSession extends Model
{
    protected $fillable = [
        'employee_id', 'work_date', 'in_at', 'out_at', 'minutes', 'source', 'in_punch_id', 'out_punch_id',
    ];

    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'in_at' => 'datetime',
            'out_at' => 'datetime',
            'minutes' => 'integer',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function isOpen(): bool
    {
        return $this->out_at === null;
    }
}
