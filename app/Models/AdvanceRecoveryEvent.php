<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdvanceRecoveryEvent extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'advance_id', 'advance_recovery_id', 'salary_sheet_id', 'employee_id',
        'event', 'old_amount', 'new_amount', 'reason', 'changed_by', 'approved_by', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'old_amount' => 'decimal:2',
            'new_amount' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }

    public function advance(): BelongsTo
    {
        return $this->belongsTo(Advance::class);
    }

    public function recovery(): BelongsTo
    {
        return $this->belongsTo(AdvanceRecovery::class, 'advance_recovery_id');
    }

    public function sheet(): BelongsTo
    {
        return $this->belongsTo(SalarySheet::class, 'salary_sheet_id');
    }

    public function changer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
