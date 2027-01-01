<?php

namespace App\Models;

use App\Models\Concerns\AuditsChanges;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AdvancePayoutSheet extends Model
{
    use AuditsChanges, BelongsToCompany;

    protected $fillable = [
        'company_id',
        'company_bank_account_id',
        'department_id',
        'generated_by',
        'from_on',
        'to_on',
        'kotak_count',
        'other_count',
        'missing_count',
        'kotak_amount',
        'other_amount',
        'generated_at',
    ];

    protected function casts(): array
    {
        return [
            'from_on' => 'date',
            'to_on' => 'date',
            'kotak_amount' => 'decimal:2',
            'other_amount' => 'decimal:2',
            'generated_at' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(CompanyBankAccount::class, 'company_bank_account_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function generator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(AdvancePayoutSheetLine::class);
    }
}
