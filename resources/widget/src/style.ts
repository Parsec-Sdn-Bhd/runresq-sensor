// The panel's styles, inside the Shadow DOM only (nothing is injected into the host document). Colour tokens are held to resources/css/tokens.css by tests/tokens-parity.test.ts (layout from hi-fi 07); the system font stack, not the screen's
// web fonts: a widget makes no request to a third party from a client's page.
export const STYLE = `
:host{all:initial;display:block;--surface:#ffffff;--surface-2:#eef0f3;--border:#e4e7ec;--border-strong:#cdd3dc;--text:#0f1217;--text-2:#5b6271;--text-3:#5b6271;
--accent:#35609c;--accent-hover:#2b4f82;--accent-text:#2f5791;--secondary:#0f1217;--success-weak:#e8f2ec;--success-badge:#245a3e;--warning-weak:#f7ece2;--warning-badge:#7f4114;--danger:#a3416a;
font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;color:var(--text);font-size:14px;line-height:1.5}
*{box-sizing:border-box;margin:0;padding:0}
.panel{background:var(--surface);border:1px solid var(--border);border-radius:16px;box-shadow:0 8px 30px rgba(32,36,44,.14),0 2px 6px rgba(32,36,44,.08);overflow:hidden;max-width:360px}
.top{display:flex;align-items:center;gap:9px;padding:14px 16px;border-bottom:1px solid var(--border)}
.mark{width:24px;height:24px;border-radius:6px;background-image:linear-gradient(135deg,var(--accent),var(--secondary));display:grid;place-items:center;flex:none}
.mark::after{content:"";width:9px;height:9px;border:2.2px solid var(--surface);border-radius:50%}
.title{font-weight:600;font-size:14px;flex:1}
.lang{display:flex;border:1px solid var(--border-strong);border-radius:9999px;overflow:hidden;font-size:11px;font-weight:600}
.lang button{border:0;background:var(--surface);color:var(--text-3);padding:4px 9px;cursor:pointer;font:inherit}
.lang button[aria-pressed=true]{background:var(--text);color:#fff}
.body{padding:16px}
.flabel{display:block;font-size:13px;font-weight:600;color:var(--text);margin-bottom:4px}
.guide{font-size:12.5px;font-weight:600;color:var(--text-2);margin-bottom:6px}
textarea,input{display:block;width:100%;border:1px solid var(--border-strong);border-radius:7px;padding:9px 11px;font:inherit;font-size:13.5px;color:var(--text);background:var(--surface)}
textarea{min-height:74px;resize:none;margin-bottom:13px}
input{margin-bottom:6px}
textarea[aria-invalid=true]{border-color:var(--danger)}
.hint{font-size:11.5px;color:var(--text-3);margin-bottom:14px}
.err{color:var(--danger);font-size:12px;font-weight:600;margin:-8px 0 12px}
.err.block{margin:0 0 12px}
.send{width:100%;font:inherit;font-weight:600;font-size:14px;background:var(--accent);color:#fff;border:0;border-radius:7px;padding:11px;cursor:pointer}
.send:hover{background:var(--accent-hover)}
.send[disabled]{opacity:.6;cursor:default}
.busy{font-size:12.5px;color:var(--text-2);margin-bottom:10px}
.ok{padding:26px 18px;text-align:center}
.okmark{width:46px;height:46px;border-radius:50%;background:var(--success-weak);display:grid;place-items:center;margin:0 auto 14px}
.okmark::after{content:"";width:9px;height:17px;border:solid var(--success-badge);border-width:0 2.6px 2.6px 0;transform:rotate(45deg) translate(-1px,-2px)}
.warn .okmark{background:var(--warning-weak)}
.warn .okmark::after{width:3px;height:16px;border:0;background:var(--warning-badge);border-radius:2px;transform:none}
.msg{font-weight:600;font-size:15px;margin-bottom:14px}
.refbox{display:flex;align-items:center;justify-content:center;gap:10px;background:var(--surface-2);border-radius:7px;padding:10px 14px;margin-bottom:12px}
.ref{font-family:ui-monospace,"SFMono-Regular",Menlo,monospace;font-weight:600;font-size:15px;user-select:all}
.file{margin-bottom:6px}
.filelabel{display:block;font-size:12.5px;font-weight:600;color:var(--text-2);margin-bottom:6px}
input[type=file]{padding:6px 8px;font-size:12.5px}
.chosen{display:flex;align-items:center;gap:10px;margin-bottom:6px;font-size:12.5px}
.filename{flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-family:ui-monospace,"SFMono-Regular",Menlo,monospace}
.remove{border:0;background:none;color:var(--accent-text);font:inherit;font-weight:600;font-size:12.5px;cursor:pointer}
.sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
.copy{border:0;background:none;color:var(--accent-text);font:inherit;font-weight:600;font-size:12.5px;cursor:pointer}
`;
