@php $money = fn ($value) => '₹'.number_format((float) $value, 2); @endphp
<div
    class="ar-body"
    data-live-list="advance-records"
    data-page="{{ $people->currentPage() }}"
    data-last="{{ $people->lastPage() }}"
    data-total="{{ $people->total() }}"
>
    <div class="ar-cards" data-list-rows>
        @forelse($people as $person)
            @php
                $latest = $person->latestAdvance;
                $creator = $latest ? \App\Support\PayrollMath::actorSummary($latest->author, $latest->created_at) : null;
                $approver = ($latest && $latest->decided_at) ? \App\Support\PayrollMath::actorSummary($latest->decider, $latest->decided_at) : null;
            @endphp
            <article class="card ar-card">
                <div class="ar-card-top">
                    <x-employee-avatar :employee="$person" :size="40" />
                    <div>
                        <b>{{ $person->full_name }}</b>
                        <small>{{ $person->employee_code }}@if($person->department) · {{ $person->department->name }}@endif</small>
                    </div>
                </div>
                <div class="ar-facts">
                    <div><span>{{ __('Pending') }}</span><b>{{ (int) $person->pending_count }}</b></div>
                    <div><span>{{ __('Approved') }}</span><b>{{ (int) $person->approved_count }}</b></div>
                    <div><span>{{ __('Taken') }}</span><b>{{ $money($person->taken_amount) }}</b></div>
                    <div><span>{{ __('Remaining') }}</span><b>{{ $money($person->open_balance) }}</b></div>
                    <div>
                        <span>{{ __('Last requested') }}</span>
                        <b>{{ $creator ? $creator['name'].' ('.$creator['code'].')' : '—' }}</b>
                        @if($creator)<small class="ad-actor-dt">{{ $creator['at'] }}</small>@endif
                    </div>
                    <div>
                        <span>{{ __('Last approved') }}</span>
                        <b>{{ $approver ? $approver['name'].' ('.$approver['code'].')' : '—' }}</b>
                        @if($approver)<small class="ad-actor-dt">{{ $approver['at'] }}</small>@endif
                    </div>
                </div>
                <a class="btn sm" href="{{ route('advances.records.show', $person) }}">{{ __('Detail') }}</a>
            </article>
        @empty
            <p class="ad-empty" data-list-empty>{{ __('No advance records match this list.') }}</p>
        @endforelse
    </div>

    <div class="tw ar-table">
        <table>
            <thead>
                <tr>
                    <th>{{ __('Employee') }}</th>
                    <th>{{ __('Pending') }}</th>
                    <th>{{ __('Approved') }}</th>
                    <th>{{ __('Recovered') }}</th>
                    <th class="ad-money">{{ __('Taken') }}</th>
                    <th class="ad-money">{{ __('Remaining') }}</th>
                    <th>{{ __('Latest Requested by') }}</th>
                    <th>{{ __('Latest Approved by') }}</th>
                    <th class="ad-act">{{ __('Detail') }}</th>
                </tr>
            </thead>
            <tbody data-list-rows>
            @forelse($people as $person)
                @php
                    $latest = $person->latestAdvance;
                    $creator = $latest ? \App\Support\PayrollMath::actorSummary($latest->author, $latest->created_at) : null;
                    $approver = ($latest && $latest->decided_at) ? \App\Support\PayrollMath::actorSummary($latest->decider, $latest->decided_at) : null;
                @endphp
                <tr>
                    <td>
                        <div class="who">
                            <x-employee-avatar :employee="$person" :size="32" />
                            <div>
                                <b>{{ $person->full_name }}</b>
                                <small>{{ $person->employee_code }}@if($person->department) · {{ $person->department->name }}@endif</small>
                            </div>
                        </div>
                    </td>
                    <td>{{ (int) $person->pending_count }}</td>
                    <td>{{ (int) $person->approved_count }}</td>
                    <td>{{ (int) $person->recovered_count }}</td>
                    <td class="ad-money">{{ $money($person->taken_amount) }}</td>
                    <td class="ad-money">{{ $money($person->open_balance) }}</td>
                    <td class="ad-actor-cell">
                        @if($creator)
                            <b>{{ $creator['name'] }} <span class="ad-id-chip">{{ $creator['code'] }}</span></b>
                            <small>{{ $creator['at'] }}</small>
                        @else
                            <span class="ad-muted">—</span>
                        @endif
                    </td>
                    <td class="ad-actor-cell">
                        @if($approver)
                            <b>{{ $approver['name'] }} <span class="ad-id-chip">{{ $approver['code'] }}</span></b>
                            <small>{{ $approver['at'] }}</small>
                        @else
                            <span class="ad-muted">—</span>
                        @endif
                    </td>
                    <td class="ad-act"><a class="btn sm" href="{{ route('advances.records.show', $person) }}">{{ __('Detail') }}</a></td>
                </tr>
            @empty
                <tr data-list-empty>
                    <td colspan="9" class="ad-empty">{{ __('No advance records match this list.') }}</td>
                </tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @include('partials.list-footer', ['paginator' => $people])
</div>
