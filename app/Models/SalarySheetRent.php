<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalarySheetRent extends Model
{
    protected $fillable = [
        'salary_sheet_id',
        'salary_sheet_line_id',
        'employee_id',
        'rent_month',
        'monthly_rate',
        'amount',
        'status',
        'approved_by',
        'posted_at',
    ];

    protected function casts(): array
    {
        return [
            'monthly_rate' => 'decimal:2',
            'amount' => 'decimal:2',
            'posted_at' => 'datetime',
        ];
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

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
