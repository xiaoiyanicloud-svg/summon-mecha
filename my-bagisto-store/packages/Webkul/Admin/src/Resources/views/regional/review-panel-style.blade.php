@once
@push('scripts')
    <style>
        dialog.sm-partners {
            --line:#dbe3ed;--panel:#fff;--text:#182c47;--muted:#526782;--accent:#1758cf;--soft:#f4f7fb;
            background:var(--panel);color:var(--text);font-size:14px;line-height:1.55;text-align:start;
            position:fixed;inset:0;margin:auto;width:min(1120px,95vw);height:min(820px,91dvh);max-height:94dvh;
            border:1px solid var(--line);border-radius:14px;white-space:normal;overflow:hidden;
            overflow-wrap:anywhere;box-shadow:0 18px 72px #0b1d3933
        }
        .dark dialog.sm-partners {--line:#334760;--panel:#101e31;--text:#edf3ff;--muted:#afbed5;--accent:#95bcff;--soft:#182c45}
        dialog.sm-partners[open] {display:flex;flex-direction:column}
        .sm-partners::backdrop {background:#11284680}
        .sm-partners .pd-heading {display:flex;gap:12px;align-items:center;padding:16px 20px;border-bottom:1px solid var(--line)}
        .sm-partners .pd-heading div {flex:1}
        .sm-partners strong {font-size:19px;line-height:1.4}
        .sm-partners small {display:block;font-size:13px;color:var(--muted);margin-top:3px}
        .sm-partners .pd-columns {display:grid;grid-template-columns:minmax(275px,30%) minmax(0,1fr);flex:1;min-height:0}
        .sm-partners .pd-directory,.sm-partners .pd-sheet {overflow:auto;padding:18px;overscroll-behavior:contain}
        .sm-partners .pd-directory {border-inline-end:1px solid var(--line);background:var(--soft)}
        .sm-partners [data-partner-find] {display:flex;gap:6px}
        .sm-partners [data-partner-find] input {flex:1;min-width:0}
        .sm-partners :is(button,select,input,textarea) {background:var(--panel);color:inherit;border:1px solid var(--line);padding:8px 11px;border-radius:7px;max-width:100%}
        .sm-partners button:hover,.sm-partners button[aria-current=true] {border-color:var(--accent);color:var(--accent)}
        .sm-partners .pd-primary {background:#1758cf;color:white;border-color:#1758cf}
        .sm-partners .pd-primary:hover {background:#1345a7;color:white}
        .sm-partners [data-partner-list] button {display:block;text-align:start;width:100%;font-weight:600;line-height:1.5;margin-top:9px}
        .sm-partners [data-partner-create],.sm-partners [data-partner-next] {width:100%;margin-top:10px}
        .sm-partners [data-partner-list] small {font-weight:400}
        .sm-partners .pd-sheet h3 {font-size:16px;font-weight:600;margin:18px 0 7px}
        .sm-partners .pd-sheet form {display:grid;gap:12px;padding-top:14px}
        .sm-partners .pd-sheet label {display:grid;gap:5px}
        .sm-partners .pd-sheet input,.sm-partners .pd-sheet textarea {font-family:inherit;width:100%;min-width:0}
        .sm-partners .pd-sheet button {justify-self:start;margin-top:7px}
        .sm-partners .pd-card {padding:12px 14px;border:1px solid var(--line);border-radius:9px;margin:8px 0}
        .sm-partners .pd-card b {display:block}
        .sm-partners .pd-badge {background:var(--soft);padding:3px 9px;border-radius:6px;color:var(--accent);display:inline-block;margin-inline-start:10px}
        .sm-partners .pd-warn {color:#ab3c10;background:#fff1e6}
        .sm-partners [data-partner-notice] {border-top:1px solid var(--line);padding:9px 20px;min-height:42px;color:var(--muted)}
        .sm-partners [data-partner-notice][data-error] {color:#a52d13;background:#fff2ed}
        @media(max-width:740px) {
            .sm-partners .pd-heading {flex-wrap:wrap;gap:8px;padding:10px}
            .sm-partners .pd-heading div {flex-basis:100%}
            .sm-partners .pd-columns {grid-template-columns:minmax(0,1fr);grid-template-rows:minmax(120px,31%) minmax(0,1fr)}
            .sm-partners .pd-directory,.sm-partners .pd-sheet {padding:12px}
        }
    </style>
@endpush
@endonce
