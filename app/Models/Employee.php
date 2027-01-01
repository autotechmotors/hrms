<?php

namespace App\Models;

use App\Models\Concerns\AuditsChanges;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasReportingTree;
use App\Services\AccessScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Crypt;

class Employee extends Model
{
    use AuditsChanges, BelongsToCompany, HasReportingTree;

    protected $fillable = [
        'company_id',
        'department_id',
        'department_manually_assigned',
        'employee_type_id',
        'employment_status_id',
        'role_id',
        'reporting_manager_id',
        'user_id',
        'generated_password',
        'employee_code',
        'first_name',
        'middle_name',
        'last_name',
        'email',
        'phone',
        'alternate_phone',
        'date_of_birth',
        'gender',
        'address',
        'city',
        'state',
        'postal_code',
        'photograph_path',
        'joining_date',
        'confirmation_date',
        'probation_days',
        'notice_period_days',
        'salary_type',
        'is_blocked',
        'block_inactive_days',
        'in_suspended',
        'in_opened_at',
        'out_door_closed',
        'out_door_forced',
        'out_lock_enforced',
    ];

    public const SALARY_HOURS = 'hours';

    public const SALARY_PIECE = 'piece';

    protected function casts(): array
    {
        return [
            'department_manually_assigned' => 'boolean',
            'date_of_birth' => 'date',
            'joining_date' => 'date',
            'confirmation_date' => 'date',
            'is_blocked' => 'boolean',
            'block_inactive_days' => 'integer',
            'in_suspended' => 'boolean',
            'in_opened_at' => 'datetime',
            'out_door_closed' => 'boolean',
            'out_door_forced' => 'boolean',
            'out_lock_enforced' => 'boolean',
        ];
    }

    protected function generatedPassword(): Attribute
    {
        return Attribute::make(
            get: function (?string $value): ?string {
                if (! filled($value)) {
                    return null;
                }

                try {
                    return Crypt::decryptString($value);
                } catch (\Throwable) {
                    return $this->isEncryptedPayload($value) ? null : $value;
                }
            },
            set: function (?string $value): ?string {
                if (! filled($value)) {
                    return null;
                }

                try {
                    Crypt::decryptString($value);

                    return $value;
                } catch (\Throwable) {
                    return Crypt::encryptString($value);
                }
            },
        );
    }

    protected function isEncryptedPayload(string $value): bool
    {
        $decoded = json_decode(base64_decode($value, true) ?: '', true);

        return is_array($decoded) && isset($decoded['iv'], $decoded['value'], $decoded['mac']);
    }

    public static function generatePlainPassword(string $name, string $employeeId): string
    {
        $firstName = strtolower((string) preg_replace('/[^a-z]/i', '', explode(' ', trim($name))[0] ?? ''));
        $digits = preg_replace('/\D/', '', $employeeId) ?: '0';
        $digits = str_pad($digits, 3, '0', STR_PAD_LEFT);
        $namePart = $firstName !== '' ? $firstName : 'user';

        foreach ([3, 2] as $idLen) {
            $idPart = substr($digits, -$idLen);
            $total = strlen($namePart) + $idLen;
            if ($total >= 6 && $total <= 8) {
                return $namePart.$idPart;
            }
        }

        if (strlen($namePart) < 4) {
            $need = 6 - strlen($namePart);

            return $namePart.str_pad(substr($digits, -$need), $need, '0', STR_PAD_LEFT);
        }

        $idPart = substr($digits, -2);

        return substr($namePart, 0, 8 - strlen($idPart)).$idPart;
    }

    public function loginCopyText(): string
    {
        $lines = ['Employee ID: '.$this->employee_code];

        if (filled($this->generated_password)) {
            $lines[] = 'Password: '.$this->generated_password;
        }

        return implode("\n", $lines);
    }

    public function isHoursSalary(): bool
    {
        return $this->salary_type === self::SALARY_HOURS;
    }

    public function isPieceSalary(): bool
    {
        return $this->salary_type === self::SALARY_PIECE;
    }

    public function salaryTypeLabel(): string
    {
        return match ($this->salary_type) {
            self::SALARY_HOURS => 'Hours based',
            self::SALARY_PIECE => 'Piece based',
            default => 'Not set',
        };
    }

    public function getFullNameAttribute(): string
    {
        return trim(implode(' ', array_filter([
            $this->first_name,
            $this->middle_name,
            $this->last_name,
        ])));
    }

    public function credentials(): HasMany
    {
        return $this->hasMany(EmployeeCredential::class);
    }

    public function punches(): HasMany
    {
        return $this->hasMany(AttendancePunch::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function workHour(): HasOne
    {
        return $this->hasOne(EmployeeWorkHour::class);
    }

    public function shiftSpans(): HasMany
    {
        return $this->hasMany(EmployeeShiftSpan::class);
    }

    public function salaries(): HasMany
    {
        return $this->hasMany(EmployeeSalary::class);
    }

    public function rents(): HasMany
    {
        return $this->hasMany(EmployeeRent::class);
    }

    public function advances(): HasMany
    {
        return $this->hasMany(Advance::class);
    }

    public function latestAdvance(): HasOne
    {
        return $this->hasOne(Advance::class)->latestOfMany('id');
    }

    public function currentSalary(): HasOne
    {
        return $this->hasOne(EmployeeSalary::class)->ofMany(
            ['effective_from' => 'max', 'id' => 'max'],
            fn (Builder $query) => $query->where('effective_from', '<=', now()->toDateString())
        );
    }

    public function currentRent(): HasOne
    {
        return $this->hasOne(EmployeeRent::class)->ofMany(
            ['effective_from' => 'max', 'id' => 'max'],
            fn (Builder $query) => $query->where('effective_month', '<=', now('Asia/Kolkata')->format('Y-m'))
        );
    }

    public function employeeType(): BelongsTo
    {
        return $this->belongsTo(EmployeeType::class);
    }

    public function employmentStatus(): BelongsTo
    {
        return $this->belongsTo(EmploymentStatus::class);
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reporting_manager_id');
    }

    public function directReports(): HasMany
    {
        return $this->hasMany(self::class, 'reporting_manager_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function needsReportingManager(): bool
    {
        $this->loadMissing(['role', 'user.roles']);

        if ($this->role?->requiresReportingManager()) {
            return true;
        }

        return (bool) $this->user?->roles->contains(
            fn (Role $role) => $role->requiresReportingManager()
        );
    }

    public function canBeReportingManager(): bool
    {
        $this->loadMissing(['role', 'user.roles']);

        if ($this->role?->appearsInManagerList()) {
            return true;
        }

        return (bool) $this->user?->roles->contains(
            fn (Role $role) => $role->appearsInManagerList()
        );
    }

    public function isParentCandidate(): bool
    {
        if ($this->canBeReportingManager()) {
            return true;
        }

        return $this->directReports()->exists();
    }

    public function scopeCanManagePeople(Builder $query): Builder
    {
        return $query->where(function (Builder $inner): void {
            $inner->whereHas(
                'role',
                fn (Builder $roles) => $roles->where('has_child', true)->where('is_active', true)
            )->orWhereHas(
                'user.roles',
                fn (Builder $roles) => $roles->where('has_child', true)->where('is_active', true)
            );
        });
    }

    /**
     * People who may appear in the Parent select: child-capable role, or already
     * a parent in the reporting tree (legacy rows that never got role_id).
     */
    public function scopeParentCandidates(Builder $query): Builder
    {
        return $query->where(function (Builder $inner): void {
            $inner->canManagePeople()->orWhereHas('directReports');
        });
    }

    public function documents(): HasMany
    {
        return $this->hasMany(EmployeeDocument::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(EmploymentEvent::class);
    }

    public function exits(): HasMany
    {
        return $this->hasMany(EmployeeExit::class);
    }

    public function latestExit(): HasOne
    {
        return $this->hasOne(EmployeeExit::class)->latestOfMany();
    }

    public function bankAccounts(): HasMany
    {
        return $this->hasMany(EmployeeBankAccount::class);
    }

    public function activeBankAccount(): HasOne
    {
        return $this->hasOne(EmployeeBankAccount::class)->where('is_active', true);
    }

    public function customValues(): HasMany
    {
        return $this->hasMany(EmployeeCustomFieldValue::class);
    }

    public function gatePasses(): HasMany
    {
        return $this->hasMany(GatePass::class);
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return app(AccessScope::class)->applyToEmployees($query, $user);
    }

    /**
     * Match employee code, email, phone, or multi-word full names across first/middle/last name.
     */
    public function scopeSearch(Builder $query, string $term): Builder
    {
        $clean = trim((string) preg_replace('/\s+/', ' ', $term));
        if ($clean === '') {
            return $query;
        }

        $tokens = array_values(array_filter(explode(' ', $clean), fn (string $word) => $word !== ''));
        $fullLike = '%'.$clean.'%';

        return $query->where(function (Builder $outer) use ($fullLike, $tokens): void {
            $outer->where('employee_code', 'like', $fullLike)
                ->orWhere('email', 'like', $fullLike)
                ->orWhere('phone', 'like', $fullLike)
                ->orWhere('alternate_phone', 'like', $fullLike)
                ->orWhere(function (Builder $wordMatch) use ($tokens): void {
                    foreach ($tokens as $token) {
                        $part = '%'.$token.'%';
                        $wordMatch->where(function (Builder $word) use ($part): void {
                            $word->where('first_name', 'like', $part)
                                ->orWhere('middle_name', 'like', $part)
                                ->orWhere('last_name', 'like', $part)
                                ->orWhere('employee_code', 'like', $part)
                                ->orWhere('email', 'like', $part);
                        });
                    }
                });
        });
    }

    /**
     * Mask an employee code or password for list display while keeping the last 3 characters visible (****xyz).
     */
    public static function maskCredential(?string $value): string
    {
        $text = trim((string) $value);
        if ($text === '') {
            return '';
        }

        $tail = mb_strlen($text) <= 3 ? $text : mb_substr($text, -3);

        return '****'.$tail;
    }
}
