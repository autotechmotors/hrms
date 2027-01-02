<?php

namespace App\Models;

use App\Models\Concerns\AuditsChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SalarySheetDraft extends Model
{
    use AuditsChanges;

    protected $fillable = [
        'company_id',
        'department_id',
        'employee_id',
        'starts_on',
        'ends_on',
        'piece_amount',
        'advance_deduction',
        'edited_by',
        'edited_at',
    ];

    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'piece_amount' => 'decimal:2',
            'advance_deduction' => 'decimal:2',
            'edited_at' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'edited_by');
    }

    public function events(): HasMany
    {
        return $this->hasMany(SalarySheetDraftEvent::class)->orderByDesc('created_at')->orderByDesc('id');
    }
}
