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
                    <th class="ad-act">{{ __('Detail') }}</th>
                </tr>
            </thead>
            <tbody data-list-rows>
            @forelse($people as $person)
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
                    <td class="ad-act"><a class="btn sm" href="{{ route('advances.records.show', $person) }}">{{ __('Detail') }}</a></td>
                </tr>
            @empty
                <tr data-list-empty>
                    <td colspan="7" class="ad-empty">{{ __('No advance records match this list.') }}</td>
                </tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @include('partials.list-footer', ['paginator' => $people])
</div>
