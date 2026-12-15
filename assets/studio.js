'use strict';
const fr=document.documentElement.lang==='fr';
const tr=(en,frText)=>fr?frText:en;
const hold=document.querySelector('#hold');
const notice=document.querySelector('#notice');
let busy=false;
const errors={
  conflict:tr('Time already reserved. Refresh and choose another time.','Créneau déjà réservé. Actualisez le planning et choisissez une autre heure.'),
  closed:tr('This option is no longer valid. Refresh the schedule.','Option expirée ou indisponible. Actualisez le planning.'),
  time:tr('This time is ambiguous or missing during a clock change.','Heure ambiguë ou inexistante lors du changement d’heure.'),
  past:tr('Choose a future start.','Choisissez une heure de début future.'),
  invalid:tr('Check the fields and select a duration of up to 24 hours.','Vérifiez les données et choisissez une durée de 24 heures maximum.'),
  duplicate:tr('This entry already exists.','Cette entrée existe déjà.'),
};
notice.textContent=sessionStorage.getItem('slotledger-feedback')||'';
sessionStorage.removeItem('slotledger-feedback');
function refresh(message,artist){
  sessionStorage.setItem('slotledger-feedback',message);
  const url=new URL(location.href);
  if(artist)url.searchParams.set('artist',artist);
  url.hash='';
  location.assign(url);
}
async function change(payload,output=notice){
  if(busy)return;
  busy=true;
  output.textContent=tr('Saving…','Enregistrement…');
  try {
    const token=await fetch(document.body.dataset.token,{cache:'no-store'}).then(r=>r.text());
    const response=await fetch(document.body.dataset.url,{
      method:'POST',body:JSON.stringify(payload),headers:{'Content-Type':'application/json','X-CSRF-Token':token}
    });
    const data=await response.json();
    if(!response.ok){
      output.textContent=errors[data.error]||tr('Unable to save. Refresh the page.','Échec de l’enregistrement. Actualisez la page.');
      return;
    }
    refresh({hold:tr('Hold placed. Open ••• to confirm.','Option posée. Ouvrez ••• pour confirmer.'),confirmed:tr('Booking confirmed.','Réservation confirmée.'),cancelled:tr('Booking cancelled.','Réservation annulée.'),add:tr('Artist added.','Artiste ajouté.')}[payload.action],payload.action==='add'?data.id:null);
  }catch{
    output.textContent=tr('Could not verify the result. Refresh the schedule.','Résultat incertain. Actualisez le planning.');
  }finally{busy=false;}
}
let key;
hold?.addEventListener('input',()=>{key=null;});
document.querySelectorAll('form').forEach(f=>f.onsubmit=ev=>{
  ev.preventDefault();
  const values=Object.fromEntries(new FormData(f));
  if(f===hold){
    const d=new Date(values.date+'T00:00:00Z');
    if(values.overnight)d.setUTCDate(d.getUTCDate()+1);
    values.start=values.date+'T'+values.from;
    values.end=d.toISOString().slice(0,10)+'T'+values.to;
    key??=crypto.getRandomValues(new Uint32Array(4)).join('-');
    values.key=key.replaceAll('-','').slice(0,36);
  }
  change({...values,action:f.id},f.querySelector('[role=alert]'));
});
document.querySelectorAll('[data-action]').forEach(b=>b.onclick=()=>{
  if(b.dataset.action==='cancelled'&&!confirm(tr('Release this booking?','Libérer cette réservation ?')))return;
  change({action:b.dataset.action,id:b.dataset.id});
});
document.querySelectorAll('[data-date]').forEach(b=>b.onclick=()=>{
  key=null;
  hold.elements.date.value=b.dataset.date;
  hold.elements.project.focus();
});
document.querySelector('[data-open]')?.addEventListener('click',()=>document.querySelector('dialog').showModal());
document.querySelector('[data-close]')?.addEventListener('click',()=>document.querySelector('dialog').close());
function tick(){
  for(const el of document.querySelectorAll('[data-until]')){
    const sec=Math.max(0,Number(el.dataset.until)-Math.floor(Date.now()/1000));
    el.textContent=sec?Math.floor(sec/60)+':'+String(sec%60).padStart(2,'0'):tr('Expired','Expirée');
  }
}
tick();setInterval(tick,1000);
