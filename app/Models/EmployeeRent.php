<?php

namespace App\Models;

use App\Models\Concerns\AuditsChanges;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeRent extends Model
{
    use AuditsChanges;

    protected $fillable = [
        'employee_id',
        'monthly_amount',
        'effective_month',
        'effective_from',
        'note',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'monthly_amount' => 'decimal:2',
            'effective_from' => 'date',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function monthLabel(): string
    {
        if (preg_match('/^\d{4}-\d{2}$/', (string) $this->effective_month)) {
            return Carbon::createFromFormat('!Y-m', (string) $this->effective_month)->format('M Y');
        }

        return (string) ($this->effective_from?->format('M Y') ?? $this->effective_month);
    }
}
