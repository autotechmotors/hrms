@extends('layouts.app')
@section('title', $employee->full_name)
@section('content')
    @php
        $money = fn ($value) => '₹'.number_format((float) $value, 2);
        $isSuperAdmin = (bool) ($isSuperAdmin ?? false);
    @endphp
    <div class="ph">
        <div>
            <x-back :href="route('advances.records')" :label="__('Advance records')" />
            <h1>{{ $employee->full_name }}</h1>
            <p>{{ $employee->employee_code }}@if($employee->department) · {{ $employee->department->name }}@endif</p>
        </div>
    </div>

    <div class="ar-stats g c4">
        <div class="card kp">
            <small>{{ __('Salary') }}</small>
            <b>{{ $basis['label'] }}</b>
            <span>{{ $basis['kind'] === 'piece' ? __('Latest sheet net') : __('Hours based monthly salary') }}</span>
        </div>
        <div class="card kp">
            <small>{{ __('Times taken') }}</small>
            <b>{{ $history['taken'] }}</b>
            <span>{{ __('Advance requests on this person') }}</span>
        </div>
        <div class="card kp">
            <small>{{ __('Recovered') }}</small>
            <b>{{ $money($history['recovered']) }}</b>
            <span>
                {{ __('Posted from approved sheets') }}@if(($history['planned'] ?? 0) > 0) · {{ __('Planned (pending)') }}: {{ $money($history['planned']) }}@endif
            </span>
        </div>
        <div class="card kp">
            <small>{{ __('Remaining') }}</small>
            <b>{{ $money($history['outstanding']) }}</b>
            <span>{{ __('Still to deduct') }}</span>
        </div>
    </div>

    @if($months->isNotEmpty())
        <div class="ar-months">
            @foreach($months as $month)
                <article class="card ar-month">
                    <small>{{ $month['month'] ? \Carbon\Carbon::createFromFormat('Y-m', $month['month'])->format('M Y') : '—' }}</small>
                    <b>{{ $money($month['amount']) }}</b>
                    <span>{{ __('Deducted this month') }}</span>
                </article>
            @endforeach
        </div>
    @endif

    <section class="card ar-detail" id="arDetailSection">
        <header>
            <div>
                <h3>{{ __('Advance history') }}</h3>
                <p>{{ __('Each request, who created and approved it with Employee ID & timestamp, and posted salary deductions.') }}</p>
            </div>
        </header>
        <div class="tw">
            <table>
                <thead>
                    <tr>
                        <th>{{ __('Date') }}</th>
                        <th>{{ __('Title') }}</th>
                        <th class="ad-money">{{ __('Amount') }}</th>
                        <th class="ad-money">{{ __('Remaining') }}</th>
                        <th>{{ __('Requested by') }}</th>
                        <th>{{ __('Approved / Decided by') }}</th>
                        <th>{{ __('Status') }}</th>
                        @if($isSuperAdmin)
                            <th class="ad-act">{{ __('Action') }}</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                @forelse($advances as $advance)
                    @php
                        $over = \App\Support\AdvancePayBasis::exceeds($basis['salary'], (float) $advance->amount);
                        $creator = \App\Support\PayrollMath::actorSummary($advance->author, $advance->created_at);
                        $approver = $advance->decided_at ? \App\Support\PayrollMath::actorSummary($advance->decider, $advance->decided_at) : null;
                    @endphp
                    <tr data-advance-row="{{ $advance->id }}">
                        <td>{{ $advance->starts_on?->format('d M Y') ?: '—' }}</td>
                        <td>
                            <b>{{ $advance->title }}</b>
                            @if($over)
                                <small class="ad-over-inline">{{ __('More than salary') }}</small>
                            @endif
                            @if($advance->status === 'rejected' && $advance->decision_note)
                                <small class="ad-reason-inline">{{ __('Reason') }}: {{ $advance->decision_note }}</small>
                            @endif
                            @foreach($advance->recoveries->where('status', 'posted') as $recovery)
                                <small class="ar-deduct">
                                    {{ $recovery->sheet?->ends_on?->format('M Y') ?? $recovery->posted_at?->format('M Y') }}
                                    · {{ $money($recovery->amount) }}
                                    · {{ __('left') }} {{ $money($recovery->closing_balance) }}
                                </small>
                            @endforeach
                            @foreach($advance->recoveries->where('status', 'planned')->filter(fn ($r) => $r->sheet?->status === 'pending' && (float) $r->amount > 0) as $plannedRec)
                                <small class="ar-deduct is-planned">
                                    {{ __('Planned on pending sheet') }} #{{ $plannedRec->salary_sheet_id }}
                                    · {{ $money($plannedRec->amount) }}
                                </small>
                            @endforeach
                        </td>
                        <td class="ad-money">{{ $money($advance->amount) }}</td>
                        <td class="ad-money">{{ $money($advance->balance) }}</td>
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
                        <td>{{ ucfirst($advance->status === 'active' ? 'approved' : $advance->status) }}</td>
                        @if($isSuperAdmin)
                            <td class="ad-act">
                                <button
                                    class="ib ar-edit"
                                    type="button"
                                    title="{{ __('Edit') }}"
                                    data-url="{{ route('advances.update', $advance) }}"
                                    data-title="{{ $advance->title }}"
                                    data-amount="{{ number_format((float) $advance->amount, 2, '.', '') }}"
                                    data-balance="{{ number_format((float) $advance->balance, 2, '.', '') }}"
                                    data-starts="{{ $advance->starts_on?->toDateString() }}"
                                ><x-i name="pen" :size="14" /></button>
                                <button
                                    class="ib ar-delete"
                                    type="button"
                                    title="{{ __('Delete') }}"
                                    data-url="{{ route('advances.destroy', $advance) }}"
                                ><x-i name="trash" :size="14" /></button>
                            </td>
                        @endif
                    </tr>
                @empty
                    <tr><td colspan="{{ $isSuperAdmin ? 8 : 7 }}" class="ad-empty">{{ __('No advances on this person.') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </section>

    @if($isSuperAdmin)
        <div class="modal fade" id="arEditModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <form class="modal-content" id="arEditForm">
                    <div class="modal-header">
                        <h5 class="modal-title">{{ __('Edit advance') }}</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                    </div>
                    <div class="modal-body">
                        <label class="d-block mb-3">
                            <span>{{ __('Title') }}</span>
                            <input class="in form-control" name="title" required maxlength="120">
                        </label>
                        <label class="d-block mb-3">
                            <span>{{ __('Amount') }}</span>
                            <input class="in form-control" type="number" name="amount" min="1" step="0.01" required>
                        </label>
                        <div class="row g-2">
                            <div class="col-6">
                                <label class="d-block">
                                    <span>{{ __('Remaining balance') }}</span>
                                    <input class="in form-control" type="number" name="balance" min="0" step="0.01">
                                </label>
                            </div>
                            <div class="col-6">
                                <label class="d-block">
                                    <span>{{ __('Advance date') }}</span>
                                    <input class="in form-control" type="date" name="starts_on">
                                </label>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                        <button type="submit" class="btn pr">{{ __('Save') }}</button>
                    </div>
                </form>
            </div>
        </div>
    @endif
@endsection

@if($isSuperAdmin)
@push('scripts')
<script>
(function ($) {
    const token = $('meta[name="csrf-token"]').attr('content');
    const detail = $('#arDetailSection');
    if (!detail.length) return;

    function failMsg(xhr, fallback) {
        const errors = xhr.responseJSON && xhr.responseJSON.errors;
        if (errors) {
            const first = Object.values(errors)[0];
            if (first && first[0]) return first[0];
        }
        return (xhr.responseJSON && xhr.responseJSON.message) || fallback;
    }

    detail.on('click', '.ar-edit', function () {
        const btn = this;
        const form = $('#arEditForm');
        form.data('url', btn.getAttribute('data-url'));
        form.find('[name="title"]').val(btn.getAttribute('data-title') || '');
        form.find('[name="amount"]').val(btn.getAttribute('data-amount') || '');
        form.find('[name="balance"]').val(btn.getAttribute('data-balance') || '');
        const dateEl = form.find('[name="starts_on"]');
        const dateVal = btn.getAttribute('data-starts') || '';
        if (dateEl[0] && dateEl[0]._flatpickr) dateEl[0]._flatpickr.setDate(dateVal, false);
        else dateEl.val(dateVal);
        bootstrap.Modal.getOrCreateInstance(document.getElementById('arEditModal')).show();
    });

    $('#arEditForm').on('submit', function (event) {
        event.preventDefault();
        const form = $(this);
        $.ajax({
            url: form.data('url'),
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': token },
            data: form.serialize() + '&_method=PUT&_token=' + encodeURIComponent(token)
        }).done(function (res) {
            bootstrap.Modal.getOrCreateInstance(document.getElementById('arEditModal')).hide();
            window.toast((res && res.message) || @json(__('Advance updated.')));
            window.location.reload();
        }).fail(function (xhr) {
            window.toast(failMsg(xhr, @json(__('Could not update this advance.'))), 'er');
        });
    });

    detail.on('click', '.ar-delete', function () {
        const url = this.getAttribute('data-url');
        const go = function () {
            $.ajax({
                url: url,
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': token },
                data: { _token: token, _method: 'DELETE' }
            }).done(function (res) {
                window.toast((res && res.message) || @json(__('Advance deleted.')));
                window.location.reload();
            }).fail(function (xhr) {
                window.toast(failMsg(xhr, @json(__('Could not delete this advance.'))), 'er');
            });
        };
        if (window.askConfirm) {
            window.askConfirm(@json(__('Delete this advance permanently? Any pending sheet plans for it will recalculate.')), { label: @json(__('Delete')), danger: true }).then(function (ok) {
                if (ok) go();
            });
            return;
        }
        go();
    });
})(jQuery);
</script>
@endpush
@endif
