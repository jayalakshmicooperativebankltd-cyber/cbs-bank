'use strict';
/* Shop poster: owner-only data via the authenticated API; no QR is drawn unless the server returns a UPI ID. */
document.addEventListener('DOMContentLoaded',async()=>{
  const id=Number(new URLSearchParams(location.search).get('id')),msg=qs('#poster-msg');
  qs('#poster-print')?.addEventListener('click',()=>window.print());
  if(!id||!token()){msg.textContent='Please sign in to Customer Web first, then use Print shop poster.';return}
  try{
    const i=await api('/api/customer/savings-qr/'+id+'/poster-info');
    qs('#poster-name').textContent=i.name;qs('#poster-acct').textContent='A/C '+i.account_masked;
    const box=qs('#poster-qr');
    if(!i.vpa){box.innerHTML='<div class="poster-pending">QR activation pending</div>';qs('#poster-print').disabled=true;return}
    const url=URL.createObjectURL(await apiBlob('/api/customer/savings-qr/'+id+'/vpa-qr.svg'));
    box.innerHTML='<img alt="UPI QR" src="'+url+'">';qs('#poster-vpa').textContent='UPI ID: '+i.vpa;
  }catch(e){msg.textContent=e.message||'Session expired. Please sign in again.'}
});
