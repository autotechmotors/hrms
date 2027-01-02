<header class="au-head" data-audit-list data-from="{{ $from }}" data-to="{{ $to }}">
    <strong>{{ number_format($logs->total()) }} {{ Str::plural('activity', $logs->total()) }}</strong>
    <span>{{ $from === today()->toDateString() && $from === $to ? 'Today · ' : '' }}{{ \Carbon\Carbon::parse($from)->format('d M Y') }}{{ $from !== $to ? ' – '.\Carbon\Carbon::parse($to)->format('d M Y') : '' }}</span>
    <select data-native data-audit-size class="in" aria-label="Rows per page">
        @foreach(\App\Support\PageSize::CHOICES as $size)<option value="{{ $size }}" @selected($size === $logs->perPage())>{{ $size }} rows</option>@endforeach
    </select>
</header>
<div class="au-grid au-titles"><span>Time</span><span>Performed by</span><span>Page &amp; action</span><span>Activity</span><span>Employee / record</span><span>Details</span></div>
@forelse($logs as $log)
    @php
        $actor = $log->user?->employee;
        $target = $log->employee;
        $route = $log->route_name;
        $record = Str::headline(class_basename((string) $log->auditable_type));
        $before = \App\Services\AuditLogger::clean($log->old_values ?? []);
        $after = \App\Services\AuditLogger::clean($log->new_values ?? []);
        $keys = array_keys($before + $after);
        $display = static fn ($value) => is_null($value) ? '—' : (is_bool($value) ? ($value ? 'Yes' : 'No') : (is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : (string) $value));
    @endphp
    <details class="au-item">
        <summary class="au-grid">
            <span class="au-when">{{ $log->created_at->format('h:i:s A') }}<small>{{ $log->created_at->format('d M Y') }}</small></span>
            <span class="au-actor"><strong>{{ $actor?->full_name ?: ($log->user?->name ?? (in_array($log->event, ['login_failed','mfa_failed']) ? 'Sign-in attempt' : 'System')) }}</strong>
                <small>{{ $actor?->employee_code ?? $log->company?->name }}</small>
            </span>
            <span class="au-area">{{ $route ? Str::headline(Str::before($route, '.')) : 'Page not recorded' }}
                <small>{{ $route && str_contains($route, '.') ? Str::headline(str_replace('.', ' ', Str::after($route, '.'))) : $record }}</small>
            </span>
            <span class="au-tag" data-event="{{ $log->event }}">{{ $events[$log->event] ?? Str::headline($log->event) }}</span>
            <span class="au-target">{{ $target ? $target->employee_code.' · '.$target->full_name : ($record ?: '—') }}
                <small>{{ $target ? $record : '' }} {{ $log->auditable_id ? '#'.$log->auditable_id : '' }}</small>
            </span>
            <span class="au-more">{{ count($keys) ? count($keys).' '.Str::plural('field', count($keys)) : 'View' }} <x-i name="down" :size="13"/></span>
        </summary>
        <div class="au-body">
            <div class="au-meta"><span>Log #{{ $log->id }}</span><span>{{ $log->company?->name }}</span><span>{{ $route }}</span><span>IP {{ $log->ip_address ?: '—' }}</span></div>
            @if($keys)
                <div class="au-diff"><b>Field</b><b>Before</b><b>After</b>
                    @foreach($keys as $key)
                        <strong>{{ Str::headline((string) $key) }}</strong>
                        <span>{{ $display($before[$key] ?? null) }}</span>
                        <span>{{ $display($after[$key] ?? null) }}</span>
                    @endforeach
                </div>
            @else
                <p>No field changes recorded.</p>
            @endif
        </div>
    </details>
@empty
    <div class="au-empty"><x-i name="log" :size="26"/><strong>No activity found</strong><span>Try a different date or employee.</span></div>
@endforelse
@if($logs->hasPages())<div class="pgn"><span>{{ $logs->firstItem() }}–{{ $logs->lastItem() }} of {{ $logs->total() }}</span>{{ $logs->links('partials.list-pager') }}</div>@endif
