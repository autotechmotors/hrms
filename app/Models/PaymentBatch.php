<?php

namespace App\Models;

use App\Models\Concerns\AuditsChanges;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentBatch extends Model
{
    use AuditsChanges, BelongsToCompany;

    protected $fillable = [
        'company_id',
        'payroll_run_id',
        'salary_sheet_id',
        'salary_sheet_ids',
        'company_bank_account_id',
        'scheduled_on',
        'status',
        'total',
    ];

    protected function casts(): array
    {
        return [
            'salary_sheet_ids' => 'array',
            'scheduled_on' => 'date',
            'total' => 'decimal:2',
        ];
    }

    /**
     * All approved salary sheet IDs included in this batch.
     *
     * @return array<int, int>
     */
    public function resolvedSheetIds(): array
    {
        $ids = collect(is_array($this->salary_sheet_ids) ? $this->salary_sheet_ids : [])
            ->merge($this->salary_sheet_id ? [$this->salary_sheet_id] : [])
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values();

        return $ids->all();
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class, 'payroll_run_id');
    }

    public function sheet(): BelongsTo
    {
        return $this->belongsTo(SalarySheet::class, 'salary_sheet_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(CompanyBankAccount::class, 'company_bank_account_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PaymentBatchLine::class);
    }
}
