'use strict';
window.GGTurnEditor={split(text,valid){
 const parts=[];let start=0;
 for(let i=0;i<text.length;i++){
  if(!/[.!?…]/u.test(text[i]))continue;
  let end=i+1;while(end<text.length&&/[.!?…]/u.test(text[end]))end++;
  if(/[“”«»"‘]/u.test(text[end]||''))end++;
  if(end<text.length&&!/\s/u.test(text[end])){i=end-1;continue;}
  const piece=text.slice(start,end).trim(),rest=text.slice(end).trim();
  if(rest&&/\b(?:Dr|Prof|bzw|ca|usw|z|B|d|h|u|a)\.$/u.test(piece)){i=end-1;continue;}
  if(valid(piece)){parts.push(piece);start=end;i=end-1;}
 }
 return {parts,tail:text.slice(start).trim()};
},mount(form,inputs,live,valid){
 if(!form||!inputs.length||document.getElementById('story-studio')?.dataset.quick!=='1')return null;
 const fields=document.getElementById('turn-fields'),sheets=inputs.map(i=>i.closest('.sentence-sheet')),wrap=document.createElement('div'),textarea=document.createElement('textarea'),hint=document.createElement('p'),preview=document.createElement('p'),toggle=document.createElement('button');
 wrap.className='free-editor';const label=document.createElement('label');label.htmlFor='free-turn';label.textContent='Schreib '+inputs.length+' '+(inputs.length===1?'Satz':'Sätze');
 textarea.id='free-turn';textarea.rows=5;textarea.maxLength=inputs.length*310;textarea.placeholder=inputs[0].placeholder.includes('davor')?'Was geschah davor?':'Schreib einfach weiter …';textarea.value=inputs.map(i=>i.value).filter(Boolean).join(' ');
 hint.id='free-feedback';hint.className='hint';textarea.setAttribute('aria-describedby',hint.id);preview.className='free-preview';preview.hidden=true;toggle.type='button';toggle.className='secondary manual-toggle';toggle.textContent='Einzelfelder verwenden';
 wrap.append(label,textarea,hint,preview);const options=document.getElementById('editor-options');(options||wrap).append(toggle);fields.querySelector('legend').after(wrap);
 let manual=false,notify=()=>{},result={parts:[],tail:''};
 const read=()=>{result=window.GGTurnEditor.split(textarea.value,valid);inputs.forEach((input,i)=>{input.value=result.parts[i]??(i===result.parts.length?result.tail:'');});hint.textContent=result.parts.length+' / '+inputs.length+' Sätze'+(result.parts.length>inputs.length?' · Zu viele Sätze':result.tail?' · Letzter Satz noch offen':'');const ready=result.parts.length===inputs.length&&!result.tail;preview.hidden=!ready;preview.textContent=ready?'Weitergegeben wird: '+result.parts[sheets[0]?.dataset.last==='1'?0:inputs.length-1]:'';};
 const switchMode=()=>{if(textarea.readOnly||textarea.disabled)return;if(!manual&&(result.parts.length>inputs.length||(result.parts.length===inputs.length&&result.tail))){hint.textContent='Zu viele Sätze. Kürze den Text vor dem Wechsel zu Einzelfeldern.';textarea.focus();return;}manual=!manual;wrap.classList.toggle('manual-mode',manual);sheets.forEach((sheet,i)=>{sheet.hidden=!manual;inputs[i].required=manual;});if(!manual){textarea.value=inputs.map(i=>i.value).filter(Boolean).join(' ');read();}toggle.textContent=manual?'Zusammenhängend schreiben':'Einzelfelder verwenden';notify();};
 sheets.forEach((sheet,i)=>{sheet.hidden=true;inputs[i].required=false;});read();textarea.addEventListener('input',()=>{read();notify();});toggle.addEventListener('click',switchMode);
 return {valid:()=>manual||result.parts.length===inputs.length&&!result.tail,hasDraft:()=>!manual&&!!textarea.value.trim(),text:()=>manual?inputs.map(i=>i.value).join('\n'):textarea.value,onChange:fn=>{notify=fn;},sync:(allowed,transition,sending)=>{textarea.readOnly=transition;textarea.disabled=sending||!allowed&&!transition;toggle.disabled=textarea.readOnly||textarea.disabled;},focus:()=>manual?inputs[0].focus():textarea.focus(),clear:()=>{textarea.value='';read();}};
}};
(()=>{
 const create=document.querySelector('.quick-create form');
 if(create){const random=document.getElementById('random-title'),titles=['Ein ganz normaler Dienstag','Das verschwundene Käsebrot','Als die Oma den Mond kaufte','Der Pinguin im Fahrstuhl','Eine Nachricht aus dem Kühlschrank','Der seltsamste Urlaub der Welt','Ein Unfall mit Kartoffelsalat','Niemand hatte damit gerechnet'];random.hidden=false;random.addEventListener('click',()=>{const options=titles.filter(t=>t!==create.elements.title.value);create.elements.title.value=options[Math.floor(Math.random()*options.length)];create.elements.title.dispatchEvent(new Event('input',{bubbles:true}));window.GGArt?.play(random.querySelector('img'),'dice');});
 const sync=()=>{document.getElementById('round-name').hidden=create.elements.play_mode.value!=='remote';document.getElementById('prompt-deck').hidden=create.elements.game_mode.value!=='dice';};create.addEventListener('change',sync);sync();}
 const copy=document.getElementById('copy-recovery');if(copy){copy.hidden=false;copy.addEventListener('click',async()=>{try{await navigator.clipboard.writeText(copy.closest('details').querySelector('code').textContent);document.getElementById('recovery-status').textContent='Verwaltungslink kopiert.';}catch{document.getElementById('recovery-status').textContent='Markiere und kopiere den Code manuell.';}});}
 const lobby=document.getElementById('round-lobby');
 if(lobby&&document.getElementById('lobby-count')){let busy=false;setInterval(async()=>{if(busy||document.hidden||!navigator.onLine)return;busy=true;try{const r=await fetch(lobby.dataset.stateUrl,{credentials:'same-origin',cache:'no-store',signal:AbortSignal.timeout(8000)});if(!r.ok)return;const state=await r.json();if(state.status!=='lobby'){location.reload();return;}if(!state.round)return;const p=state.round.players,el=document.getElementById('lobby-players');document.getElementById('lobby-count').textContent=p.length+' von '+state.round.slots+' dabei';const old=Array.from(el.children,li=>li.textContent);if(JSON.stringify(old)!==JSON.stringify(p.map(x=>x.name))){el.replaceChildren(...p.map((x,i)=>{const li=document.createElement('li');li.textContent=x.name;if(old[i]!==x.name)window.GGArt?.play(li,'arrive');return li;}));}const start=document.getElementById('lobby-start');if(start)start.disabled=p.length!==state.round.slots;const small=document.getElementById('lobby-small');if(small)small.hidden=p.length<2||p.length>=state.round.slots;}catch{}finally{busy=false;}},2500);}
 const stage=document.getElementById('reveal-stage'),start=document.getElementById('reveal-start');
 if(stage&&start){const sentences=Array.from(document.getElementById('reveal-sentences').content.querySelectorAll('span'),s=>s.textContent),next=document.getElementById('reveal-next'),back=document.getElementById('reveal-back'),text=document.getElementById('reveal-text'),counter=document.getElementById('reveal-counter'),close=document.getElementById('reveal-close');let i=0;const book=document.getElementById('reading-book'),tools=document.querySelector('.studio-reader-tools');const showBook=show=>{book.hidden=!show;if(tools)tools.hidden=!show;};if(document.getElementById('story-studio')?.dataset.quick==='1'&&!location.hash)showBook(false);
 const show=()=>{counter.textContent=(i+1)+' / '+sentences.length;text.textContent=sentences[i]||'';back.disabled=i===0;next.textContent=i===sentences.length-1?'Alles lesen':'Nächster Satz →';text.classList.remove('reveal-in');void text.offsetWidth;text.classList.add('reveal-in');};
 const end=()=>{stage.hidden=true;showBook(true);start.focus();};start.hidden=!sentences.length;start.addEventListener('click',()=>{i=0;stage.hidden=false;showBook(false);show();next.focus();});next.addEventListener('click',()=>{if(i+1<sentences.length){i++;show();}else end();});back.addEventListener('click',()=>{if(i>0){i--;show();}});close.addEventListener('click',end);document.getElementById('read-all').addEventListener('click',()=>{stage.hidden=true;showBook(true);});document.querySelector('a[href="#speech-player"]')?.addEventListener('click',()=>{stage.hidden=true;showBook(true);});}
 document.querySelectorAll('.guess-form').forEach(form=>{form.addEventListener('change',()=>{form.querySelector('.guess-result').textContent='';});form.addEventListener('submit',async e=>{e.preventDefault();const button=form.querySelector('button'),result=form.querySelector('.guess-result');button.disabled=true;try{const r=await fetch(form.action,{method:'POST',credentials:'same-origin',body:new URLSearchParams(new FormData(form))});if(!r.ok)throw Error('Auflösung nicht verfügbar.');const data=await r.json();result.textContent=(data.correct?'Richtig! ':'Es war: ')+(data.name??data.answer);}catch(e){result.textContent=e.message;}finally{button.disabled=false;}});});
})();

(()=>{
 const panel=document.getElementById('online-finale');if(!panel)return;
 const stage=document.getElementById('sync-stage'),join=document.getElementById('sync-join'),leave=document.getElementById('sync-leave'),counter=document.getElementById('sync-counter'),text=document.getElementById('sync-text'),message=document.getElementById('sync-message'),rematch=document.getElementById('rematch-join'),book=document.getElementById('reading-book'),tools=document.querySelector('.studio-reader-tools'),local=document.getElementById('reveal-stage');
 const sentences=Array.from(document.getElementById('reveal-sentences').content.querySelectorAll('span'),s=>s.textContent);
 const host=panel.dataset.host==='1',buttons=Array.from(panel.querySelectorAll('[data-sync-move]'));
 let joined=false,busy=false,denied=false,revision=Number(panel.dataset.revision),position=-1,timer,failed=0;
 const setMessage=value=>{if(message.textContent!==value)message.textContent=value;};
 const render=state=>{
  if(state.revision<revision)return;revision=state.revision;position=state.position;rematch.hidden=!state.rematch;
  join.textContent=host?(position<0?'Gemeinsames Lesen starten':'Gemeinsames Lesen fortsetzen'):'Live mitlesen';
  if(!joined)return;
  counter.textContent=position<0?'Warte auf die Spielleitung':(position+1)+' / '+sentences.length;
  const value=position<0?'Das gemeinsame Lesen beginnt gleich.':sentences[position]||'';
  if(text.textContent!==value){text.textContent=value;text.classList.remove('reveal-in');void text.offsetWidth;text.classList.add('reveal-in');}
  buttons.forEach(b=>{b.disabled=busy||position<0||(b.dataset.syncMove==='back'&&position===0)||(b.dataset.syncMove==='next'&&position>=sentences.length-1);});
 };
 const stop=()=>{joined=false;stage.hidden=true;join.hidden=false;setMessage('');schedule();};
 const poll=async()=>{if(busy||document.hidden||!navigator.onLine)return;busy=true;join.disabled=true;try{const r=await fetch(panel.dataset.stateUrl,{credentials:'same-origin',cache:'no-store',signal:AbortSignal.timeout(8000)});if(r.status===403){clearTimeout(timer);denied=true;setMessage('Gemeinsamer Zugang nicht mehr verfügbar.');return;}if(!r.ok)throw Error();const state=await r.json();failed=0;busy=false;render(state);setMessage('');}catch{failed=Math.min(3,failed+1);setMessage('Verbindung unterbrochen.');}finally{busy=false;join.disabled=denied;}};
 function schedule(){clearTimeout(timer);if(document.hidden||!navigator.onLine||denied)return;timer=setTimeout(async()=>{await poll();schedule();},failed?Math.min(30000,2000*2**failed):joined?2000:8000);}
 const move=async action=>{if(busy)return;busy=true;buttons.forEach(b=>b.disabled=true);try{const r=await fetch(panel.dataset.url,{method:'POST',credentials:'same-origin',signal:AbortSignal.timeout(8000),body:new URLSearchParams({action:'finale_move',move:action,revision:String(revision),csrf:panel.querySelector('[name=csrf]').value})});if(!r.ok)throw Error();const state=await r.json();busy=false;render(state);if(action==='end'){stop();book.hidden=false;if(tools)tools.hidden=false;join.focus();}}catch{busy=false;await poll();setMessage('Ansicht aktualisiert. Versuche es erneut.');}finally{busy=false;schedule();}};
 join.hidden=false;join.addEventListener('click',async()=>{joined=true;stage.hidden=false;join.hidden=true;book.hidden=true;if(tools)tools.hidden=true;if(local)local.hidden=true;await poll();if(host&&position<0)await move('start');leave.focus();schedule();});
 leave.addEventListener('click',()=>{stop();book.hidden=false;if(tools)tools.hidden=false;join.focus();});
 buttons.forEach(button=>button.addEventListener('click',()=>move(button.dataset.syncMove)));
 ['reveal-start','read-all'].forEach(id=>document.getElementById(id)?.addEventListener('click',stop));
 document.querySelector('a[href="#speech-player"]')?.addEventListener('click',stop);
 document.addEventListener('visibilitychange',()=>{if(!document.hidden)poll();schedule();});
 window.addEventListener('online',()=>{poll();schedule();});window.addEventListener('offline',()=>{clearTimeout(timer);setMessage('Verbindung unterbrochen.');});
 poll();schedule();
})();

(()=>{
 const form=document.getElementById('owner-recovery-form');if(!form)return;
 const match=location.hash.match(/^#recover=([a-f0-9]{64})$/);
 if(match){form.elements.recovery.value=match[1];form.hidden=false;history.replaceState(null,'',location.pathname+location.search);}
})();

if(typeof location!=='undefined'&&location.hash==='#delete-story'){const details=document.getElementById('delete-story');if(details)details.open=true;}

(()=>{
 const panel=document.getElementById('finale-preferences');if(!panel)return;
 const badge=document.getElementById('publication-badge'),pub=document.getElementById('publication-progress'),cover=document.getElementById('cover-progress'),refresh=document.getElementById('preferences-refresh');
 let timer,busy=false,failed=0,polling=null;
 const schedule=()=>{clearTimeout(timer);if(!document.hidden&&navigator.onLine)timer=setTimeout(poll,failed?15000:6000);};
 const render=state=>{
  panel.dataset.currentCover=state.cover?'1':'0';
  badge.textContent=state.public?'Öffentlich':'Privat';
  pub.textContent=state.publication.approved+' von '+state.total+' für öffentlich';
  cover.textContent=state.cover?'Pixabay aktiv':state.coverVote.approved+' von '+state.total+' für Pixabay';
  for(const form of panel.querySelectorAll('.finale-choice-row')){
   const own=state.own?.[form.elements.seat.value];if(!own)continue;
   for(const button of form.querySelectorAll('.finale-choice')){
    const on=own[button.name]===1;button.value=on?'0':'1';button.setAttribute('aria-pressed',String(on));button.classList.toggle('is-on',on);
   }
  }
  const changed=(panel.dataset.public==='1')!==state.public||(panel.dataset.cover==='1')!==state.cover;
  if(changed){
   // Reload only after an explicit vote, or show an optional refresh for changes from other devices.
   // Preserve the reader's position and any unrelated draft while polling.
   refresh.hidden=false;
   if(!state.public){const share=document.getElementById('share-story');if(share)share.hidden=true;const fallback=document.getElementById('share-fallback');if(fallback)fallback.hidden=true;}
   if(!state.cover){const status=document.getElementById('cover-status');if(status)status.hidden=true;const img=document.getElementById('reading-cover-image');if(img&&img.getAttribute('src')!==img.dataset.fallback)img.src=img.dataset.fallback;const credit=document.getElementById('cover-credit');if(credit)credit.textContent='Lokale Themenillustration';}
  }else refresh.hidden=true;
  return changed;
 };
 async function poll(){if(busy||polling||document.hidden||!navigator.onLine){schedule();return;}polling=new AbortController();const controller=polling;const timeout=setTimeout(()=>controller.abort(),8000);try{
 const r=await fetch(panel.dataset.url,{credentials:'same-origin',cache:'no-store',signal:controller.signal});
 if(controller.signal.aborted)return;if(r.status===403||r.status===404){location.reload();return;}if(!r.ok)throw Error();const state=await r.json();if(!controller.signal.aborted){render(state);failed=0;}
 }catch{if(!controller.signal.aborted)failed++;}finally{clearTimeout(timeout);if(polling===controller)polling=null;schedule();}}
 for(const form of panel.querySelectorAll('.finale-choice-row')){
  form.addEventListener('submit',async e=>{
   const button=e.submitter;if(!button?.classList.contains('finale-choice'))return;
   e.preventDefault();if(busy)return;
   busy=true;clearTimeout(timer);polling?.abort();
   const fields=new URLSearchParams(new FormData(form));fields.set(button.name,button.value);fields.set('format','json');
   const buttons=panel.querySelectorAll('.finale-choice');buttons.forEach(b=>b.disabled=true);
   try{
    const r=await fetch(form.action,{method:'POST',credentials:'same-origin',body:fields,signal:AbortSignal.timeout(10000)});
    if(!r.ok)throw Error();const state=await r.json();failed=0;const note=document.getElementById('preferences-error');if(note)note.hidden=true;
    if(render(state)){location.hash='finale-preferences';location.reload();return;}
   }catch{failed++;const note=document.getElementById('preferences-error');if(note)note.hidden=false;refresh.hidden=false;}finally{busy=false;buttons.forEach(b=>b.disabled=false);schedule();}
  });
 }
 document.addEventListener('visibilitychange',()=>{if(document.hidden)clearTimeout(timer);else poll();});window.addEventListener('online',poll);window.addEventListener('offline',()=>clearTimeout(timer));schedule();
})();
