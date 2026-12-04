<?php
declare(strict_types=1);
require dirname(__DIR__).'/cbs-api-base.php';$api=cbs_api_base();
$p=parse_url($api);$connect="'self'";if($p&&isset($p['scheme'],$p['host']))$connect.=' '.$p['scheme'].'://'.$p['host'];
header("Content-Security-Policy: default-src 'self'; img-src 'self' data: blob:; script-src 'self'; style-src 'self'; connect-src $connect; object-src 'none'; base-uri 'self'; frame-ancestors 'none'; form-action 'self'");
header('X-Content-Type-Options: nosniff');header('X-Frame-Options: DENY');header('Referrer-Policy: no-referrer');header('Cache-Control: no-store');
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><meta name="cbs-api-base" content="<?=htmlspecialchars($api,ENT_QUOTES)?>"><title>Shop Poster · Jayalakshmi Society</title><link rel="stylesheet" href="assets/poster.css?v=c15-1"></head><body>
<div class="poster-bar"><button id="poster-print" class="btn" type="button">Print (A5)</button><span id="poster-msg" class="note"></span></div>
<main class="poster"><img class="poster-logo" src="assets/brand.png" alt="Jayalakshmi Society"><h1 id="poster-name"></h1><p id="poster-acct"></p>
<div id="poster-qr" class="poster-qr"></div><p class="poster-scan">Scan with any UPI app</p><p id="poster-vpa" class="poster-vpa"></p>
<p class="poster-foot">Payment credited only after bank confirmation.</p></main>
<script src="assets/api.js" defer></script><script src="assets/poster.js?v=c15-1" defer></script></body></html>
