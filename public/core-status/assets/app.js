'use strict';
document.addEventListener('DOMContentLoaded',async()=>{try{const h=await api('/api/health');qs('#health').innerHTML='<span class="badge ok">ONLINE</span> Central API · Database '+(h.database?'Connected':'Unavailable')+' · '+esc(h.time)}catch(e){qs('#health').innerHTML='<span class="badge bad">OFFLINE</span> '+esc(e.message)}});
