@php
    $depth = (int) ($depth ?? 0);
    $groups = $node['department_groups'] ?? [];
    $children = $node['children'] ?? [];
    $open = $depth < 3;
@endphp
<div class="oc-node" data-depth="{{ $depth }}" data-open="{{ $children === [] || $open ? '1' : '0' }}" data-id="{{ $node['id'] }}">
    <div class="oc-card-wrap">
        @include('employees.partials.org-person', ['node' => $node])
        @if($children !== [])
            <button class="oc-fold" type="button" data-oc-fold aria-expanded="{{ $open ? 'true' : 'false' }}" aria-label="{{ __('Show or hide reports') }}">
                <span>{{ $open ? '−' : '+' }}</span>
            </button>
        @endif
    </div>

    @if($children !== [])
        <div class="oc-down" @if(! $open) hidden @endif>
            <div class="oc-join" aria-hidden="true"></div>
            @if(count($groups) > 1)
                <div class="oc-depts">
                    @foreach($groups as $group)
                        @php $tone = abs(crc32((string) ($group['id'] ?? $group['name']))) % 6; @endphp
                        <div class="oc-dept" data-tone="{{ $tone }}">
                            <div class="oc-band">{{ $group['name'] }} <small>{{ count($group['nodes']) }}</small></div>
                            @include('employees.partials.org-kids', ['nodes' => $group['nodes'], 'depth' => $depth + 1])
                        </div>
                    @endforeach
                </div>
            @else
                @include('employees.partials.org-kids', ['nodes' => $children, 'depth' => $depth + 1])
            @endif
        </div>
    @endif
</div>
