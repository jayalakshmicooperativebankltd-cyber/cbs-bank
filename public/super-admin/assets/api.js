'use strict';
const API_BASE=(document.querySelector('meta[name="cbs-api-base"]')?.content||'https://centralcore.jlkcbank.in').replace(/\/$/,'');
const TOKEN_KEY='cbs_access_token';
function token(){return sessionStorage.getItem(TOKEN_KEY)||''}
function apiUrl(path){return (API_BASE||'')+path}
async function apiCore(path,opt={}){
  const h=new Headers(opt.headers||{});
  h.set('Accept','application/json');
  if(opt.body && !(opt.body instanceof FormData))h.set('Content-Type','application/json');
  if(token())h.set('Authorization','Bearer '+token());
  const r=await fetch(apiUrl(path),{...opt,headers:h,cache:'no-store',credentials:'omit',mode:'cors'});
  let data=null;const ct=r.headers.get('content-type')||'';
  if(ct.includes('application/json'))data=await r.json();else data=await r.text();
  if(!r.ok){const msg=(data&&data.detail)||(data&&data.error)||data||('HTTP '+r.status);if(r.status===401&&!/^\/api\/auth\/|otp\/verify/.test(path)){sessionStorage.removeItem(TOKEN_KEY);showLogin();const le=qs('#login-error');if(le)le.textContent='Session expired. Please sign in again.';throw new Error('')}throw new Error(String(msg))}
  return data;
}
async function apiBlob(path){const h=new Headers();if(token())h.set('Authorization','Bearer '+token());const r=await fetch(apiUrl(path),{headers:h,cache:'no-store',credentials:'omit',mode:'cors'});if(!r.ok){let x;try{x=await r.json()}catch{x=await r.text()}throw new Error(x?.detail||x?.error||x||('HTTP '+r.status))}return r.blob()}
async function login(username,password){let d=await api('/api/auth/login',{method:'POST',body:JSON.stringify({username,password})});if(d.mfa_required){const code=window.prompt('Enter the 6-digit Authenticator code');if(!code)throw new Error('Authenticator code required');d=await api('/api/auth/mfa/verify',{method:'POST',body:JSON.stringify({challenge_token:d.challenge_token,code:code.trim()})})}sessionStorage.setItem(TOKEN_KEY,d.access_token);try{return await me()}catch(e){return d.user}}
async function me(){return api('/api/me')}
function logout(){sessionStorage.removeItem(TOKEN_KEY);location.reload()}
function esc(v){return String(v??'').replace(/[&<>'"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#39;','"':'&quot;'}[c]))}
function money(v){const n=Number(v||0);return new Intl.NumberFormat('en-IN',{style:'currency',currency:'INR',maximumFractionDigits:2}).format(n)}
function qs(s,p=document){return p.querySelector(s)}function qsa(s,p=document){return [...p.querySelectorAll(s)]}
function toast(msg){if(!msg)return;let t=qs('.toast');if(!t){t=document.createElement('div');t.className='toast';document.body.appendChild(t)}t.textContent=msg;t.classList.remove('hidden');clearTimeout(window.__toast);window.__toast=setTimeout(()=>t.classList.add('hidden'),3500)}
function statusBadge(s){s=String(s||'');const c=/SUCCESS|PASS|ACTIVE|MATCHED|RECONCILED|COMPLETED|VERIFIED|CLOSED|APPROVED/.test(s)?'ok':/FAILED|REJECT|BLOCK|ERROR|INACTIVE/.test(s)?'bad':'warn';return `<span class="badge ${c}">${esc(s)}</span>`}
async function downloadProtected(path,name){const blob=await apiBlob(path);const u=URL.createObjectURL(blob);const a=document.createElement('a');a.href=u;a.download=name;document.body.appendChild(a);a.click();a.remove();setTimeout(()=>URL.revokeObjectURL(u),1000)}
async function boot(allowed,onReady){if(!token()){showLogin();return}try{const u=await me();if(!allowed.includes(u.role)&&u.role!=='SUPER_ADMIN')throw new Error('This account is not permitted for this portal');showApp(u);await onReady(u)}catch(e){sessionStorage.removeItem(TOKEN_KEY);showLogin();const le=qs('#login-error');if(le)le.textContent=e.message}}
function showLogin(){qs('#login-view')?.classList.remove('hidden');qs('#app-view')?.classList.add('hidden')}
function showApp(u){qs('#login-view')?.classList.add('hidden');qs('#app-view')?.classList.remove('hidden');qsa('[data-user]').forEach(x=>x.textContent=u.display_name||u.username);qsa('[data-role]').forEach(x=>x.textContent=u.role)}
function wireLogin(allowed,onReady){qs('#login-form')?.addEventListener('submit',async e=>{e.preventDefault();const err=qs('#login-error');if(err)err.textContent='';try{const u=await login(qs('#username').value.trim(),qs('#password').value);if(!allowed.includes(u.role)&&u.role!=='SUPER_ADMIN'){logout();return}showApp(u);await onReady(u)}catch(ex){if(err)err.textContent=ex.message}})}
function wireLogout(){qsa('[data-action="logout"]').forEach(b=>b.addEventListener('click',logout))}
function showPanel(name){qsa('[data-panel]').forEach(p=>p.classList.toggle('hidden',p.dataset.panel!==name));qsa('[data-nav]').forEach(b=>b.classList.toggle('active',b.dataset.nav===name));qsa('[data-group-panel]').forEach(g=>{const kids=[...g.querySelectorAll('[data-nav]')].some(x=>x.dataset.nav===name);const t=qs('[data-group-toggle="'+g.dataset.groupPanel+'"],[data-group="'+g.dataset.groupPanel+'"]');if(kids&&g.dataset.startClosed!=='1'){g.classList.add('open');if(t){t.classList.add('open');t.setAttribute('aria-expanded','true')}}});if(name)history.replaceState(null,'','#'+encodeURIComponent(name))}
function wirePanels(defaultName){qsa('[data-nav]').forEach(b=>b.addEventListener('click',()=>showPanel(b.dataset.nav)));const h=decodeURIComponent((location.hash||'').replace(/^#/,''));const names=qsa('[data-panel]').map(p=>p.dataset.panel);showPanel(names.includes(h)?h:defaultName)}
function uuid(){return globalThis.crypto?.randomUUID?crypto.randomUUID():(Date.now().toString(36)+'-'+Math.random().toString(36).slice(2))}
document.addEventListener('DOMContentLoaded',wireLogout);
/* c13: global loading bar while any API call is pending (shows after 200ms). */
let __apiBusy=0,__apiTimer=null;
function __apiBar(on){let b=document.getElementById('api-bar');if(!b&&document.body){b=document.createElement('div');b.id='api-bar';b.className='api-bar';b.setAttribute('role','progressbar');b.setAttribute('aria-label','Loading');document.body.appendChild(b)}if(document.body)document.body.classList.toggle('api-busy',on)}
async function api(path,opt={}){__apiBusy++;if(__apiBusy===1){clearTimeout(__apiTimer);__apiTimer=setTimeout(()=>{if(__apiBusy>0)__apiBar(true)},200)}
  try{return await apiCore(path,opt)}finally{__apiBusy=Math.max(0,__apiBusy-1);if(__apiBusy===0){clearTimeout(__apiTimer);__apiBar(false)}}}
