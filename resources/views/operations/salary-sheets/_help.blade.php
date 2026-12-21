@php
    $wide = $wide ?? false;
    $id = $id ?? 'sgSheetHelp';
    $popId = $id.'Pop';
    $btnId = $id.'Btn';
@endphp
<div class="sg-help {{ $wide ? 'is-wide' : '' }}" id="{{ $id }}">
    <button class="sg-info" id="{{ $btnId }}" type="button" aria-label="{{ __('How this sheet is read') }}" aria-expanded="false" aria-controls="{{ $popId }}">
        <x-i name="help" :size="15" />
    </button>
    <div class="sg-pop sg-pop-sheet" id="{{ $popId }}" hidden>
        <div class="sg-pop-block">
            <h4>{{ __('Pay rules') }}</h4>
            <ul class="sg-pop-list">
                <li>Day pay = monthly salary ÷ the real days in that month.</li>
                <li>Completing Sunday pays the same day as completing Monday.</li>
                <li>A night shift does not work Sunday: that day is paid and has no cutoff.</li>
                <li>Late and early minutes are cut at the Monday–Saturday minute rate.</li>
                <li>A missing punch on a working day cuts the whole day.</li>
                <li>A public holiday and a person’s own paid day pay the full day.</li>
                <li>Unpaid leave pays nothing.</li>
                <li>Overtime before the shift start, and after the shift end, is a separate line.</li>
                <li>An approved advance stays outstanding. This sheet plans a recovery, defaulting to what this month can pay. You can edit it before approval. The rest carries forward.</li>
                <li>Excel and PDF next to a name download that person’s full sheet.</li>
            </ul>
        </div>
        <div class="sg-pop-block">
            <h4>{{ __('Status tags') }}</h4>
            <dl class="sg-tags">
                <div><dt>P</dt><dd>Present — punched in and counted as worked</dd></div>
                <div><dt>A</dt><dd>Absent — working day with no valid punch; full day cutoff</dd></div>
                <div><dt>L</dt><dd>Leave — approved paid leave; no salary cutoff</dd></div>
                <div><dt>UL</dt><dd>Unpaid leave — leave with salary cutoff</dd></div>
                <div><dt>H</dt><dd>Holiday — company / own paid holiday (or holiday cutoff when marked)</dd></div>
                <div><dt>N</dt><dd>Sunday off — paid day off, no punch needed</dd></div>
                <div><dt>BJ</dt><dd>Before pay start — before joining date, or before the first salary start if that is earlier; not paid</dd></div>
                <div><dt>NS</dt><dd>No salary — no monthly salary amount set for that date; not paid</dd></div>
            </dl>
            <p class="sg-pop-note">The day grid also names the holiday, the leave, and any gate pass. Late and early leave are minutes against the clock window.</p>
        </div>
    </div>
</div>
@once
    @push('scripts')
    <script>
    (function () {
        document.querySelectorAll('.sg-help').forEach(function (wrap) {
            if (wrap.dataset.bound === '1') return;
            wrap.dataset.bound = '1';
            var btn = wrap.querySelector('.sg-info');
            var pop = wrap.querySelector('.sg-pop');
            if (!btn || !pop) return;
            var pinned = false;
            function show() {
                pop.hidden = false;
                btn.classList.add('is-open');
            }
            function hide() {
                if (pinned) return;
                pop.hidden = true;
                btn.classList.remove('is-open');
                btn.setAttribute('aria-expanded', 'false');
            }
            wrap.addEventListener('mouseenter', show);
            wrap.addEventListener('mouseleave', hide);
            btn.addEventListener('click', function (event) {
                event.preventDefault();
                event.stopPropagation();
                pinned = !pinned;
                if (pinned) {
                    show();
                    btn.setAttribute('aria-expanded', 'true');
                    return;
                }
                pop.hidden = true;
                btn.classList.remove('is-open');
                btn.setAttribute('aria-expanded', 'false');
            });
            pop.addEventListener('click', function (event) { event.stopPropagation(); });
            document.addEventListener('click', function () {
                if (!pinned) return;
                pinned = false;
                hide();
            });
            document.addEventListener('keydown', function (event) {
                if (event.key !== 'Escape' || pop.hidden) return;
                pinned = false;
                hide();
            });
        });
    })();
    </script>
    @endpush
@endonce
