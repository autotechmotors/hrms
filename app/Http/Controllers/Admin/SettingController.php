<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\UsesWorkspace;
use App\Models\CompanySetting;
use App\Services\Devices\FaceAccess;
use App\Services\Employees\InactivePunchBlocker;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;

class SettingController extends Controller
{
    use UsesWorkspace;

    public function edit(Request $request, InactivePunchBlocker $blocker): View
    {
        abort_unless($request->user()->hasPermission('settings.manage'), 403);

        $setting = CompanySetting::forCompany($this->companyId());
        $people = $blocker->candidates($setting);
        $term = trim((string) $request->query('overdue', ''));
        $matched = $term === ''
            ? $people
            : $people->filter(function ($person) use ($term): bool {
                $haystack = mb_strtolower($person->full_name.' '.$person->employee_code);

                return str_contains($haystack, mb_strtolower($term));
            })->values();

        $perPage = \App\Support\PageSize::resolve($request, 12);
        $page = max(1, (int) $request->query('page', 1));
        $idle = new LengthAwarePaginator(
            $matched->forPage($page, $perPage)->values(),
            $matched->count(),
            $perPage,
            $page,
            ['path' => route('settings.edit'), 'pageName' => 'page'],
        );
        $idle->appends($request->except('page', 'partial'))->onEachSide(1);

        $data = [
            'setting' => $setting,
            'idle' => $idle,
            'blocker' => $blocker,
            'overdueTotal' => $people->count(),
            'overdueTerm' => $term,
        ];

        if ($request->boolean('partial')) {
            return view('admin.settings._idle', $data);
        }

        return view('admin.settings.index', $data);
    }

    public function update(Request $request, InactivePunchBlocker $blocker): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('settings.manage'), 403);

        $data = $request->validate([
            'block_inactive_enabled' => ['sometimes', 'boolean'],
            'block_inactive_days' => ['required', 'integer', 'min:1', 'max:365'],
            'out_inactive_minutes' => ['required', 'integer', 'min:0', 'max:240'],
            'out_lock_paused' => ['sometimes', 'boolean'],
        ]);

        $setting = CompanySetting::forCompany($this->companyId());
        $wasPaused = (bool) $setting->out_lock_paused;
        $paused = $request->boolean('out_lock_paused');
        $setting->update([
            'block_inactive_enabled' => $request->boolean('block_inactive_enabled'),
            'block_inactive_days' => (int) $data['block_inactive_days'],
            'out_inactive_minutes' => (int) $data['out_inactive_minutes'],
            'out_lock_paused' => $paused,
        ]);
        if ($wasPaused !== $paused) {
            app(FaceAccess::class)->syncOpen();
        }

        $blocked = $setting->block_inactive_enabled
            ? $blocker->apply($setting->company_id)
            : 0;

        $message = $setting->block_inactive_enabled
            ? ($blocked ? "Settings saved. {$blocked} employee(s) suspended on the IN device." : 'Settings saved. No employees needed suspending.')
            : 'Settings saved. Auto-suspend is off.';
        if ($wasPaused !== $paused) {
            $message .= $paused
                ? ' OUT lock is paused, so an IN does not close the OUT door.'
                : ' OUT lock is on again.';
        }

        return redirect()->route('settings.edit')->with('success', $message);
    }
}
