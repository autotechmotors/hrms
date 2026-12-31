<?php

namespace App\Http\Controllers\Employees;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\UsesWorkspace;
use App\Models\EmployeeNote;
use App\Models\EmployeeNoteRecipient;
use App\Notifications\EmployeeNoteNotice;
use App\Services\Employees\EmployeeNoteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class EmployeeNoteController extends Controller
{
    use UsesWorkspace;

    public function __construct(private readonly EmployeeNoteService $notes) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        abort_unless($user->hasAnyPermission([
            'employee_notes.view',
            'employee_notes.create',
            'employee_notes.edit',
            'employee_notes.delete',
            'employee_notes.readers',
            'employee_notes.manage',
        ]), 403);
        $companyId = $this->companyId();
        $perms = $this->notes->permissions($user);

        $highlightId = (int) $request->input('note', 0);
        if ($highlightId > 0 && $perms['view']) {
            $target = EmployeeNote::query()->where('company_id', $companyId)->find($highlightId);
            if ($target && $this->notes->canViewNote($user, $companyId, $target)) {
                $this->notes->markRead($user, $target);
            }
        }

        $defaultTab = $perms['view'] ? 'inbox' : ($perms['manage'] ? 'all' : 'sent');
        $filters = [
            'tab' => $request->input('tab', $defaultTab),
            'priority' => $request->input('priority', ''),
            'q' => $request->input('q', ''),
        ];

        $feed = $this->notes->feed($user, $companyId, $filters);
        $stats = $this->notes->stats($user, $companyId);

        if ($request->ajax() || $request->boolean('partial')) {
            return view('employees.notes._list', [
                'notes' => $feed,
                'tab' => $filters['tab'],
                'stats' => $stats,
                'notePerms' => $perms,
                'highlightId' => $highlightId,
            ]);
        }

        $compose = $this->notes->composeOptions($user, $companyId);

        return view('employees.notes.index', [
            'notes' => $feed,
            'tab' => $filters['tab'],
            'priority' => $filters['priority'],
            'q' => $filters['q'],
            'stats' => $stats,
            'notePerms' => $perms,
            'compose' => $compose,
            'highlightId' => $highlightId,
            'preselectEmployeeId' => (int) $request->input('employee_id', 0),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->hasPermission('employee_notes.create'), 403);
        $companyId = $this->companyId();
        abort_unless($this->notes->canCompose($user, $companyId), 403);

        $data = $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:160'],
            'body' => ['required', 'string', 'min:2', 'max:4000'],
            'priority' => ['required', 'in:normal,important,urgent'],
            'target_type' => ['required', 'in:all_team,department,role,employee'],
            'department_ids' => ['nullable', 'array'],
            'department_ids.*' => ['integer'],
            'role_ids' => ['nullable', 'array'],
            'role_ids.*' => ['integer'],
            'employee_ids' => ['nullable', 'array'],
            'employee_ids.*' => ['integer'],
            'is_pinned' => ['nullable', 'boolean'],
        ]);

        $note = $this->notes->send($user, $companyId, $data);
        $stats = $this->notes->stats($user, $companyId);
        $meta = $note->target_meta ?? [];
        $targetCount = (int) ($meta['target_count'] ?? 0);
        $oversightCount = (int) ($meta['oversight_count'] ?? 0);

        $message = 'Note sent to '.$targetCount.' '.($targetCount === 1 ? 'employee' : 'employees').'.';
        if ($oversightCount > 0) {
            $message .= ' Also shared with '.$oversightCount.' upper '.($oversightCount === 1 ? 'lead' : 'leads').' (Head / Owner).';
        }

        return response()->json([
            'message' => $message,
            'note_id' => $note->id,
            'stats' => $stats,
        ], 201);
    }

    public function update(Request $request, EmployeeNote $employeeNote): JsonResponse
    {
        $user = $request->user();
        $companyId = $this->companyId();
        abort_unless((int) $employeeNote->company_id === $companyId, 404);
        abort_unless($this->notes->canEditNote($user, $companyId, $employeeNote), 403);

        $data = $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:160'],
            'body' => ['required', 'string', 'min:2', 'max:4000'],
            'priority' => ['required', 'in:normal,important,urgent'],
            'is_pinned' => ['nullable', 'boolean'],
        ]);

        $employeeNote->update([
            'title' => trim((string) $data['title']),
            'body' => trim((string) $data['body']),
            'priority' => (string) $data['priority'],
            'is_pinned' => $request->has('is_pinned')
                ? $request->boolean('is_pinned')
                : (bool) $employeeNote->is_pinned,
        ]);

        return response()->json([
            'ok' => true,
            'message' => __('Note updated.'),
            'note_id' => $employeeNote->id,
            'stats' => $this->notes->stats($user, $companyId),
        ]);
    }

    public function markRead(Request $request, EmployeeNote $employeeNote): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->hasPermission('employee_notes.view'), 403);
        abort_unless($this->notes->canViewNote($user, $this->companyId(), $employeeNote), 404);

        $row = $this->notes->markRead($user, $employeeNote);

        return response()->json([
            'ok' => true,
            'read_at' => $row?->read_at?->toIso8601String(),
            'unread_notes' => $this->notes->stats($user, $this->companyId())['unread'],
            'unread_notifications' => $user->unreadNotifications()->count(),
        ]);
    }

    public function acknowledge(Request $request, EmployeeNote $employeeNote): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->hasPermission('employee_notes.view'), 403);
        abort_unless($this->notes->canViewNote($user, $this->companyId(), $employeeNote), 404);

        $row = $this->notes->acknowledge($user, $employeeNote);

        return response()->json([
            'ok' => true,
            'message' => __('Note acknowledged.'),
            'acknowledged_at' => $row?->acknowledged_at?->timezone('Asia/Kolkata')->format('d M Y, h:i A'),
            'unread_notes' => $this->notes->stats($user, $this->companyId())['unread'],
            'unread_notifications' => $user->unreadNotifications()->count(),
        ]);
    }

    public function togglePin(Request $request, EmployeeNote $employeeNote): JsonResponse
    {
        $user = $request->user();
        $companyId = $this->companyId();
        abort_unless((int) $employeeNote->company_id === $companyId, 404);
        abort_unless($this->notes->canEditNote($user, $companyId, $employeeNote), 403);

        $employeeNote->update(['is_pinned' => ! $employeeNote->is_pinned]);

        return response()->json([
            'ok' => true,
            'is_pinned' => (bool) $employeeNote->is_pinned,
            'message' => $employeeNote->is_pinned ? __('Note pinned.') : __('Note unpinned.'),
        ]);
    }

    public function readers(Request $request, EmployeeNote $employeeNote): JsonResponse
    {
        $user = $request->user();
        $companyId = $this->companyId();
        abort_unless((int) $employeeNote->company_id === $companyId, 404);
        abort_unless($this->notes->canViewReaders($user, $companyId, $employeeNote), 403);

        $rows = EmployeeNoteRecipient::query()
            ->where('employee_note_id', $employeeNote->id)
            ->with(['user.roles', 'employee.department', 'employee.role'])
            ->orderBy('recipient_kind')
            ->orderByDesc('read_at')
            ->get()
            ->map(function (EmployeeNoteRecipient $rec): array {
                $name = $rec->employee?->full_name ?: ($rec->user?->name ?? 'User');
                $role = $rec->employee?->role?->name ?: ($rec->user?->roles?->first()?->name ?: '—');

                return [
                    'name' => $name,
                    'code' => (string) ($rec->employee?->employee_code ?? ''),
                    'department' => (string) ($rec->employee?->department?->name ?? '—'),
                    'role' => (string) $role,
                    'kind' => $rec->recipient_kind,
                    'read' => $rec->read_at !== null,
                    'read_at' => $rec->read_at?->timezone('Asia/Kolkata')->format('d M, h:i A'),
                    'acknowledged' => $rec->acknowledged_at !== null,
                ];
            })
            ->values();

        return response()->json([
            'title' => $employeeNote->title,
            'target_summary' => $employeeNote->target_summary,
            'total' => $rows->count(),
            'read_count' => $rows->where('read', true)->count(),
            'ack_count' => $rows->where('acknowledged', true)->count(),
            'rows' => $rows,
        ]);
    }

    public function destroy(Request $request, EmployeeNote $employeeNote): JsonResponse
    {
        $user = $request->user();
        $companyId = $this->companyId();
        abort_unless((int) $employeeNote->company_id === $companyId, 404);
        abort_unless($this->notes->canDeleteNote($user, $companyId, $employeeNote), 403);

        $noteId = (int) $employeeNote->id;
        DB::transaction(function () use ($employeeNote, $noteId): void {
            DB::table('notifications')
                ->where('type', EmployeeNoteNotice::class)
                ->where('data', 'like', '%"note_id":'.$noteId.'%')
                ->get(['id', 'data'])
                ->each(function ($row) use ($noteId): void {
                    $decoded = json_decode((string) $row->data, true);
                    if ((int) ($decoded['note_id'] ?? 0) === $noteId) {
                        DB::table('notifications')->where('id', $row->id)->delete();
                    }
                });

            $employeeNote->recipients()->delete();
            $employeeNote->delete();
        });

        return response()->json([
            'ok' => true,
            'message' => __('Note deleted.'),
            'stats' => $this->notes->stats($user, $this->companyId()),
        ]);
    }
}
