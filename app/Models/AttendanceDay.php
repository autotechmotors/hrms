<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceDay extends Model
{
    protected $fillable = [
        'employee_id', 'work_date', 'shift_id', 'punch_in', 'punch_out',
        'status', 'minutes_worked', 'minutes_away', 'minutes_personal', 'minutes_office',
        'source', 'in_edited', 'out_edited', 'remarks',
    ];

    protected function casts(): array
    {
        return ['work_date' => 'date', 'in_edited' => 'boolean', 'out_edited' => 'boolean'];
    }

    /** Is the check-in a hand-typed time? A manual day with no flag means both times were typed. */
    public function inIsManual(): bool
    {
        return $this->source === 'manual' && ($this->in_edited || ! $this->out_edited);
    }

    public function outIsManual(): bool
    {
        return $this->source === 'manual' && ($this->out_edited || ! $this->in_edited);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }
}
