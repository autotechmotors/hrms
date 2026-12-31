<?php

namespace App\Models;

use App\Models\Concerns\AuditsChanges;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class AttendanceRule extends Model
{
    use AuditsChanges, BelongsToCompany;

    protected $fillable = [
        'company_id',
        'grace_minutes',
        'half_day_minutes',
        'full_day_minutes',
        'mark_absent_without_punch',
        'holiday_sandwich_enabled',
        'store_selfie',
    ];

    protected function casts(): array
    {
        return [
            'mark_absent_without_punch' => 'boolean',
            'holiday_sandwich_enabled' => 'boolean',
            'store_selfie' => 'boolean',
        ];
    }

    public static function forCompany(int $companyId): self
    {
        return self::query()->firstOrCreate(
            ['company_id' => $companyId],
            [
                'grace_minutes' => 0,
                'mark_absent_without_punch' => true,
                'holiday_sandwich_enabled' => true,
                'store_selfie' => true,
            ],
        );
    }
}
