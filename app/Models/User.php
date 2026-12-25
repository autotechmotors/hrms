<?php

namespace App\Models;

use App\Models\Concerns\AuditsChanges;
use App\Models\Concerns\DecidesGatePasses;
use App\Notifications\ResetPasswordNotice;
use App\Services\AccessScope;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use AuditsChanges, DecidesGatePasses, HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
        'is_active',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'two_factor_confirmed_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'user_roles')->withTimestamps();
    }

    public function scopes(): HasMany
    {
        return $this->hasMany(UserScope::class);
    }

    public function employee(): HasOne
    {
        return $this->hasOne(Employee::class);
    }

    public function isSuperAdmin(): bool
    {
        return $this->hasRole('super-admin');
    }

    public function hasRole(string $slug): bool
    {
        $this->loadMissing('roles');

        return $this->roles->contains(fn (Role $role) => $role->slug === $slug);
    }

    public function hasPermission(string $slug): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        $this->loadMissing('roles.permissions');

        return $this->roles
            ->flatMap(fn (Role $role) => $role->permissions)
            ->contains(fn (Permission $permission) => $permission->slug === $slug);
    }

    /**
     * @param  list<string>  $slugs
     */
    public function hasAnyPermission(array $slugs): bool
    {
        foreach ($slugs as $slug) {
            if ($this->hasPermission($slug)) {
                return true;
            }
        }

        return false;
    }

    public function requiresMfa(): bool
    {
        $this->loadMissing('roles');

        return $this->roles->contains(fn (Role $role) => $role->requires_mfa);
    }

    public function hasStaffLogin(): bool
    {
        $this->loadMissing(['roles', 'employee']);

        if ($this->employee?->is_blocked) {
            return false;
        }

        if ($this->roles->contains(fn (Role $role) => $role->is_active)) {
            return true;
        }

        // Employee ID login: linked people can sign in even before a role is assigned.
        return $this->employee !== null;
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotice($token));
    }

    public function notificationActionUrl(array $data): string
    {
        $gatePassId = $data['gate_pass_id'] ?? null;
        if ($gatePassId) {
            return route('gate-passes.show', $gatePassId, false);
        }

        if (! empty($data['note_id'])) {
            return route('notes.index', ['note' => $data['note_id']], false);
        }

        return $data['action_url'] ?? route('notifications.index');
    }

    public function scopeVisibleTo(Builder $query, User $actor): Builder
    {
        if ($actor->isSuperAdmin()) {
            return $query;
        }

        $companyIds = app(AccessScope::class)->companyIds($actor);

        return $query
            ->whereDoesntHave('roles', fn (Builder $roles) => $roles->where('slug', 'super-admin'))
            ->where(function (Builder $inner) use ($actor, $companyIds): void {
                $inner->where('users.id', $actor->id)
                    ->orWhereHas('employee', fn (Builder $employee) => $employee->whereIn('company_id', $companyIds))
                    ->orWhereHas('scopes', fn (Builder $scopes) => $scopes
                        ->where('scope_type', 'company')
                        ->whereIn('scope_id', $companyIds));
            });
    }
}
