<?php
declare(strict_types=1);
/**
 * CBS-hosted Razorpay Standard Checkout page.
 * Share URL: /pay/?o=<order_id>. Opens the native Razorpay payment modal (UPI QR + apps + cards),
 * with contact pre-filled, instead of the hosted payment-link page. The order is created server-side
 * (secret stays on the server); this page only receives public params from /api/pay/order/{id}.
 */
$order = isset($_GET['o']) ? trim((string) $_GET['o']) : '';
$valid = (bool) preg_match('/^order_[A-Za-z0-9]{8,70}$/D', $order);
header('Content-Type: text/html; charset=utf-8');
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https://checkout.razorpay.com; frame-src https://api.razorpay.com https://checkout.razorpay.com; style-src 'self' 'unsafe-inline'; img-src 'self' data: https:; connect-src 'self' https://*.razorpay.com");
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Secure Payment · Jayalakshmi Society</title>
<style>
:root{--bg:#f4f5f7;--card:#fff;--ink:#0b1020;--muted:#667085;--brand:#1f6feb;--ok:#16a34a;--err:#b42318}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--ink);font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:16px}
.card{background:var(--card);max-width:420px;width:100%;border-radius:16px;box-shadow:0 10px 40px rgba(16,24,40,.12);padding:28px;text-align:center}
h1{font-size:20px;margin:0 0 4px}
.muted{color:var(--muted);font-size:14px;margin:0 0 20px}
.amt{font-size:34px;font-weight:700;margin:12px 0}
.row{display:flex;justify-content:space-between;font-size:14px;color:var(--muted);padding:6px 0;border-top:1px solid #eef0f3}
.btn{display:inline-block;width:100%;margin-top:20px;padding:14px;border:0;border-radius:10px;background:var(--brand);color:#fff;font-size:16px;font-weight:600;cursor:pointer}
.btn:disabled{opacity:.6;cursor:not-allowed}
.ok{color:var(--ok);font-weight:600}.err{color:var(--err)}
.sm{font-size:12px;color:var(--muted);margin-top:14px}
.lbl{display:block;text-align:left;font-size:13px;color:var(--muted);margin:14px 0 6px}
.in{width:100%;font-size:16px;padding:11px 12px;border:1px solid #d0d5dd;border-radius:10px}
#payer-err{font-size:13px;margin:8px 0 0;min-height:1em}
</style>
</head>
<body>
<div class="card" id="card">
  <h1>Jayalakshmi Society</h1>
  <p class="muted">Secure UPI / Card payment</p>
  <div id="body"><p class="muted">Loading payment…</p></div>
  <p class="sm">Payments are processed by Razorpay. You will receive a receipt reference after payment.</p>
</div>
<script src="https://checkout.razorpay.com/v1/checkout.js"></script>
<script>
(function(){
  "use strict";
  var order = <?php echo json_encode($valid ? $order : null); ?>;
  var body = document.getElementById('body');
  function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]})}
  function formatZjmacsVirtualAccount(v){v=String(v||'').trim().toUpperCase().replace(/\s+/g,'');if(!v)return '';if(/^ZJMACS[0-9]{10}$/.test(v))return v;var d='',p=v.match(/^(?:JMACCS|JMACC)([0-9]+)$/);if(p)d=p[1];else if(/^[0-9]{10,24}$/.test(v))d=v;else d=v.replace(/\D/g,'');if(!d)return '';return 'ZJMACS'+d.padStart(10,'0').slice(-10)}
  function err(m){body.innerHTML='<p class="err">'+esc(m)+'</p>'}
  if(!order){err('Invalid or missing payment reference.');return}
  fetch('/api/pay/order/'+encodeURIComponent(order)).then(function(r){return r.json().then(function(j){return {ok:r.ok,j:j}})}).then(function(res){
    if(!res.ok){err(res.j && res.j.error ? res.j.error : 'Unable to load this payment.');return}
    var d=res.j;
    if(d.status==='PAID'){body.innerHTML='<p class="ok">This payment is already completed.</p>'+(d.ledger_reference?'<p class="sm">Reference: '+esc(d.ledger_reference)+'</p>':'');return}
    var rupees=(d.amount/100).toFixed(2);
    body.innerHTML='<div class="amt">₹'+esc(rupees)+'</div>'+
      '<div class="row"><span>Pay to</span><span>'+esc(d.customer_name||'Current Account')+'</span></div>'+
      '<div class="row"><span>Virtual Account Number</span><span>'+esc(formatZjmacsVirtualAccount(d.virtual_account_display||d.account_no)||'')+'</span></div>'+
      '<label class="lbl" for="payer-name">Your name</label><input class="in" id="payer-name" maxlength="100" autocomplete="name" placeholder="Name of the person paying" required>'+
      '<label class="lbl" for="payer-mobile">Your mobile (optional)</label><input class="in" id="payer-mobile" inputmode="numeric" maxlength="10" autocomplete="tel-national" placeholder="10-digit mobile">'+
      '<p class="err" id="payer-err"></p>'+
      '<button class="btn" id="pay">Pay ₹'+esc(rupees)+'</button>';
    function payer(){
      var n=String(document.getElementById('payer-name').value||'').replace(/\s+/g,' ').trim();
      var m=String(document.getElementById('payer-mobile').value||'').replace(/\D/g,'');
      var e=document.getElementById('payer-err');
      if(n.length<2){e.textContent='Please enter your name.';return null}
      if(m&&!/^[6-9][0-9]{9}$/.test(m)){e.textContent='Enter a valid 10-digit mobile number or leave it blank.';return null}
      e.textContent='';return {name:n.slice(0,100),mobile:m};
    }
    function open(){
      var who=payer();if(!who)return;
      var opts={
        key:d.key_id, order_id:d.order_id, amount:d.amount, currency:d.currency||'INR',
        name:d.name||'Jayalakshmi Society', description:d.description||'Collection',
        // Attached to the Razorpay payment, so the account holder's statement shows who paid (success or failure).
        notes:{payer_name:who.name, payer_mobile:who.mobile},
        prefill:{name:who.name, contact:(d.prefill&&d.prefill.contact)||(d.hide_contact===true?'':who.mobile), email:(d.prefill&&d.prefill.email)||''},
        hidden:d.hide_contact===true?{contact:true,email:true}:undefined,
        remember_customer:d.hide_contact===true?false:undefined,
        theme:{color:'#1f6feb'},
        handler:function(resp){
          body.innerHTML='<p class="muted">Confirming payment with the bank…</p>';
          fetch('/api/pay/order/'+encodeURIComponent(order)+'/confirm',{
            method:'POST',headers:{'Content-Type':'application/json'},
            body:JSON.stringify({
              razorpay_payment_id:resp.razorpay_payment_id,
              razorpay_order_id:resp.razorpay_order_id,
              razorpay_signature:resp.razorpay_signature
            })
          }).then(function(r){return r.json().then(function(j){return {ok:r.ok,j:j};});}).then(function(x){
            if(x.ok&&(x.j.status==='POSTED'||x.j.duplicate)){
              var ref=x.j.reference?'<p class="sm">Reference: '+esc(x.j.reference)+'</p>':'';
              body.innerHTML='<p class="ok">Payment successful. Your account has been credited.</p><p class="sm">Payment ID: '+esc(resp.razorpay_payment_id||'')+'</p>'+ref;
              return;
            }
            body.innerHTML='<p class="muted">Payment submitted. Awaiting bank confirmation.</p><p class="sm">Payment ID: '+esc(resp.razorpay_payment_id||'')+'</p><p class="sm">Account credit will appear after confirmation.</p>';
          }).catch(function(){
            body.innerHTML='<p class="muted">Payment submitted. Awaiting bank confirmation.</p><p class="sm">Payment ID: '+esc(resp.razorpay_payment_id||'')+'</p><p class="sm">Account credit will appear after confirmation.</p>';
          });
        },
        modal:{ondismiss:function(){/* user closed; button stays available */}}
      };
      try{ var rz=new Razorpay(opts); rz.on('payment.failed',function(e){
          // Report the failed attempt; the server verifies it with Razorpay before recording it. Page stays open for retry.
          var pid=e&&e.error&&e.error.metadata?e.error.metadata.payment_id:'';
          if(pid)fetch('/api/pay/order/'+encodeURIComponent(order)+'/failed',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({razorpay_payment_id:pid})}).catch(function(){});
        }); rz.open(); }
      catch(e){ err('Could not open the payment window. Please refresh and try again.'); }
    }
    document.getElementById('pay').addEventListener('click',open);
    document.getElementById('payer-name').focus();
  }).catch(function(){ err('Network error loading this payment.'); });
})();
</script>
</body>
</html>
