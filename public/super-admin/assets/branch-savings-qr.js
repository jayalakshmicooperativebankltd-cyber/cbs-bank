'use strict';
// Branch Savings QR addon. Separate from V7 legacy QR service.
(function(){
  let branchRows=[];
  const $=s=>document.querySelector(s);
  const $$=s=>[...document.querySelectorAll(s)];
  async function readImage(file){
    if(!file)return null;
    if(!['image/png','image/jpeg'].includes(file.type)||file.size>450000)throw Error('Upload PNG/JPEG, maximum 450 KB');
    return new Promise((resolve,reject)=>{const fr=new FileReader();fr.onload=()=>resolve(fr.result);fr.onerror=()=>reject(Error('Image read failed'));fr.readAsDataURL(file)});
  }
  function rowHtml(r){return `<tr><td>${Number(r.branch_id)}</td><td>${esc(r.name)}</td><td>${esc(r.bank_code||'—')}</td><td>${esc(r.bank_vpa||'—')}</td><td>${statusBadge(r.status||'UNCONFIGURED')}</td><td>${r.reference_echo_verified?'Bank reference echo attested':'Manual reconciliation'}</td><td><button type="button" class="btn small" data-bsq-edit="${Number(r.branch_id)}">Configure</button></td></tr>`}
  async function load(){
    branchRows=await api('/api/superadmin/savings-qr/branches');
    const body=$('#branch-savings-qr-table');if(body)body.innerHTML=`<table><thead><tr><th>ID</th><th>Branch</th><th>Bank</th><th>Receiving VPA</th><th>Status</th><th>Customer mapping</th><th>Action</th></tr></thead><tbody>${branchRows.map(rowHtml).join('')}</tbody></table>`;
    const select=$('#branch-savings-qr-branch');if(select){const chosen=select.value;select.innerHTML='<option value="">Select branch</option>'+branchRows.map(x=>`<option value="${Number(x.branch_id)}">${esc(x.name)} (#${Number(x.branch_id)})</option>`).join('');if(chosen)select.value=chosen;}
    $$('#branch-savings-qr-table [data-bsq-edit]').forEach(b=>b.addEventListener('click',()=>{select.value=b.dataset.bsqEdit;select.dispatchEvent(new Event('change'));$('#branch-savings-qr-form')?.scrollIntoView({behavior:'smooth',block:'center'})}));
    await loadDevices();await loadEvents();
  }
  function applySelected(){
    const id=Number($('#branch-savings-qr-branch')?.value||0),r=branchRows.find(x=>Number(x.branch_id)===id);const f=$('#branch-savings-qr-form');if(!f)return;
    for(const name of ['bank_code','bank_vpa','payee_name','evidence_ref','sms_sender','reference_echo_evidence'])if(f.elements[name])f.elements[name].value=r?.[name]||'';
    f.elements.status.value=r?.status||'SUSPENDED';f.elements.reference_echo_verified.checked=!!Number(r?.reference_echo_verified||0);
    f.elements.official_upi_payload.value='';f.elements.original_qr_image.value='';
    $('#branch-savings-qr-existing')?.replaceChildren(document.createTextNode(r?.bank_vpa?'Existing branch VPA: '+r.bank_vpa+'. Paste the bank-issued decoded UPI URI again before saving.':'No branch QR configured yet.'));
  }
  async function save(e){
    e.preventDefault();const f=e.currentTarget,id=Number(f.branch_id.value);if(!id)throw Error('Choose a branch');
    const payload={branch_id:id};for(const name of ['bank_code','bank_vpa','payee_name','evidence_ref','sms_sender','reference_echo_evidence','status','official_upi_payload'])payload[name]=f.elements[name].value.trim();
    payload.reference_echo_verified=f.reference_echo_verified.checked;
    payload.original_qr_image=await readImage(f.original_qr_image.files[0]);
    if(!confirm('Bank-issued VPA and decoded QR must match the uploaded bank QR image. Confirm verified against official bank evidence?'))return;
    const result=await api('/api/superadmin/savings-qr/branches/'+id,{method:'POST',body:JSON.stringify(payload)});
    toast('Branch Savings QR '+result.status+' (bank webhook still requires separate UAT)');await load();
  }
  async function loadDevices(){const box=$('#branch-savings-qr-devices');if(!box)return;const list=await api('/api/superadmin/savings-qr/relay-devices');box.innerHTML=list.map(d=>`<div class="card section"><b>${esc(d.label)}</b> • ${esc(d.branch_name)} • <code>${esc(d.device_code)}</code> • ${statusBadge(d.enabled?'ACTIVE':'DISABLED')} <button class="btn small" data-bsq-device="${esc(d.device_code)}" data-bsq-enable="${d.enabled?0:1}">${d.enabled?'Disable':'Enable'}</button></div>`).join('')||'<p>No SMS Relay devices registered.</p>';
    $$('#branch-savings-qr-devices [data-bsq-device]').forEach(b=>b.addEventListener('click',async()=>{try{await api('/api/superadmin/savings-qr/relay-devices/'+b.dataset.bsqDevice+'/status',{method:'POST',body:JSON.stringify({enabled:b.dataset.bsqEnable==='1'})});await loadDevices()}catch(e){toast(e.message)}}));
  }
  async function addDevice(e){e.preventDefault();const f=e.currentTarget;const result=await api('/api/superadmin/savings-qr/relay-devices',{method:'POST',body:JSON.stringify({branch_id:Number(f.branch_id.value),label:f.label.value.trim()})});const display=$('#branch-savings-qr-device-secret');display.textContent='DEVICE CODE: '+result.device_code+'\nAPI SECRET (SHOW ONCE): '+result.api_secret+'\nStore securely in the Android relay app, not a public sheet.';f.reset();await loadDevices();}
  async function loadEvents(){const box=$('#branch-savings-qr-events');if(!box)return;const data=await api('/api/superadmin/savings-qr/events');const bank=data.bank_events||[],sms=data.sms_events||[];
    box.innerHTML='<h4>Bank-confirmed QR events</h4><div class="table-wrap"><table><thead><tr><th>UTR</th><th>Branch</th><th>Customer Ref</th><th>Amount (Rs)</th><th>Result</th><th>Reason</th></tr></thead><tbody>'+bank.map(x=>`<tr><td>${esc(x.utr)}</td><td>${esc(x.branch_id)}</td><td>${esc(x.customer_reference)}</td><td>${(Number(x.amount_paise)/100).toFixed(2)}</td><td>${statusBadge(x.status)}</td><td>${esc(x.reason)}</td></tr>`).join('')+'</tbody></table></div><h4>SMS signals (NEVER automatic financial credit)</h4><div class="table-wrap"><table><thead><tr><th>Branch</th><th>UTR</th><th>Member hint</th><th>Status</th></tr></thead><tbody>'+sms.map(x=>`<tr><td>${esc(x.branch_id)}</td><td>${esc(x.utr)}</td><td>${esc(x.customer_reference)}</td><td>${statusBadge(x.status)}</td></tr>`).join('')+'</tbody></table></div>';
  }
  document.addEventListener('DOMContentLoaded',()=>{
    // Chrome/Android support optional BarcodeDetector auto-fill from uploaded bank QR;
    // developer still must compare its decoded payload to official bank evidence.
    $('#branch-savings-qr-form [name="original_qr_image"]')?.addEventListener('change',async e=>{
      const file=e.target.files?.[0],form=$('#branch-savings-qr-form');
      if(!file||!form||typeof BarcodeDetector==='undefined'||typeof createImageBitmap!=='function')return;
      try{
        const detector=new BarcodeDetector({formats:['qr_code']});const bmp=await createImageBitmap(file);
        const found=await detector.detect(bmp);bmp.close?.();
        const text=String(found?.[0]?.rawValue||'');
        if(!text.toLowerCase().startsWith('upi://pay?'))throw Error('Uploaded image has no decoded bank UPI QR');
        const uri=new URL(text),vpa=uri.searchParams.get('pa')||'',payee=uri.searchParams.get('pn')||'';
        if(!vpa||!payee)throw Error('QR missing payee VPA/name');
        form.official_upi_payload.value=text;form.bank_vpa.value=vpa;form.payee_name.value=payee;
        toast('Bank QR decoded; verify image/VPA against official bank evidence before saving');
      }catch(ex){toast('QR auto-decode unavailable: '+ex.message+'; paste decoded upi://pay URI manually')}
    });
    $('#branch-savings-qr-branch')?.addEventListener('change',applySelected);
    $('#branch-savings-qr-form')?.addEventListener('submit',e=>save(e).catch(x=>toast(x.message)));
    $('#branch-savings-qr-device-form')?.addEventListener('submit',e=>addDevice(e).catch(x=>toast(x.message)));
    $('#branch-savings-qr-reload')?.addEventListener('click',()=>load().catch(x=>toast(x.message)));
    $$('[data-nav="qr-service"]').forEach(b=>b.addEventListener('click',()=>load().catch(x=>toast(x.message))));
    if(location.hash==='#qr-service')load().catch(x=>toast(x.message));
  });
})();
