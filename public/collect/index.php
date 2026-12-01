<?php
declare(strict_types=1);
/**
 * Permanent DYNAMIC payment page for a Collection API client.
 * Share URL: /collect/?c=<pay_slug>. The payer enters any amount, we create a Razorpay order
 * on the fly and open Standard Checkout (UPI QR + apps). Settles into the client's bound current
 * account and fires the client webhook. No secret or API key is exposed to the browser.
 */
$slug = isset($_GET['c']) ? trim((string) $_GET['c']) : '';
$valid = (bool) preg_match('/^[a-f0-9]{16,40}$/D', $slug);
header('Content-Type: text/html; charset=utf-8');
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https://checkout.razorpay.com; frame-src https://api.razorpay.com https://checkout.razorpay.com; style-src 'self' 'unsafe-inline'; img-src 'self' data: https:; connect-src 'self' https://*.razorpay.com");
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Pay · Jayalakshmi Society</title>
<style>
:root{--bg:#f4f5f7;--card:#fff;--ink:#0b1020;--muted:#667085;--brand:#1f6feb;--ok:#16a34a;--err:#b42318}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--ink);font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:16px}
.card{background:var(--card);max-width:420px;width:100%;border-radius:16px;box-shadow:0 10px 40px rgba(16,24,40,.12);padding:28px}
h1{font-size:20px;margin:0 0 4px;text-align:center}
.muted{color:var(--muted);font-size:14px;margin:0 0 18px;text-align:center}
.who{text-align:center;font-weight:600;margin:6px 0 2px}
label{display:block;font-size:13px;color:var(--muted);margin:16px 0 6px}
.amtin{width:100%;font-size:28px;font-weight:700;padding:12px 14px;border:1px solid #d0d5dd;border-radius:10px;text-align:center}
.btn{display:block;width:100%;margin-top:18px;padding:14px;border:0;border-radius:10px;background:var(--brand);color:#fff;font-size:16px;font-weight:600;cursor:pointer}
.btn:disabled{opacity:.6;cursor:not-allowed}
.ok{color:var(--ok);font-weight:600;text-align:center}.err{color:var(--err);text-align:center}
.sm{font-size:12px;color:var(--muted);margin-top:14px;text-align:center}
.in{width:100%;font-size:16px;padding:11px 12px;border:1px solid #d0d5dd;border-radius:10px}
#payer-err{font-size:13px;margin:10px 0 0;min-height:1em}
.rcpt{text-align:center}
.tick{width:72px;height:72px;margin:4px auto 12px;border-radius:50%;background:#e7f6ec;display:flex;align-items:center;justify-content:center;animation:pop .35s ease-out}
.tick svg{width:40px;height:40px;stroke:var(--ok);stroke-width:3;fill:none;stroke-linecap:round;stroke-linejoin:round}
@keyframes pop{0%{transform:scale(.6);opacity:0}100%{transform:scale(1);opacity:1}}
.rh{font-size:20px;font-weight:700;color:var(--ok);margin:0}
.rs{font-size:13px;color:var(--muted);margin:4px 0 0}
.ramt{font-size:36px;font-weight:800;margin:16px 0 14px}
.rbox{text-align:left;background:#f8fafc;border:1px solid #eef0f3;border-radius:12px;padding:4px 14px}
.rbox .row{border-top:1px solid #eef0f3}.rbox .row:first-child{border-top:0}
.rbox .row span:last-child{color:var(--ink);font-weight:600;text-align:right;word-break:break-all;margin-left:12px}
.btn2{display:inline-block;width:100%;margin-top:10px;padding:12px;border:1px solid #d0d5dd;border-radius:10px;background:#fff;color:var(--ink);font-size:15px;font-weight:600;cursor:pointer}
@media print{body{background:#fff}.card{box-shadow:none}.noprint{display:none!important}}
</style>
</head>
<body>
<div class="card" id="card">
  <h1>Jayalakshmi Society</h1>
  <p class="muted">Secure UPI / Card payment</p>
  <div id="body"><p class="muted">Loading…</p></div>
  <p class="sm">Payments are processed by Razorpay. A receipt reference is issued after payment.</p>
</div>
<script src="https://checkout.razorpay.com/v1/checkout.js"></script>
<script>
function formatZjmacsVirtualAccount(v){v=String(v||'').trim().toUpperCase().replace(/\s+/g,'');if(!v)return '';if(/^ZJMACS[0-9]{10}$/.test(v))return v;var d='',p=v.match(/^(?:JMACCS|JMACC)([0-9]+)$/);if(p)d=p[1];else if(/^[0-9]{10,24}$/.test(v))d=v;else d=v.replace(/\D/g,'');if(!d)return '';return 'ZJMACS'+d.padStart(10,'0').slice(-10)}

(function(){
  "use strict";
  var slug = <?php echo json_encode($valid ? $slug : null); ?>;
  var body = document.getElementById('body');
  function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]})}
  function err(m){body.innerHTML='<p class="err">'+esc(m)+'</p>'}
  if(!slug){err('Invalid or missing payment link.');return}
  fetch('/api/collect/page/'+encodeURIComponent(slug)).then(function(r){return r.json().then(function(j){return {ok:r.ok,j:j}})}).then(function(res){
    if(!res.ok){err(res.j && res.j.error ? res.j.error : 'This payment link is not available.');return}
    var d=res.j;
    body.innerHTML='<p class="who">Pay to '+esc(d.customer_name||'Current Account')+'</p>'+
      '<p class="muted">'+esc(formatZjmacsVirtualAccount(d.virtual_account_display||d.account_no)||'')+(d.label?(' · '+esc(d.label)):'')+'</p>'+
      '<label>Amount (INR)</label>'+
      '<input class="amtin" id="amt" type="number" inputmode="decimal" min="1" step="0.01" placeholder="0.00" autofocus>'+
      '<label for="payer-name">Your name</label><input class="in" id="payer-name" maxlength="100" autocomplete="name" placeholder="Name of the person paying">'+
      '<label for="payer-mobile">Your mobile (optional)</label><input class="in" id="payer-mobile" inputmode="numeric" maxlength="10" autocomplete="tel-national" placeholder="10-digit mobile">'+
      '<p class="err" id="payer-err"></p>'+
      '<button class="btn" id="pay">Proceed to Pay</button>';
    // Optional hand-off from another app: ?amount=50000.00&ref=ABC123 (validated; the payer can still edit the amount).
    var q=new URLSearchParams(location.search), preAmt=q.get('amount')||'', preRef=q.get('ref')||'';
    if(/^\d+(\.\d{1,2})?$/.test(preAmt)&&Number(preAmt)>=1)document.getElementById('amt').value=preAmt;
    if(!/^[A-Za-z0-9_-]{1,64}$/.test(preRef))preRef='';
    function pay(){
      var amt=String((document.getElementById('amt').value||'').trim());
      var pe=document.getElementById('payer-err');
      if(!amt || Number(amt)<1){pe.textContent='Enter an amount of at least ₹1.'; return;}
      var who=String(document.getElementById('payer-name').value||'').replace(/\s+/g,' ').trim().slice(0,100);
      var mob=String(document.getElementById('payer-mobile').value||'').replace(/\D/g,'');
      if(who.length<2){pe.textContent='Please enter your name.'; return;}
      if(mob&&!/^[6-9][0-9]{9}$/.test(mob)){pe.textContent='Enter a valid 10-digit mobile number or leave it blank.'; return;}
      pe.textContent='';
      var btn=document.getElementById('pay'); if(btn){btn.disabled=true; btn.textContent='Starting…';}
      fetch('/api/collect/page/'+encodeURIComponent(slug)+'/order',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(preRef?{amount:amt,reference:preRef}:{amount:amt})})
        .then(function(r){return r.json().then(function(j){return {ok:r.ok,j:j}})}).then(function(o){
          if(!o.ok){ if(btn){btn.disabled=false;btn.textContent='Proceed to Pay';} alert(o.j && o.j.error ? o.j.error : 'Could not start payment.'); return; }
          var d2=o.j;
          var opts={ key:d2.key_id, order_id:d2.order_id, amount:d2.amount, currency:d2.currency||'INR',
            name:d2.name||'Jayalakshmi Society', description:d2.description||'Collection',
            // Attached to the Razorpay payment, so the account holder's statement shows who paid (success or failure).
            notes:{payer_name:who, payer_mobile:mob},
            prefill:{name:who, contact:(d2.prefill&&d2.prefill.contact)||(d2.hide_contact===true?'':mob), email:(d2.prefill&&d2.prefill.email)||''},
            hidden:d2.hide_contact===true?{contact:true,email:true}:undefined,
            remember_customer:d2.hide_contact===true?false:undefined,
            theme:{color:'#1f6feb'},
            handler:function(resp){
              function pending(){
                body.innerHTML='<p class="muted">Payment submitted. Awaiting bank confirmation.</p><p class="sm">Payment ID: '+esc(resp.razorpay_payment_id||'')+'</p>';
              }
              pending();
              fetch('/api/pay/order/'+encodeURIComponent(d2.order_id)+'/confirm',{
                method:'POST',headers:{'Content-Type':'application/json'},
                body:JSON.stringify({
                  razorpay_payment_id:resp.razorpay_payment_id,
                  razorpay_order_id:resp.razorpay_order_id,
                  razorpay_signature:resp.razorpay_signature
                })
              }).then(function(r){return r.json().then(function(j){return {ok:r.ok,j:j}})})
                .then(function(result){
                  if(result.ok && result.j.status==='POSTED'){
                    var when=new Date().toLocaleString('en-IN',{day:'2-digit',month:'short',year:'numeric',hour:'2-digit',minute:'2-digit'});
                    var va=formatZjmacsVirtualAccount(d.virtual_account_display||d.account_no)||'';
                    body.innerHTML='<div class="rcpt"><div class="tick"><svg viewBox="0 0 24 24"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg></div>'+
                      '<p class="rh">Payment successful</p><p class="rs">Amount credited to the account</p>'+
                      '<div class="ramt">₹'+esc((Number(d2.amount)/100).toFixed(2))+'</div><div class="rbox">'+
                      '<div class="row"><span>Paid to</span><span>'+esc(d.customer_name||'Current Account')+'</span></div>'+
                      (va?'<div class="row"><span>Account</span><span>'+esc(va)+'</span></div>':'')+
                      '<div class="row"><span>Paid by</span><span>'+esc(who)+'</span></div>'+
                      '<div class="row"><span>Date &amp; time</span><span>'+esc(when)+'</span></div>'+
                      '<div class="row"><span>Payment ID</span><span>'+esc(resp.razorpay_payment_id||'')+'</span></div>'+
                      (result.j.reference?'<div class="row"><span>Reference</span><span>'+esc(result.j.reference)+'</span></div>':'')+
                      '</div><button class="btn noprint" id="rcpt-print">Download / Print receipt</button><button class="btn2 noprint" id="rcpt-close">Done</button></div>';
                    document.getElementById('rcpt-print').addEventListener('click',function(){window.print()});
                    document.getElementById('rcpt-close').addEventListener('click',function(){try{window.close()}catch(e){}setTimeout(function(){var c=document.getElementById('card');if(c)c.innerHTML='<div class="rcpt"><div class="tick"><svg viewBox="0 0 24 24"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg></div><p class="rh">All done</p><p class="rs">You can close this window now.</p></div>'},200)});var ft=document.querySelector('#card > p.sm:last-child');if(ft)ft.style.display='none';
                  }
                }).catch(function(){ /* The verified webhook can still confirm the payment. */ });
            },
            modal:{ondismiss:function(){ if(btn){btn.disabled=false;btn.textContent='Proceed to Pay';} }}
          };
          try{ var rz=new Razorpay(opts); rz.on('payment.failed',function(e){
              var pid=e&&e.error&&e.error.metadata?e.error.metadata.payment_id:'';
              if(pid)fetch('/api/pay/order/'+encodeURIComponent(d2.order_id)+'/failed',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({razorpay_payment_id:pid})}).catch(function(){});
            }); rz.open(); }catch(e){ if(btn){btn.disabled=false;btn.textContent='Proceed to Pay';} alert('Could not open the payment window.'); }
        }).catch(function(){ if(btn){btn.disabled=false;btn.textContent='Proceed to Pay';} alert('Network error. Try again.'); });
    }
    function render(){ /* re-render handled by reload of page state if needed */ }
    document.getElementById('pay').addEventListener('click',pay);
    document.getElementById('amt').addEventListener('keydown',function(e){ if(e.key==='Enter')pay(); });
  }).catch(function(){ err('Network error loading this payment link.'); });
})();
</script>
</body>
</html>
