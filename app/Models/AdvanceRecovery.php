<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AdvanceRecovery extends Model
{
    protected $fillable = [
        'advance_id', 'salary_sheet_id', 'salary_sheet_line_id', 'employee_id',
        'opening_balance', 'default_amount', 'amount', 'closing_balance',
        'reason', 'status', 'edited_by', 'approved_by', 'posted_at',
    ];

    protected function casts(): array
    {
        return [
            'opening_balance' => 'decimal:2',
            'default_amount' => 'decimal:2',
            'amount' => 'decimal:2',
            'closing_balance' => 'decimal:2',
            'posted_at' => 'datetime',
        ];
    }

    public function advance(): BelongsTo
    {
        return $this->belongsTo(Advance::class);
    }

    public function sheet(): BelongsTo
    {
        return $this->belongsTo(SalarySheet::class, 'salary_sheet_id');
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(SalarySheetLine::class, 'salary_sheet_line_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'edited_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function events(): HasMany
    {
        return $this->hasMany(AdvanceRecoveryEvent::class);
    }
}
