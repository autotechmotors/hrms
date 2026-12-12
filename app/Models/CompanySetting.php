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
        'default_department_id',
        'auto_assign_department_on_create',
        'auto_assign_department_on_code_update',
    ];

    protected function casts(): array
    {
        return [
            'block_inactive_enabled' => 'boolean',
            'block_inactive_days' => 'integer',
            'out_inactive_minutes' => 'integer',
            'out_lock_paused' => 'boolean',
            'default_department_id' => 'integer',
            'auto_assign_department_on_create' => 'boolean',
            'auto_assign_department_on_code_update' => 'boolean',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function defaultDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'default_department_id');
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
                'auto_assign_department_on_create' => true,
                'auto_assign_department_on_code_update' => true,
            ]
        );
    }
}
