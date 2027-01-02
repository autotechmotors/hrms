<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\User;
use App\Services\AccessScope;
use App\Support\PageSize;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AuditLogController extends Controller
{
    public function index(Request $request, AccessScope $scope): View|JsonResponse
    {
        $user = $request->user();
        abort_unless($user->hasPermission('audit_logs.view'), 403);
        $companies = $user->isSuperAdmin() ? null : $scope->companyIds($user);
        $companyScope = fn ($q) => $q->when($companies !== null, fn ($q) => $q->whereIn('company_id', $companies));
        $people = $companyScope(Employee::query());
        $fields = ['id', 'user_id', 'employee_code', 'first_name', 'middle_name', 'last_name'];

        if ($request->boolean('lookup')) {
            $request->validate(['term' => 'nullable|string|max:80', 'page' => 'sometimes|integer|min:1']);
            $options = $people->search(trim((string) $request->input('term')))
                ->orderBy('employee_code')->orderBy('id')->simplePaginate(25, $fields);

            return response()->json([
                'results' => $options->getCollection()->map(fn ($person) => [
                    'id' => $person->id, 'text' => $person->employee_code.' · '.$person->full_name,
                ]),
                'pagination' => ['more' => $options->hasMorePages()],
            ]);
        }

        $data = $request->validate([
            'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d',
            'employee' => 'nullable|integer|min:1', 'role' => 'nullable|in:any,actor,subject',
            'event' => 'nullable|string|max:40', 'area' => 'nullable|string|max:100|regex:/^[a-zA-Z0-9-]+$/',
            'q' => 'nullable|string|max:100', 'page' => 'sometimes|integer|min:1',
            'per_page' => 'nullable|in:12,24,48,96,all',
        ]);
        $from = $data['from'] ?? $data['to'] ?? today()->toDateString();
        $to = $data['to'] ?? today()->toDateString();
        if ($from > $to) {
            throw ValidationException::withMessages(['to' => 'End date must be on or after start date.']);
        }

        $query = $companyScope(AuditLog::query())
            ->where('created_at', '>=', $from.' 00:00:00')
            ->where('created_at', '<', Carbon::parse($to)->addDay()->toDateString().' 00:00:00');
        $selected = null;
        if (! empty($data['employee'])) {
            $selected = (clone $people)->findOrFail($data['employee'], $fields);
            $role = $data['role'] ?? 'any';
            $query->where(function ($q) use ($selected, $role) {
                if ($role !== 'subject') {
                    $q->where('user_id', $selected->user_id ?: 0);
                }
                if ($role !== 'actor') {
                    $q->orWhere('employee_id', $selected->id)
                        ->orWhere(fn ($e) => $e->where('auditable_type', Employee::class)->where('auditable_id', $selected->id));
                    if ($selected->user_id) {
                        $q->orWhere(fn ($e) => $e->where('auditable_type', User::class)->where('auditable_id', $selected->user_id));
                    }
                }
            });
        }
        if ($request->filled('event')) {
            $query->where('event', $data['event']);
        }
        if ($request->filled('area')) {
            $area = $data['area'];
            $query->where(fn ($q) => $q->where('route_name', $area)->orWhere('route_name', 'like', $area.'.%'));
        }
        if ($request->filled('q')) {
            $term = trim($data['q']);
            $like = '%'.$term.'%';
            $matches = (clone $people)->search($term);
            $query->where(function ($q) use ($matches, $like, $term) {
                $q->where('event', 'like', $like)->orWhere('ip_address', 'like', $like)
                    ->orWhere('route_name', 'like', '%'.str_replace(' ', '-', $term).'%')
                    ->orWhere('auditable_type', 'like', '%'.str_replace(' ', '', $term).'%')
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $like))
                    ->orWhereIn('user_id', (clone $matches)->select('user_id'))
                    ->orWhereIn('employee_id', (clone $matches)->select('id'))
                    ->orWhere(fn ($e) => $e->where('auditable_type', Employee::class)->whereIn('auditable_id', (clone $matches)->select('id')));
                if (ctype_digit($term)) {
                    $q->orWhere('auditable_id', $term);
                }
            });
        }
        $loadPerson = fn ($q) => $companyScope($q)->select($fields);
        $logs = $query->with(['user:id,name', 'company:id,name', 'employee' => $loadPerson, 'user.employee' => $loadPerson])
            ->latest()->orderByDesc('id')->paginate(min(96, PageSize::resolve($request, 24)))
            ->appends(['from' => $from, 'to' => $to] + $request->except('page', 'partial'))->onEachSide(1);

        $events = [
            'viewed' => 'Page viewed', 'action' => 'Action', 'created' => 'Created', 'updated' => 'Updated',
            'deleted' => 'Deleted', 'downloaded' => 'Downloaded', 'login_succeeded' => 'Signed in',
            'login_failed' => 'Sign-in failed', 'mfa_failed' => 'MFA failed', 'logout' => 'Signed out',
        ];
        if ($request->boolean('partial')) {
            return view('admin.audit._list', compact('logs', 'events', 'from', 'to'));
        }

        $areas = collect(app('router')->getRoutes()->getRoutesByName())
            ->filter(fn ($route) => in_array('auth', $route->middleware(), true))
            ->keys()->map(fn ($name) => Str::before($name, '.'))->push('login', 'two-factor')
            ->reject(fn ($area) => $area === 'audit-logs')->unique()->sort()->values();

        return view('admin.audit.index', compact('logs', 'events', 'areas', 'selected', 'from', 'to'));
    }
}
