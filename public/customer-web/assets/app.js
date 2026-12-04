'use strict';
let user=null,accounts=[],beneficiaries=[],transfers=[],loans=[],profile=null,notifications=[],complaints=[],cards=[],cheques=[];
function formatZjmacsVirtualAccount(v){let s=String(v||'').trim().toUpperCase().replace(/\s+/g,'');if(!s)return '';if(/^ZJMACS[0-9]{10}$/.test(s))return s;let d='';const p=s.match(/^(?:JMACCS|JMACC)([0-9]+)$/);if(p)d=p[1];else if(/^[0-9]{10,24}$/.test(s))d=s;else{d=s.replace(/\D/g,'')}if(!d)return '';return 'ZJMACS'+d.padStart(10,'0').slice(-10)}
function showAcct(v){return formatZjmacsVirtualAccount(v)||String(v||'')}
function customerVirtualAccount(r){if(r.razorpay_va_number)return String(r.razorpay_va_number);const d=formatZjmacsVirtualAccount(r.virtual_account_display||r.va_display||r.virtual_account||r.account_no||'');return d||'Allocation Pending'}
function table(rows,cols,empty='No records'){return `<table class="table"><thead><tr>${cols.map(c=>`<th>${esc(c[0])}</th>`).join('')}</tr></thead><tbody>${rows.length?rows.map(r=>`<tr>${cols.map(c=>`<td>${c[2]?c[2](r[c[1]],r):esc(r[c[1]])}</td>`).join('')}</tr>`).join(''):`<tr><td colspan="${cols.length}">${esc(empty)}</td></tr>`}</tbody></table>`}
function renderExtras(){
  const c=profile?.customer||{},s=profile?.security||{};
  qs('#profile-body').innerHTML=`<p><b>${esc(c.name||'')}</b></p><p>CIF: ${esc(c.cif||'')} · Member: ${esc(c.member_id||'')}</p><p>Mobile: ${esc(c.mobile||'')} · KYC: ${statusBadge(c.kyc_status||'')}</p><p>Address: ${esc(c.address||'')}</p><p>TPIN: ${statusBadge(s.tpin_configured?'CONFIGURED':'NOT CONFIGURED')}</p>`;
  const lf=qs('#limits-form'); if(lf){lf.daily_transfer_limit.value=s.daily_transfer_limit??'';lf.per_transaction_limit.value=s.per_transaction_limit??'';lf.alerts_enabled.checked=!!s.alerts_enabled;}
  qs('#notifications-list').innerHTML=notifications.length?notifications.map(n=>`<p><b>${esc(n.channel)}</b> · ${esc(n.message)}<br><small>${esc(n.created_at)} · ${n.is_read?'READ':`<button class="btn small" data-read-notification="${Number(n.id)}">Mark read</button>`}</small></p>`).join(''):'<p class="note">No notifications.</p>';
  qs('#complaints-table').innerHTML=table(complaints,[['Ticket','ticket_no'],['Subject','subject'],['Priority','priority'],['Status','status',v=>statusBadge(v)],['Updated','updated_at']]);
  qs('#cards-table').innerHTML=table(cards,[['Card Ref','card_ref'],['PAN','masked_pan'],['Account','account_no',v=>esc(showAcct(v))],['ATM Limit','daily_atm_limit',v=>money(v)],['POS Limit','daily_pos_limit',v=>money(v)],['Status','status',v=>statusBadge(v)]]);
  qs('#cheques-table').innerHTML=table(cheques,[['Reference','cheque_ref'],['Cheque No','cheque_no'],['Account','account_no',v=>esc(showAcct(v))],['Direction','direction'],['Amount','amount',v=>money(v)],['Status','status',v=>statusBadge(v)],['Date','cheque_date']]);
}
let _lastTotal=null;
async function load(){
  [accounts,beneficiaries,transfers,loans,profile,notifications,complaints,cards,cheques]=await Promise.all([
    api('/api/customer/accounts'),api('/api/customer/beneficiaries'),api('/api/customer/transfers'),api('/api/customer/loans'),api('/api/customer/profile'),api('/api/customer/notifications'),api('/api/customer/complaints'),api('/api/customer/cards'),api('/api/customer/cheques')
  ]);
  const total=accounts.reduce((a,x)=>a+Number(x.balance||0),0);_lastTotal=total;
  qs('#stats').innerHTML=[['Accounts',accounts.length],['Total Balance',money(total)],['Beneficiaries',beneficiaries.length],['Loans',loans.length]].map(x=>`<div class="card stat"><div class="label">${esc(x[0])}</div><div class="value">${esc(x[1])}</div></div>`).join('');
  qs('#accounts-table').innerHTML=table(accounts,[['Virtual Account Number','va_display',(_,r)=>esc(customerVirtualAccount(r))+(r.razorpay_va_number&&r.razorpay_va_ifsc?'<br><small>IFSC '+esc(r.razorpay_va_ifsc)+'</small>':'')],['Type','type'],['Posted balance','balance',v=>money(v)],['Unpaid fees','unpaid_fees',v=>money(v)],['Net after fees','net_after_unpaid_fees',v=>money(v)],['Member loan overdue','loan_overdue',v=>v==null?'—':money(v)],['Savings less loan overdue (display only)','illustrative_net_after_overdue',v=>v==null?'—':money(v)],['Status','status',v=>statusBadge(v)]]);
  recentTxns(accounts);
  const accountOptions=accounts.map(a=>{const va=customerVirtualAccount(a);return `<option value="${esc(a.account_no)}">${esc(va)} · ${esc(a.type)} · ${money(a.balance)}</option>`}).join('');
  qs('#from-account').innerHTML=accountOptions;qs('#passbook-account').innerHTML=accountOptions;
  qs('#beneficiary').innerHTML=beneficiaries.map(b=>`<option value="${Number(b.id)}">${esc(b.beneficiary_name)} · ${esc(b.beneficiary_type)}</option>`).join('');
  qs('#beneficiaries-table').innerHTML=table(beneficiaries,[['Name','beneficiary_name'],['Type','beneficiary_type'],['Internal A/C','internal_account_no'],['Bank A/C','bank_account_no_masked'],['IFSC','ifsc'],['Verified','verified',(v,r)=>statusBadge(v?'VERIFIED':'PENDING')+(v?'':` <button class="btn small" data-verify-beneficiary="${Number(r.id)}">Verify</button>`)]]);
  qs('#transfers-table').innerHTML=table(transfers,[['Reference','transfer_ref'],['Rail','rail'],['Amount','amount',v=>money(v)],['Status','status',v=>statusBadge(v)],['Provider Ref','provider_reference']]);
  qs('#loans-table').innerHTML=table(loans,[['Loan','loan_account_no'],['Status','status',v=>statusBadge(v)],['Sanctioned','sanctioned',v=>money(v)],['Outstanding','outstanding',v=>money(v)]]);
  await loadCustomerProductStatements();
  renderExtras();
}
async function loadPassbook(){const no=qs('#passbook-account').value;if(!no)return;try{const p=await api('/api/cms/passbook/'+encodeURIComponent(no));qs('#passbook').innerHTML=`<p>Posted balance ${money(p.account.balance)} · Unpaid fees ${money(p.account.unpaid_fees)} · Net after unpaid fees ${money(p.account.net_after_unpaid_fees)}</p>`+table(p.transactions||[],[['Date & Time (IST)','business_date',(v,r)=>esc(r&&r.created_at?String(r.created_at).slice(0,16)+' IST':(v||''))],['Reference','reference'],['Description','description'],['DR/CR','side'],['Amount','amount',v=>money(v)]],'No passbook entries')+`<h3>Fee and GST ledger (including unpaid)</h3>`+table(p.fee_events||[],[['When','created_at'],['Fee / reference','event_key'],['Fee paise','amount_paise'],['GST paise','gst_paise'],['Total paise','total_paise'],['Recovered paise','recovered_paise'],['Status','status']],'No fee events')}catch(e){toast(e.message)}}
document.addEventListener('DOMContentLoaded',()=>{
  wirePanels('accounts');wireLogin(['CUSTOMER'],async u=>{user=u;await load()});boot(['CUSTOMER'],async u=>{user=u;await load()});
  qs('#refresh').addEventListener('click',()=>load().catch(e=>toast(e.message)));
  qs('#statement').addEventListener('click',()=>downloadProtected('/api/customer/consolidated-statement.pdf','jayalakshmi-consolidated-statement.pdf').catch(e=>toast(e.message)));
  qs('#load-passbook').addEventListener('click',loadPassbook);
  qs('#beneficiary-form').addEventListener('submit',async e=>{e.preventDefault();const form=e.currentTarget,f=new FormData(form),type=String(f.get('beneficiary_type')||'INTERNAL'),p={beneficiary_type:type,beneficiary_name:String(f.get('beneficiary_name')||'').trim()};if(type==='INTERNAL')p.internal_account_no=String(f.get('account_ref')||'').trim();else{p.bank_account_no=String(f.get('account_ref')||'').trim();p.ifsc=String(f.get('ifsc')||'').trim().toUpperCase()}try{const r=await api('/api/customer/beneficiaries',{method:'POST',body:JSON.stringify(p)});toast(r.verified?'Beneficiary saved and verified':'Beneficiary saved as pending');form.reset();await load();showPanel('beneficiaries')}catch(x){toast(x.message)}});
  qs('#beneficiaries-table').addEventListener('click',async e=>{const b=e.target.closest('[data-verify-beneficiary]');if(!b)return;try{const r=await api('/api/customer/beneficiaries/'+encodeURIComponent(b.dataset.verifyBeneficiary)+'/verify',{method:'POST',body:'{}'});toast(r.verified?'Bank beneficiary verified':'Still pending');await load();showPanel('beneficiaries')}catch(x){toast(x.message)}});
  qs('#transfer-form').addEventListener('submit',async e=>{e.preventDefault();const form=e.currentTarget,f=new FormData(form);if(!f.get('beneficiary_id'))return toast('Add a beneficiary first');const p={from_account_no:String(f.get('from_account_no')||''),beneficiary_id:Number(f.get('beneficiary_id')),rail:String(f.get('rail')||'INTERNAL'),amount:Number(f.get('amount')),narration:String(f.get('narration')||'')};const t=String(f.get('tpin')||'').trim();if(t)p.tpin=t;try{await api('/api/customer/transfers',{method:'POST',headers:{'Idempotency-Key':uuid()},body:JSON.stringify(p)});toast('Transfer submitted for checker approval');form.reset();await load();showPanel('transfers')}catch(x){toast(x.message)}});
  qs('#limits-form').addEventListener('submit',async e=>{e.preventDefault();const f=new FormData(e.currentTarget);try{await api('/api/customer/security/limits',{method:'POST',body:JSON.stringify({daily_transfer_limit:Number(f.get('daily_transfer_limit')),per_transaction_limit:Number(f.get('per_transaction_limit')),alerts_enabled:!!f.get('alerts_enabled')})});toast('Transfer limits updated');await load()}catch(x){toast(x.message)}});
  qs('#tpin-form').addEventListener('submit',async e=>{e.preventDefault();const form=e.currentTarget,f=new FormData(form);try{await api('/api/customer/security/tpin',{method:'POST',body:JSON.stringify({tpin:String(f.get('tpin')||'')})});form.reset();toast('TPIN updated');await load()}catch(x){toast(x.message)}});
  qs('#otp-request-form').addEventListener('submit',async e=>{e.preventDefault();const f=new FormData(e.currentTarget);try{const r=await api('/api/customer/security/otp/request',{method:'POST',body:JSON.stringify({purpose:String(f.get('purpose')||'PROFILE_CHANGE'),channel:String(f.get('channel')||'SMS'),target:String(f.get('target')||'')})});qs('#otp-verify-form [name=challenge_ref]').value=r.challenge_ref||'';toast('OTP queued for delivery')}catch(x){toast(x.message)}});
  qs('#otp-verify-form').addEventListener('submit',async e=>{e.preventDefault();const f=new FormData(e.currentTarget);try{await api('/api/customer/security/otp/verify',{method:'POST',body:JSON.stringify({challenge_ref:String(f.get('challenge_ref')||''),code:String(f.get('code')||'')})});toast('OTP verified')}catch(x){toast(x.message)}});
  qs('#complaint-form').addEventListener('submit',async e=>{e.preventDefault();const form=e.currentTarget,f=new FormData(form);try{await api('/api/customer/complaints',{method:'POST',body:JSON.stringify({subject:String(f.get('subject')||'').trim(),description:String(f.get('description')||'').trim(),priority:String(f.get('priority')||'NORMAL')})});form.reset();toast('Complaint submitted');await load();showPanel('support')}catch(x){toast(x.message)}});
  qs('#notifications-list').addEventListener('click',async e=>{const b=e.target.closest('[data-read-notification]');if(!b)return;try{await api('/api/customer/notifications/'+encodeURIComponent(b.dataset.readNotification)+'/read',{method:'POST',body:'{}'});await load()}catch(x){toast(x.message)}});
});

async function loadCustomerProductStatements(){
 if(!qs('#customer-products'))return;
 const rows=await api('/api/customer/product-ledgers');
 qs('#customer-products').innerHTML=table(rows,[['Internal product account','subaccount_no'],['Kind','product_kind'],['Rate (bps)','annual_rate_bps'],['Principal ₹','principal'],['Interest ₹','interest_due'],['Status','status'],['Separate statement','id',v=>`<button class="btn small" data-product-pdf="${Number(v)}">PDF</button>`]],'No new product subaccounts');
 qsa('[data-product-pdf]').forEach(b=>b.addEventListener('click',()=>downloadProtected('/api/product-ledgers/'+Number(b.dataset.productPdf)+'/statement.pdf','my-product-statement.pdf').catch(e=>toast(e.message))));
}

// V7 QR Service
async function loadCustomerQr(){
  const box=qs('#customer-qr-list');if(!box)return;const rows=await api('/api/customer/qr/profiles');
  if(!rows.length){box.innerHTML='<section class="card"><p class="note">No QR profile yet. Super Admin sync/provision is required.</p></section>';return;}
  box.innerHTML=rows.map(r=>`<section class="card" data-qr-card="${Number(r.id)}"><h3>${esc(r.display_name)}</h3><p>${statusBadge(r.status)} · ${esc(r.target_type)} · Ref ${esc(r.qr_ref)}</p><div class="qr-img" data-qr-image="${Number(r.id)}"><p class="note">${r.status==='ACTIVE'?'Loading QR…':'Bank/provider confirmation pending.'}</p></div>${r.status==='ACTIVE'?`<button class="btn primary" data-qr-download="${Number(r.id)}">Download / Print QR</button>`:''}${r.target_type==='CURRENT'?` <button class="btn small" data-qr-merchant="${Number(r.id)}" data-enabled="${r.merchant_print_enabled?1:0}">${r.merchant_print_enabled?'Business print enabled':'Enable business print'}</button>`:''}</section>`).join('');
  for(const r of rows.filter(x=>x.status==='ACTIVE')){try{const blob=await apiBlob('/api/qr/'+r.id+'/image.svg');const url=URL.createObjectURL(blob);const el=qs('[data-qr-image="'+r.id+'"]',box);if(el)el.innerHTML=`<img class="sty-11f804" src="${url}" alt="Payment QR">`;setTimeout(()=>URL.revokeObjectURL(url),60000)}catch(e){const el=qs('[data-qr-image="'+r.id+'"]',box);if(el)el.innerHTML='<p class="error">'+esc(e.message)+'</p>'}}
  qsa('[data-qr-download]',box).forEach(b=>b.addEventListener('click',()=>downloadProtected('/api/qr/'+b.dataset.qrDownload+'/image.svg','jayalakshmi-payment-qr-'+b.dataset.qrDownload+'.svg').catch(e=>toast(e.message))));
  qsa('[data-qr-merchant]',box).forEach(b=>b.addEventListener('click',async()=>{try{await api('/api/customer/qr/'+b.dataset.qrMerchant+'/merchant-print',{method:'POST',body:JSON.stringify({enabled:b.dataset.enabled!=='1'})});toast('QR business print setting updated');await loadCustomerQr()}catch(e){toast(e.message)}}));
}
document.addEventListener('DOMContentLoaded',()=>{qsa('[data-nav="my-qr"]').forEach(b=>b.addEventListener('click',()=>loadCustomerQr().catch(e=>toast(e.message))));qs('#qr-refresh')?.addEventListener('click',()=>loadCustomerQr().catch(e=>toast(e.message)));});

// Razorpay Collection Links (one-time) — the CBS server owns all API credentials.
function rplTargetOptionLabel(x){
 const va=customerVirtualAccount(x);const name=String(x.customer_name||'').trim();
 if(va&&name)return va+' · '+name;
 return String(x.label||'');
}
async function customerRplTargets(){
 const el=qs('#customer-rpl-target');if(!el)return;
 el.innerHTML='<option value="">Loading...</option>';
 try{const t=qs('#customer-rpl-type').value;const data=await api('/api/customer/razorpay/payment-link-targets?type='+encodeURIComponent(t));
 el.innerHTML='<option value="">Choose your virtual account</option>'+data.map(x=>`<option value="${Number(x.id)}">${esc(rplTargetOptionLabel(x))}</option>`).join('');
 }catch(e){el.innerHTML='<option value="">Unavailable</option>';toast(e.message)}
}
async function customerRplList(){const el=qs('#customer-rpl-list');if(!el)return;try{const rows=await api('/api/customer/razorpay/payment-links');el.innerHTML=table(rows,[['Reference','reference_id'],['Target','target_type'],['Amount','amount',v=>money(v)],['Status','status',v=>statusBadge(v)],['CBS Reference','ledger_reference']],'No payment links created')}catch(e){el.textContent=e.message}}
// Pull-and-post: ask Razorpay whether each unpaid link was paid, post it, then refresh balances.
function rplStamp(){const b=qs('#customer-rpl-refresh');if(!b)return;let t=qs('#customer-rpl-stamp');if(!t){t=document.createElement('small');t.id='customer-rpl-stamp';t.style.cssText='margin-left:12px;color:#667085';b.insertAdjacentElement('afterend',t)}t.textContent='Last refreshed: '+new Date().toLocaleTimeString('en-IN',{hour:'2-digit',minute:'2-digit',second:'2-digit'})}
async function customerRplRefresh(){
 const btn=qs('#customer-rpl-refresh');if(btn)btn.disabled=true;
 try{const rows=await api('/api/customer/razorpay/payment-links');const pending=rows.filter(r=>r.status==='CREATED');let posted=0;
  for(const r of pending){try{const res=await api('/api/customer/razorpay/payment-links/'+Number(r.id)+'/reconcile',{method:'POST'});if(res&&res.status==='POSTED')posted++;}catch(e){}}
  await customerRplList();
  if(posted>0){toast(posted+' payment(s) confirmed and credited');try{await load()}catch(e){}}else{toast('No new confirmed payments yet')}
 }catch(e){toast(e.message)}finally{if(btn)btn.disabled=false;rplStamp()}
}
// Razorpay Standard Checkout: create an order and share a /pay link that opens the native payment modal.
async function customerRplCheckout(){
 const btn=qs('#customer-rpl-checkout');const acct=Number(qs('#customer-rpl-target').value);const amount=String(qs('#customer-rpl-form').elements.amount.value);const out=qs('#customer-rpl-checkout-out');
 if(!acct){toast('Select your Current account');return}
 if(btn)btn.disabled=true;if(out)out.innerHTML='<p class="note">Creating checkout…</p>';
 try{const r=await api('/api/customer/razorpay/checkout-orders',{method:'POST',body:JSON.stringify({account_id:acct,amount:amount})});
  const url=r.pay_url || (window.location.origin+'/pay/?o='+encodeURIComponent(r.order_id));
  const vaDisp=customerVirtualAccount(r)||'';
  if(out)out.innerHTML='<div class="card"><h4>Checkout link ready — opens Razorpay modal (UPI QR + apps)</h4>'+
    '<p class="note">Share this link. Settles into '+esc(vaDisp||'your virtual account')+' · '+esc(r.customer_name||'')+' · ₹'+esc((r.amount/100).toFixed(2))+'.</p>'+
    '<p><a class="btn small" href="'+esc(url)+'" target="_blank" rel="noopener noreferrer">Open Checkout</a></p>'+
    '<p><code>'+esc(url)+'</code></p></div>';
 }catch(e){if(out)out.innerHTML='<p class="error">'+esc(e.message)+'</p>'}finally{if(btn)btn.disabled=false}
}
document.addEventListener('DOMContentLoaded',()=>{
 if(!qs('#customer-rpl-form'))return;
 qs('#customer-rpl-type').addEventListener('change',customerRplTargets);
 qsa('[data-nav="pay-link"]').forEach(b=>b.addEventListener('click',()=>{customerRplTargets();customerRplList()}));
 qs('#customer-rpl-refresh').addEventListener('click',customerRplRefresh);
 qs('#customer-rpl-form').addEventListener('submit',e=>{e.preventDefault();customerRplCheckout()});
});

// Collection API — issue scoped CBS keys+webhook to developer/merchant clients.
async function collapiAccounts(){
 const el=qs('#collapi-account');if(!el)return;
 try{const data=await api('/api/customer/razorpay/payment-link-targets?type=CURRENT');
  el.innerHTML=data.length?('<option value="">Select virtual account</option>'+data.map(x=>`<option value="${Number(x.id)}">${esc(rplTargetOptionLabel(x))}</option>`).join('')):'<option value="">No Current account</option>';
 }catch(e){el.innerHTML='<option value="">Unavailable</option>'}
}
async function collapiList(){
 const el=qs('#collapi-list');if(!el)return;
 try{const rows=await api('/api/customer/collection-clients');
  el.innerHTML='<h4>Your API Clients</h4>'+table(rows,[['Key ID','key_id'],['Label','label'],['Account','account_no',v=>esc(showAcct(v))],['Dynamic Payment Link','pay_slug',(v)=>v?`<a href="${location.origin}/collect/?c=${encodeURIComponent(v)}" target="_blank" rel="noopener noreferrer">Open</a> <button class="btn small" data-collapi-copy="${esc(v)}">Copy</button>`:'—'],['Status','status',v=>statusBadge(v)],['Webhook','webhook_url',v=>esc(v||'—')],['','id',(v,r)=>r.status==='ACTIVE'?`<button class="btn small" data-collapi-qr="${Number(v)}">Reusable QR</button> <button class="btn small" data-collapi-revoke="${Number(v)}">Revoke</button>`:'']],'No API clients yet')+'<div id="collapi-qr-box" class="section"></div>';
  qsa('[data-collapi-copy]',el).forEach(b=>b.addEventListener('click',()=>{const u=location.origin+'/collect/?c='+b.dataset.collapiCopy;navigator.clipboard?.writeText(u).then(()=>toast('Link copied')).catch(()=>toast(u))}));
  qsa('[data-collapi-revoke]',el).forEach(b=>b.addEventListener('click',async()=>{if(!confirm('Revoke this API key? Clients using it will stop working immediately.'))return;try{await api('/api/customer/collection-clients/'+b.dataset.collapiRevoke+'/revoke',{method:'POST'});toast('API key revoked');await collapiList()}catch(e){toast(e.message)}}));
  qsa('[data-collapi-qr]',el).forEach(b=>b.addEventListener('click',()=>collapiShowQr(b.dataset.collapiQr).catch(e=>toast(e.message))));
  qsa('[data-collapi-checkout]',el).forEach(b=>b.addEventListener('click',()=>collapiCheckout(b.dataset.collapiCheckout).catch(e=>toast(e.message))));
 }catch(e){el.textContent=e.message}
}
// Create a Razorpay Checkout (blue modal) link for this API client's current account.
async function collapiCheckout(id){
 const box=qs('#collapi-qr-box');if(!box)return;
 const amount=prompt('Amount to collect (INR):','100');if(amount===null)return;
 box.innerHTML='<p class="note">Creating checkout…</p>';
 let r;try{r=await api('/api/customer/collection-clients/'+id+'/checkout',{method:'POST',body:JSON.stringify({amount:String(amount)})});}
 catch(e){box.innerHTML='<p class="error">'+esc(e.message)+'</p>';return}
 const url=r.pay_url || (window.location.origin+'/pay/?o='+encodeURIComponent(r.order_id));
 box.innerHTML='<div class="card"><h4>Checkout link ready — opens Razorpay modal (UPI QR + apps)</h4>'+
  '<p class="note">Share with the payer. Settles into '+esc(r.customer_name||'')+' · '+esc(showAcct(r.account_no))+' · ₹'+esc((r.amount/100).toFixed(2))+'. The client webhook fires on payment.</p>'+
  '<p><a class="btn small" href="'+esc(url)+'" target="_blank" rel="noopener noreferrer">Open Checkout</a></p>'+
  '<p><code>'+esc(url)+'</code></p></div>';
}
async function collapiShowQr(id,regen){
 const box=qs('#collapi-qr-box');if(!box)return;box.innerHTML='<p class="note">Loading reusable QR…</p>';
 let q;
 try{q=await api('/api/customer/collection-clients/'+id+'/qr'+(regen?'/regenerate':''),{method:'POST'});}
 catch(e){box.innerHTML='<p class="error">'+esc(e.message)+'</p>';return}
 box.innerHTML=`<div class="card"><h4>Permanent Reusable QR — ${esc(q.customer_name||'')} · ${esc(showAcct(q.account_no))}</h4>
  <p class="note">Anyone can scan this to pay into this Current account. It accepts unlimited payments until you regenerate it. Each payment credits the account and (if set) notifies the client webhook.</p>
  ${q.image_url?`<img class="sty-cf40e4" src="${esc(q.image_url)}" alt="Reusable payment QR">`:'<p class="error">QR image unavailable</p>'}
  <p><b>QR Ref:</b> <code>${esc(q.qr_ref)}</code> · <b>Status:</b> ${statusBadge(q.status)}</p>
  <p><button class="btn small" id="collapi-qr-regen" data-id="${Number(id)}">Regenerate (invalidate old QR)</button></p></div>`;
 const rb=qs('#collapi-qr-regen');if(rb)rb.addEventListener('click',()=>{if(confirm('Regenerate? The old QR will stop accepting payments immediately.'))collapiShowQr(id,true).catch(e=>toast(e.message))});
}
function collapiShowCreated(r){
 const out=qs('#collapi-result');if(!out)return;const base=window.location.origin;
 const snippet=`curl -X POST ${base}/api/collect/payment-links \\\n  -H "X-Api-Key: ${r.key_id}" \\\n  -H "X-Api-Secret: ${r.secret}" \\\n  -H "Content-Type: application/json" \\\n  -d '{"amount":"100","reference":"order-123"}'`;
 out.innerHTML=`<div class="sty-11163f card">
  <h4>API credentials created — copy the secret now</h4>
  <p class="error">${esc(r.notice||'The secret is shown only once.')}</p>
  <p><b>Key ID:</b> <code>${esc(r.key_id)}</code></p>
  <p><b>Secret:</b> <code>${esc(r.secret)}</code></p>
  <p><b>Webhook signing secret:</b> <code>${esc(r.webhook_secret)}</code></p>
  <p><b>Settles into:</b> ${esc(showAcct(r.account_no))}</p>
  ${r.pay_slug?`<p><b>Permanent dynamic payment link</b> (share with the payer — they enter any amount):</p><p><a class="btn small" href="${location.origin}/collect/?c=${encodeURIComponent(r.pay_slug)}" target="_blank" rel="noopener noreferrer">Open Payment Page</a></p><p><code>${esc(location.origin+'/collect/?c='+r.pay_slug)}</code></p>`:''}
  <p class="note">Or your client creates a payment programmatically like this:</p>
  <pre class="sty-0fa614"><code>${esc(snippet)}</code></pre>
  <p class="note">On payment we POST a JSON <code>collection.paid</code> event to the client's webhook URL, signed with the webhook secret in header <code>X-CBS-Signature</code> (HMAC-SHA256 of the raw body).</p>
 </div>`;
}
document.addEventListener('DOMContentLoaded',()=>{
 if(!qs('#collapi-form'))return;
 qsa('[data-nav="pay-link"]').forEach(b=>b.addEventListener('click',()=>{collapiAccounts();collapiList()}));
 qs('#collapi-form').addEventListener('submit',async e=>{
  e.preventDefault();const btn=qs('#collapi-create');btn.disabled=true;
  try{const p={account_id:Number(qs('#collapi-account').value),label:qs('#collapi-label').value,webhook_url:qs('#collapi-webhook').value};
   if(!p.account_id){toast('Select your Current account');return}
   const r=await api('/api/customer/collection-clients',{method:'POST',body:JSON.stringify(p)});
   collapiShowCreated(r);qs('#collapi-label').value='';qs('#collapi-webhook').value='';await collapiList();
  }catch(e){toast(e.message)}finally{btn.disabled=false}
 });
});

// Link Payment Statement — payments made by others on links this customer shared (who paid, amount, success/failed).
let slpRows=[];
const SLP_KIND={CHECKOUT_LINK:'Pay link',COLLECT_PAGE:'Collect page',PAYMENT_LINK:'Payment link'};
function slpQuery(){const p=new URLSearchParams();const s=qs('#slp-status').value,f=qs('#slp-from').value,t=qs('#slp-to').value;if(s)p.set('status',s);if(f)p.set('from',f);if(t)p.set('to',t);const q=p.toString();return q?'?'+q:''}
function slpPayer(r){const bits=[r.payer_contact,r.payer_vpa].filter(Boolean).map(esc);return `<b>${esc(r.payer_name||'Name not provided')}</b>${bits.length?'<br><small>'+bits.join(' · ')+'</small>':''}`}
async function loadLinkPayments(){
 const box=qs('#slp-table');if(!box)return;box.innerHTML='<p class="note">Loading…</p>';
 try{const d=await api('/api/customer/shared-link-payments'+slpQuery());slpRows=d.rows||[];const s=d.summary||{};
  qs('#slp-stats').innerHTML=[['Successful payments',s.success_count??0],['Amount received',money(s.success_amount)],['Failed attempts',s.failed_count??0],['Failed amount',money(s.failed_amount)]].map(x=>`<div class="card stat"><div class="label">${esc(x[0])}</div><div class="value">${esc(x[1])}</div></div>`).join('');
  box.innerHTML=table(slpRows,[['Date & time','date'],['Paid by','payer_name',(_,r)=>slpPayer(r)],['Amount','amount',v=>money(v)],['Status','status',(v,r)=>statusBadge(v)+(v==='FAILED'&&r.failure_reason?'<br><small>'+esc(r.failure_reason)+'</small>':'')],['Method','method'],['Credited to','account_no',(v,r)=>esc(showAcct(v))+'<br><small>'+esc(SLP_KIND[r.link_kind]||r.link_kind)+'</small>'],['CBS Reference','ledger_reference',v=>esc(v||'—')],['Payment ID','payment_id']],'No payments on your shared links yet');
 }catch(e){box.innerHTML='<p class="error">'+esc(e.message)+'</p>'}
}
function slpCsv(){
 if(!slpRows.length){toast('Nothing to download — load the statement first');return}
 // Payer names come from outside the bank: neutralise spreadsheet formulas.
 const cell=v=>{let s=String(v??'');if(/^[=+\-@\t\r]/.test(s))s="'"+s;return '"'+s.replace(/"/g,'""')+'"'};
 const head=['Date','Payer name','Payer mobile','Payer UPI','Amount (INR)','Status','Failure reason','Method','Credited to','Link type','CBS reference','Payment ID'];
 const lines=[head.map(cell).join(',')].concat(slpRows.map(r=>[r.date,r.payer_name,r.payer_contact,r.payer_vpa,r.amount,r.status,r.failure_reason,r.method,showAcct(r.account_no),SLP_KIND[r.link_kind]||r.link_kind,r.ledger_reference,r.payment_id].map(cell).join(',')));
 const url=URL.createObjectURL(new Blob(['﻿'+lines.join('\r\n')],{type:'text/csv;charset=utf-8'}));
 const a=document.createElement('a');a.href=url;a.download='link-payment-statement.csv';document.body.appendChild(a);a.click();a.remove();setTimeout(()=>URL.revokeObjectURL(url),30000);
}
document.addEventListener('DOMContentLoaded',()=>{
 if(!qs('#slp-form'))return;
 qsa('[data-nav="link-payments"]').forEach(b=>b.addEventListener('click',loadLinkPayments));
 qs('#slp-form').addEventListener('submit',e=>{e.preventDefault();loadLinkPayments()});
 qs('#slp-refresh').addEventListener('click',loadLinkPayments);
 qs('#slp-csv').addEventListener('click',slpCsv);
 if(location.hash==='#link-payments')setTimeout(()=>{if(token())loadLinkPayments()},800);
});

// Live balance: payments credited by the Razorpay webhook (payment links, API keys, QR) show up without a manual refresh.
async function pollBalance(){
 if(document.hidden||!token())return;
 try{const a=await api('/api/customer/accounts');const t=a.reduce((x,y)=>x+Number(y.balance||0),0);
  if(_lastTotal!==null&&Math.abs(t-_lastTotal)>0.0049){const d=t-_lastTotal;await load();toast(d>0?'Payment received: balance increased by '+money(d):'Balance updated')}
  _lastTotal=t}catch(e){}
}
setInterval(pollBalance,20000);
// Branch Savings UPI QR (Savings accounts only). Money reaches the branch bank VPA; CBS credits the Savings ledger only after signed bank confirmation with the member reference.
async function loadSavingsQr(){
  const box=qs('#savings-qr-list');if(!box)return;
  box.innerHTML='<p class="note">Loading Savings QR…</p>';
  try{
    const rows=await api('/api/customer/savings-qr/profiles');
    if(!rows.length){box.innerHTML='<section class="card"><p class="note">No Savings account is eligible for the branch UPI QR. Current accounts are not included.</p></section>';return}
    box.innerHTML=rows.map(r=>{const id=Number(r.account_id);return `<section class="card" data-sqr="${id}"><h3>Jayalakshmi Savings QR • ${esc(r.branch_name)}</h3><p>A/C ${esc(r.account_no)} · ${statusBadge(r.status)}</p>${r.source==='RAZORPAY'?'<p class="note">Your own UPI QR. Your Savings balance is credited automatically once the payment is confirmed.</p>':`<p>Member payment reference: <b>${esc(r.customer_reference||'Not assigned')}</b></p><p class="note">Your Savings balance is credited only after the bank confirms the payment with your reference.</p>`}${r.source!=='RAZORPAY'?`<p><button class="btn primary" type="button" data-sqr-activate="${id}">Get my UPI QR (instant credit)</button></p>`:''}<div class="qr-img" data-sqr-img="${id}">${r.status==='ACTIVE'?'<p class="note">Loading QR…</p>':'<p class="note">QR not available for this account.</p>'}</div>${r.status==='ACTIVE'?`<button class="btn primary" type="button" data-sqr-png="${id}">Download Savings QR (PNG)</button> <button class="btn" type="button" data-sqr-svg="${id}">Download SVG</button>`:''}</section>`}).join('');
    for(const r of rows){const id=Number(r.account_id);qs('[data-sqr="'+id+'"]',box)?.insertAdjacentHTML('beforeend','<p><button class="btn" type="button" data-sqr-poster="'+id+'">Print shop poster</button></p>');}
    for(const r of rows.filter(x=>x.status==='ACTIVE')){const id=Number(r.account_id);
      try{const blob=await apiBlob('/api/customer/savings-qr/'+id+'/poster.svg');const url=URL.createObjectURL(blob);const el=qs('[data-sqr-img="'+id+'"]',box);if(el)el.innerHTML=`<img class="sty-b904f2" src="${url}" alt="Jayalakshmi Savings UPI QR">`;setTimeout(()=>URL.revokeObjectURL(url),60000)}
      catch(e){const el=qs('[data-sqr-img="'+id+'"]',box);if(el)el.innerHTML='<p class="error">'+esc(e.message)+'</p>'}}
    qsa('[data-sqr-activate]',box).forEach(b=>b.addEventListener('click',async()=>{b.disabled=true;try{await api('/api/customer/savings-qr/'+Number(b.dataset.sqrActivate)+'/razorpay',{method:'POST',body:JSON.stringify({})});toast('UPI QR created');loadSavingsQr()}catch(e){b.disabled=false;toast(e.message)}}));
    // No noopener: the poster tab must inherit this tab's sessionStorage login token.
    qsa('[data-sqr-poster]',box).forEach(b=>b.addEventListener('click',()=>window.open('poster.php?id='+Number(b.dataset.sqrPoster),'_blank')));
    qsa('[data-sqr-svg]',box).forEach(b=>b.addEventListener('click',()=>{const id=Number(b.dataset.sqrSvg);downloadProtected('/api/customer/savings-qr/'+id+'/poster.svg','jayalakshmi-savings-qr-'+id+'.svg').catch(e=>toast(e.message))}));
    qsa('[data-sqr-png]',box).forEach(b=>b.addEventListener('click',()=>downloadSavingsQrPng(Number(b.dataset.sqrPng)).catch(e=>toast(e.message))));
  }catch(e){box.innerHTML='<p class="error">'+esc(e.message)+'</p>'}
}
// PNG copy of the official-seal SVG poster for sharing; QR modules are not redrawn.
async function downloadSavingsQrPng(accountId){
  const id=Number(accountId),path='/api/customer/savings-qr/'+id+'/poster.svg';
  const svgUrl=URL.createObjectURL(await apiBlob(path));
  try{
    const img=new Image();
    await new Promise((resolve,reject)=>{img.onload=resolve;img.onerror=()=>reject(new Error('Poster render failed'));img.src=svgUrl});
    const canvas=document.createElement('canvas');canvas.width=760;canvas.height=1040;
    const ctx=canvas.getContext('2d');if(!ctx)throw new Error('Canvas unavailable');
    ctx.fillStyle='#fff';ctx.fillRect(0,0,760,1040);ctx.drawImage(img,0,0,760,1040);
    const png=await new Promise(resolve=>canvas.toBlob(resolve,'image/png'));
    if(!png)throw new Error('PNG conversion unavailable');
    const u=URL.createObjectURL(png),a=document.createElement('a');
    a.href=u;a.download='jayalakshmi-savings-qr-'+id+'.png';document.body.appendChild(a);a.click();a.remove();
    setTimeout(()=>URL.revokeObjectURL(u),2000);
  }catch(e){toast('PNG unavailable; downloading SVG instead');await downloadProtected(path,'jayalakshmi-savings-qr-'+id+'.svg')}
  finally{URL.revokeObjectURL(svgUrl)}
}
document.addEventListener('DOMContentLoaded',()=>{
  qsa('[data-nav="my-qr"],[data-go="my-qr"]').forEach(b=>b.addEventListener('click',()=>loadSavingsQr().catch(e=>toast(e.message))));
  qs('#qr-refresh')?.addEventListener('click',()=>loadSavingsQr().catch(e=>toast(e.message)));
});
// changes11: My Payments Received - Razorpay Virtual Account (Smart Collect) payment outcomes, read-only.
const VAP_STATE={PAID:['ok','Paid'],PENDING:['warn','In progress'],ATTENTION:['warn','Needs checking'],REFUND:['warn','Refund'],FAILED:['bad','Not completed']};
async function loadVaPayments(){
 const accBox=qs('#vap-accounts'),listBox=qs('#vap-list');if(!accBox||!listBox)return;
 listBox.innerHTML='<p class="note">Loading…</p>';
 let d;try{d=await api('/api/customer/razorpay/va/payments')}catch(e){listBox.innerHTML='<p class="error">'+esc(e.message)+'</p>';return}
 const vas=d.virtual_accounts||[],rows=d.payments||[];
 accBox.innerHTML=vas.length?vas.map(v=>`<section class="card"><h3>${esc(v.kind||'Collection account')} ${esc(v.target_ref||'')}</h3>
  <p>Account number <b>${esc(v.account_number_masked||'—')}</b>${v.ifsc?' · IFSC <b>'+esc(v.ifsc)+'</b>':''}</p>
  <p class="note">Reference ID ${esc(v.va_id||'—')}</p>
  <p>${statusBadge(v.ready?'ACTIVE':'PENDING')} ${esc(v.message)}</p></section>`).join('')
  :'<section class="card"><p class="note">No collection account has been issued to you yet. Please ask the branch, or use Pay by Link.</p></section>';
 listBox.innerHTML=rows.length?('<div class="grid forms">'+rows.map(r=>{const st=VAP_STATE[r.state]||['warn',r.state||''];
  return `<section class="card"><h3>${esc(r.title)}</h3>
  <p>${r.amount!=null?'<b>'+money(r.amount)+'</b> · ':''}${statusBadge(st[0]==='ok'?'SUCCESS':st[0]==='bad'?'FAILED':'PENDING')} ${esc(st[1])}</p>
  <p>${esc(r.message)}</p>
  <p class="note">${esc(r.at||'')}${r.paid_into?' · paid into '+esc(r.paid_into):''}${r.utr?' · UTR '+esc(r.utr):''}${r.reference?' · receipt '+esc(r.reference):''}</p></section>`}).join('')+'</div>')
  :'<p class="note">No payments to your collection account yet. After you pay, the status appears here within a few minutes.</p>';
 if(d.note)listBox.innerHTML+='<p class="note">'+esc(d.note)+'</p>';
}
document.addEventListener('DOMContentLoaded',()=>{
 if(!qs('#vap-list'))return;
 qsa('[data-nav="va-payments"]').forEach(b=>b.addEventListener('click',()=>loadVaPayments()));
 qs('#vap-refresh')?.addEventListener('click',()=>loadVaPayments());
 if(location.hash==='#va-payments')setTimeout(()=>{if(token())loadVaPayments()},800);
 if(location.hash==='#pay-link')setTimeout(()=>{if(token()){customerRplTargets();customerRplList()}},800);
});

// changes11: full-screen loader from "Secure Sign In" until the dashboard data has loaded.
// Styles are set through JS (CSP blocks inline style attributes). Never blocks the app: auto-hides after 30 s.
(function(){
 let el=null,timer=null;
 function make(){if(el)return el;el=document.createElement('div');el.setAttribute('role','status');el.setAttribute('aria-live','polite');
  Object.assign(el.style,{position:'fixed',inset:'0',zIndex:'9999',display:'none',alignItems:'center',justifyContent:'center',flexDirection:'column',gap:'14px',background:'rgba(255,255,255,0.92)',fontFamily:'inherit',color:'#006838'});
  const sp=document.createElement('div');Object.assign(sp.style,{width:'46px',height:'46px',border:'5px solid #cfe8d9',borderTopColor:'#006838',borderRadius:'50%'});
  sp.animate([{transform:'rotate(0deg)'},{transform:'rotate(360deg)'}],{duration:900,iterations:Infinity});
  const t=document.createElement('div');t.textContent='Opening your banking…';Object.assign(t.style,{fontWeight:'600',fontSize:'16px'});
  el.append(sp,t);document.body.appendChild(el);return el}
 window.cbsLoader={show(){if(!document.body){document.addEventListener('DOMContentLoaded',()=>cbsLoader.show());return}make().style.display='flex';clearTimeout(timer);timer=setTimeout(()=>this.hide(),30000)},hide(){if(el)el.style.display='none';clearTimeout(timer)}};
 if(typeof load==='function'){const orig=load;load=async function(...a){cbsLoader.show();try{return await orig.apply(this,a)}finally{cbsLoader.hide()}}}
 // Refresh / deep link: show loader (not the login form) while the saved session is checked.
 // No session -> login form. Login form shown for any reason (expired, error) -> loader hides.
 if(token()){cbsLoader.show()}else{document.addEventListener('DOMContentLoaded',()=>qs('#login-view')?.classList.remove('hidden'))}
 document.addEventListener('DOMContentLoaded',()=>{
  const lv=qs('#login-view');if(lv)new MutationObserver(()=>{if(!lv.classList.contains('hidden'))cbsLoader.hide()}).observe(lv,{attributes:true,attributeFilter:['class']});
  qs('#login-form')?.addEventListener('submit',()=>cbsLoader.show(),true);
  const err=qs('#login-error');if(err)new MutationObserver(()=>{if(err.textContent.trim())cbsLoader.hide()}).observe(err,{childList:true,characterData:true,subtree:true});
 });
})();
/* Shop Alerts (Phase 4): staff list, add/verify/remove, away toggle. */
(()=>{
const A='/api/customer/alert-staff/',acc=()=>qs('#sa-account')?.value||'';
async function load(){const sel=qs('#sa-account');if(!sel)return;
  if(!sel.querySelector('option[value]:not([value=""])')){const l=await api('/api/customer/alert-accounts');sel.innerHTML=(l||[]).map(a=>'<option value="'+esc(a.id)+'">'+esc(a.account_no)+'</option>').join('');}
  if(!acc()){qs('#sa-list').textContent='No savings account.';return}
  const r=await api(A+acc());qs('#sa-away').checked=!!r.owner_away;
  qs('#sa-list').innerHTML=r.staff.length?r.staff.map(s=>'<div class="sa-row"><span>'+esc(s.name)+' · '+esc(s.mobile_masked)+' · '+esc(s.status)+'</span>'+(s.status==='PENDING'?'<input class="sa-otp" placeholder="OTP" inputmode="numeric" maxlength="6"><button class="btn small" data-sa-verify="'+esc(s.id)+'">Verify</button><button class="btn small" data-sa-resend="'+esc(s.id)+'">Resend OTP</button>':'')+'<button class="btn small" data-sa-remove="'+esc(s.id)+'">Remove</button></div>').join(''):'<p class="note">No staff added.</p>';}
const run=f=>f().then(load).catch(e=>toast(e.message));
document.addEventListener('DOMContentLoaded',()=>{
  document.addEventListener('click',e=>{if(e.target.closest('[data-nav="my-qr"],[data-go="my-qr"]'))run(async()=>{})});
  qs('#sa-account')?.addEventListener('change',()=>run(async()=>{}));
  qs('#sa-away')?.addEventListener('change',e=>run(()=>api(A+acc()+'/away',{method:'POST',body:JSON.stringify({away:e.target.checked})})));
  qs('#sa-form')?.addEventListener('submit',e=>{e.preventDefault();const f=new FormData(e.currentTarget);run(async()=>{const r=await api(A+acc(),{method:'POST',body:JSON.stringify({name:String(f.get('name')||''),mobile:String(f.get('mobile')||'')})});e.target.reset();toast('OTP sent to staff mobile'+(r.test_otp?' (test '+r.test_otp+')':''))})});
  qs('#sa-list')?.addEventListener('click',e=>{const v=e.target.closest('[data-sa-verify]'),d=e.target.closest('[data-sa-remove]');const rs=e.target.closest('[data-sa-resend]');if(rs)run(async()=>{const r=await api(A+acc()+'/'+rs.dataset.saResend+'/otp',{method:'POST'});toast('OTP sent'+(r&&r.test_otp?' (test '+r.test_otp+')':''))});
    if(v)run(async()=>{await api(A+acc()+'/'+v.dataset.saVerify+'/verify',{method:'POST',body:JSON.stringify({code:v.previousElementSibling.value})});toast('Staff verified')});
    if(d)run(()=>api(A+acc()+'/'+d.dataset.saRemove,{method:'DELETE'}));});
});
})();

/* c14: dashboard last 10 transactions + last credit, times in IST (DB clock is IST). */
async function recentTxns(accounts){const box=qs('#recent-txns'),lc=qs('#last-credit');if(!box)return;
 try{const all=[];for(const a of (accounts||[])){if(!a.account_no)continue;try{const p=await api('/api/cms/passbook/'+encodeURIComponent(a.account_no));(p.transactions||[]).forEach(t=>all.push(Object.assign({acct:a.account_no},t)))}catch(e){}}
  all.sort((x,y)=>String(y.created_at||y.business_date||'').localeCompare(String(x.created_at||x.business_date||'')));
  const ist=t=>t.created_at?String(t.created_at).slice(0,16)+' IST':(t.business_date||'');
  const cr=all.find(t=>String(t.side).toUpperCase()==='CR');
  if(lc)lc.textContent=cr?('Last credit: '+money(cr.amount)+' to '+cr.acct+' at '+ist(cr)):'';
  box.innerHTML=table(all.slice(0,10),[['Date & Time (IST)','created_at',(v,r)=>esc(ist(r))],['Account','acct'],['Description','description'],['DR/CR','side'],['Amount','amount',v=>money(v)]],'No transactions yet');
 }catch(e){box.innerHTML='<p class="note">Could not load transactions.</p>'}}
