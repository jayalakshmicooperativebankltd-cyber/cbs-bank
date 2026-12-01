'use strict';
let user=null,selectedService=null;
function table(rows,cols,empty='No records'){return `<table class="table"><thead><tr>${cols.map(c=>`<th>${esc(c[0])}</th>`).join('')}</tr></thead><tbody>${rows.length?rows.map(r=>`<tr>${cols.map(c=>`<td>${c[2]?c[2](r[c[1]],r):esc(r[c[1]])}</td>`).join('')}</tr>`).join(''):`<tr><td colspan="${cols.length}">${esc(empty)}</td></tr>`}</tbody></table>`}
async function load(){const [s,a,t,c]=await Promise.all([api('/api/superadmin/system-summary'),api('/api/superadmin/audit/all'),api('/api/admin/customer-transfers?status=PENDING_CHECKER'),api('/api/superadmin/connectors')]);qs('#stats').innerHTML=[['Branches',s.branches??0],['Customers',s.customers??0],['Active Accounts',s.active_accounts??0],['Active Loans',s.active_loans??0],['Ledger',s.ledger_balanced?'Balanced':'Attention']].map(x=>`<div class="card stat"><div class="label">${esc(x[0])}</div><div class="value">${esc(x[1])}</div></div>`).join('');qs('#audit').innerHTML=table(a.branches||[],[['Branch','branch_code'],['Name','branch_name'],['Date','business_date'],['Status','audit_status',v=>statusBadge(v)],['Exceptions','exception_count']]);qs('#transfers').innerHTML=table(t,[['Reference','transfer_ref'],['Branch','branch_id'],['Rail','rail'],['Amount','amount',v=>money(v)],['Status','status',v=>statusBadge(v)],['Action','id',(_,r)=>`<button class="btn small green" data-approve="${r.id}">Approve</button> <button class="btn small danger" data-reject="${r.id}">Reject</button>`]]);qs('#connectors').innerHTML=table(c,[['Code','code'],['Provider','display_name'],['Type','connector_type'],['Mode','mode'],['Status','status',v=>statusBadge(v)],['Enabled','enabled',v=>statusBadge(v?'ACTIVE':'INACTIVE')],['Notes','notes']]);qsa('[data-approve]').forEach(b=>b.addEventListener('click',()=>decide(b.dataset.approve,'approve')));qsa('[data-reject]').forEach(b=>b.addEventListener('click',()=>decide(b.dataset.reject,'reject')))}
async function decide(id,action){try{await api(`/api/admin/customer-transfers/${id}/${action}`,{method:'POST',body:JSON.stringify({note:`${action} from Super Admin portal`})});toast(`Transfer ${action}d`);await load()}catch(e){toast(e.message)}}
async function loadServices(q=''){const [stats,rows]=await Promise.all([api('/api/admin/services/452/stats/coverage'),api('/api/admin/services/452'+(q?'?q='+encodeURIComponent(q):''))]);qs('#service-stats').textContent=`Catalogue ${stats.catalogue_total} · Internal ${stats.internal_live_surface} · External connectors ${stats.external_pending}`;qs('#services-table').innerHTML=table(rows,[['Service ID','service_id'],['Name','name'],['Mode','mode'],['Status','live_status',v=>statusBadge(v)],['Implementation','implementation'],['Action','service_id',v=>`<button class="btn small" data-service="${esc(v)}">Select</button>`]]);qsa('[data-service]').forEach(b=>b.addEventListener('click',()=>selectService(b.dataset.service)))}
function renderServiceExecutions(rows){const el=qs('#service-executions');if(!el)return;el.innerHTML=table(rows||[],[['Execution','exec_ref'],['Status','status',v=>statusBadge(v)],['Entity','entity_ref'],['Maker','maker_user_id'],['Checker','checker_user_id'],['Created','created_at'],['Action','id',(_,r)=>r.status==='PENDING_APPROVAL'?`<button class="btn small green" data-service-decision="approve" data-exec="${Number(r.id)}">Approve</button> <button class="btn small danger" data-service-decision="reject" data-exec="${Number(r.id)}">Reject</button>`:'']]);qsa('[data-service-decision]',el).forEach(b=>b.addEventListener('click',async()=>{const action=b.dataset.serviceDecision,note=window.prompt((action==='approve'?'Approval':'Rejection')+' note')||'';try{await api('/api/admin/services/452/executions/'+encodeURIComponent(b.dataset.exec)+'/'+action,{method:'POST',body:JSON.stringify({note})});toast('Execution '+action+'d');await selectService(selectedService)}catch(e){toast(e.message)}}))}
async function selectService(id){try{selectedService=id;const d=await api('/api/admin/services/452/'+encodeURIComponent(id)+'/detail');qs('#service-detail').innerHTML=`<b>${esc(d.name||id)}</b><br>Service ID: ${esc(id)}<br>Mode: ${esc(d.mode||'')}<br>Status: ${statusBadge(d.live_status||'')}<br>Implementation: ${esc(d.implementation||'')}<br>Native endpoint: ${esc(d.native_endpoint||'')}<br>Approval: ${esc(d.approval_required?'MAKER-CHECKER':'NOT REQUIRED')}`;qs('#service-run').disabled=!(user&&['SUPER_ADMIN','ADMIN','STAFF'].includes(user.role));renderServiceExecutions(d.recent||[])}catch(e){toast(e.message)}}
async function loadBranchAdmins(){
  const admins=await api('/api/superadmin/branch-admins');
  qs('#branch-admins-table').innerHTML=table(admins,[['Username','username'],['Name','display_name'],['Branch','branch_code',(_,r)=>`${esc(r.branch_code)} · ${esc(r.branch_name)}`],['Status','active',v=>statusBadge(Number(v)!==0?'ACTIVE':'INACTIVE')],['Last Login','last_login_at'],['Created','created_at']]);
}
let employeeModules=[],employeeRoles=[];
const PERM_ACTS=['view','create','edit','approve','delete','print','export'];
const PERM_LABELS={view:'View',create:'Create',edit:'Edit',approve:'Approve',delete:'Delete',print:'Print',export:'Export'};
const DEFAULT_MODULES=[{code:'dashboard',name:'Dashboard'},{code:'cashier',name:'Cashier'},{code:'members',name:'Search Member / Customer Details'},{code:'customers',name:'Customers'},{code:'accounts',name:'Accounts'},{code:'loans',name:'Loans'},{code:'collections',name:'Collections'},{code:'transfers',name:'Transfer Approvals'},{code:'staff',name:'Staff & Employees'},{code:'audit',name:'EOD / Audit'},{code:'services',name:'452 Services'}];
function asList(v){return Array.isArray(v)?v:[]}
async function apiList(path){try{const d=await api(path);return asList(d)}catch(e){toast(e.message);return[]}}
function permOn(perms,mod,act){return !!(perms&&perms[mod]&&Number(perms[mod][act]))}
function permMatrix(perms){const mods=employeeModules.length?employeeModules:DEFAULT_MODULES;let h='<table class="table perm-table"><thead><tr><th>Module</th><th>All</th>'+PERM_ACTS.map(a=>`<th>${PERM_LABELS[a]}</th>`).join('')+'</tr></thead><tbody>';for(const m of mods){const all=PERM_ACTS.every(a=>permOn(perms,m.code,a));h+=`<tr><td>${esc(m.name)}</td><td><input type="checkbox" data-perm-all="${esc(m.code)}"${all?' checked':''} title="All permissions"></td>`;for(const a of PERM_ACTS){h+=`<td><input type="checkbox" data-perm-mod="${esc(m.code)}" data-perm-act="${esc(a)}"${permOn(perms,m.code,a)?' checked':''}></td>`}h+='</tr>'}return h+'</tbody></table>'}
function collectPerms(){const p={};qsa('[data-perm-mod]').forEach(el=>{const m=el.dataset.permMod,a=el.dataset.permAct;p[m]=p[m]||{};p[m][a]=el.checked?1:0});return p}
function syncPermAll(mod){const boxes=qsa('[data-perm-mod="'+mod+'"]');const all=qs('[data-perm-all="'+mod+'"]');if(all)all.checked=boxes.length>0&&boxes.every(el=>el.checked)}
function bindPermMatrix(){const el=qs('#employee-perm-matrix');if(!el)return;el.onchange=e=>{const t=e.target;if(!t||t.type!=='checkbox')return;if(t.dataset.permAll){qsa('[data-perm-mod="'+t.dataset.permAll+'"]',el).forEach(box=>box.checked=t.checked)}else if(t.dataset.permMod){syncPermAll(t.dataset.permMod)}}}
function resetRoleForm(){const form=qs('#employee-role-form');if(!form)return;form.reset();if(qs('#employee-role-id'))qs('#employee-role-id').value='';if(qs('#employee-role-form-title'))qs('#employee-role-form-title').textContent='Create Employee Role';if(qs('#employee-perm-matrix'))qs('#employee-perm-matrix').innerHTML=permMatrix({});bindPermMatrix()}
function fillRoleForm(r){if(!r)return;qs('#employee-role-id').value=r.id||'';qs('[name=role_code]').value=r.role_code||'';qs('[name=role_name]').value=r.role_name||'';qs('[name=department]').value=r.department||'';qs('[name=designation]').value=r.designation||'';qs('[name=branch_scope]').value=r.branch_scope||'OWN_BRANCH';qs('#employee-role-form-title').textContent='Edit Employee Role · '+(r.role_code||'');qs('#employee-perm-matrix').innerHTML=permMatrix(r.permissions||{});bindPermMatrix()}
function renderRoleLists(roles,emps,aud,branches){
  employeeRoles=asList(roles);
  const roleEl=qs('#employee-roles-table');
  if(roleEl){roleEl.innerHTML=table(employeeRoles,[['Code','role_code'],['Name','role_name'],['Department','department'],['Designation','designation'],['Scope','branch_scope'],['Status','status',v=>statusBadge(v)],['Action','id',(_,r)=>`<button class="btn small" data-role-edit="${Number(r.id)}">Edit</button> <button class="btn small ${r.status==='DISABLED'?'green':'danger'}" data-role-status="${Number(r.id)}" data-status="${r.status==='DISABLED'?'ACTIVE':'DISABLED'}">${r.status==='DISABLED'?'Enable':'Disable'}</button>`]],'No employee roles');
    qsa('[data-role-edit]',roleEl).forEach(b=>b.addEventListener('click',()=>{const r=employeeRoles.find(x=>Number(x.id)===Number(b.dataset.roleEdit));fillRoleForm(r);qs('#employee-role-form')?.scrollIntoView({behavior:'smooth'})}));
    qsa('[data-role-status]',roleEl).forEach(b=>b.addEventListener('click',async()=>{try{await api('/api/superadmin/employee-roles/'+encodeURIComponent(b.dataset.roleStatus)+'/status',{method:'POST',body:JSON.stringify({status:b.dataset.status})});toast('Role '+b.dataset.status.toLowerCase());await loadEmployeeMaster()}catch(e){toast(e.message)}}));
  }
  const empSel=qs('#employee-role');if(empSel)empSel.innerHTML=employeeRoles.filter(r=>r.status==='ACTIVE').map(r=>`<option value="${Number(r.id)}">${esc(r.role_name)} · ${esc(r.role_code)}</option>`).join('');
  const brSel=qs('#employee-branch');if(brSel)brSel.innerHTML=asList(branches).map(b=>`<option value="${Number(b.id)}">${esc(b.code)} · ${esc(b.name)}</option>`).join('');
  const empEl=qs('#employees-table');
  if(empEl){empEl.innerHTML=table(asList(emps),[['Username','username'],['Name','display_name'],['Role','role_name',(_,r)=>esc(r.role_name||r.role)],['Department','department'],['Branch','branch_code',(_,r)=>`${esc(r.branch_code||'')} · ${esc(r.branch_name||'')}`],['Status','active',v=>statusBadge(Number(v)?'ACTIVE':'DISABLED')],['Last Login','last_login_at'],['Action','id',(_,r)=>r.role==='ADMIN'||!Number(r.active)?'—':`<button class="btn small danger" data-emp-disable="${Number(r.id)}">Disable</button>`]],'No employees');
    qsa('[data-emp-disable]',empEl).forEach(b=>b.addEventListener('click',async()=>{try{await api('/api/superadmin/employees/'+encodeURIComponent(b.dataset.empDisable)+'/disable',{method:'POST',body:'{}'});toast('Employee disabled');await loadEmployeeMaster()}catch(e){toast(e.message)}}));
  }
  const audEl=qs('#employee-audit-table');
  if(audEl)audEl.innerHTML=table(asList(aud),[['When','created_at'],['Actor','actor_user_id'],['Action','action'],['Type','entity_type'],['ID','entity_id'],['Details','details',v=>esc(typeof v==='string'?v:JSON.stringify(v||''))]],'No audit events');
}
async function loadEmployeeMaster(){
  if(!employeeModules.length)employeeModules=DEFAULT_MODULES.slice();
  if(!qs('#employee-role-id')?.value && qs('#employee-perm-matrix') && !qs('#employee-perm-matrix input')){qs('#employee-perm-matrix').innerHTML=permMatrix({});bindPermMatrix()}
  const [mods,roles,emps,aud,branches]=await Promise.all([
    apiList('/api/superadmin/employee-role-modules'),
    apiList('/api/superadmin/employee-roles'),
    apiList('/api/superadmin/employees'),
    apiList('/api/superadmin/employee-audit'),
    apiList('/api/admin/branches')
  ]);
  employeeModules=mods.length?mods:DEFAULT_MODULES.slice();
  if(!qs('#employee-role-id')?.value){qs('#employee-perm-matrix').innerHTML=permMatrix({});bindPermMatrix()}
  renderRoleLists(roles,emps,aud,branches);
}
async function loadEmployeeRoles(){return loadEmployeeMaster()}
const CAM_PANELS=['customer-approvals','kyc-approvals','account-approvals','all-customers','all-accounts','customer-logins','virtual-accounts','bank-reconciliation','customer-audit'];
function camData(d){return asList(d&&d.data?d.data:d)}
function camNote(required){const n=window.prompt(required?'Remarks (mandatory)':'Remarks (optional)')||'';if(required&&!n.trim())throw new Error('Remarks are mandatory');return n}
async function camDecide(path,decision,requiredNote,extra={}){const remarks=camNote(!!requiredNote||decision!=='APPROVE');return api(path,{method:'POST',body:JSON.stringify(Object.assign({decision,remarks,note:remarks},extra))})}
async function loadCam(name){
  if(name==='customer-approvals'||name==='cam-queue'){const el=qs('#cam-queue-table');if(!el)return;const rows=camData(await api('/api/super-admin/customer-approvals'));el.innerHTML=table(rows,[['Branch','branch_name'],['CIF','cif'],['Customer','name'],['KYC','kyc_status',v=>statusBadge(v)],['Account','account_no',v=>esc(v||'-')],['Status','status',v=>statusBadge(v)]],'No pending customer requests');return}
  if(name==='kyc-approvals'||name==='cam-kyc'){const el=qs('#cam-kyc-table');if(!el)return;const rows=camData(await api('/api/superadmin/cam/kyc'));el.innerHTML=table(rows,[['Customer','name'],['CIF','cif'],['Branch','branch_name'],['Mobile','mobile'],['PAN','pan',v=>esc(v?('XXXXX'+String(v).slice(-5)):'-')],['KYC','kyc_status',v=>statusBadge(v)],['Branch Verified By','branch_verified_by_name'],['Verified','kyc_verified_at'],['Action','id',id=>`<button class="btn small" data-kyc-open="${Number(id)}">Open</button>`]],'No KYC items');qsa('[data-kyc-open]',el).forEach(b=>b.addEventListener('click',()=>openKyc(Number(b.dataset.kycOpen))));return}
  if(name==='account-approvals'||name==='cam-accounts'){const d=await api('/api/superadmin/cam/accounts');const pending=qs('#cam-accounts-pending');if(pending){pending.innerHTML=table(camData(d),[['Branch','branch_name'],['Customer','customer_name'],['CIF','cif'],['KYC','kyc_status',v=>statusBadge(v)],['Account Type','account_type'],['Product','product_code'],['Requested By','requested_by_name'],['Requested','created_at'],['Account Number','id',id=>`<input data-acc-no="${Number(id)}" maxlength="16" placeholder="ZJMACS0000000001">`],['Action','id',id=>`<button class="btn small green" data-acc-dec="${Number(id)}" data-dec="APPROVE">Approve Account</button> <button class="btn small" data-acc-dec="${Number(id)}" data-dec="RETURN">Return</button> <button class="btn small danger" data-acc-dec="${Number(id)}" data-dec="REJECT">Reject</button>`]],'No pending account requests');qsa('[data-acc-dec]',pending).forEach(b=>b.addEventListener('click',async()=>{try{const typed=(qs('[data-acc-no="'+b.dataset.accDec+'"]')?.value||'').trim().toUpperCase();if(b.dataset.dec==='APPROVE'&&!/^ZJMACS[0-9]{10}$/.test(typed)){toast('Account number must be ZJMACS + exactly 10 digits (16 characters)');return;}const r=await camDecide('/api/super-admin/account-requests/'+b.dataset.accDec+'/decision',b.dataset.dec,b.dataset.dec!=='APPROVE',{account_no:typed});const box=qs('#cam-account-result');if(box&&r.account_no){box.classList.remove('hidden');box.innerHTML=`<h3>ACCOUNT APPROVED</h3><p>Account: <b>${esc(r.account_no)}</b></p><p>Virtual Account: <b>${esc(r.virtual_account||'NOT ALLOCATED')}</b>${r.virtual_account_state?` <span class="badge">${esc(r.virtual_account_state)}</span>`:''}</p>`}toast(r.status||'Updated');await loadCam('account-approvals')}catch(e){toast(e.message)}}))}return}
  if(name==='all-customers'){const el=qs('#cam-all-customers');if(!el)return;el.innerHTML=table(camData(await api('/api/superadmin/cam/all-customers')),[['Branch','branch_name'],['CIF','cif'],['Customer','name'],['Mobile','mobile'],['KYC','kyc_status',v=>statusBadge(v)],['Account','account_no',v=>esc(v||'-')],['Status','status',v=>statusBadge(v)]],'No customers');return}
  if(name==='all-accounts'){const el=qs('#cam-all-accounts');if(!el)return;el.innerHTML=table(camData(await api('/api/superadmin/cam/all-accounts')),[['Branch','branch_name'],['CIF','cif'],['Customer','customer_name'],['Account','account_no',(_,r)=>`<input data-acc-edit="${Number(r.id)}" maxlength="32" value="${esc(r.account_no||'ZJMACS')}">`],['Type','account_type'],['Balance','balance'],['VA','va_display',v=>esc(v||'NOT ALLOCATED')],['Status','status',v=>statusBadge(v)],['Action','id',id=>`<button class="btn small" data-acc-save="${Number(id)}">Update Number</button>`]],'No accounts');qsa('[data-acc-save]',el).forEach(b=>b.addEventListener('click',async()=>{try{const no=qs('[data-acc-edit="'+b.dataset.accSave+'"]')?.value||'';const r=await api('/api/superadmin/cam/accounts/'+b.dataset.accSave+'/number',{method:'POST',body:JSON.stringify({account_no:no})});toast('Account updated: '+(r.account_no||no));await loadCam('all-accounts')}catch(e){toast(e.message)}}));return}
  if(name==='customer-logins'||name==='cam-logins'){const el=qs('#cam-logins-table');if(!el)return;const rows=camData(await api('/api/superadmin/cam/logins'));el.innerHTML=table(rows,[['Customer','name'],['CIF','cif'],['KYC','kyc_status',v=>statusBadge(v)],['CBS Account','account_no',v=>esc(v||'-')],['VA','va_status',v=>statusBadge(v||'NOT ALLOCATED')],['Login','login_active',(_,r)=>statusBadge(r.user_id?(Number(r.login_active)?'ACTIVE':'LOCKED'):'NOT CREATED')],['Mobile','mobile'],['Action','user_id',(_,r)=>r.user_id?`<button class="btn small danger" data-login-lock="${Number(r.user_id)}">Lock Login</button> <button class="btn small" data-login-reset="${Number(r.user_id)}">Reset Access</button> <button class="btn small" data-login-sec="${Number(r.customer_id)}">View Security Log</button>`:'—']],'No customers');qsa('[data-login-lock]',el).forEach(b=>b.addEventListener('click',async()=>{try{await api('/api/superadmin/cam/logins/'+b.dataset.loginLock+'/lock',{method:'POST',body:JSON.stringify({note:camNote(false)})});toast('Login locked');await loadCam('customer-logins')}catch(e){toast(e.message)}}));qsa('[data-login-reset]',el).forEach(b=>b.addEventListener('click',async()=>{const pw = window.prompt('New password (minimum 12 characters)');

    if (!pw) return;
    
    if (pw.length < 12) {
        toast('Password must be at least 12 characters');
        return;
    };try{await api('/api/superadmin/cam/logins/'+b.dataset.loginReset+'/reset',{method:'POST',body:JSON.stringify({password:pw})});toast('Access reset');await loadCam('customer-logins')}catch(e){toast(e.message)}}));qsa('[data-login-sec]',el).forEach(b=>b.addEventListener('click',async()=>{try{const rows=await api('/api/superadmin/cam/logins/'+b.dataset.loginSec+'/security');qs('#cam-security-log').innerHTML=table(asList(rows),[['When','created_at'],['Action','action'],['Type','entity_type'],['Details','details',v=>esc(typeof v==='string'?v:JSON.stringify(v||''))]],'No security events')}catch(e){toast(e.message)}}));return}
  if(name==='virtual-accounts'||name==='cam-virtual'){const d=await api('/api/superadmin/cam/virtual-accounts');const acc=qs('#cam-va-account'),bank=qs('#cam-va-bank');if(acc)acc.innerHTML=asList(d.eligible).map(a=>`<option value="${Number(a.account_id)}">${esc(a.account_no||'Account')} · ${esc(a.customer_name)} · ${esc(a.cif)} · VA ${esc(a.va_status||'NOT ALLOCATED')}</option>`).join('');if(bank)bank.innerHTML=asList(d.banks).map(b=>`<option value="${esc(b.code)}">${esc(b.display_name||b.code)}</option>`).join('');const el=qs('#cam-virtual-table');if(el){el.innerHTML=table(camData(d),[['Customer','customer_name'],['CIF','cif'],['Account','account_no'],['VA Number','virtual_account_number',v=>esc(v||'NOT ALLOCATED')],['Status','status',v=>statusBadge(v)],['Bank','bank_code'],['Requested','created_at'],['Action','id',(_,r)=>r.status==='ALLOCATION_PENDING'||r.status==='BANK_PENDING'?`<button class="btn small green" data-va-approve="${Number(r.id)}">Approve (Checker)</button>`:'—']],'No VA requests');qsa('[data-va-approve]',el).forEach(b=>b.addEventListener('click',async()=>{try{const proof={};if(user&&Number(user.mfa_enabled)){const code=window.prompt('Enter 6-digit authenticator code to approve this VA');if(!code)return;proof.mfa_code=code.trim()}
const r=await api('/api/super-admin/virtual-accounts/'+b.dataset.vaApprove+'/approve',{method:'POST',body:JSON.stringify(proof)});toast(r.status==='ACTIVE'?'VA ACTIVE after bank confirmation':(r.message||r.status));await loadCam('virtual-accounts')}catch(e){toast(e.message)}}))}return}
  if(name==='bank-reconciliation'||name==='cam-recon'){const f=qs('#cam-recon-filters');const q=f?new URLSearchParams([...new FormData(f)].filter(([,v])=>String(v||'').trim())).toString():'';const d=await api('/api/superadmin/cam/reconciliation'+(q?'?'+q:''));const el=qs('#cam-recon-table');if(!el)return;el.innerHTML=table(camData(d),[['Date','created_at'],['Branch','branch_name'],['Ref','source_reference'],['Amount','amount',v=>esc(v)],['External','external_status'],['Ledger','ledger_status'],['Status','status',v=>statusBadge(v)],['Action','id',(_,r)=>`<button class="btn small" data-recon-retry="${Number(r.id)}">Retry Verification</button> <button class="btn small" data-recon-rev="${Number(r.id)}">Mark For Review</button>`]],'No reconciliation items');qsa('[data-recon-retry]',el).forEach(b=>b.addEventListener('click',async()=>{try{await api('/api/superadmin/cam/reconciliation/'+b.dataset.reconRetry+'/retry',{method:'POST',body:'{}'});await loadCam('bank-reconciliation')}catch(e){toast(e.message)}}));qsa('[data-recon-rev]',el).forEach(b=>b.addEventListener('click',async()=>{try{await api('/api/superadmin/cam/reconciliation/'+b.dataset.reconRev+'/resolve',{method:'POST',body:JSON.stringify({status:'REVIEW',note:camNote(true)})});await loadCam('bank-reconciliation')}catch(e){toast(e.message)}}));return}
  if(name==='customer-audit'||name==='cam-audit'){const el=qs('#cam-audit-table');if(!el)return;const rows=camData(await api('/api/superadmin/cam/audit'));el.innerHTML=table(rows,[['When','created_at'],['User','actor_username'],['Role','actor_role'],['Action','action'],['Type','entity_type'],['ID','entity_id'],['Details','details',v=>esc(typeof v==='string'?v:JSON.stringify(v||''))]],'No customer audit events')}
}
function kycCss(){if(document.getElementById('kyc-css'))return;const st=document.createElement('style');st.id='kyc-css';st.textContent=`
.kyc-card{background:#fff;border:1px solid #e4e7ec;border-radius:14px;padding:20px;max-width:760px}
.kyc-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;padding-bottom:14px;border-bottom:1px solid #eef0f3}
.kyc-head h3{margin:2px 0 2px;font-size:20px}.kyc-eyebrow{margin:0;font-size:11px;letter-spacing:.08em;text-transform:uppercase;color:#667085}.kyc-sub{margin:0;color:#667085;font-size:13px}
.kyc-chip{font-style:normal;font-size:12px;font-weight:600;padding:4px 10px;border-radius:999px;background:#ecfdf3;color:#067647;white-space:nowrap}.kyc-chip.warn{background:#fffaeb;color:#b54708}
.kyc-sec{padding:16px 0;border-bottom:1px solid #eef0f3}.kyc-sec h4{margin:0 0 10px;font-size:13px;color:#344054}
.kyc-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px}
.kyc-kv{background:#f8fafc;border-radius:10px;padding:10px 12px}.kyc-kv span{display:block;font-size:12px;color:#667085}.kyc-kv b{font-size:14px;word-break:break-word}
.kyc-docs{list-style:none;margin:0;padding:0;display:grid;gap:8px}.kyc-docs li{display:flex;align-items:center;gap:10px;border:1px solid #eef0f3;border-radius:10px;padding:10px 12px}
.kyc-docs li>span:nth-child(2){flex:1}.kyc-docs small{display:block;color:#667085}.kyc-doc-ic{font-size:18px}
.kyc-empty{margin:0;padding:12px;border:1px dashed #d0d5dd;border-radius:10px;color:#667085;font-size:13px}
.kyc-remark{margin-top:10px;background:#f8fafc;border-radius:10px;padding:10px 12px}.kyc-remark span{font-size:12px;color:#667085}.kyc-remark p{margin:4px 0 0}
.kyc-actions{display:flex;justify-content:flex-end;flex-wrap:wrap;gap:10px;padding-top:16px}
@media(max-width:600px){.kyc-actions .btn{flex:1 1 100%}}`;document.head.appendChild(st)}
async function openKyc(id){
  try{
    const d=await api('/api/superadmin/cam/kyc/'+id);
    const box=qs('#cam-kyc-detail');if(!box)return;box.classList.remove('hidden');
    const docs=asList(d.documents).map(x=>`<div>${esc(x.document_type)} · ${esc(x.file_name||x.document_ref)} · ${esc(x.status||'')}</div>`).join('')||'<div class="note">No files uploaded yet. Branch remarks still apply.</div>';
    kycCss();
    const kv=(k,v)=>`<div class="kyc-kv"><span>${esc(k)}</span><b>${esc(v||'-')}</b></div>`;
    const docList=asList(d.documents).map(x=>`<li><span class="kyc-doc-ic">📄</span><span><b>${esc(x.document_type||'Document')}</b><small>${esc(x.file_name||x.document_ref||'')}</small></span><em class="kyc-chip">${esc(x.status||'UPLOADED')}</em></li>`).join('');
    box.innerHTML=`<div class="kyc-card">
      <div class="kyc-head"><div><p class="kyc-eyebrow">KYC approval</p><h3>${esc(d.name||'')}</h3><p class="kyc-sub">CIF ${esc(d.cif||'')}</p></div><em class="kyc-chip warn">Awaiting final approval</em></div>
      <div class="kyc-sec"><h4>Customer details</h4><div class="kyc-grid">${kv('Branch',d.branch_name)}${kv('Mobile',d.mobile)}${kv('PAN',d.pan_masked||d.pan)}${kv('CIF',d.cif)}</div></div>
      <div class="kyc-sec"><h4>Identity / address documents</h4>${docList?`<ul class="kyc-docs">${docList}</ul>`:'<p class="kyc-empty">No files uploaded. Branch verification remarks apply.</p>'}</div>
      <div class="kyc-sec"><h4>Branch verification</h4><div class="kyc-grid">${kv('Verified by',d.branch_verified_by_name||d.kyc_verified_by)}${kv('Verified on',d.kyc_verified_at)}</div><div class="kyc-remark"><span>Remarks</span><p>${esc(d.kyc_branch_remarks||'-')}</p></div></div>
      <div class="kyc-actions"><button class="btn" data-kyc-dec="RETURN">Return for correction</button><button class="btn danger" data-kyc-dec="REJECT">Reject</button><button class="btn green" data-kyc-dec="APPROVE">Approve KYC</button></div>
    </div>`;
    qsa('[data-kyc-dec]',box).forEach(b=>b.addEventListener('click',async()=>{try{await camDecide('/api/super-admin/kyc/'+id+'/decision',b.dataset.kycDec,b.dataset.kycDec!=='APPROVE');toast('KYC '+b.dataset.kycDec);box.classList.add('hidden');await loadCam('kyc-approvals')}catch(e){toast(e.message)}}));
  }catch(e){toast(e.message)}
}
async function createBranchAdmin(form){
  const f=new FormData(form),payload={branch_code:String(f.get('branch_code')||'').trim().toUpperCase(),branch_name:String(f.get('branch_name')||'').trim(),display_name:String(f.get('display_name')||'').trim(),username:String(f.get('username')||'').trim(),password:String(f.get('password')||'')};
  if(!payload.branch_code)throw new Error('Enter a branch code');
  if(!payload.branch_name)throw new Error('Enter a branch name');
  if(payload.password.length<12)throw new Error('Password must be at least 12 characters');
  const r=await api('/api/superadmin/branch-admins',{method:'POST',body:JSON.stringify(payload)});
  form.reset();
  await loadBranchAdmins();
  return r;
}
document.addEventListener('DOMContentLoaded',()=>{
  wirePanels('dashboard');
  if(qs('#employee-perm-matrix')){qs('#employee-perm-matrix').innerHTML=permMatrix({});bindPermMatrix()}
  renderRoleLists([],[],[],[]);
  wireLogin(['SUPER_ADMIN'],async u=>{user=u;await readySuperAdmin()});
  boot(['SUPER_ADMIN'],async u=>{user=u;await readySuperAdmin()});
  qs('#refresh').addEventListener('click',()=>load().catch(e=>toast(e.message)));
  qs('#audit-pdf').addEventListener('click',()=>downloadProtected('/api/superadmin/audit/all/report.pdf','jayalakshmi-all-branch-audit.pdf').catch(e=>toast(e.message)));
  qs('#service-search-btn').addEventListener('click',()=>loadServices(qs('#service-search').value.trim()).catch(e=>toast(e.message)));
  qsa('[data-nav="iec-erp"]').forEach(b=>b.addEventListener('click',()=>loadIecErp().catch(e=>toast(e.message))));
  qsa('[data-nav="services"]').forEach(b=>b.addEventListener('click',()=>loadServices().catch(e=>toast(e.message))));
  qsa('[data-nav="branch-admins"]').forEach(b=>b.addEventListener('click',()=>loadBranchAdmins().catch(e=>toast(e.message))));
  qsa('[data-nav="employee-roles"]').forEach(b=>b.addEventListener('click',()=>loadEmployeeMaster().catch(e=>toast(e.message))));
  qs('#branch-admin-form').addEventListener('submit',async e=>{e.preventDefault();const form=e.currentTarget;try{const r=await createBranchAdmin(form);toast(`Branch Admin created: ${r.username} · ${r.branch_code}${r.branch_created?' (new branch saved)':''}`)}catch(x){toast(x.message)}});
  qs('#role-new')?.addEventListener('click',resetRoleForm);
  qs('#role-reset')?.addEventListener('click',resetRoleForm);
  qs('#role-reset-bottom')?.addEventListener('click',resetRoleForm);
  qs('#employee-role-form')?.addEventListener('submit',async e=>{e.preventDefault();const form=e.currentTarget,f=new FormData(form),id=String(f.get('role_id')||'').trim(),payload={role_code:String(f.get('role_code')||'').trim().toUpperCase(),role_name:String(f.get('role_name')||'').trim(),department:String(f.get('department')||'').trim(),designation:String(f.get('designation')||'').trim(),branch_scope:String(f.get('branch_scope')||'OWN_BRANCH'),permissions:collectPerms()};try{const path=id?'/api/superadmin/employee-roles/'+encodeURIComponent(id):'/api/superadmin/employee-roles';const r=await api(path,{method:'POST',body:JSON.stringify(payload)});resetRoleForm();await loadEmployeeMaster();toast('Role saved: '+(r.role_code||payload.role_code))}catch(x){toast(x.message)}});
  qs('#employee-create-form')?.addEventListener('submit',async e=>{e.preventDefault();const form=e.currentTarget,f=new FormData(form),payload={branch_id:Number(f.get('branch_id')),employee_role_id:Number(f.get('employee_role_id')),display_name:String(f.get('display_name')||'').trim(),username:String(f.get('username')||'').trim(),password:String(f.get('password')||'')};try{const r=await api('/api/superadmin/employees',{method:'POST',body:JSON.stringify(payload)});form.reset();await loadEmployeeMaster();toast('Employee created: '+(r.username||payload.username))}catch(x){toast(x.message)}});
  qs('#service-run').addEventListener('click',async()=>{if(!selectedService)return;try{const body=JSON.parse(qs('#service-payload').value||'{}');const r=await api('/api/admin/services/452/'+encodeURIComponent(selectedService)+'/run',{method:'POST',body:JSON.stringify(body)});toast('Service submitted: '+(r.status||'OK'));await selectService(selectedService)}catch(e){toast(e.message)}});
  qsa('.nav-group-toggle,[data-group-toggle]').forEach(b=>b.addEventListener('click',e=>{e.preventDefault();const id=b.dataset.groupToggle||b.dataset.group;const p=qs('[data-group-panel="'+id+'"]');if(!p)return;const open=!p.classList.contains('open');p.classList.toggle('open',open);b.classList.toggle('open',open);b.setAttribute('aria-expanded',open?'true':'false')}));
  CAM_PANELS.forEach(n=>qsa('[data-nav="'+n+'"]').forEach(b=>b.addEventListener('click',()=>loadCam(n).catch(e=>toast(e.message)))));
  qsa('[data-cam-refresh]').forEach(b=>b.addEventListener('click',()=>loadCam(b.dataset.camRefresh).catch(e=>toast(e.message))));
  qs('#iec-refresh')?.addEventListener('click',()=>loadIecErp().catch(e=>toast(e.message)));
  qs('#iec-profile-form')?.addEventListener('submit',async e=>{e.preventDefault();const f=new FormData(e.currentTarget),data=Object.fromEntries(f.entries());try{await api('/api/superadmin/iec/profile',{method:'POST',body:JSON.stringify(data)});toast('Bank IEC profile saved');await loadIecErp()}catch(x){toast(x.message)}});
  qs('#iec-bank-confirm-form')?.addEventListener('submit',async e=>{e.preventDefault();const f=new FormData(e.currentTarget),data=Object.fromEntries(f.entries());const id=Number(data.va_id);delete data.va_id;if(!Number.isSafeInteger(id)||id<=0)return toast('Select a pending IEC request');if(!window.confirm('Only record a VA confirmed in the bank CMS with documentary evidence. Continue?'))return;try{const r=await api('/api/superadmin/iec/virtual-accounts/'+id+'/bank-confirm',{method:'POST',body:JSON.stringify(data)});toast('Bank CMS allocation recorded: '+r.status);e.target.reset();await loadIecErp()}catch(x){toast(x.message)}});
  qs('#iec-erp-export')?.addEventListener('click',()=>downloadProtected('/api/superadmin/iec/erp/virtual-accounts.csv','indusind_iec_cbs_erp_va_mapping.csv').catch(x=>toast(x.message)));
  qs('#cam-va-form')?.addEventListener('submit',async e=>{e.preventDefault();const form=e.currentTarget,f=new FormData(form);try{const r=await api('/api/superadmin/cam/virtual-accounts',{method:'POST',body:JSON.stringify({account_id:Number(f.get('account_id')),bank_code:String(f.get('bank_code')||'')})});toast('VA request '+ (r.request_reference||'') +' · '+ (r.status||'ALLOCATION_PENDING'));await loadCam('virtual-accounts')}catch(x){toast(x.message)}});
  qs('#cam-recon-filters')?.addEventListener('submit',e=>{e.preventDefault();loadCam('bank-reconciliation').catch(x=>toast(x.message))});
});
async function readySuperAdmin(){
  const jobs=[load().catch(e=>toast(e.message)),loadEmployeeMaster().catch(e=>toast(e.message))];
  const h=decodeURIComponent((location.hash||'').replace(/^#/,''));
  if(CAM_PANELS.includes(h)||h.startsWith('cam-')) jobs.push(loadCam(h).catch(e=>toast(e.message)));
  if(h==='iec-erp') jobs.push(loadIecErp().catch(e=>toast(e.message)));
  await Promise.all(jobs);
}

async function loadIecErp(){
  const [profile,vas]=await Promise.all([api('/api/superadmin/iec/profile'),api('/api/superadmin/cam/virtual-accounts')]);
  const p=profile.profile||{};
  for(const f of ['bank_prefix','ifsc','master_account_last4','iec_customer_code','bank_onboarding_reference']){const i=qs('#iec-profile-form [name="'+f+'"]');if(i)i.value=p[f]||''}
  const stat=qs('#iec-status');if(stat)stat.textContent=p.bank_prefix?'Profile recorded; live bank API and automated bank-credit verification are NOT enabled.':'Await the bank-issued IEC prefix, IFSC and onboarding reference.';
  const rows=asList(vas.data).filter(v=>v.bank_code==='INDUSIND_IEC');
  const el=qs('#iec-table');if(el)el.innerHTML=table(rows,[['Request','request_reference'],['CIF','cif'],['Branch','branch_code'],['CBS Account','account_no'],['VA (bank issued)','virtual_account_number',v=>esc(v||'NOT ALLOCATED')],['Status','status',v=>statusBadge(v)],['Evidence Ref','bank_evidence_ref',v=>esc(v||'—')]],'No IndusInd IEC requests. Save profile and request a VA from the Account page.');
  const sel=qs('#iec-pending');if(sel)sel.innerHTML=rows.filter(v=>v.status==='BANK_PENDING').map(v=>`<option value="${Number(v.id)}">${esc(v.request_reference)} · ${esc(v.account_no)} · ${esc(v.cif)}</option>`).join('');
}

// CMS Accounting V8: all edits are authenticated server-side; no bank-credit simulation.
async function accountingLoad(){
 const d=await api('/api/superadmin/accounting/overview');const c=d.config||{};
 for(const k of ['enabled','auto_recovery','min_out','max_out','daily_out']){const e=qs('#acct-config [name="'+k+'"]');if(e)e.value=String(c[k]??0)}
 qs('#acct-policies').innerHTML=table(asList(d.policies),[['Type','code'],['Account','account_type'],['Amount ₹','amount'],['GST bps','gst_bps'],['Minimum ₹','threshold'],['Frequency','frequency'],['Effective','effective_date'],['Enabled','enabled']], 'No active policy configured');
 qs('#acct-pending').innerHTML=table(asList(d.pending_requests),[['ID','id'],['Account','account_no',v=>esc(showAcct(v))],['Fee','code'],['Evidence','evidence_ref'],['Maker','maker_id'],['Approve','id',v=>`<button type="button" class="btn small" data-approve-fee="${Number(v)}">Approve</button>`],['Reject','id',v=>`<button type="button" class="btn small" data-reject-fee="${Number(v)}">Reject</button>`]],'No pending requests');
 qsa('[data-approve-fee],[data-reject-fee]').forEach(b=>b.addEventListener('click',async()=>{if(!confirm('Confirm independent fee decision?'))return;try{const id=Number(b.dataset.approveFee||b.dataset.rejectFee);const decision=b.dataset.approveFee?'APPROVE':'REJECT';await api('/api/superadmin/accounting/fee-requests/'+id+'/decision',{method:'POST',body:JSON.stringify({decision})});toast('Fee request '+decision);await accountingLoad()}catch(e){toast(e.message)}}));
 qs('#acct-recent').innerHTML=table(asList(d.recent_fees),[['ID','id'],['Account','account_no',v=>esc(showAcct(v))],['Fee paise','amount_paise'],['GST paise','gst_paise'],['Total paise','total_paise'],['Recovered paise','recovered_paise'],['Status','status'],['Date','created_at']],'No fees posted');
}
const paiseToRs=v=>(Number(v||0)/100).toLocaleString('en-IN',{minimumFractionDigits:2,maximumFractionDigits:2});
async function crLoad(){
 if(!qs('#charge-rules'))return;
 const d=await api('/api/superadmin/charge-rules');
 qs('#cr-modes').innerHTML=table(asList(d.modes),[['Feature','feature'],['.env setting','env'],['Mode','mode',v=>`<b>${esc(String(v).toUpperCase())}</b>`],['Grace days','grace_days',v=>v==null?'-':esc(v)],['Effective date','effective_date',v=>v?esc(v):'-']],'');
 const need='<p class="note">Run the bin/migrate scripts for these tables first.</p>';
 qs('#cr-min').innerHTML=d.min_balance_rules==null?need:table(asList(d.min_balance_rules),[['Account','account_type'],['Required avg ₹','required'],['Rate bps','rate_bps'],['Cap ₹','cap',v=>v==null?'none':esc(v)],['Grace days','grace_days'],['Effective','effective_date'],['Enabled','enabled',v=>Number(v)?'YES':'no'],['Approval','approval_ref',v=>v?esc(v):'-']],'');
 qs('#cr-platform').innerHTML=d.online_platform_rules==null?need:table(asList(d.online_platform_rules),[['Service','service_code'],['Markup bps','markup_bps'],['Enabled','enabled',v=>Number(v)?'YES':'no'],['Approval','approval_ref',v=>v?esc(v):'-']],'');
 qs('#cr-policies').innerHTML=table(asList(d.fee_policies||[]),[['Code','code'],['Account','account_type'],['Amount ₹','amount_paise',v=>paiseToRs(v)],['GST bps','gst_bps'],['Effective','effective_date'],['Enabled','enabled',v=>Number(v)?'YES':'no']],'No SMS / minimum balance fee settings yet');
 const sh=d.shadow||{},rows=[];
 (sh.loan_penalty||[]).forEach(r=>rows.push({what:'Loan penalty ('+r.mode+')',count:r.loans+' loans / '+r.accruals+' accruals',amount:paiseToRs(r.total_paise),extra:'unpaid ₹'+paiseToRs(r.unpaid_paise)}));
 (sh.min_balance_latest_month||[]).forEach(r=>rows.push({what:'Min balance '+r.period_key+' ('+r.mode+') '+r.outcome,count:r.accounts+' accounts',amount:paiseToRs(r.fee_paise),extra:''}));
 (sh.online_platform||[]).forEach(r=>rows.push({what:'Online platform '+r.service_code+' '+r.status,count:r.payments+' payments',amount:paiseToRs(r.charge_paise),extra:''}));
 qs('#cr-shadow').innerHTML=table(rows,[['What','what'],['Count','count'],['Amount ₹','amount'],['Notes','extra']],'Nothing recorded yet (modes are off, or no month-end / overdue / payment has run)');
}
{const _al=accountingLoad;accountingLoad=async function(){await _al();await crLoad().catch(e=>toast(e.message))}}
document.addEventListener('DOMContentLoaded',()=>{
 for(const [id,url] of [['cr-min-form','/api/superadmin/charge-rules/min-balance'],['cr-platform-form','/api/superadmin/charge-rules/online-platform']]){
  qs('#'+id)?.addEventListener('submit',async e=>{e.preventDefault();const body=Object.fromEntries(new FormData(e.currentTarget).entries());try{const r=await api(url,{method:'POST',body:JSON.stringify(body)});toast('Saved. '+(r.note||''));await crLoad()}catch(x){toast(x.message)}});
 }
 const dt=qs('#cr-min-form [name="effective_date"]');if(dt&&!dt.value)dt.value=new Date().toISOString().slice(0,10);
});
async function accountingHolds(accountId){const d=await api('/api/superadmin/accounting/holds/'+accountId);qs('#acct-holds').innerHTML=table(asList(d),[['ID','id'],['Type','kind'],['Amount paise','amount_paise'],['Complaint','complaint_ref'],['Reason','reason'],['Status','status'],['Release','id',v=>`<button class="btn small" type="button" data-release-hold="${Number(v)}">Release</button>`]],'No holds for this account');qsa('[data-release-hold]').forEach(b=>b.addEventListener('click',async()=>{const reason=prompt('Documented release reason (different Super Admin only):');if(!reason)return;try{await api('/api/superadmin/accounting/holds/'+Number(b.dataset.releaseHold)+'/release',{method:'POST',body:JSON.stringify({release_reason:reason})});toast('Hold released');await accountingHolds(accountId)}catch(e){toast(e.message)}}))}
document.addEventListener('DOMContentLoaded',()=>{
 qsa('[data-nav="cms-accounting"]').forEach(b=>b.addEventListener('click',()=>accountingLoad().catch(e=>toast(e.message))));
 qs('#acct-refresh')?.addEventListener('click',()=>accountingLoad().catch(e=>toast(e.message)));
 for(const [id,url] of [['acct-config','/api/superadmin/accounting/config'],['acct-policy','/api/superadmin/accounting/policy'],['acct-hold','/api/superadmin/accounting/holds'],['acct-fee-request','/api/superadmin/accounting/fee-requests'],['acct-monthly','/api/superadmin/accounting/monthly'],['acct-sms-eligible','/api/superadmin/accounting/sms-eligibility']]){
   qs('#'+id)?.addEventListener('submit',async e=>{e.preventDefault();const body=Object.fromEntries(new FormData(e.currentTarget).entries());if(id==='acct-policy')body.frequency=['MIN_BALANCE','SMS'].includes(body.code)?'MONTHLY':'MANUAL';try{const d=await api(url,{method:'POST',body:JSON.stringify(body)});toast(id==='acct-monthly'?`Posted ${d.posted}, due ${d.due}, errors ${d.errors?.length||0}`:'Saved / submitted');await accountingLoad()}catch(x){toast(x.message)}})
 }
 qs('#acct-hold-search')?.addEventListener('submit',e=>{e.preventDefault();accountingHolds(Number(new FormData(e.currentTarget).get('account_id'))).catch(x=>toast(x.message))});
 qs('#acct-recover')?.addEventListener('click',async()=>{if(!confirm('Recover unpaid fees from eligible available account balances?'))return;try{const d=await api('/api/superadmin/accounting/recover',{method:'POST',body:'{}'});toast(`Recovered ${d.recovered_invoices}, errors ${d.errors?.length||0}`);await accountingLoad()}catch(x){toast(x.message)}});
 qs('#acct-statement')?.addEventListener('submit',async e=>{e.preventDefault();try{const id=Number(new FormData(e.currentTarget).get('account_id'));const d=await api('/api/superadmin/accounting/statement/'+id);qs('#acct-statement-box').innerHTML=`<p>Account ${esc(showAcct(d.account_no))} · Posted ₹${esc(d.posted_balance)} · Due ₹${esc(d.unpaid_fees)} · Net after due ₹${esc(d.net_after_unpaid_fees)}</p>`+table(asList(d.events),[['Event','event_key'],['Fee paise','amount_paise'],['GST paise','gst_paise'],['Total paise','total_paise'],['Recovered paise','recovered_paise'],['Status','status'],['Billed ref','billed_reference'],['Recovery ref','recovery_reference']],'No fee entries')}catch(x){toast(x.message)}});
 const date=qs('#acct-policy [name="effective_date"]');if(date&&!date.value)date.value=new Date().toISOString().slice(0,10);
 const month=qs('#acct-monthly [name="period"]');if(month&&!month.value)month.value=new Date().toISOString().slice(0,7);
});

// Product ledger controls are always server-validated. No client-side interest computation.
async function productLedgersLoad(){
 const [rates,plans,rows]=await Promise.all([api('/api/superadmin/product-ledgers/loan-rates'),api('/api/superadmin/product-ledgers/deposit-plans'),api('/api/superadmin/product-ledgers')]);
 qs('#prod-loan-code').innerHTML=rates.map(r=>`<option value="${esc(r.code)}">${esc(r.name)} · ${esc(r.product_type)}</option>`).join('');
 qs('#prod-loan-rates').innerHTML=table(rates,[['Product','code'],['Name','name'],['Type','product_type'],['Rate bps','annual_rate_bps'],['Tenure days','tenure_days']]);
 qs('#prod-plans').innerHTML=table(plans,[['Plan','code'],['Type','kind'],['Rate bps','annual_rate_bps'],['Tenure days','tenure_days'],['Minimum paise','minimum_contribution_paise'],['Enabled','enabled']]);
 qs('#prod-list').innerHTML=table(rows,[['ID','id'],['Internal account','subaccount_no'],['Kind','product_kind'],['Customer ID','customer_id'],['Branch','branch_id'],['Plan','plan_code'],['Rate bps','annual_rate_bps'],['Principal ₹','principal'],['Interest ₹','interest_due'],['Maturity','maturity_date'],['Status','status'],['Statement','id',v=>`<button type="button" class="btn small" data-product-statement="${Number(v)}">View</button>`]],'No product accounts yet');
 qsa('[data-product-statement]').forEach(b=>b.addEventListener('click',()=>productStatement(Number(b.dataset.productStatement)).catch(e=>toast(e.message))));
}
async function productStatement(id){
 const d=await api('/api/product-ledgers/'+id+'/statement');
 qs('#prod-statement').innerHTML=`<p><b>${esc(d.subaccount_no)}</b> · ${esc(d.kind)} · Annual rate frozen ${esc(d.rate_snapshot_bps)} bps · Principal ₹${esc(d.principal)} · Interest ₹${esc(d.accrued_interest)} · ${esc(d.status)}<br>Bank VA: ${esc(d.bank_va_status)}</p><button type="button" class="btn" id="prod-pdf">Download PDF</button>`+table(d.events||[],[['Time','posted_at'],['Event','event_type'],['Principal ₹','principal_change'],['Interest ₹','interest_change'],['Paid ₹','payment'],['Journal','journal_reference']]);
 qs('#prod-pdf').addEventListener('click',()=>downloadProtected('/api/product-ledgers/'+id+'/statement.pdf','product-'+id+'-statement.pdf').catch(e=>toast(e.message)));
}
document.addEventListener('DOMContentLoaded',()=>{
 qsa('[data-nav="product-ledgers"]').forEach(b=>b.addEventListener('click',()=>productLedgersLoad().catch(e=>toast(e.message))));
 qs('#prod-refresh')?.addEventListener('click',()=>productLedgersLoad().catch(e=>toast(e.message)));
 for(const [form,url] of [['prod-loan-rate-form','/api/superadmin/product-ledgers/loan-rates'],['prod-plan-form','/api/superadmin/product-ledgers/deposit-plans']])qs('#'+form)?.addEventListener('submit',async e=>{e.preventDefault();try{const v=Object.fromEntries(new FormData(e.currentTarget).entries());if(v.upfront_limit_bps==='')delete v.upfront_limit_bps;const r=await api(url,{method:'POST',body:JSON.stringify(v)});toast('Saved for FUTURE product accounts; current rates remain frozen');await productLedgersLoad()}catch(x){toast(x.message)}});
 qs('#prod-gold-form')?.addEventListener('submit',async e=>{e.preventDefault();const data=Object.fromEntries(new FormData(e.currentTarget).entries());const id=Number(data.loan_id);delete data.loan_id;if(!confirm('Confirm physical appraisal and gold custody evidence have been independently checked?'))return;try{await api('/api/superadmin/product-ledgers/gold/'+id+'/verify',{method:'POST',body:JSON.stringify(data)});toast('Gold collateral verification recorded');e.target.reset()}catch(x){toast(x.message)}});
 qs('#prod-statement-form')?.addEventListener('submit',e=>{e.preventDefault();productStatement(Number(new FormData(e.currentTarget).get('id'))).catch(x=>toast(x.message))});
 qs('#prod-accrue')?.addEventListener('click',async()=>{if(!confirm('Post simple interest for active product accounts through today?'))return;try{const x=await api('/api/superadmin/product-ledgers/accrue',{method:'POST',body:JSON.stringify({})});toast('Processed '+x.processed+'; errors '+x.errors.length+'; check batch result');await productLedgersLoad()}catch(e){toast(e.message)}});
 qs('#prod-close-form')?.addEventListener('submit',async e=>{e.preventDefault();if(!confirm('Close matured deposit and credit customer savings/current account?'))return;try{const id=Number(new FormData(e.currentTarget).get('id'));const r=await api('/api/superadmin/product-ledgers/deposits/'+id+'/close',{method:'POST',body:'{}'});toast('Closed; credited ₹'+r.credited+' · '+r.reference);await productLedgersLoad()}catch(x){toast(x.message)}});
});

// V7 QR Service control
async function loadQrAdmin(){
 const [cfg,rows]=await Promise.all([api('/api/superadmin/qr/config'),api('/api/superadmin/qr/profiles')]);const f=qs('#qr-config-form');if(f){for(const k of ['service_enabled','auto_savings','auto_loans','auto_product_deposits','auto_groups','customer_print_enabled','branch_provision_enabled','auto_bank_request'])if(f.elements[k])f.elements[k].checked=!!Number(cfg[k]);if(f.elements.default_bank_code)f.elements.default_bank_code.value=cfg.default_bank_code||'BANK_QR'}
 const box=qs('#qr-admin-table');if(box)box.innerHTML=table(rows,[['ID','id'],['QR Ref','qr_ref'],['Target','target_type'],['Target ID','target_id'],['Name','display_name'],['Bank','bank_code'],['Provider Ref','provider_reference'],['Status','status',v=>statusBadge(v)],['Actions','id',(v,r)=>`${r.status!=='ACTIVE'?`<button class="btn small" data-qr-bank="${Number(v)}">Request Bank</button>`:''} ${r.status==='ACTIVE'?`<button class="btn small danger" data-qr-suspend="${Number(v)}">Suspend</button>`:''}`]],'No QR profiles');
 qsa('[data-qr-bank]',box||document).forEach(b=>b.addEventListener('click',async()=>{try{const r=await api('/api/superadmin/qr/'+b.dataset.qrBank+'/request-bank',{method:'POST',body:'{}'});toast('Bank QR: '+(r.status||r.bank_request||'updated'));await loadQrAdmin()}catch(e){toast(e.message)}}));
 qsa('[data-qr-suspend]',box||document).forEach(b=>b.addEventListener('click',async()=>{if(!confirm('Suspend this QR? Incoming verified bank credits will be moved to suspense for review.'))return;try{await api('/api/superadmin/qr/'+b.dataset.qrSuspend+'/status',{method:'POST',body:JSON.stringify({status:'SUSPENDED'})});await loadQrAdmin()}catch(e){toast(e.message)}}));
}
document.addEventListener('DOMContentLoaded',()=>{
 qsa('[data-nav="qr-service"]').forEach(b=>b.addEventListener('click',()=>loadQrAdmin().catch(e=>toast(e.message))));qs('#qr-admin-refresh')?.addEventListener('click',()=>loadQrAdmin().catch(e=>toast(e.message)));
 qs('#qr-config-form')?.addEventListener('submit',async e=>{e.preventDefault();const f=e.currentTarget,p={default_bank_code:f.default_bank_code.value.trim()};for(const k of ['service_enabled','auto_savings','auto_loans','auto_product_deposits','auto_groups','customer_print_enabled','branch_provision_enabled','auto_bank_request'])p[k]=f.elements[k].checked;try{await api('/api/superadmin/qr/config',{method:'POST',body:JSON.stringify(p)});toast('QR policy saved');await loadQrAdmin()}catch(x){toast(x.message)}});
 qs('#qr-sync')?.addEventListener('click',async()=>{if(!confirm('Create missing QR profiles for all eligible savings, loans, RD/FD and groups? Bank calls occur only when Auto-call bank adapter is enabled.'))return;try{const r=await api('/api/superadmin/qr/sync',{method:'POST',body:'{}'});qs('#qr-sync-result').textContent=`Eligible ${r.eligible}; created ${r.created}; existing ${r.existing}; errors ${r.errors.length}`;await loadQrAdmin()}catch(e){toast(e.message)}});
 qs('#qr-provision-form')?.addEventListener('submit',async e=>{e.preventDefault();const f=new FormData(e.currentTarget);try{const r=await api('/api/superadmin/qr/provision',{method:'POST',body:JSON.stringify({target_type:String(f.get('target_type')),target_id:Number(f.get('target_id')),request_bank_now:f.get('request_bank_now')==='on'})});toast('QR profile '+r.qr_ref+' '+r.status);await loadQrAdmin()}catch(x){toast(x.message)}});
 qs('#qr-confirm-form')?.addEventListener('submit',async e=>{e.preventDefault();const f=new FormData(e.currentTarget),id=Number(f.get('id'));try{await api('/api/superadmin/qr/'+id+'/confirm-bank',{method:'POST',body:JSON.stringify({bank_code:String(f.get('bank_code')),provider_reference:String(f.get('provider_reference')),bank_evidence_ref:String(f.get('bank_evidence_ref')),qr_payload:String(f.get('qr_payload'))})});toast('Bank-confirmed QR activated');e.target.reset();await loadQrAdmin()}catch(x){toast(x.message)}});
});

// ===== ZJMACS Virtual Accounts panel =====
function zjAcc(){return (qs('#zj-account')?.value||'').trim().toUpperCase();}
function zjRange(){const f=qs('#zj-from')?.value||'',t=qs('#zj-to')?.value||'';return {f,t};}
function zjRequireAcc(){const a=zjAcc();if(!/^ZJMACS[0-9]{10}$/.test(a)){toast('Account number must be ZJMACS + exactly 10 digits');throw new Error('bad account');}return a;}
async function zjLookup(){const a=zjRequireAcc();const r=await api('/api/zjmacs/va/by-account?account_no='+encodeURIComponent(a));const box=qs('#zj-result');box.classList.remove('hidden');if(!r||!r.va_number){box.innerHTML='<p>No virtual account mapped for <b>'+esc(a)+'</b>. Use <b>Reserve VA</b> to create it.</p>';return;}
  box.innerHTML='<h3>Virtual Account</h3><p>VA: <b>'+esc(r.va_number)+'</b> '+statusBadge(r.state)+'</p><p>Customer ID: <b>'+esc(r.customer_id)+'</b> · Branch: '+esc(r.branch_id)+'</p>'+
    (r.state==='RESERVED'?'<button class="btn small" id="zj-reqbank">Request Bank</button>':'')+
    (r.state==='PENDING_BANK'?'<button class="btn small green" id="zj-confbank">Confirm Bank (different checker)</button>':'');
  qs('#zj-reqbank')?.addEventListener('click',async()=>{try{const prov=prompt('Bank provider (e.g. INDUSIND_CMS)')||'';const ref=prompt('Bank request reference')||'';await api('/api/zjmacs/va/'+r.id+'/request-bank',{method:'POST',body:JSON.stringify({provider:prov,request_reference:ref})});toast('Sent to bank (PENDING_BANK)');await zjLookup();}catch(e){toast(e.message);}});
  qs('#zj-confbank')?.addEventListener('click',async()=>{try{const ref=prompt('Bank confirmation reference')||'';await api('/api/zjmacs/va/'+r.id+'/confirm-bank',{method:'POST',body:JSON.stringify({bank_reference:ref})});toast('VA ACTIVE');await zjLookup();}catch(e){toast(e.message);}});
}
async function zjReserve(){const a=zjRequireAcc();const fav=a.slice(6);const r=await api('/api/zjmacs/va/reserve',{method:'POST',body:JSON.stringify({account_no:a,favorite:fav})});toast('Reserved '+(r.va_number||'')); await zjLookup();}
async function zjStatement(){const a=zjRequireAcc();const {f,t}=zjRange();if(!f||!t){toast('Pick From and To dates');return;}const d=await api('/api/zjmacs/statement?account_no='+encodeURIComponent(a)+'&from='+f+'&to='+t);
  const box=qs('#zj-result');box.classList.remove('hidden');box.innerHTML='<h3>Statement · '+esc(d.holder_name)+'</h3><p>Account: <b>'+esc(d.account_id)+'</b> · Customer ID: <b>'+esc(d.customer_id)+'</b> · VA: <b>'+esc(d.virtual_account||'-')+'</b></p><p>Period: '+esc(d.from)+' to '+esc(d.to)+' · Opening: INR '+esc(d.opening_balance)+'</p>';
  qs('#zj-statement-box').innerHTML=table(d.entries||[],[['Date','date'],['Particulars','details'],['Reference','reference'],['Debit','debit'],['Credit','credit'],['Balance','balance']],'No posted transactions for this period');}
async function zjOpen(path,dl){const blob=await apiBlob(path);const u=URL.createObjectURL(blob);if(dl){const a=document.createElement('a');a.href=u;a.download=dl;document.body.appendChild(a);a.click();a.remove();}else{window.open(u,'_blank');}setTimeout(()=>URL.revokeObjectURL(u),4000);}
async function zjPassbook(){const a=zjRequireAcc();const {f,t}=zjRange();if(!f||!t){toast('Pick From and To dates');return;}await zjOpen('/api/zjmacs/passbook.html?account_no='+encodeURIComponent(a)+'&from='+f+'&to='+t);}
async function zjPdf(){const a=zjRequireAcc();const {f,t}=zjRange();if(!f||!t){toast('Pick From and To dates');return;}try{await zjOpen('/api/zjmacs/statement.pdf?account_no='+encodeURIComponent(a)+'&from='+f+'&to='+t,'zjmacs-statement.pdf');}catch(e){toast(e.message);}}
async function zjHold(){const a=zjRequireAcc();const cr=prompt('Case / FIR reference')||'';const au=prompt('Issuing authority (e.g. Cyber Cell)')||'';const doc=prompt('Order / document reference')||'';if(!cr||!au||!doc){toast('Case, authority and document are required');return;}const r=await api('/api/zjmacs/holds',{method:'POST',body:JSON.stringify({account_no:a,case_reference:cr,issuing_authority:au,document_reference:doc,kind:'FULL_DEBIT'})});toast('Hold placed (#'+r.hold_id+'). Debits now blocked on this account.');await zjAudit();}
async function zjAudit(){const a=zjAcc();const d=await api('/api/zjmacs/audit'+(a?'?account_no='+encodeURIComponent(a):''));qs('#zj-audit-box').innerHTML='<h3>Audit Trail</h3>'+table(d.events||[],[['When','occurred_at'],['Event','event_type'],['Account','account_ref'],['Actor','actor_id'],['Role','actor_role'],['Details','event_data_json']],'No audit events');}
function zjDefaults(){const today=new Date().toISOString().slice(0,10);const y=new Date();y.setFullYear(y.getFullYear()-1);const from=y.toISOString().slice(0,10);if(qs('#zj-from')&&!qs('#zj-from').value)qs('#zj-from').value=from;if(qs('#zj-to')&&!qs('#zj-to').value)qs('#zj-to').value=today;}
document.addEventListener('DOMContentLoaded',()=>{
  qsa('[data-nav="zjmacs-va"]').forEach(b=>b.addEventListener('click',()=>zjDefaults()));
  zjDefaults();
  qs('#zj-refresh')?.addEventListener('click',()=>zjLookup().catch(e=>toast(e.message)));
  qs('#zj-lookup')?.addEventListener('click',()=>zjLookup().catch(e=>toast(e.message)));
  qs('#zj-reserve')?.addEventListener('click',()=>zjReserve().catch(e=>toast(e.message)));
  qs('#zj-statement')?.addEventListener('click',()=>zjStatement().catch(e=>toast(e.message)));
  qs('#zj-passbook')?.addEventListener('click',()=>zjPassbook().catch(e=>toast(e.message)));
  qs('#zj-pdf')?.addEventListener('click',()=>zjPdf().catch(e=>toast(e.message)));
  qs('#zj-hold')?.addEventListener('click',()=>{if(confirm('Place a FULL debit hold (cyber/police) on this account? All debits will be blocked.'))zjHold().catch(e=>toast(e.message));});
  qs('#zj-audit')?.addEventListener('click',()=>zjAudit().catch(e=>toast(e.message)));
});

// ===== SMS Alerts panel =====
async function smsLoad(){
  const st=qs('#sms-status')?.value||'';
  const d=await api('/api/superadmin/sms/alerts'+(st?'?status='+encodeURIComponent(st):''));
  const sum=qs('#sms-summary');
  if(sum){const cards=(d.summary||[]).map(s=>`<div class="card stat"><div class="label">${esc(s.status)}</div><div class="value">${esc(s.n)}</div></div>`).join('');
    sum.innerHTML=cards+`<div class="card stat"><div class="label">Enqueue</div><div class="value">${d.enqueue_enabled?'ON':'OFF'}</div></div><div class="card stat"><div class="label">Sending</div><div class="value">${d.send_enabled?'ON':'OFF'}</div></div>`;}
  const el=qs('#sms-table');if(!el)return;
  el.innerHTML=table(d.alerts||[],[['ID','id'],['Type','template_code'],['Mobile','target'],['Message','message'],['Status','status',v=>statusBadge(v)],['Tries','attempt_count'],['Error','last_error',v=>esc(v||'')],['Created','created_at'],['Action','id',(id,r)=>['REVIEW','REJECTED','CONFIG_BLOCKED','EXPIRED','FAILED'].includes(String(r.status))?`<button class="btn small" data-sms-requeue="${Number(id)}">Requeue</button>`:'']],'No SMS alerts yet. Do a cash deposit/withdrawal, approve KYC or a loan, or place a hold.');
  qsa('[data-sms-requeue]',el).forEach(b=>b.addEventListener('click',async()=>{try{await api('/api/superadmin/sms/alerts/'+b.dataset.smsRequeue+'/requeue',{method:'POST',body:'{}'});toast('Requeued');await smsLoad();}catch(e){toast(e.message);}}));
}
document.addEventListener('DOMContentLoaded',()=>{
  qsa('[data-nav="sms-alerts"]').forEach(b=>b.addEventListener('click',()=>smsLoad().catch(e=>toast(e.message))));
  qs('#sms-refresh')?.addEventListener('click',()=>smsLoad().catch(e=>toast(e.message)));
  qs('#sms-status')?.addEventListener('change',()=>smsLoad().catch(e=>toast(e.message)));
  qs('#sms-send-now')?.addEventListener('click',async()=>{if(!confirm('Send all currently queued SMS now? Real messages will be delivered to customers.'))return;try{const r=await api('/api/superadmin/sms/send-now',{method:'POST',body:'{}'});toast('Processed '+r.processed+': accepted '+r.accepted+', review '+r.review+', rejected '+r.rejected+', blocked '+r.blocked);await smsLoad();}catch(e){toast(e.message);}});
});

async function refreshLoanReview(){
  const rows=(await api('/api/superadmin/loans')).filter(row=>row.status==='APPLIED');
  qs('#loan-review-list').innerHTML=table(rows,[
    ['Loan','loan_account_no'],
    ['Branch','branch_id'],
    ['Member ID','customer_id'],
    ['Sanctioned','sanctioned',v=>money(v)],
    ['Proposed annual rate','rate_snapshot_bps',v=>v==null?'Unavailable':esc((Number(v)/100).toFixed(2)+'%')],
    ['Proposed processing fee','processing_snapshot_paise',v=>v==null?'Unavailable':money(Number(v)/100)],
    ['Decision','id',(_,row)=>{
      const rate=row.rate_snapshot_bps==null?'':(Number(row.rate_snapshot_bps)/100).toFixed(2);
      return `<form data-finalize-loan="${Number(row.id)}">
        <label>Final annual rate (%) <input type="number" name="final_rate_percent" min="0" max="100" step="0.01" value="${esc(rate)}" required ${row.product_code==='DAILY_10000_100D'?'readonly':''}></label>
        <label>Final processing fee (INR) <input name="final_processing_fee" type="number" min="0.01" step="0.01" value="${esc(row.processing_snapshot_paise==null?'':(Number(row.processing_snapshot_paise)/100).toFixed(2))}" ${row.product_code==='DAILY_10000_100D'?'readonly':'required'}></label>
        <label>Reason if changed <input name="reason" maxlength="500"></label>
        <button class="btn small primary">Approve</button>
      </form>`;
    }]
  ],'No pending loans');
}
qs('#loan-review-refresh')?.addEventListener('click',()=>refreshLoanReview().catch(e=>toast(e.message)));
qsa('[data-nav="product-ledgers"]').forEach(button=>button.addEventListener('click',()=>refreshLoanReview().catch(e=>toast(e.message))));
qs('#loan-review-list')?.addEventListener('submit',async e=>{
  const form=e.target.closest('[data-finalize-loan]');
  if(!form)return;
  e.preventDefault();
  if(!confirm('Approve this loan with the displayed annual rate?'))return;
  try{
    await api('/api/superadmin/loans/'+Number(form.dataset.finalizeLoan)+'/approve',{
      method:'POST',body:JSON.stringify(Object.fromEntries(new FormData(form)))
    });
    await refreshLoanReview();
  }catch(err){toast(err.message)}
});
qs('#create-loan-product')?.addEventListener('submit',async e=>{
  e.preventDefault();
  const form=e.currentTarget;
  try{
    await api('/api/superadmin/loan-products',{method:'POST',body:JSON.stringify(Object.fromEntries(new FormData(form)))});
    form.reset();
    await productLedgersLoad();
  }catch(err){toast(err.message)}
});

qs('#recovery-policy')?.addEventListener('submit',async e=>{
  e.preventDefault();
  if(!confirm('Save the recovery policy for this product?'))return;
  try{
    await api('/api/superadmin/loan-recovery-policy',{method:'POST',body:JSON.stringify(Object.fromEntries(new FormData(e.currentTarget)))});
    toast('Recovery policy saved');
  }catch(err){toast(err.message)}
});
async function refreshWaiverRequests(){
  const rows=await api('/api/superadmin/loan-waivers');
  qs('#waiver-list').innerHTML=table(rows,[['Loan','loan_account_no'],['Amount','amount_paise',value=>money(Number(value)/100)],
    ['Reason','reason'],['Decision','id',id=>`<button type="button" class="btn" data-waiver-id="${Number(id)}" data-waiver-decision="APPROVED">Approve</button>
    <button type="button" class="btn" data-waiver-id="${Number(id)}" data-waiver-decision="REJECTED">Reject</button>`]],'No pending requests');
}
qs('#waiver-refresh')?.addEventListener('click',()=>refreshWaiverRequests().catch(err=>toast(err.message)));
qs('#waiver-list')?.addEventListener('click',async e=>{
  const b=e.target.closest('[data-waiver-id]');
  if(!b||!confirm('Confirm this waiver decision?'))return;
  try{
    await api('/api/superadmin/loan-waivers/'+Number(b.dataset.waiverId),{method:'POST',body:JSON.stringify({decision:b.dataset.waiverDecision})});
    await refreshWaiverRequests();
  }catch(err){toast(err.message)}
});

async function capiLoad(){
 if(!qs('#capi-list'))return;
 const [el,rows]=await Promise.all([api('/api/superadmin/collection-clients/eligible'),api('/api/superadmin/collection-clients')]);
 qs('#capi-pick').innerHTML='<option value="">Select customer…</option>'+asList(el).map(c=>`<option value="${Number(c.customer_id)}:${Number(c.account_id)}" title="${esc(c.name)}">${esc(c.name)} — ${esc(c.cif||('#'+c.customer_id))} — Current ${c.virtual_account?'VA '+esc(c.virtual_account):'A/c '+esc(c.account_digits)+' (VA not allocated)'}</option>`).join('');
 qs('#capi-list').innerHTML=table(asList(rows),[['Customer','customer_name',(v,r)=>esc(v)+(r.cif?'<br><small>'+esc(r.cif)+'</small>':'')],['Current account','account_no',(v,r)=>r.virtual_account?esc(r.virtual_account):esc(r.account_digits||v)+'<br><small>VA not allocated</small>'],['Key ID','key_id'],['Label','label',v=>v?esc(v):'-'],['Status','status',v=>statusBadge(v)],['Last used','last_used_at',v=>v?esc(v):'never'],['Created','created_at'],['Action','id',(v,r)=>r.status==='ACTIVE'?`<button type="button" class="btn small" data-capi-revoke="${Number(v)}">Revoke</button>`:'']],'No API keys issued yet');
 qsa('[data-capi-revoke]').forEach(b=>b.addEventListener('click',async()=>{if(!confirm('Revoke this API key? Clients using it stop working immediately.'))return;try{await api('/api/superadmin/collection-clients/'+Number(b.dataset.capiRevoke)+'/revoke',{method:'POST',body:'{}'});toast('Key revoked');await capiLoad()}catch(e){toast(e.message)}}));
}
document.addEventListener('DOMContentLoaded',()=>{
 qsa('[data-nav="collection-api"]').forEach(b=>b.addEventListener('click',()=>capiLoad().catch(e=>toast(e.message))));
 qs('#capi-refresh')?.addEventListener('click',()=>capiLoad().catch(e=>toast(e.message)));
 qs('#capi-form')?.addEventListener('submit',async e=>{e.preventDefault();const f=new FormData(e.currentTarget),[cid,aid]=String(f.get('pick')||'').split(':');if(!cid||!aid){toast('Select a customer');return}
  try{const r=await api('/api/superadmin/collection-clients',{method:'POST',body:JSON.stringify({customer_id:Number(cid),account_id:Number(aid),label:String(f.get('label')||''),webhook_url:String(f.get('webhook_url')||'')})});
   const box=qs('#capi-result');box.classList.remove('hidden');
   box.innerHTML='<b>Key created for account '+esc(r.account_no)+'. Copy these now: the secret is shown only once.</b><br>Key ID: <code>'+esc(r.key_id)+'</code><br>Secret: <code>'+esc(r.secret)+'</code><br>Webhook signing secret: <code>'+esc(r.webhook_secret)+'</code><br>Payment page: <code>'+esc(r.dynamic_pay_url)+'</code><br>Internal webhook inbox (poll with the same key and secret): <code>'+esc((r.internal_webhook||{}).events_url||'')+'</code>';
   e.currentTarget.reset();await capiLoad()}catch(x){toast(x.message)}});
});

// Account numbers are shown in the current virtual-account format (ZJMACS + 10 digits) everywhere, never the old JMACC prefix.
function showAcct(v){let s=String(v||'').trim().toUpperCase().replace(/\s+/g,'');if(!s)return '';if(/^ZJMACS[0-9]{10}$/.test(s))return s;let d='';const p=s.match(/^(?:JMACCS|JMACC)([0-9]+)$/);if(p)d=p[1];else if(/^[0-9]{10,24}$/.test(s))d=s;else d=s.replace(/\D/g,'');if(!d)return String(v||'');return 'ZJMACS'+d.padStart(10,'0').slice(-10)}
