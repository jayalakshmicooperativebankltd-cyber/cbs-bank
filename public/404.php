<?php
declare(strict_types=1);
http_response_code(404);
header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Not Found · Jayalakshmi CBS</title>
<link rel="icon" href="/customer-web/assets/icon.png" type="image/png">
<style>
body{margin:0;font-family:system-ui,sans-serif;background:#f4f7f5;color:#123;display:flex;min-height:100vh;align-items:center;justify-content:center;padding:20px}
.card{background:#fff;border:1px solid #d7e3db;border-radius:12px;padding:28px;max-width:420px;text-align:center}
a{color:#006838}
</style>
</head>
<body>
<div class="card">
  <h1>404 — Not found</h1>
  <p>This path is not on the CBS central server.</p>
  <p><a href="/">Back to portal</a></p>
</div>
</body>
</html>