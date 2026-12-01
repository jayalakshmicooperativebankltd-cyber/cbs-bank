<?php
declare(strict_types=1);
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Jayalakshmi CBS · Central Server</title>
<link rel="icon" href="/customer-web/assets/icon.png" type="image/png">
<style>
:root { --green:#006838; --ink:#123; --muted:#5b6b63; --bg:#f4f7f5; }
*{box-sizing:border-box} body{margin:0;font-family:Segoe UI,Arial,sans-serif;background:var(--bg);color:var(--ink)}
.wrap{max-width:980px;margin:0 auto;padding:32px 20px 56px}
.brand{display:flex;align-items:center;gap:14px}
.mark{width:42px;height:42px;border-radius:10px;background:var(--green);color:#fff;display:grid;place-items:center;font-weight:700}
h1{margin:8px 0 4px;font-size:1.6rem} p{color:var(--muted);line-height:1.45}
.health{margin:18px 0 28px;padding:10px 14px;border-radius:8px;background:#fff;border:1px solid #d7e3db}
.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:14px}
a.card{display:block;background:#fff;border:1px solid #d7e3db;border-radius:12px;padding:16px 18px;text-decoration:none;color:inherit}
a.card:hover{border-color:var(--green);box-shadow:0 6px 18px rgba(0,104,56,.08)}
a.card b{display:block;color:var(--green);margin-bottom:6px}
small{color:#7a8a82}
</style>
</head>
<body>
<div class="wrap">
  <div class="brand"><div class="mark">JL</div><div><b>JAYALAKSHMI SOCIETY CBS</b><div>Central Server · database jlkc_cbs5</div></div></div>
  <h1>Local portal launcher</h1>
  <p>All web and PWA modules are served from this Central Server public folder and use the same CBS database <b>jlkc_cbs5</b>.</p>
  <div class="health" id="health">Checking API health…</div>
  <div class="grid">
    <a class="card" href="/super-admin/"><b>Super Admin</b>Society control, audit and 452 services.<br><small>/super-admin/</small></a>
    <a class="card" href="/branch-admin/"><b>Branch Admin</b>Customers, accounts, loans and collections.<br><small>/branch-admin/</small></a>
    <a class="card" href="/customer-web/"><b>Customer Web</b>Member banking portal.<br><small>/customer-web/</small></a>
    <a class="card" href="/android-customer/"><b>Android Customer PWA</b>Installable Android customer app.<br><small>/android-customer/</small></a>
    <a class="card" href="/ios-customer/"><b>iOS Customer PWA</b>Installable iOS customer app.<br><small>/ios-customer/</small></a>
    <a class="card" href="/collection-android/"><b>Collection Android</b>Field collection PWA.<br><small>/collection-android/</small></a>
    <a class="card" href="/core-status/"><b>Core Status</b>Central engine health view.<br><small>/core-status/</small></a>
    <a class="card" href="/api/health"><b>API Health</b>JSON status of the core engine.<br><small>/api/health</small></a>
  </div>
</div>
<script>
fetch('/api/health',{cache:'no-store'}).then(r=>r.json()).then(d=>{
  document.getElementById('health').textContent = 'API: '+(d.status||'unknown')+' · '+(d.service||'')+' v'+(d.version||'')+' · DB '+(d.database?'connected':'down');
}).catch(e=>{document.getElementById('health').textContent='API health check failed: '+e.message});
</script>
</body>
</html>
