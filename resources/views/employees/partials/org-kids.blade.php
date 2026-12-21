@php
    $nodes = $nodes ?? [];
    $depth = (int) ($depth ?? 0);
    $branches = [];
    $leaves = [];
    foreach ($nodes as $child) {
        if (! empty($child['children'])) {
            $branches[] = $child;
        } else {
            $leaves[] = $child;
        }
    }
    $team = count($leaves) > 6;
@endphp
@if($branches !== [])
    <div class="oc-kids">
        @foreach($branches as $child)
            @include('employees.partials.org-node', ['node' => $child, 'depth' => $depth])
        @endforeach
    </div>
@endif
@if($leaves !== [] && ! $team)
    <div class="oc-kids">
        @foreach($leaves as $child)
            @include('employees.partials.org-node', ['node' => $child, 'depth' => $depth])
        @endforeach
    </div>
@elseif($team)
    <div class="oc-team" data-open="0">
        <button class="oc-team-toggle" type="button" data-oc-team>
            <b>{{ trans_choice(':count person|:count people', count($leaves), ['count' => count($leaves)]) }}</b>
            <span>{{ __('Team') }}</span>
        </button>
        <div class="oc-team-grid" hidden>
            @foreach($leaves as $child)
                @include('employees.partials.org-person', ['node' => $child, 'compact' => true])
            @endforeach
        </div>
    </div>
@endif
