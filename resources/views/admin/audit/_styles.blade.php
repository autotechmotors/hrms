<style>
.au-page { min-width:0;display:grid;grid-template-columns:minmax(0,1fr);gap:16px }
.au-page .ph { margin:0 }
.au-zone,.au-meta,.au-head span,.au-item small,.au-empty { color:var(--mu);font-size:12px }
.au-zone,.au-buttons,.au-more,.au-head,.au-meta { display:flex;align-items:center;gap:8px }
.au-filters { display:grid;grid-template-columns:1.45fr 1fr 1fr 1.35fr;gap:14px 12px;padding:18px }
.au-filters>label,.au-person { display:grid;gap:5px;color:var(--mu);font-weight:600;font-size:12px;min-width:0;margin:0 }
.au-filters .in,.au-filters .select2-container .select2-selection--single { width:100%;height:40px;min-width:0;color:var(--tx);background:var(--sf);font-size:13px;font-weight:500 }
.au-filters .select2-container { min-width:0;max-width:100% }
.au-filters .select2-selection__rendered { line-height:38px!important }
.au-buttons { align-self:end }
.au-buttons .btn { height:40px }
.au-buttons button { flex:1 }
.au-results { overflow:hidden;min-width:0;scroll-margin-top:82px }
.au-results[aria-busy=true] { opacity:.62;pointer-events:none }
#auError { color:var(--er);margin:0 }
.au-head { padding:14px 18px;gap:14px;flex-wrap:wrap }
.au-head strong { font-size:15px }
.au-head .in { width:auto;margin-left:auto;font-size:12px;height:32px;padding:0 8px }
.au-grid { display:grid;align-items:center;grid-template-columns:1fr 1.55fr 1.45fr 1.12fr 1.8fr .8fr;gap:12px;padding:14px 18px;font-size:13px }
.au-grid>span { overflow-wrap:anywhere;min-width:0 }
.au-titles { background:var(--bg);color:var(--mu);font-size:11px;font-weight:650;letter-spacing:.04em;text-transform:uppercase;padding-block:11px }
.au-item { border-top:1px solid var(--bd) }
.au-item summary { list-style:none;cursor:pointer }
.au-item summary::-webkit-details-marker { display:none }
.au-item summary:hover,.au-item[open] summary,.au-body { background:color-mix(in srgb,var(--bg) 72%,var(--sf)) }
.au-item small { display:block;margin-top:3px;font-size:11.5px }
.au-when { font-variant-numeric:tabular-nums;font-size:12px }
.au-tag { justify-self:start;border-radius:20px;padding:4px 9px;color:var(--ok);background:var(--oks);font-size:11px;font-weight:650 }
.au-tag:is([data-event=viewed],[data-event=downloaded]) { background:#e9efff;color:#36599c }
.au-tag:is([data-event=deleted],[data-event=login_failed],[data-event=mfa_failed]) { background:var(--ers);color:var(--er) }
.au-tag:is([data-event=updated],[data-event=action]) { background:var(--wns);color:var(--wn) }
.au-more { font-size:12px;justify-content:space-between;color:var(--mu) }
.au-item[open] .au-more svg { transform:rotate(180deg) }
.au-meta { flex-wrap:wrap;gap:6px 20px;margin-bottom:10px;overflow-wrap:anywhere }
.au-body { padding:4px 18px 16px }
.au-body p { margin:0;font-size:12px;color:var(--mu) }
.au-diff { display:grid;grid-template-columns:1fr 2fr 2fr;gap:1px;background:var(--bd);border:1px solid var(--bd);border-radius:10px;overflow:hidden;font-size:12px }
.au-diff>* { padding:9px 12px;background:var(--sf);white-space:pre-wrap;overflow-wrap:anywhere;min-width:0 }
.au-diff>b { color:var(--mu);background:var(--bg) }
.au-empty { display:grid;justify-items:center;gap:7px;padding:48px 10px }
.au-empty strong { color:var(--tx);font-size:15px }
@media(max-width:1130px) {
.au-filters { grid-template-columns:repeat(2,minmax(0,1fr)) }
.au-titles { display:none }
.au-item summary { grid-template-columns:minmax(0,1.4fr) minmax(0,1fr);gap:8px 14px;padding:14px }
.au-actor { grid-area:1/1 }
.au-when { grid-area:1/2;text-align:right }
.au-tag { grid-area:2/2;justify-self:end }
.au-more { justify-self:end }
.au-target { color:var(--mu);font-size:12px }
}
@media(max-width:620px) {
.au-zone { display:none }
.au-filters { padding:12px;gap:10px }
.au-search,.au-buttons { grid-column:1/-1 }
.au-head { gap:6px;padding:12px }
.au-head span { order:3;width:100% }
.au-page .in { padding-inline:6px;font-size:12px }
.au-body { padding:4px 10px 12px }
.au-diff { grid-template-columns:1fr 1fr 1fr;font-size:11px }
.au-diff>* { padding:7px }
}
</style>
