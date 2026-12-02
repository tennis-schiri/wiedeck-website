'use strict';
document.querySelectorAll('.ws-contact-form').forEach(form=>{
  const status=form.querySelector('.ws-form-status'), button=form.querySelector('button[type="submit"]');
  form.addEventListener('submit',async e=>{
    if(!window.fetch)return;
    e.preventDefault();button.disabled=true;status.hidden=false;status.textContent=document.documentElement.lang==='en'?'Sending…':'Wird gesendet…';delete status.dataset.error;
    try{
      const response=await fetch(form.action,{method:'POST',body:new FormData(form),headers:{Accept:'application/json'},credentials:'same-origin'});
      const data=await response.json();
      status.dataset.error=String(!response.ok||!data.ok);status.textContent=data.message;
      if(response.ok&&data.ok)form.reset();
    }catch(error){status.dataset.error='true';status.textContent=document.documentElement.lang==='en'?'The result could not be confirmed. Please contact michael@wiedeck.de directly.':'Das Ergebnis konnte nicht bestätigt werden. Bitte wende dich direkt an michael@wiedeck.de.';}
    finally{button.disabled=false;}
  });
});
