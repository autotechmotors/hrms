<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompanySetting extends Model
{
    protected $fillable = [
        'company_id',
        'block_inactive_enabled',
        'block_inactive_days',
        'out_inactive_minutes',
        'out_lock_paused',
    ];

    protected function casts(): array
    {
        return [
            'block_inactive_enabled' => 'boolean',
            'block_inactive_days' => 'integer',
            'out_inactive_minutes' => 'integer',
            'out_lock_paused' => 'boolean',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public static function forCompany(int $companyId): self
    {
        return static::query()->firstOrCreate(
            ['company_id' => $companyId],
            [
                'block_inactive_enabled' => false,
                'block_inactive_days' => 7,
                'out_inactive_minutes' => 10,
                'out_lock_paused' => false,
            ]
        );
    }
}
