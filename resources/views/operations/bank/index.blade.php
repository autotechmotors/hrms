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
                            <span class="bk-tiprow"><em>2</em><span><b>{{ __('Prepare file') }}</b> — {{ __('Pick one or more approved salary sheets, the real pay-from account, and date. Ready people and missing bank stay apart.') }}</span></span>
                            <span class="bk-tiprow"><em>3</em><span><b>{{ __('Kotak Excel') }}</b> — {{ __('Download Kotak to Kotak and Kotak to Other bank files directly from Payment files.') }}</span></span>
                        </span>
                    </button>
                </h1>
                <p>{{ __('Prepare bulk Kotak payout Excel files from one or multiple approved salary sheets. Each row uses that person’s net pay, from the company account to their payout account.') }}</p>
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
                <b id="bkStatAccounts">{{ $accounts->count() }}</b>
                <span id="bkStatPrimaryMask">{{ $primary ? $primary->label.' · '.$primary->masked_account : __('Add an account to pay from') }}</span>
            </div>
            <div class="card kp">
                <small>{{ __('Primary') }}</small>
                <b id="bkStatPrimaryBank">{{ $primary ? $primary->bank_name : '—' }}</b>
                <span id="bkStatPrimaryIfsc">{{ $primary ? ($primary->ifsc ?: __('IFSC optional')) : __('No primary yet') }}</span>
            </div>
            <div class="card kp">
                <small>{{ __('Ready files') }}</small>
                <b id="bkStatDrafts">{{ $draftCount }}</b>
                <span>{{ __('Draft — download and upload to the bank') }}</span>
            </div>
            <div class="card kp">
                <small>{{ __('Downloaded') }}</small>
                <b id="bkStatExported">{{ $exportedCount }}</b>
                <span>{{ __('Already marked exported') }}</span>
            </div>
        </div>

        @if($canEdit)
            <section class="card bk-panel bk-prepare">
                <header>
                    <div>
                        <h3>{{ __('Prepare bulk payment file') }}</h3>
                        <p>{{ __('Select one or multiple approved salary sheets. Ready people split automatically into Kotak to Kotak and Kotak to Other exports.') }}</p>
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
                            <div class="mb-3 bk-sheets-field">
                                <label class="form-label" for="salary_sheet_ids">{{ __('Approved salary sheet') }} <span class="text-danger">*</span></label>
                                <select
                                    name="salary_sheet_ids[]"
                                    id="salary_sheet_ids"
                                    class="form-select @if($errors->has('salary_sheet_ids') || $errors->has('salary_sheet_ids.*')) is-invalid @endif"
                                    multiple
                                    required
                                    data-search
                                    data-placeholder="{{ __('Select approved salary sheets') }}"
                                    data-preview-url="{{ route('bank.preview') }}"
                                >
                                    @foreach($sheets as $sheet)
                                        <option value="{{ $sheet->id }}" @selected(in_array((int) $sheet->id, $pickedSheetIds, true))>
                                            {{ $sheet->title }} · {{ $sheet->starts_on->format('d M') }}–{{ $sheet->ends_on->format('d M Y') }} · {{ $sheet->lines_count }} {{ __('people') }}
                                        </option>
                                    @endforeach
                                </select>
                                @error('salary_sheet_ids')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                @error('salary_sheet_ids.*')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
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
                                    <span id="bkPreviewCounts">
                                        @if(!empty($pickedSheetIds))
                                            {{ $readyCount }} {{ __('ready') }} ({{ $kotakCount }} {{ __('Kotak') }} · {{ $otherCount }} {{ __('Other') }}) · {{ $missingCount }} {{ __('missing bank') }}@if(($reviewCount ?? 0) > 0) · {{ $reviewCount }} {{ __('payroll review') }}@endif.
                                        @endif
                                    </span>
                                    {{ __('Creates a draft file. Ready rows debit the company account you pick.') }}
                                </span>
                            </div>
                        </form>
                    @endif
                </div>
            </section>
        @endif

        <section class="card bk-panel" id="bkAccountsSection">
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
                    <div class="bk-accounts" id="bkAccountsGrid">
                        @foreach($accounts as $account)
                            <article class="bk-account @if($account->is_primary) is-primary @endif" data-account-id="{{ $account->id }}">
                                <div class="bk-account-top">
                                    <div>
                                        <h4>{{ $account->label }}</h4>
                                        <p>{{ $account->account_holder }}</p>
                                    </div>
                                    <div class="bk-account-actions">
                                        @if($account->is_primary)
                                            <span class="b ok bk-primary-badge">{{ __('Primary') }}</span>
                                        @endif
                                        @if($canEdit)
                                            <form
                                                class="bk-inline-form js-bk-ajax-delete"
                                                method="post"
                                                action="{{ route('bank.accounts.destroy', $account) }}"
                                                data-bk-kind="account"
                                                data-bk-id="{{ $account->id }}"
                                                data-bk-confirm="{{ __('Delete company account :label?', ['label' => $account->label]) }}"
                                            >
                                                @csrf
                                                @method('delete')
                                                <button
                                                    type="submit"
                                                    class="btn sm ic bk-del-btn"
                                                    title="{{ __('Delete company account') }}"
                                                    aria-label="{{ __('Delete company account') }}"
                                                >
                                                    <x-i name="trash" :size="14" />
                                                </button>
                                            </form>
                                        @endif
                                    </div>
                                </div>
                                <dl class="bk-account-meta">
                                    <div><dt>{{ __('Bank') }}</dt><dd>{{ $account->bank_name }}</dd></div>
                                    <div><dt>{{ __('Branch') }}</dt><dd>{{ $account->branch_name ?: '—' }}</dd></div>
                                    <div><dt>{{ __('Account') }}</dt><dd class="bk-num">{{ $account->masked_account }}</dd></div>
                                    <div><dt>{{ __('IFSC') }}</dt><dd class="bk-num">{{ $account->ifsc ?: '—' }}</dd></div>
                                    <div><dt>{{ __('GST') }}</dt><dd>{{ $account->gst_number ?: '—' }}</dd></div>
                                </dl>
                            </article>
                        @endforeach
                    </div>
                @endif
            </div>
        </section>

        <section class="card bk-panel" id="bkBatchesSection">
            <header>
                <div>
                    <h3>{{ __('Payment files') }}</h3>
                    <p>{{ __('Download Kotak to Kotak and Kotak to Other Excel files and upload them to the bank. Download marks the file as exported.') }}</p>
                </div>
            </header>
            <div class="cb">
                @if($batches->isEmpty())
                    <div class="bk-empty">
                        <b>{{ __('No payment files yet') }}</b>
                        <p>{{ __('Prepare a bulk file from one or more approved salary sheets above.') }}</p>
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
                            <tbody id="bkBatchesBody">
                            @foreach($batches as $batch)
                                @php
                                    $batchSheets = $batch->getAttribute('sheets_collection') ?? collect();
                                    $minStart = $batchSheets->pluck('starts_on')->filter()->sort()->first() ?? $batch->sheet?->starts_on;
                                    $maxEnd = $batchSheets->pluck('ends_on')->filter()->sort()->last() ?? $batch->sheet?->ends_on;
                                    $sheetTitles = $batchSheets->pluck('title')->filter()->values();
                                    if ($sheetTitles->isEmpty() && $batch->sheet?->title) {
                                        $sheetTitles = collect([$batch->sheet->title]);
                                    }
                                    $kotakRows = (int) ($batch->getAttribute('kotak_count') ?? 0);
                                    $otherRows = (int) ($batch->getAttribute('other_count') ?? 0);
                                @endphp
                                <tr data-batch-id="{{ $batch->id }}" data-status="{{ $batch->status }}">
                                    <td>
                                        <b class="bk-period">{{ $minStart && $maxEnd ? $minStart->format('d M').'–'.$maxEnd->format('d M Y') : ($batch->run ? \Carbon\Carbon::create($batch->run->period_year, $batch->run->period_month, 1)->format('M Y') : '—') }}</b>
                                        @if($sheetTitles->isNotEmpty())
                                            <small class="bk-sub">{{ $sheetTitles->implode(' · ') }}</small>
                                        @endif
                                    </td>
                                    <td>{{ $batch->lines_count }}</td>
                                    <td>{{ $batch->account?->label ?: '—' }}</td>
                                    <td>{{ $batch->scheduled_on->format('d M Y') }}</td>
                                    <td class="bk-amt">₹{{ number_format((float) $batch->total, 2) }}</td>
                                    <td>
                                        <span class="b bk-status-pill {{ $batch->status === 'exported' ? 'ok' : 'wn' }}">
                                            {{ $batch->status === 'exported' ? __('Downloaded') : __('Ready') }}
                                        </span>
                                    </td>
                                    <td class="bk-row-act">
                                        @if($canEdit)
                                            <div class="bk-row-btns">
                                                <a class="btn sm pr js-bk-export" href="{{ route('bank.export', ['batch' => $batch, 'format' => 'kotak']) }}" title="{{ __('Download Kotak to Kotak Excel') }}">
                                                    <x-i name="dl" :size="14" /> {{ __('Kotak to Kotak') }} <small class="bk-cnt">({{ $kotakRows }})</small>
                                                </a>
                                                <a class="btn sm js-bk-export" href="{{ route('bank.export', ['batch' => $batch, 'format' => 'other']) }}" title="{{ __('Download Kotak to Other Excel') }}">
                                                    <x-i name="dl" :size="14" /> {{ __('Kotak to Other') }} <small class="bk-cnt">({{ $otherRows }})</small>
                                                </a>
                                                <form
                                                    class="bk-inline-form js-bk-ajax-delete"
                                                    method="post"
                                                    action="{{ route('bank.batches.destroy', $batch) }}"
                                                    data-bk-kind="batch"
                                                    data-bk-id="{{ $batch->id }}"
                                                    data-bk-confirm="{{ __('Delete this payment file?') }}"
                                                >
                                                    @csrf
                                                    @method('delete')
                                                    <button
                                                        type="submit"
                                                        class="btn sm ic bk-del-btn"
                                                        title="{{ __('Delete payment file') }}"
                                                        aria-label="{{ __('Delete payment file') }}"
                                                    >
                                                        <x-i name="trash" :size="14" />
                                                    </button>
                                                </form>
                                            </div>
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
                            <x-text-field name="ifsc" :label="__('IFSC')" :placeholder="__('Optional')" />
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

        const $sheetPick = $('#salary_sheet_ids');
        const $previewBox = $('#bkPreviewCounts');
        let previewReq = null;
        if ($sheetPick.length) {
            $sheetPick.on('change', function () {
                const ids = ($sheetPick.val() || []).filter(Boolean);
                const previewUrl = $sheetPick.data('preview-url');
                if (previewReq) {
                    previewReq.abort();
                }
                if (!ids.length) {
                    $previewBox.text('');
                    return;
                }
                previewReq = $.ajax({
                    url: previewUrl,
                    data: { salary_sheet_ids: ids },
                    headers: { 'Accept': 'application/json' },
                }).done(function (res) {
                    let line = res.ready + ' ready (' + res.kotak + ' Kotak · ' + res.other + ' Other) · ' + res.missing + ' missing bank';
                    if (Number(res.review || 0) > 0) {
                        line += ' · ' + res.review + ' payroll review';
                    }
                    $previewBox.text(line + '. ');
                });
            });
        }

        const refreshBatchStats = () => {
            const $rows = $('#bkBatchesBody tr[data-batch-id]');
            const exported = $rows.filter('[data-status="exported"]').length;
            const drafts = $rows.length - exported;
            $('#bkStatDrafts').text(drafts);
            $('#bkStatExported').text(exported);
        };

        $(document).on('click', '.js-bk-export', function () {
            const $row = $(this).closest('tr[data-batch-id]');
            if ($row.length && $row.attr('data-status') !== 'exported') {
                $row.attr('data-status', 'exported');
                $row.find('.bk-status-pill').removeClass('wn').addClass('ok').text(@json(__('Downloaded')));
                refreshBatchStats();
            }
        });

        $(document).on('submit', '.js-bk-ajax-delete', function (event) {
            event.preventDefault();
            const form = this;
            const $form = $(form);
            if ($form.data('busy')) return;

            const message = $form.attr('data-bk-confirm') || @json(__('Are you sure you want to delete this item?'));
            const runDelete = () => {
                $form.data('busy', true);
                const $btn = $form.find('button[type="submit"]').prop('disabled', true);
                $.ajax({
                    url: $form.attr('action'),
                    method: 'POST',
                    data: $form.serialize(),
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                }).done(function (res) {
                    if (window.toast && res?.message) {
                        window.toast(res.message, 'ok');
                    }
                    const kind = $form.attr('data-bk-kind');
                    const id = $form.attr('data-bk-id');
                    if (kind === 'account') {
                        const $card = $form.closest('.bk-account');
                        $card.remove();
                        const remaining = $('#bkAccountsGrid .bk-account').length;
                        if (remaining === 0) {
                            window.location.reload();
                            return;
                        }
                        $('#bkStatAccounts').text(remaining);
                        $('[name="company_bank_account_id"] option[value="' + id + '"]').remove();
                        $('[name="company_bank_account_id"]').trigger('change.select2');
                        if (res?.primary) {
                            $('#bkStatPrimaryMask').text(res.primary.label + ' · ' + res.primary.masked_account);
                            $('#bkStatPrimaryBank').text(res.primary.bank_name);
                            $('#bkStatPrimaryIfsc').text(res.primary.ifsc || '—');
                            const $nextCard = $('#bkAccountsGrid .bk-account[data-account-id="' + res.primary.id + '"]');
                            $('#bkAccountsGrid .bk-account').removeClass('is-primary').find('.bk-primary-badge').remove();
                            $nextCard.addClass('is-primary');
                            if (!$nextCard.find('.bk-primary-badge').length) {
                                $nextCard.find('.bk-account-actions').prepend('<span class="b ok bk-primary-badge">' + @json(__('Primary')) + '</span>');
                            }
                        }
                    } else if (kind === 'batch') {
                        $form.closest('tr[data-batch-id]').remove();
                        if ($('#bkBatchesBody tr[data-batch-id]').length === 0) {
                            window.location.reload();
                            return;
                        }
                        refreshBatchStats();
                    }
                }).fail(function (xhr) {
                    const msg = xhr?.responseJSON?.message || @json(__('Could not delete item.'));
                    if (window.toast) {
                        window.toast(msg, 'er');
                    } else {
                        alert(msg);
                    }
                }).always(function () {
                    $form.data('busy', false);
                    $btn.prop('disabled', false);
                });
            };

            if (window.askConfirm) {
                window.askConfirm(message, { danger: true, label: @json(__('Delete')) }).then(function (ok) {
                    if (ok) runDelete();
                });
            } else if (window.confirm(message)) {
                runDelete();
            }
        });
    })(window.jQuery);
</script>
@endpush
