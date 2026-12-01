/* c12: password show/hide eye + confirm-password match for new-password fields. Display only; server rules unchanged. */
(function(){
  'use strict';
  var EYE='<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z"/><circle cx="12" cy="12" r="3"/></svg>';
  var EYE_OFF='<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 19c-7 0-11-7-11-7a18.4 18.4 0 0 1 5.06-5.94M9.9 4.24A9.1 9.1 0 0 1 12 4c7 0 11 7 11 7a18.5 18.5 0 0 1-2.16 3.19M1 1l22 22"/></svg>';
  function css(){
    if(document.getElementById('pwh-css'))return;
    var s=document.createElement('style');s.id='pwh-css';
    s.textContent='.pwh-wrap{position:relative;display:block}.pwh-wrap>input{width:100%;padding-right:42px!important}'+
      '.pwh-eye{position:absolute;right:6px;top:50%;transform:translateY(-50%);border:0;background:transparent;color:#667085;cursor:pointer;padding:6px;line-height:0;border-radius:6px}'+
      '.pwh-eye:hover{color:#0b1020;background:#f2f4f7}.pwh-eye:focus-visible{outline:2px solid #1f6feb}'+
      '.pwh-msg{display:block;font-size:12px;margin-top:4px;min-height:1em}.pwh-msg.ok{color:#16a34a}.pwh-msg.bad{color:#b42318}';
    document.head.appendChild(s);
  }
  function eye(inp){
    if(inp.dataset.pwh)return;inp.dataset.pwh='1';
    var w=document.createElement('span');w.className='pwh-wrap';
    inp.parentNode.insertBefore(w,inp);w.appendChild(inp);
    var b=document.createElement('button');b.type='button';b.className='pwh-eye';b.innerHTML=EYE;
    b.setAttribute('aria-label','Show password');b.tabIndex=0;
    b.addEventListener('click',function(){
      var show=inp.type==='password';inp.type=show?'text':'password';
      b.innerHTML=show?EYE_OFF:EYE;b.setAttribute('aria-label',show?'Hide password':'Show password');inp.focus();
    });
    w.appendChild(b);
  }
  function needsConfirm(inp){
    return inp.name==='password' && (inp.getAttribute('autocomplete')||'')==='new-password' && inp.form && !inp.dataset.pwhConfirm;
  }
  function addConfirm(inp){
    inp.dataset.pwhConfirm='1';
    var field=inp.closest('.field')||inp.parentNode;
    var box=document.createElement('div');box.className=field.className||'field';
    var lab=document.createElement('label');lab.textContent='Confirm password';
    var c=document.createElement('input');c.type='password';c.autocomplete='new-password';c.required=inp.required;
    c.setAttribute('data-pwh-confirm-for','1');c.placeholder='Type the same password again';
    var msg=document.createElement('small');msg.className='pwh-msg';msg.setAttribute('aria-live','polite');
    box.appendChild(lab);box.appendChild(c);box.appendChild(msg);
    field.parentNode.insertBefore(box,field.nextSibling);
    eye(c);
    function check(){
      if(!c.value){msg.textContent='';msg.className='pwh-msg';c.setCustomValidity('');return true}
      var same=c.value===inp.value;
      msg.textContent=same?'Passwords match':'Passwords do not match';
      msg.className='pwh-msg '+(same?'ok':'bad');
      c.setCustomValidity(same?'':'Passwords do not match');return same;
    }
    c.addEventListener('input',check);inp.addEventListener('input',check);
    inp.form.addEventListener('reset',function(){setTimeout(function(){c.value='';check()},0)});
    var form=inp.form;
    document.addEventListener('submit',function(e){
      if(e.target!==form)return;
      if(c.value!==inp.value){e.preventDefault();e.stopImmediatePropagation();e.stopPropagation();check();c.reportValidity();c.focus();}
    },true);
  }
  function scan(root){
    var list=(root||document).querySelectorAll('input[type="password"]:not([data-pwh-confirm-for])');
    for(var i=0;i<list.length;i++){var inp=list[i];eye(inp);if(needsConfirm(inp))addConfirm(inp);}
  }
  function start(){css();scan(document);
    if(window.MutationObserver)new MutationObserver(function(){scan(document)}).observe(document.body,{childList:true,subtree:true});
  }
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',start);else start();
})();
