@php
    $canDecide = $canDecide ?? false;
    $canDelete = $canDelete ?? false;
    $selfOnly = $selfOnly ?? false;
@endphp
<div class="sg-history" data-live-list="salary-sheets" data-page="{{ $sheets->currentPage() }}" data-last="{{ $sheets->lastPage() }}">
    <div class="tw">
        <table class="sg-table">
            <thead>
            <tr>
                <th>{{ __('Sheet') }}</th>
                <th>{{ __('Dates') }}</th>
                <th>{{ __('People') }}</th>
                <th>{{ __('Net') }}</th>
                <th>{{ __('Status') }}</th>
                <th class="sg-act">{{ __('Actions') }}</th>
            </tr>
            </thead>
            <tbody data-list-rows>
            @forelse($sheets as $row)
                <tr data-sheet-row="{{ $row->id }}">
                    @php
                        $badge = match ($row->status) {
                            'approved' => 'ok',
                            'rejected' => 'er',
                            default => 'wn',
                        };
                        $label = match ($row->status) {
                            'approved' => 'Approved',
                            'rejected' => 'Rejected',
                            default => 'Pending',
                        };
                    @endphp
                    <td>
                        <b>{{ $row->title }}</b>
                        <small>{{ $row->created_at?->format('d M Y, H:i') }}</small>
                        @if($row->status === 'rejected' && $row->decision_note)
                            <small>Reason: {{ $row->decision_note }}</small>
                        @endif
                    </td>
                    <td>{{ $row->starts_on->format('d M Y') }} – {{ $row->ends_on->format('d M Y') }}</td>
                    <td>{{ $row->lines_count }}</td>
                    <td class="sg-money">₹{{ number_format((float) $row->lines_sum_net, 2) }}</td>
                    <td><span class="b {{ $badge }}">{{ $label }}</span></td>
                    <td class="sg-act">
                        <div class="sg-ops">
                            @if($canDecide && $row->status === 'pending')
                                <button class="btn sm pr sg-approve" type="button" data-url="{{ route('salary-sheets.approve', $row) }}">Approve</button>
                                <button class="btn sm sg-reject" type="button" data-url="{{ route('salary-sheets.reject', $row) }}">Reject</button>
                            @endif
                            <a class="ib" href="{{ route('salary-sheets.show', $row) }}" title="{{ __('View') }}" aria-label="{{ __('View') }}"><x-i name="eye" :size="15" /></a>
                            @unless($selfOnly)
                            <a class="ib" href="{{ route('salary-sheets.excel', $row) }}" title="Excel" aria-label="{{ __('Excel') }}"><x-i name="dl" :size="15" /></a>
                            <a class="ib" href="{{ route('salary-sheets.pdf', $row) }}" title="PDF" aria-label="{{ __('PDF') }}"><x-i name="dl" :size="15" /></a>
                            @endunless
                            @if(! $selfOnly && $row->status === 'approved')
                                <a class="btn sm sg-payout-btn" href="{{ route('salary-sheets.payout-excel', $row) }}" title="{{ __('Bank Payout Excel (Account & Approved Net)') }}" aria-label="{{ __('Payout Excel') }}">
                                    <x-i name="dl" :size="14" /> {{ __('Payout Excel') }}
                                </a>
                                @if(auth()->user()->hasPermission('bank.view') || auth()->user()->hasPermission('payments.release') || auth()->user()->hasPermission('bank_accounts.manage'))
                                    <a class="btn sm sg-bank-btn" href="{{ route('bank.index', ['salary_sheet_id' => $row->id]) }}">{{ __('Prepare bank file') }}</a>
                                @endif
                            @endif
                            @if($canDelete)
                                <form class="sg-del" method="post" action="{{ route('salary-sheets.destroy', $row) }}" data-confirm="{{ __('Delete “:title”? This cannot be undone.', ['title' => $row->title]) }}">
                                    @csrf
                                    @method('delete')
                                    <button class="ib er" type="submit" title="{{ __('Delete') }}" aria-label="{{ __('Delete') }}"><x-i name="trash" :size="15" /></button>
                                </form>
                            @endif
                        </div>
                    </td>
                </tr>
            @empty
                <tr data-list-empty>
                    <td colspan="6" class="sg-empty">No salary request matches this list.</td>
                </tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @include('partials.list-footer', ['paginator' => $sheets])
</div>
