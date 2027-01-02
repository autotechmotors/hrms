<style>
.st-page,.st-workspace,.st-content,.st-config,.st-config .cb,.st-page .st-stat { min-width:0 }
.st-page [data-settings-panel][hidden],.st-page .st-mobile-nav { display:none }
.st-heading { align-items:center;gap:8px;flex-wrap:wrap }
.st-zone { display:flex;align-items:center;gap:7px;font-size:12px;color:var(--mu) }
.st-workspace { display:grid;grid-template-columns:clamp(218px,20vw,278px) minmax(0,1fr);align-items:start;gap:20px }
.st-nav { position:sticky;top:76px;display:grid;gap:4px;padding:10px;border-radius:16px }
.st-group { padding:10px 12px 6px;font-size:10px;font-weight:700;color:var(--mu);letter-spacing:.1em;text-transform:uppercase }
.st-group:not(:first-child) { margin-top:6px;border-top:1px solid var(--bd);padding-top:16px }
.st-nav button { display:flex;align-items:center;gap:11px;padding:12px;border:0;border-radius:10px;background:transparent;color:var(--mu);text-align:left;font-weight:600;cursor:pointer }
.st-nav button span { flex:1 }
.st-nav button:hover { background:var(--bg);color:var(--tx) }
.st-nav button[aria-current=true] { background:var(--as);color:var(--ac) }
.st-nav button svg:last-child { opacity:.42 }
.st-nav button b { padding:2px 7px;border-radius:14px;background:var(--wns);color:var(--wn);font-size:11px }
.st-nav button.is-edited span::after { content:"";display:inline-block;border-radius:50%;width:6px;height:6px;background:var(--ac);margin:0 0 2px 7px }
.st-config>header { display:flex;justify-content:flex-start;align-items:center;gap:14px;padding:22px 24px;border-bottom:1px solid var(--bd) }
.st-symbol { flex:none;display:grid;place-items:center;background:var(--as);color:var(--ac);border-radius:13px;width:44px;height:44px }
.st-config>header h3 { font-size:17px;margin:0 0 4px }
.st-config>header p,.st-config .form-text { color:var(--mu);font-size:12px;line-height:1.6;margin:4px 0 0 }
.st-page .st-config .cb { display:grid;gap:18px;padding:24px;margin:0 }
.st-config .st-brand { align-items:flex-start;gap:24px }
.st-config .st-brand-fields { max-width:600px;display:grid;gap:8px }
.st-config .st-brand .brand-icon { width:86px;height:86px;border-radius:20px;object-fit:contain;padding:9px;background:var(--sf) }
.st-return-note { padding:14px 16px;border-radius:12px;background:var(--bg) }
.st-config .st-notes { background:var(--bg);padding:15px 20px 15px 32px;border-radius:12px;line-height:1.6 }
.st-config .st-shift-grid { max-width:none;margin:10px 0 }
.st-config input[type=number] { max-width:240px }
.st-page .st-actions { display:flex;align-items:center;justify-content:space-between;gap:8px;padding:16px 24px;border-top:1px solid var(--bd);color:var(--mu);font-size:12px }
.st-actions .is-saved { color:var(--ok) }
.st-content .st-stat { padding:24px;gap:8px }
.st-content .st-act { max-width:540px }
.st-content .st-idle { margin:0 }
.st-config + .st-stat { margin-top:14px }
@media(max-width:960px) {
    .st-workspace { grid-template-columns:minmax(0,1fr);gap:12px }
    .st-page .st-nav { display:none }
    .st-page .st-mobile-nav { display:block;appearance:auto;width:100%;font-weight:650;background-color:var(--sf);color:var(--tx) }
}
@media(max-width:620px) {
    .st-config>header,.st-page .st-config .cb,.st-content .st-stat,.st-page .st-actions { padding:15px }
    .st-config>header { align-items:flex-start;gap:10px;flex-wrap:nowrap }
    .st-config>header h3 { font-size:15px }
    .st-symbol { width:34px;height:34px;border-radius:10px }
    .st-zone { font-size:11px }
    .st-config .st-brand { display:grid;grid-template-columns:minmax(0,1fr);gap:12px }
    .st-config .st-brand .brand-icon { width:58px;height:58px }
    .st-config .st-shift-grid { grid-template-columns:minmax(0,1fr) }
    .st-config .st-ip-row { flex-wrap:wrap }
    .st-config .st-ip-row input { flex:1;min-width:120px }
    .st-page .form-control { max-width:100% }
}
</style>
