<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EmployeeNote extends Model
{
    public const PRIORITY_NORMAL = 'normal';

    public const PRIORITY_IMPORTANT = 'important';

    public const PRIORITY_URGENT = 'urgent';

    public const TARGET_ALL_TEAM = 'all_team';

    public const TARGET_DEPARTMENT = 'department';

    public const TARGET_ROLE = 'role';

    public const TARGET_EMPLOYEE = 'employee';

    protected $fillable = [
        'company_id',
        'sender_user_id',
        'sender_employee_id',
        'title',
        'body',
        'priority',
        'target_type',
        'target_summary',
        'target_meta',
        'is_pinned',
    ];

    protected function casts(): array
    {
        return [
            'target_meta' => 'array',
            'is_pinned' => 'boolean',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function senderUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_user_id');
    }

    public function senderEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'sender_employee_id');
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(EmployeeNoteRecipient::class, 'employee_note_id');
    }
}
