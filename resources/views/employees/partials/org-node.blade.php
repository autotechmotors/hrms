@php
    $depth = (int) ($depth ?? 0);
    $groups = $node['department_groups'] ?? [];
    $children = $node['children'] ?? [];
    $useBands = $depth === 0 && count($groups) > 0;
@endphp
<div class="oc-node" data-depth="{{ $depth }}">
    @include('employees.partials.org-person', ['node' => $node])

    @if($useBands)
        <div class="oc-join" aria-hidden="true"></div>
        <div class="oc-depts">
            @foreach($groups as $group)
                @php $tone = abs(crc32((string) ($group['id'] ?? $group['name']))) % 6; @endphp
                <div class="oc-dept" data-tone="{{ $tone }}">
                    <div class="oc-band">{{ $group['name'] }}</div>
                    <div class="oc-stack">
                        @foreach($group['nodes'] as $child)
                            @include('employees.partials.org-node', ['node' => $child, 'depth' => $depth + 1])
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div>
    @elseif(count($children) > 0)
        <div class="oc-join" aria-hidden="true"></div>
        <div class="oc-stack">
            @foreach($children as $child)
                @include('employees.partials.org-node', ['node' => $child, 'depth' => $depth + 1])
            @endforeach
        </div>
    @endif
</div>
