<?php

namespace App\Services\Employees;

use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeNote;
use App\Models\EmployeeNoteRecipient;
use App\Models\Role;
use App\Models\User;
use App\Notifications\EmployeeNoteNotice;
use App\Services\AccessScope;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EmployeeNoteService
{
    public function __construct(private readonly AccessScope $scope) {}

    public function canCompose(User $user, int $companyId): bool
    {
        if (! $user->hasPermission('employee_notes.create')) {
            return false;
        }

        return $this->downwardEmployees($user, $companyId)->isNotEmpty();
    }

    /**
     * @return array{view: bool, create: bool, edit: bool, delete: bool, readers: bool, manage: bool}
     */
    public function permissions(User $user): array
    {
        $manage = $user->hasPermission('employee_notes.manage');

        return [
            'view' => $user->hasPermission('employee_notes.view'),
            'create' => $user->hasPermission('employee_notes.create'),
            'edit' => $user->hasPermission('employee_notes.edit'),
            'delete' => $user->hasPermission('employee_notes.delete'),
            'readers' => $user->hasAnyPermission(['employee_notes.readers', 'employee_notes.manage']),
            'manage' => $manage,
        ];
    }

    /**
     * All active subordinate employees the sender is allowed to send notes to.
     *
     * @return Collection<int, Employee>
     */
    public function downwardEmployees(User $user, int $companyId): Collection
    {
        $user->loadMissing(['roles', 'employee.role']);

        $isBroadOwner = $user->isSuperAdmin()
            || $user->hasPermission('employee_notes.manage')
            || ($user->hasRole('hr-admin') && ! $user->employee)
            || ($user->employee && $user->employee->reporting_manager_id === null && $user->employee->isSupervisor());

        $query = Employee::query()
            ->where('company_id', $companyId)
            ->where('is_blocked', false)
            ->with(['department:id,name,code', 'role:id,name,slug', 'user.roles:id,name,slug']);

        if ($user->employee) {
            $query->whereKeyNot($user->employee->id);
        }

        if (! $isBroadOwner) {
            if (! $user->employee) {
                return collect();
            }
            $ids = $user->employee->managedEmployeeIds()
                ->map(fn ($id) => (int) $id)
                ->filter(fn ($id) => $id > 0)
                ->values()
                ->all();

            if ($ids === []) {
                return collect();
            }
            $query->whereIn('employees.id', $ids);
        }

        return $query->orderBy('employees.employee_code')->get([
            'employees.id',
            'employees.company_id',
            'employees.department_id',
            'employees.role_id',
            'employees.user_id',
            'employees.employee_code',
            'employees.first_name',
            'employees.middle_name',
            'employees.last_name',
        ]);
    }

    /**
     * Upward reporting ancestors plus company Owners / Directors / Super Admins who stay informed.
     *
     * @return Collection<int, User>
     */
    public function resolveOversightUsers(User $sender, int $companyId): Collection
    {
        $sender->loadMissing(['employee.user']);
        $users = collect();

        if ($sender->employee) {
            foreach ($sender->employee->ancestorChain() as $ancestor) {
                if ((int) $ancestor->company_id !== $companyId) {
                    continue;
                }
                if ($ancestor->user_id) {
                    $ancestorUser = User::query()
                        ->whereKey($ancestor->user_id)
                        ->where('is_active', true)
                        ->with(['roles:id,name,slug', 'employee:id,user_id,first_name,middle_name,last_name,role_id'])
                        ->first();
                    if ($ancestorUser) {
                        $users->put((int) $ancestorUser->id, $ancestorUser);
                    }
                }
            }
        }

        // Always include company Owners / Super Admins / Directors in the same company.
        $owners = User::query()
            ->where('is_active', true)
            ->whereHas('roles', fn ($q) => $q->whereIn('slug', ['super-admin', 'director']))
            ->with(['roles:id,name,slug', 'employee:id,user_id,company_id,first_name,middle_name,last_name,role_id'])
            ->get()
            ->filter(function (User $candidate) use ($companyId): bool {
                if ($candidate->isSuperAdmin()) {
                    return true;
                }

                return in_array($companyId, $this->scope->companyIds($candidate), true);
            });

        foreach ($owners as $owner) {
            $users->put((int) $owner->id, $owner);
        }

        $users->forget((int) $sender->id);

        return $users->values();
    }

    /**
     * @return array<string, mixed>
     */
    public function composeOptions(User $user, int $companyId): array
    {
        if (! $user->hasPermission('employee_notes.create')) {
            return [
                'can_compose' => false,
                'all_count' => 0,
                'departments' => collect(),
                'roles' => collect(),
                'employees' => collect(),
                'oversight' => collect(),
            ];
        }

        $downward = $this->downwardEmployees($user, $companyId);
        if ($downward->isEmpty()) {
            return [
                'can_compose' => false,
                'all_count' => 0,
                'departments' => collect(),
                'roles' => collect(),
                'employees' => collect(),
                'oversight' => collect(),
            ];
        }

        $departments = $downward
            ->filter(fn (Employee $emp) => $emp->department !== null)
            ->groupBy('department_id')
            ->map(function (Collection $group) {
                /** @var Department $dept */
                $dept = $group->first()->department;

                return [
                    'id' => (int) $dept->id,
                    'name' => (string) $dept->name,
                    'code' => (string) $dept->code,
                    'count' => $group->count(),
                ];
            })
            ->sortBy('name')
            ->values();

        $roles = collect();
        foreach ($downward as $emp) {
            $role = $this->effectiveRole($emp);
            if (! $role) {
                continue;
            }
            $rid = (int) $role->id;
            if (! $roles->has($rid)) {
                $roles->put($rid, [
                    'id' => $rid,
                    'name' => (string) $role->name,
                    'count' => 0,
                ]);
            }
            $current = $roles->get($rid);
            $current['count']++;
            $roles->put($rid, $current);
        }
        $roles = $roles->sortBy('name')->values();

        $employees = $downward->map(function (Employee $emp) {
            $role = $this->effectiveRole($emp);

            return [
                'id' => (int) $emp->id,
                'code' => (string) $emp->employee_code,
                'name' => (string) $emp->full_name,
                'department' => (string) ($emp->department?->name ?? '—'),
                'role' => (string) ($role?->name ?? '—'),
                'has_login' => $emp->user_id !== null,
            ];
        })->values();

        $oversight = $this->resolveOversightUsers($user, $companyId)->map(function (User $u) {
            $roleName = $u->employee?->role?->name ?: ($u->roles->first()?->name ?: 'Admin');
            $displayName = $u->employee?->full_name ?: $u->name;

            return [
                'id' => (int) $u->id,
                'name' => (string) $displayName,
                'role' => (string) $roleName,
            ];
        })->values();

        return [
            'can_compose' => true,
            'all_count' => $downward->count(),
            'departments' => $departments,
            'roles' => $roles,
            'employees' => $employees,
            'oversight' => $oversight,
        ];
    }

    /**
     * Validate targets against the sender's downward tree, create the note, save recipients, and send notifications.
     *
     * @param  array<string, mixed>  $data
     */
    public function send(User $sender, int $companyId, array $data): EmployeeNote
    {
        $downward = $this->downwardEmployees($sender, $companyId);
        abort_if($downward->isEmpty(), 403, 'Only supervisors or department heads with assigned employees can send notes.');

        $targetType = (string) ($data['target_type'] ?? EmployeeNote::TARGET_ALL_TEAM);
        $allowedDeptIds = $downward->pluck('department_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        $allowedRoleIds = $downward->map(fn (Employee $emp) => $this->effectiveRole($emp)?->id)
            ->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        $allowedEmpIds = $downward->pluck('id')->map(fn ($id) => (int) $id)->all();

        $deptIds = [];
        $roleIds = [];
        $empIds = [];

        if ($targetType === EmployeeNote::TARGET_DEPARTMENT) {
            $deptIds = collect((array) ($data['department_ids'] ?? []))
                ->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();
            if ($deptIds === []) {
                throw ValidationException::withMessages(['department_ids' => 'Choose at least one department under you.']);
            }
            if (array_diff($deptIds, $allowedDeptIds) !== []) {
                throw ValidationException::withMessages(['department_ids' => 'You can only send notes to departments assigned under you.']);
            }
            $targets = $downward->filter(fn (Employee $emp) => in_array((int) $emp->department_id, $deptIds, true))->values();
            $deptNames = $targets->pluck('department.name')->filter()->unique()->values()->implode(', ');
            $targetSummary = 'Department: '.$deptNames.' ('.$targets->count().')';
        } elseif ($targetType === EmployeeNote::TARGET_ROLE) {
            $roleIds = collect((array) ($data['role_ids'] ?? []))
                ->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();
            if ($roleIds === []) {
                throw ValidationException::withMessages(['role_ids' => 'Choose at least one role under you.']);
            }
            if (array_diff($roleIds, $allowedRoleIds) !== []) {
                throw ValidationException::withMessages(['role_ids' => 'You can only send notes to roles assigned under you.']);
            }
            $targets = $downward->filter(function (Employee $emp) use ($roleIds): bool {
                $rid = $this->effectiveRole($emp)?->id;

                return $rid !== null && in_array((int) $rid, $roleIds, true);
            })->values();
            $roleNames = $targets->map(fn (Employee $emp) => $this->effectiveRole($emp)?->name)->filter()->unique()->values()->implode(', ');
            $targetSummary = 'Role: '.$roleNames.' ('.$targets->count().')';
        } elseif ($targetType === EmployeeNote::TARGET_EMPLOYEE) {
            $empIds = collect((array) ($data['employee_ids'] ?? []))
                ->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();
            if ($empIds === []) {
                throw ValidationException::withMessages(['employee_ids' => 'Choose at least one employee assigned under you.']);
            }
            if (array_diff($empIds, $allowedEmpIds) !== []) {
                throw ValidationException::withMessages(['employee_ids' => 'You can only send notes to employees assigned under you.']);
            }
            $targets = $downward->filter(fn (Employee $emp) => in_array((int) $emp->id, $empIds, true))->values();
            $targetSummary = $targets->count() === 1
                ? $targets->first()->full_name.' ('.$targets->first()->employee_code.')'
                : $targets->count().' selected employees';
        } else {
            $targetType = EmployeeNote::TARGET_ALL_TEAM;
            $targets = $downward->values();
            $targetSummary = 'All team ('.$targets->count().')';
        }

        if ($targets->isEmpty()) {
            throw ValidationException::withMessages(['target_type' => 'No active employees matched this selection inside your reporting tree.']);
        }

        $oversightUsers = $this->resolveOversightUsers($sender, $companyId);
        $targetUserIds = $targets->pluck('user_id')->filter()->map(fn ($id) => (int) $id)->unique()->all();

        $activeTargetUsers = $targetUserIds !== []
            ? User::query()->whereIn('id', $targetUserIds)->where('is_active', true)->pluck('id')->map(fn ($id) => (int) $id)->all()
            : [];
        $activeTargetUserSet = array_flip($activeTargetUsers);

        $recipientRows = [];
        $notifPayloads = [];
        $seenUserIds = [];

        return DB::transaction(function () use (
            $sender,
            $companyId,
            $data,
            $targetType,
            $targetSummary,
            $deptIds,
            $roleIds,
            $empIds,
            $targets,
            $oversightUsers,
            $activeTargetUserSet,
            &$recipientRows,
            &$notifPayloads,
            &$seenUserIds,
        ): EmployeeNote {
            $note = EmployeeNote::query()->create([
                'company_id' => $companyId,
                'sender_user_id' => $sender->id,
                'sender_employee_id' => $sender->employee?->id,
                'title' => trim((string) $data['title']),
                'body' => trim((string) $data['body']),
                'priority' => (string) ($data['priority'] ?? EmployeeNote::PRIORITY_IMPORTANT),
                'target_type' => $targetType,
                'target_summary' => $targetSummary,
                'target_meta' => [
                    'department_ids' => $deptIds,
                    'role_ids' => $roleIds,
                    'employee_ids' => $empIds,
                    'target_count' => $targets->count(),
                    'oversight_count' => $oversightUsers->count(),
                ],
                'is_pinned' => (bool) ($data['is_pinned'] ?? false),
            ]);

            $now = now();
            $targetPayload = json_encode(EmployeeNoteNotice::payload($note, EmployeeNoteRecipient::KIND_TARGET), JSON_UNESCAPED_UNICODE);
            $oversightPayload = json_encode(EmployeeNoteNotice::payload($note, EmployeeNoteRecipient::KIND_OVERSIGHT), JSON_UNESCAPED_UNICODE);

            foreach ($targets as $emp) {
                $uid = (int) ($emp->user_id ?? 0);
                if ($uid <= 0 || ! isset($activeTargetUserSet[$uid]) || isset($seenUserIds[$uid]) || $uid === (int) $sender->id) {
                    continue;
                }
                $seenUserIds[$uid] = true;
                $recipientRows[] = [
                    'employee_note_id' => $note->id,
                    'user_id' => $uid,
                    'employee_id' => $emp->id,
                    'recipient_kind' => EmployeeNoteRecipient::KIND_TARGET,
                    'read_at' => null,
                    'acknowledged_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $notifPayloads[] = [
                    'id' => (string) Str::uuid(),
                    'type' => EmployeeNoteNotice::class,
                    'notifiable_type' => User::class,
                    'notifiable_id' => $uid,
                    'data' => $targetPayload,
                    'read_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach ($oversightUsers as $supervisorUser) {
                $uid = (int) $supervisorUser->id;
                if ($uid <= 0 || isset($seenUserIds[$uid]) || $uid === (int) $sender->id) {
                    continue;
                }
                $seenUserIds[$uid] = true;
                $recipientRows[] = [
                    'employee_note_id' => $note->id,
                    'user_id' => $uid,
                    'employee_id' => $supervisorUser->employee?->id,
                    'recipient_kind' => EmployeeNoteRecipient::KIND_OVERSIGHT,
                    'read_at' => null,
                    'acknowledged_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $notifPayloads[] = [
                    'id' => (string) Str::uuid(),
                    'type' => EmployeeNoteNotice::class,
                    'notifiable_type' => User::class,
                    'notifiable_id' => $uid,
                    'data' => $oversightPayload,
                    'read_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($recipientRows, 250) as $chunk) {
                EmployeeNoteRecipient::query()->insert($chunk);
            }
            foreach (array_chunk($notifPayloads, 250) as $chunk) {
                DB::table('notifications')->insert($chunk);
            }

            return $note->fresh(['senderUser.roles', 'senderEmployee.role', 'senderEmployee.department']);
        });
    }

    public function canViewNote(User $user, int $companyId, EmployeeNote $note): bool
    {
        if ((int) $note->company_id !== $companyId) {
            return false;
        }
        if ($user->isSuperAdmin() || $user->hasPermission('employee_notes.manage')) {
            return true;
        }
        if ((int) $note->sender_user_id === (int) $user->id) {
            return $user->hasAnyPermission(['employee_notes.view', 'employee_notes.create', 'employee_notes.edit', 'employee_notes.delete']);
        }
        if (! $user->hasPermission('employee_notes.view')) {
            return false;
        }

        return EmployeeNoteRecipient::query()
            ->where('employee_note_id', $note->id)
            ->where('user_id', $user->id)
            ->exists();
    }

    public function canEditNote(User $user, int $companyId, EmployeeNote $note): bool
    {
        if ((int) $note->company_id !== $companyId) {
            return false;
        }
        if (! $user->hasPermission('employee_notes.edit')) {
            return false;
        }

        return $user->isSuperAdmin()
            || $user->hasPermission('employee_notes.manage')
            || (int) $note->sender_user_id === (int) $user->id;
    }

    public function canDeleteNote(User $user, int $companyId, EmployeeNote $note): bool
    {
        if ((int) $note->company_id !== $companyId) {
            return false;
        }
        if (! $user->hasPermission('employee_notes.delete')) {
            return false;
        }

        return $user->isSuperAdmin()
            || $user->hasPermission('employee_notes.manage')
            || (int) $note->sender_user_id === (int) $user->id;
    }

    public function canViewReaders(User $user, int $companyId, EmployeeNote $note): bool
    {
        if (! $user->hasAnyPermission(['employee_notes.readers', 'employee_notes.manage'])) {
            return false;
        }

        return $this->canViewNote($user, $companyId, $note);
    }

    public function feed(User $user, int $companyId, array $filters): LengthAwarePaginator
    {
        $perms = $this->permissions($user);
        $allowedTabs = [];
        if ($perms['view']) {
            $allowedTabs = ['inbox', 'unread', 'pinned'];
        }
        if ($perms['create'] || $perms['edit'] || $perms['delete'] || $perms['manage']) {
            $allowedTabs[] = 'sent';
        }
        if ($perms['manage']) {
            $allowedTabs[] = 'all';
        }
        if ($allowedTabs === []) {
            $allowedTabs = ['sent'];
        }

        $requestedTab = (string) ($filters['tab'] ?? '');
        $tab = in_array($requestedTab, $allowedTabs, true)
            ? $requestedTab
            : ($perms['view'] ? 'inbox' : $allowedTabs[0]);

        $priority = (string) ($filters['priority'] ?? '');
        $search = trim((string) ($filters['q'] ?? ''));

        $query = EmployeeNote::query()
            ->where('company_id', $companyId)
            ->with([
                'senderUser.roles',
                'senderEmployee.role',
                'senderEmployee.department',
                'recipients' => fn ($q) => $q->where('user_id', $user->id),
            ])
            ->withCount([
                'recipients as target_recipients_count' => fn ($q) => $q->where('recipient_kind', EmployeeNoteRecipient::KIND_TARGET),
                'recipients as oversight_recipients_count' => fn ($q) => $q->where('recipient_kind', EmployeeNoteRecipient::KIND_OVERSIGHT),
                'recipients as read_recipients_count' => fn ($q) => $q->whereNotNull('read_at'),
                'recipients as ack_recipients_count' => fn ($q) => $q->whereNotNull('acknowledged_at'),
            ]);

        if ($tab === 'all' && $perms['manage']) {
            // Manage All sees every company note.
        } elseif ($tab === 'sent') {
            $query->where('sender_user_id', $user->id);
        } elseif (! $perms['view']) {
            $query->where('sender_user_id', $user->id);
        } elseif ($tab === 'unread') {
            $query->whereHas('recipients', fn ($q) => $q->where('user_id', $user->id)->whereNull('read_at'));
        } elseif ($tab === 'pinned') {
            $query->where('is_pinned', true)
                ->where(function ($inner) use ($user): void {
                    $inner->where('sender_user_id', $user->id)
                        ->orWhereHas('recipients', fn ($q) => $q->where('user_id', $user->id));
                });
        } else {
            // Inbox: direct notes + upward team oversight notes.
            $query->whereHas('recipients', fn ($q) => $q->where('user_id', $user->id));
        }

        if (in_array($priority, [EmployeeNote::PRIORITY_NORMAL, EmployeeNote::PRIORITY_IMPORTANT, EmployeeNote::PRIORITY_URGENT], true)) {
            $query->where('priority', $priority);
        }

        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(function ($inner) use ($like): void {
                $inner->where('title', 'like', $like)
                    ->orWhere('body', 'like', $like)
                    ->orWhere('target_summary', 'like', $like)
                    ->orWhereHas('senderEmployee', fn ($emp) => $emp->search(trim($like, '%')))
                    ->orWhereHas('senderUser', fn ($u) => $u->where('name', 'like', $like));
            });
        }

        return $query
            ->orderByDesc('is_pinned')
            ->orderByDesc('id')
            ->paginate(12)
            ->withQueryString();
    }

    /**
     * @return array{unread: int, received: int, sent: int, team_size: int}
     */
    public function stats(User $user, int $companyId): array
    {
        return [
            'unread' => EmployeeNoteRecipient::query()
                ->where('user_id', $user->id)
                ->whereNull('read_at')
                ->whereHas('note', fn ($q) => $q->where('company_id', $companyId))
                ->count(),
            'received' => EmployeeNoteRecipient::query()
                ->where('user_id', $user->id)
                ->whereHas('note', fn ($q) => $q->where('company_id', $companyId))
                ->count(),
            'sent' => EmployeeNote::query()
                ->where('company_id', $companyId)
                ->where('sender_user_id', $user->id)
                ->count(),
            'team_size' => $this->downwardEmployees($user, $companyId)->count(),
        ];
    }

    public function markRead(User $user, EmployeeNote $note): ?EmployeeNoteRecipient
    {
        $row = EmployeeNoteRecipient::query()
            ->where('employee_note_id', $note->id)
            ->where('user_id', $user->id)
            ->first();

        if ($row && $row->read_at === null) {
            $row->update(['read_at' => now()]);
        }

        $this->markDatabaseNotificationRead($user, $note->id);

        return $row;
    }

    public function acknowledge(User $user, EmployeeNote $note): ?EmployeeNoteRecipient
    {
        $row = EmployeeNoteRecipient::query()
            ->where('employee_note_id', $note->id)
            ->where('user_id', $user->id)
            ->first();

        if ($row) {
            $now = now();
            $row->update([
                'read_at' => $row->read_at ?? $now,
                'acknowledged_at' => $row->acknowledged_at ?? $now,
            ]);
        }

        $this->markDatabaseNotificationRead($user, $note->id);

        return $row;
    }

    private function markDatabaseNotificationRead(User $user, int $noteId): void
    {
        $user->unreadNotifications()
            ->where('type', EmployeeNoteNotice::class)
            ->get()
            ->each(function ($notification) use ($noteId): void {
                if ((int) ($notification->data['note_id'] ?? 0) === $noteId) {
                    $notification->markAsRead();
                }
            });
    }

    private function effectiveRole(Employee $employee): ?Role
    {
        if ($employee->role) {
            return $employee->role;
        }

        return $employee->user?->roles?->first();
    }
}
