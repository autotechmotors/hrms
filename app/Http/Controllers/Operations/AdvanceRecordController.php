<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\UsesWorkspace;
use App\Models\Advance;
use App\Models\AdvanceRecovery;
use App\Models\Employee;
use App\Models\SalarySheetLine;
use App\Services\Operations\AdvanceRecoveryService;
use App\Support\AdvancePayBasis;
use App\Support\PayAccess;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AdvanceRecordController extends Controller
{
    use UsesWorkspace;

    public function __construct(private readonly AdvanceRecoveryService $recoveries) {}

    public function index(Request $request): View
    {
        $this->authorizeAny('advances.view', 'advances.decide', 'advances.manage', 'salary.manage');
        $peopleIds = $this->recordEmployeeIds($request);
        $partial = $request->ajax() || $request->boolean('partial');

        $query = Employee::query()
            ->whereIn('id', $peopleIds ?: [0])
            ->whereHas('advances')
            ->with([
                'department',
                'currentSalary',
                'latestAdvance.author:id,name',
                'latestAdvance.author.employee:id,user_id,employee_code',
                'latestAdvance.decider:id,name',
                'latestAdvance.decider.employee:id,user_id,employee_code',
            ])
            ->withCount([
                'advances as pending_count' => fn ($q) => $q->where('status', 'pending'),
                'advances as approved_count' => fn ($q) => $q->whereIn('status', ['active', 'completed', 'closed']),
                'advances as recovered_count' => fn ($q) => $q->where('status', 'completed'),
            ])
            ->withSum(['advances as taken_amount' => fn ($q) => $q->whereIn('status', ['active', 'completed', 'closed'])], 'amount')
            ->withSum(['advances as open_balance' => fn ($q) => $q->where('status', 'active')], 'balance')
            ->orderBy('employee_code');

        if ($search = trim((string) $request->input('q', ''))) {
            $query->search($search);
        }

        $people = $query->paginate(\App\Support\PageSize::resolve($request, 20))->withQueryString();
        $stats = $this->stats($peopleIds);
        $months = $this->monthTotals($peopleIds);

        return view($partial ? 'operations.advances._records' : 'operations.advances.records', [
            'people' => $people,
            'stats' => $stats,
            'months' => $months,
            'filters' => ['q' => trim((string) $request->input('q', ''))],
        ]);
    }

    public function show(Request $request, Employee $employee): View
    {
        $this->authorizeAny('advances.view', 'advances.decide', 'advances.manage', 'salary.manage');
        abort_unless(in_array((int) $employee->id, $this->recordEmployeeIds($request), true), 404);

        $employee->load(['department', 'currentSalary']);
        $history = $this->recoveries->historyFor($employee);
        $pieceNet = null;
        if ($employee->isPieceSalary()) {
            $line = SalarySheetLine::query()
                ->where('employee_id', $employee->id)
                ->whereHas('sheet', fn ($query) => $query->whereIn('status', ['pending', 'approved']))
                ->latest('id')
                ->first(['net']);
            $pieceNet = $line ? (float) $line->net : null;
        }

        $months = AdvanceRecovery::query()
            ->where('employee_id', $employee->id)
            ->where('status', 'posted')
            ->with('sheet')
            ->get()
            ->groupBy(fn (AdvanceRecovery $row) => optional($row->sheet?->ends_on)->format('Y-m') ?: optional($row->posted_at)->format('Y-m'))
            ->map(fn ($rows, $month) => [
                'month' => $month,
                'amount' => round((float) $rows->sum('amount'), 2),
                'count' => $rows->count(),
            ])
            ->sortKeysDesc()
            ->values();

        return view('operations.advances.record-show', [
            'employee' => $employee,
            'history' => $history,
            'basis' => AdvancePayBasis::for($employee, $pieceNet),
            'months' => $months,
            'isSuperAdmin' => $request->user()->isSuperAdmin(),
            'advances' => Advance::query()
                ->where('employee_id', $employee->id)
                ->with([
                    'author:id,name',
                    'author.employee:id,user_id,employee_code',
                    'decider:id,name',
                    'decider.employee:id,user_id,employee_code',
                    'recoveries.sheet',
                ])
                ->latest('id')
                ->get(),
        ]);
    }

    /**
     * @return list<int>
     */
    private function recordEmployeeIds(Request $request): array
    {
        $user = $request->user();
        if (PayAccess::staffLogin($user) && ! $user->hasAnyPermission(['advances.manage', 'advances.decide', 'salary.manage'])) {
            $own = PayAccess::ownEmployeeId($user);

            return $own ? [$own] : [];
        }

        return Employee::query()
            ->visibleTo($user)
            ->where('company_id', $this->companyId())
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * @param  list<int>  $peopleIds
     * @return array{pending: int, approved: int, recovered: float, remaining: float, people: int}
     */
    private function stats(array $peopleIds): array
    {
        $base = Advance::query()->whereIn('employee_id', $peopleIds ?: [0]);

        return [
            'people' => (clone $base)->distinct('employee_id')->count('employee_id'),
            'pending' => (clone $base)->where('status', 'pending')->count(),
            'approved' => (clone $base)->whereIn('status', ['active', 'completed', 'closed'])->count(),
            'recovered' => (float) AdvanceRecovery::query()->whereIn('employee_id', $peopleIds ?: [0])->where('status', 'posted')->sum('amount'),
            'remaining' => (float) (clone $base)->where('status', 'active')->sum('balance'),
        ];
    }

    /**
     * @param  list<int>  $peopleIds
     * @return \Illuminate\Support\Collection<int, array{month: string, amount: float}>
     */
    private function monthTotals(array $peopleIds)
    {
        return Advance::query()
            ->whereIn('employee_id', $peopleIds ?: [0])
            ->whereIn('status', ['pending', 'active', 'completed', 'closed'])
            ->get(['amount', 'starts_on', 'created_at'])
            ->groupBy(fn (Advance $advance) => optional($advance->starts_on)->format('Y-m') ?: optional($advance->created_at)->format('Y-m'))
            ->map(fn ($rows, $month) => ['month' => $month, 'amount' => round((float) $rows->sum('amount'), 2)])
            ->sortKeysDesc()
            ->values();
    }
}
