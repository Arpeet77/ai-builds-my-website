<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>@yield('title', 'AI Builds My Website')</title>
<style>
:root{--ink:#1c2430;--mut:#667085;--line:#e4e7ec;--bg:#f6f7f9;--pri:#0f766e;--warn:#b54708;--warnbg:#fffaeb;--err:#b42318;--ok:#067647}
*{box-sizing:border-box}body{margin:0;font:15px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;color:var(--ink);background:var(--bg)}
header{background:#fff;border-bottom:1px solid var(--line);padding:14px 24px;display:flex;align-items:center;gap:16px}
header a{color:var(--ink);text-decoration:none;font-weight:700}header span{color:var(--mut);font-size:13px}
main{max-width:1040px;margin:24px auto;padding:0 20px}
.card{background:#fff;border:1px solid var(--line);border-radius:12px;padding:20px;margin-bottom:18px}
h1{font-size:24px;margin:0 0 6px}h2{font-size:18px;margin:0 0 12px}h3{font-size:15px;margin:14px 0 6px}
label{display:block;font-weight:600;margin:12px 0 4px}small,.mut{color:var(--mut);font-size:13px}
input[type=text],input[type=url],textarea,select,input[type=file]{width:100%;padding:9px 11px;border:1px solid #cfd4dc;border-radius:8px;font:inherit;background:#fff}
textarea{min-height:90px}
.btn{display:inline-block;background:var(--pri);color:#fff;border:0;border-radius:8px;padding:9px 16px;font:inherit;font-weight:600;cursor:pointer;text-decoration:none}
.btn.sec{background:#fff;color:var(--ink);border:1px solid #cfd4dc}.btn.sm{padding:5px 10px;font-size:13px}.btn.danger{background:#fff;color:var(--err);border:1px solid #f1b8b3}
.row{display:flex;gap:10px;align-items:center;flex-wrap:wrap}.grid2{display:grid;grid-template-columns:1fr 1fr;gap:16px}
@media(max-width:760px){.grid2{grid-template-columns:1fr}}
.pill{display:inline-block;border-radius:99px;padding:1px 9px;font-size:12px;font-weight:600;background:#eef2f6;color:#475467}
.pill.ok{background:#ecfdf3;color:var(--ok)}.pill.bad{background:#fef3f2;color:var(--err)}.pill.warn{background:var(--warnbg);color:var(--warn)}
table{width:100%;border-collapse:collapse}td,th{text-align:left;padding:7px 8px;border-bottom:1px solid var(--line);vertical-align:top;font-size:14px}th{color:var(--mut);font-weight:600;font-size:12px;text-transform:uppercase}
.q{border:1px solid #fedf89;background:var(--warnbg);border-radius:10px;padding:14px;margin-bottom:12px}.q.done{background:#f9fafb;border-color:var(--line)}
.q label.opt{display:flex;gap:8px;font-weight:400;margin:6px 0}.flash{background:#ecfdf3;border:1px solid #abefc6;border-radius:10px;padding:10px 14px;margin-bottom:16px}
.flash.w{background:var(--warnbg);border-color:#fedf89}code{background:#f2f4f7;padding:1px 5px;border-radius:5px;font-size:13px}
.ev{color:var(--mut);font-size:12px}
</style></head><body>
<header><a href="{{ route('projects.index') }}">AI Builds My Website</a><span>Laravel + MySQL. Facts only: never invents, asks when unsure.</span></header>
<main>@yield('content')</main></body></html>
