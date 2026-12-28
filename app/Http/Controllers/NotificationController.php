<?php

namespace App\Http\Controllers;

use App\Support\PageSize;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class NotificationController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $filter = $request->string('filter')->toString();
        if (! in_array($filter, ['unread', 'read'], true)) {
            $filter = 'all';
        }

        $category = $request->string('category')->toString();
        $allowedCategories = ['gate_pass', 'salary', 'advance', 'note', 'leave'];
        if (! in_array($category, $allowedCategories, true)) {
            $category = 'all';
        }

        $search = trim($request->string('q')->toString());

        $summaryRows = $user->notifications()->select(['id', 'data', 'read_at'])->get();
        $totalCount = $summaryRows->count();
        $unread = $summaryRows->whereNull('read_at')->count();
        $readCount = max(0, $totalCount - $unread);
        $categoryCounts = [
            'gate_pass' => 0,
            'salary' => 0,
            'advance' => 0,
            'note' => 0,
            'leave' => 0,
        ];
        foreach ($summaryRows as $row) {
            $cat = $this->resolveCategory((string) ($row->data['type'] ?? ''), $row->data ?? []);
            if (isset($categoryCounts[$cat])) {
                $categoryCounts[$cat]++;
            }
        }

        $query = $user->notifications()->latest();

        if ($filter === 'unread') {
            $query->whereNull('read_at');
        } elseif ($filter === 'read') {
            $query->whereNotNull('read_at');
        }

        if ($category !== 'all') {
            $patterns = match ($category) {
                'gate_pass' => ['%"type":"gate_pass_%', '%"gate_pass_id":%'],
                'salary' => ['%"type":"salary%', '%"salary_sheet_id":%'],
                'advance' => ['%"type":"advance_%', '%"advance_id":%'],
                'note' => ['%"type":"employee_note%', '%"note_id":%'],
                'leave' => ['%"type":"leave_%', '%"leave_request_id":%'],
                default => [],
            };
            if ($patterns !== []) {
                $query->where(function ($sub) use ($patterns): void {
                    foreach ($patterns as $index => $pattern) {
                        $index === 0
                            ? $sub->where('data', 'like', $pattern)
                            : $sub->orWhere('data', 'like', $pattern);
                    }
                });
            }
        }

        if ($search !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';
            $query->where('data', 'like', $like);
        }

        return view('account.notifications', [
            'notifications' => $query->paginate(PageSize::resolve($request, 20))->withQueryString(),
            'filter' => $filter,
            'category' => $category,
            'search' => $search,
            'unread' => $unread,
            'totalCount' => $totalCount,
            'readCount' => $readCount,
            'categoryCounts' => $categoryCounts,
        ]);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        $latest = $request->user()->unreadNotifications()->latest()->first();
        $data = $latest?->data ?? [];

        return response()->json([
            'count' => $request->user()->unreadNotifications()->count(),
            'latest' => $latest ? [
                'id' => $latest->id,
                'title' => $data['title'] ?? 'Notification',
                'body' => $data['body'] ?? '',
                'url' => $request->user()->notificationActionUrl($data),
                'type' => $data['type'] ?? '',
            ] : null,
        ]);
    }

    public function markRead(Request $request, string $id): JsonResponse|RedirectResponse
    {
        $notification = $request->user()->notifications()->where('id', $id)->firstOrFail();
        $notification->markAsRead();

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'unread_count' => $request->user()->unreadNotifications()->count(),
            ]);
        }

        $url = $request->user()->notificationActionUrl($notification->data ?? []);

        return redirect()->to($url);
    }

    public function markAllRead(Request $request): JsonResponse|RedirectResponse
    {
        $request->user()->unreadNotifications->markAsRead();

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'unread_count' => 0,
                'message' => __('All notifications marked as read.'),
            ]);
        }

        return back()->with('success', 'All notifications marked as read.');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveCategory(string $type, array $data): string
    {
        return match (true) {
            str_starts_with($type, 'gate_pass_') || ! empty($data['gate_pass_id']) => 'gate_pass',
            str_starts_with($type, 'salary') || ! empty($data['salary_sheet_id']) => 'salary',
            str_starts_with($type, 'advance_') || ! empty($data['advance_id']) => 'advance',
            $type === 'employee_note' || ! empty($data['note_id']) => 'note',
            str_starts_with($type, 'leave_') || ! empty($data['leave_request_id']) => 'leave',
            default => 'other',
        };
    }
}
