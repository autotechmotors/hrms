<?php

namespace App\Models;

use App\Models\Concerns\AuditsChanges;
use App\Models\Concerns\BelongsToCompany;
use App\Services\AccessScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DepartmentAssignmentRule extends Model
{
    use AuditsChanges, BelongsToCompany;

    protected $fillable = [
        'company_id',
        'department_id',
        'prefix',
        'code_pattern',
        'priority',
        'is_active',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'priority' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return app(AccessScope::class)->applyToDepartments($query, $user);
    }

    public function patternLabel(): string
    {
        $prefix = trim((string) $this->prefix);
        $pattern = trim((string) $this->code_pattern);

        return $prefix !== '' ? "{$prefix} + {$pattern}" : $pattern;
    }

    public function exampleCode(): string
    {
        return strtoupper(trim((string) $this->prefix).trim((string) $this->code_pattern)).'001';
    }
}
