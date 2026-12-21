@extends('layouts.app')
@section('title', __('Bank Transfers'))
@section('content')
    @php
        $primary = $accounts->firstWhere('is_primary', true) ?? $accounts->first();
        $draftCount = $batches->where('status', '!=', 'exported')->count();
        $exportedCount = $batches->where('status', 'exported')->count();
    @endphp

    <div class="bk-page">
        <div class="ph">
            <div>
                <h1>{{ __('Bank Transfers') }}
                    <button type="button" class="bk-i" aria-label="{{ __('How bank payout works') }}">i
                        <span class="bk-tipbox" hidden>
                            <b>{{ __('How bank payout works') }}</b>
                            <span class="bk-tiprow"><em>1</em><span><b>{{ __('Company account') }}</b> — {{ __('Add the account that will debit the salary.') }}</span></span>
                            <span class="bk-tiprow"><em>2</em><span><b>{{ __('Prepare file') }}</b> — {{ __('Pick an approved salary sheet, the real pay-from account, and date. Ready people and missing bank stay apart.') }}</span></span>
                            <span class="bk-tiprow"><em>3</em><span><b>{{ __('Download Excel') }}</b> — {{ __('Upload the Ready sheet. Missing bank is a second sheet, not a blank payout row.') }}</span></span>
                        </span>
                    </button>
                </h1>
                <p>{{ __('Prepare one Excel file from an approved salary sheet. Each line is that person’s net pay, from the company account to their payout account. HRMS does not send money — you upload the file to the bank.') }}</p>
            </div>
            @if($canEdit)
                <div class="bk-ops">
                    <button class="btn pr" type="button" data-bs-toggle="modal" data-bs-target="#companyAccountModal">
                        <x-i name="plus" :size="14" /> {{ __('Add company account') }}
                    </button>
                </div>
            @endif
        </div>

        @include('operations.errors')

        @if($placeholderDebit)
            <div class="bk-empty" role="status">
                <b>{{ __('Put the real debit account') }}</b>
                <p>{{ __('The company pay-from account is still a sample. Save the real bank, account number, and IFSC before you prepare a salary file.') }}</p>
            </div>
        @endif

        <div class="bk-stats g c4">
            <div class="card kp">
                <small>{{ __('Company accounts') }}</small>
                <b>{{ $accounts->count() }}</b>
                <span>{{ $primary ? $primary->label.' · '.$primary->masked_account : __('Add an account to pay from') }}</span>
            </div>
            <div class="card kp">
                <small>{{ __('Primary') }}</small>
                <b>{{ $primary ? $primary->bank_name : '—' }}</b>
                <span>{{ $primary ? $primary->ifsc : __('No primary yet') }}</span>
            </div>
            <div class="card kp">
                <small>{{ __('Ready files') }}</small>
                <b>{{ $draftCount }}</b>
                <span>{{ __('Draft — download and upload to the bank') }}</span>
            </div>
            <div class="card kp">
                <small>{{ __('Downloaded') }}</small>
                <b>{{ $exportedCount }}</b>
                <span>{{ __('Already marked exported') }}</span>
            </div>
        </div>

        @if($canEdit)
            <section class="card bk-panel bk-prepare">
                <header>
                    <div>
                        <h3>{{ __('Prepare bulk payment file') }}</h3>
                        <p>{{ __('Only approved salary sheets appear. Ready people go on the bank file. Missing bank stay on their own sheet.') }}</p>
                    </div>
                </header>
                <div class="cb">
                    @if($sheets->isEmpty())
                        <div class="bk-empty">
                            <b>{{ __('No approved salary sheet yet') }}</b>
                            <p>{{ __('Approve a salary sheet first. Pending sheets cannot build a bank file.') }}</p>
                            <a class="btn" href="{{ route('salary-sheets.index') }}">{{ __('Open salary sheets') }}</a>
                        </div>
                    @elseif($accounts->isEmpty())
                        <div class="bk-empty">
                            <b>{{ __('Add a company account first') }}</b>
                            <p>{{ __('You need a debit account before you can prepare a file.') }}</p>
                            <button class="btn pr" type="button" data-bs-toggle="modal" data-bs-target="#companyAccountModal">{{ __('Add company account') }}</button>
                        </div>
                    @else
                        <form class="bk-form g c3" method="post" action="{{ route('bank.batches.store') }}">
                            @csrf
                            <x-select-field name="salary_sheet_id" :label="__('Approved salary sheet')" required>
                                <option value="">{{ __('Select sheet') }}</option>
                                @foreach($sheets as $sheet)
                                    <option value="{{ $sheet->id }}" @selected((string) old('salary_sheet_id', $pickedSheetId) === (string) $sheet->id)>
                                        {{ $sheet->title }} · {{ $sheet->starts_on->format('d M') }}–{{ $sheet->ends_on->format('d M Y') }} · {{ $sheet->lines_count }} {{ __('people') }}
                                    </option>
                                @endforeach
                            </x-select-field>
                            <x-select-field name="company_bank_account_id" :label="__('Pay from')" required>
                                <option value="">{{ __('Select account') }}</option>
                                @foreach($accounts as $account)
                                    <option value="{{ $account->id }}" @selected((string) old('company_bank_account_id') === (string) $account->id || (! old('company_bank_account_id') && $account->is_primary))>
                                        {{ $account->label }} · {{ $account->masked_account }}@if($account->is_primary) · {{ __('Primary') }}@endif
                                    </option>
                                @endforeach
                            </x-select-field>
                            <x-text-field name="scheduled_on" :label="__('Date on the file')" type="date" :value="old('scheduled_on', now()->toDateString())" required />
                            <div class="bk-form-act">
                                <button class="btn pr" type="submit">{{ __('Prepare bulk file') }}</button>
                                <span class="mu">
                                    @if($pickedSheetId)
                                        {{ $readyCount }} {{ __('ready') }} · {{ $missingCount }} {{ __('missing bank') }}@if(($reviewCount ?? 0) > 0) · {{ $reviewCount }} {{ __('payroll review') }}@endif.
                                    @endif
                                    {{ __('Creates a draft file. Ready rows debit the company account you pick.') }}
                                </span>
                            </div>
                        </form>
                    @endif
                </div>
            </section>
        @endif

        <section class="card bk-panel">
            <header>
                <div>
                    <h3>{{ __('Company accounts') }}</h3>
                    <p>{{ __('Only the last four digits are shown. The full number stays encrypted.') }}</p>
                </div>
                @if($canEdit)
                    <button class="btn sm" type="button" data-bs-toggle="modal" data-bs-target="#companyAccountModal">
                        <x-i name="plus" :size="14" /> {{ __('Add') }}
                    </button>
                @endif
            </header>
            <div class="cb">
                @if($accounts->isEmpty())
                    <div class="bk-empty">
                        <b>{{ __('No company account yet') }}</b>
                        <p>{{ __('Add the account the company pays salary from.') }}</p>
                        @if($canEdit)
                            <button class="btn pr" type="button" data-bs-toggle="modal" data-bs-target="#companyAccountModal">{{ __('Add company account') }}</button>
                        @endif
                    </div>
                @else
                    <div class="bk-accounts">
                        @foreach($accounts as $account)
                            <article class="bk-account @if($account->is_primary) is-primary @endif">
                                <div class="bk-account-top">
                                    <div>
                                        <h4>{{ $account->label }}</h4>
                                        <p>{{ $account->account_holder }}</p>
                                    </div>
                                    @if($account->is_primary)
                                        <span class="b ok">{{ __('Primary') }}</span>
                                    @endif
                                </div>
                                <dl class="bk-account-meta">
                                    <div><dt>{{ __('Bank') }}</dt><dd>{{ $account->bank_name }}</dd></div>
                                    <div><dt>{{ __('Branch') }}</dt><dd>{{ $account->branch_name ?: '—' }}</dd></div>
                                    <div><dt>{{ __('Account') }}</dt><dd class="bk-num">{{ $account->masked_account }}</dd></div>
                                    <div><dt>{{ __('IFSC') }}</dt><dd class="bk-num">{{ $account->ifsc }}</dd></div>
                                    <div><dt>{{ __('GST') }}</dt><dd>{{ $account->gst_number ?: '—' }}</dd></div>
                                </dl>
                            </article>
                        @endforeach
                    </div>
                @endif
            </div>
        </section>

        <section class="card bk-panel">
            <header>
                <div>
                    <h3>{{ __('Payment files') }}</h3>
                    <p>{{ __('Download the Excel and upload it at the bank. Download marks the file as exported.') }}</p>
                </div>
            </header>
            <div class="cb">
                @if($batches->isEmpty())
                    <div class="bk-empty">
                        <b>{{ __('No payment files yet') }}</b>
                        <p>{{ __('Prepare a bulk file from an approved salary sheet above.') }}</p>
                    </div>
                @else
                    <div class="tw bk-files">
                        <table>
                            <thead>
                            <tr>
                                <th>{{ __('Period') }}</th>
                                <th>{{ __('People') }}</th>
                                <th>{{ __('Pay from') }}</th>
                                <th>{{ __('Date on file') }}</th>
                                <th>{{ __('Total') }}</th>
                                <th>{{ __('Status') }}</th>
                                <th></th>
                            </tr>
                            </thead>
                            <tbody>
                            @foreach($batches as $batch)
                                <tr>
                                    <td>
                                        <b class="bk-period">{{ $batch->sheet ? $batch->sheet->starts_on->format('d M').'–'.$batch->sheet->ends_on->format('d M Y') : ($batch->run ? \Carbon\Carbon::create($batch->run->period_year, $batch->run->period_month, 1)->format('M Y') : '—') }}</b>
                                        @if($batch->sheet?->title)
                                            <small class="bk-sub">{{ $batch->sheet->title }}</small>
                                        @endif
                                    </td>
                                    <td>{{ $batch->lines_count }}</td>
                                    <td>{{ $batch->account?->label ?: '—' }}</td>
                                    <td>{{ $batch->scheduled_on->format('d M Y') }}</td>
                                    <td class="bk-amt">₹{{ number_format((float) $batch->total, 2) }}</td>
                                    <td>
                                        <span class="b {{ $batch->status === 'exported' ? 'ok' : 'wn' }}">
                                            {{ $batch->status === 'exported' ? __('Downloaded') : __('Ready') }}
                                        </span>
                                    </td>
                                    <td class="bk-row-act">
                                        @if($canEdit)
                                            <a class="btn sm pr" href="{{ route('bank.export', $batch) }}">
                                                <x-i name="dl" :size="14" /> {{ __('Download Excel') }}
                                            </a>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </section>
    </div>

    @if($canEdit)
        <div class="modal fade" id="companyAccountModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered modal-lg">
                <form class="modal-content bk-modal" method="post" action="{{ route('bank.accounts.store') }}">
                    @csrf
                    <div class="modal-header">
                        <div>
                            <h5 class="modal-title">{{ __('Add company account') }}</h5>
                            <p class="bk-modal-sub">{{ __('This is the debit account for bulk salary files. Only the last four digits are shown later.') }}</p>
                        </div>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                    </div>
                    <div class="modal-body">
                        <div class="bk-modal-grid">
                            <x-text-field name="label" :label="__('Label')" required placeholder="{{ __('e.g. Salary current') }}" />
                            <x-text-field name="account_holder" :label="__('Account holder')" required />
                            <x-text-field name="bank_name" :label="__('Bank')" required />
                            <x-text-field name="branch_name" :label="__('Branch')" />
                            <x-text-field name="account_number" :label="__('Account number')" required autocomplete="off" />
                            <x-text-field name="ifsc" :label="__('IFSC')" required />
                            <x-text-field name="gst_number" :label="__('GST number')" maxlength="15" />
                        </div>
                        <p class="mu bk-hint">{{ __('GST number is optional. A filled GST must match the Indian GSTIN shape.') }}</p>
                        <x-check-field name="is_primary" :label="__('Primary account')" :checked="$accounts->where('is_primary', true)->isEmpty()" />
                        <p class="mu bk-hint">{{ __('Only one company account stays primary. Saving this as primary clears the others.') }}</p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                        <button class="btn pr" type="submit">{{ __('Save account') }}</button>
                    </div>
                </form>
            </div>
        </div>
        @if($errors->hasAny(['label', 'account_holder', 'bank_name', 'branch_name', 'account_number', 'ifsc', 'gst_number']))
            <script>
                document.addEventListener('DOMContentLoaded', function () {
                    var modal = document.getElementById('companyAccountModal');
                    if (modal && window.bootstrap) window.bootstrap.Modal.getOrCreateInstance(modal).show();
                });
            </script>
        @endif
    @endif
@endsection


@push('scripts')
<script>
    (function ($) {
        if (!$) return;
        let tip = null;
        const closeTip = () => {
            if (tip) tip.remove();
            tip = null;
            $('.bk-i.is-on').removeClass('is-on');
        };
        const openTip = ($button, pinned) => {
            closeTip();
            tip = $('<div class="bk-tip" role="tooltip"></div>').html($button.find('.bk-tipbox').html()).appendTo(document.body);
            tip.data('pinned', pinned);
            const rect = $button[0].getBoundingClientRect();
            const width = tip.outerWidth();
            const left = Math.max(8, Math.min(rect.left + window.scrollX - 8, window.scrollX + document.documentElement.clientWidth - width - 8));
            tip.css({left: left, top: rect.bottom + window.scrollY + 6});
            $button.toggleClass('is-on', pinned);
        };
        $(document).on('mouseenter', '.bk-i', function () {
            if (tip && tip.data('pinned')) return;
            openTip($(this), false);
        });
        $(document).on('mouseleave', '.bk-i', function () {
            if (tip && !tip.data('pinned')) closeTip();
        });
        $(document).on('click', '.bk-i', function (event) {
            event.stopPropagation();
            const $button = $(this);
            if ($button.hasClass('is-on')) { closeTip(); return; }
            openTip($button, true);
        });
        $(document).on('click', function (event) {
            if (!$(event.target).closest('.bk-tip, .bk-i').length) closeTip();
        });
        document.addEventListener('scroll', closeTip, true);
        var sheetPick = document.querySelector('[name="salary_sheet_id"]');
        if (sheetPick) {
            sheetPick.addEventListener('change', function () {
                var url = new URL(window.location.href);
                if (this.value) url.searchParams.set('salary_sheet_id', this.value);
                else url.searchParams.delete('salary_sheet_id');
                window.location = url.toString();
            });
        }
    })(window.jQuery);
</script>
@endpush