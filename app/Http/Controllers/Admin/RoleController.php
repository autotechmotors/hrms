<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\RoleRequest;
use App\Models\Employee;
use App\Models\Permission;
use App\Models\Role;
use App\Support\PermissionCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class RoleController extends Controller
{
    public function index(): View
    {
        $this->authorize('viewAny', Role::class);

        $roles = Role::query()->withCount('employees', 'users', 'permissions')->orderBy('name')->paginate(\App\Support\PageSize::resolve(request(), 20));

        return view('admin.roles.index', [
            'roles' => $roles,
            'canEdit' => request()->user()?->hasPermission('roles.edit') ?? false,
            'canDelete' => request()->user()?->hasPermission('roles.delete') ?? false,
            'stats' => [
                'total' => Role::query()->count(),
                'active' => Role::query()->where('is_active', true)->count(),
                'parent' => Role::query()->where('has_parent', true)->where('is_active', true)->count(),
                'child' => Role::query()->where('has_child', true)->where('is_active', true)->count(),
            ],
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', Role::class);

        return view('admin.roles.form', [
            'role' => null,
            'modules' => $this->permissionModules(),
        ]);
    }

    public function store(RoleRequest $request): RedirectResponse
    {
        $name = $request->string('name')->toString();
        $role = Role::query()->create([
            'name' => $name,
            'slug' => $this->uniqueSlug($name),
            'description' => $request->input('description'),
            'is_system' => false,
            'requires_mfa' => $request->boolean('requires_mfa'),
            'has_parent' => $request->boolean('has_parent'),
            'has_child' => $request->boolean('has_child'),
            'is_active' => $request->boolean('is_active'),
        ]);
        $role->permissions()->sync($request->input('permissions', []));

        return redirect()->route('roles.index')->with('success', 'Role saved.');
    }

    public function edit(Role $role): View
    {
        $this->authorize('update', $role);

        return view('admin.roles.form', [
            'role' => $role->load('permissions'),
            'modules' => $this->permissionModules(),
        ]);
    }

    /**
     * @return Collection<int, array{key: string, label: string, permissions: Collection<int, Permission>}>
     */
    protected function permissionModules(): Collection
    {
        $bySlug = Permission::query()->get()->keyBy('slug');

        return collect(PermissionCatalog::modules())
            ->map(function (array $module) use ($bySlug): array {
                $permissions = collect($module['actions'])
                    ->map(function (array $action) use ($bySlug) {
                        $permission = $bySlug->get($action['slug']);
                        if (! $permission) {
                            return null;
                        }
                        $permission->setAttribute('action_label', $action['name']);

                        return $permission;
                    })
                    ->filter()
                    ->values();

                return [
                    'key' => $module['key'],
                    'label' => $module['label'],
                    'description' => $module['description'] ?? null,
                    'permissions' => $permissions,
                ];
            })
            ->filter(fn (array $module): bool => $module['permissions']->isNotEmpty())
            ->values();
    }

    public function update(RoleRequest $request, Role $role): RedirectResponse
    {
        if ($role->slug === 'super-admin' && ! $request->user()->isSuperAdmin()) {
            return back()->with('error', 'Only a Super Admin can change the Super Admin role.');
        }

        $name = $request->string('name')->toString();
        $role->update([
            'name' => $name,
            'slug' => $role->is_system ? $role->slug : $this->uniqueSlug($name, $role->id),
            'description' => $request->input('description'),
            'requires_mfa' => $request->boolean('requires_mfa'),
            'has_parent' => $request->boolean('has_parent'),
            'has_child' => $request->boolean('has_child'),
            'is_active' => $role->slug === 'super-admin' ? true : $request->boolean('is_active'),
        ]);

        if ($role->slug !== 'super-admin') {
            $role->permissions()->sync($request->input('permissions', []));
        }

        return redirect()->route('roles.index')->with('success', 'Role updated.');
    }

    public function destroy(Request $request, Role $role): RedirectResponse
    {
        $this->authorize('delete', $role);

        if (in_array($role->slug, ['employee', 'super-admin'], true)) {
            return back()->with('error', 'The Employee and Super Admin roles cannot be deleted.');
        }

        $fallback = Role::query()->where('slug', 'employee')->first();
        if (! $fallback) {
            return back()->with('error', 'Default Employee role is missing. Create it before deleting this role.');
        }

        $moved = 0;
        DB::transaction(function () use ($role, $fallback, &$moved): void {
            $employeeIds = Employee::query()->where('role_id', $role->id)->pluck('id');
            Employee::query()->whereIn('id', $employeeIds)->update(['role_id' => $fallback->id]);

            $userIds = $role->users()->pluck('users.id');
            foreach ($userIds as $userId) {
                $role->users()->detach($userId);
                $already = DB::table('user_roles')
                    ->where('user_id', $userId)
                    ->where('role_id', $fallback->id)
                    ->exists();
                if (! $already) {
                    DB::table('user_roles')->insert([
                        'user_id' => $userId,
                        'role_id' => $fallback->id,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            $moved = $employeeIds->merge($userIds)->unique()->count();
            $role->permissions()->detach();
            $role->delete();
        });

        $message = $moved > 0
            ? 'Role deleted. '.$moved.' '.Str::plural('person', $moved).' moved to Employee.'
            : 'Role deleted.';

        return back()->with('success', $message);
    }

    protected function uniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name) ?: 'role';
        $slug = $base;
        $n = 2;
        while (Role::query()
            ->where('slug', $slug)
            ->when($ignoreId, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists()) {
            $slug = $base.'-'.$n;
            $n++;
        }

        return $slug;
    }
}
