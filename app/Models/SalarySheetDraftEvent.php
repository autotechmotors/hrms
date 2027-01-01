<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalarySheetDraftEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'salary_sheet_draft_id',
        'company_id',
        'employee_id',
        'starts_on',
        'ends_on',
        'old_deduction',
        'new_deduction',
        'old_piece_amount',
        'new_piece_amount',
        'note',
        'edited_by',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'old_deduction' => 'decimal:2',
            'new_deduction' => 'decimal:2',
            'old_piece_amount' => 'decimal:2',
            'new_piece_amount' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }

    public function draft(): BelongsTo
    {
        return $this->belongsTo(SalarySheetDraft::class, 'salary_sheet_draft_id');
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'edited_by');
    }
}
