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
 wrap.append(label,textarea,hint,preview,toggle);fields.querySelector('legend').after(wrap);
 let manual=false,notify=()=>{},result={parts:[],tail:''};
 const read=()=>{result=window.GGTurnEditor.split(textarea.value,valid);inputs.forEach((input,i)=>{input.value=result.parts[i]??(i===result.parts.length?result.tail:'');});hint.textContent=result.parts.length+' von '+inputs.length+' Sätzen'+(result.parts.length>inputs.length?' · Zu viele Sätze':result.tail?' · Letzter Satz noch offen':'');const ready=result.parts.length===inputs.length&&!result.tail;preview.hidden=!ready;preview.textContent=ready?'Weitergegeben wird: '+result.parts[sheets[0]?.dataset.last==='1'?0:inputs.length-1]:'';};
 const switchMode=()=>{manual=!manual;wrap.classList.toggle('manual-mode',manual);sheets.forEach((sheet,i)=>{sheet.hidden=!manual;inputs[i].required=manual;});if(!manual){textarea.value=inputs.map(i=>i.value).filter(Boolean).join(' ');read();}toggle.textContent=manual?'Zusammenhängend schreiben':'Einzelfelder verwenden';notify();};
 sheets.forEach((sheet,i)=>{sheet.hidden=true;inputs[i].required=false;});read();textarea.addEventListener('input',()=>{read();notify();});toggle.addEventListener('click',switchMode);
 return {valid:()=>manual||result.parts.length===inputs.length&&!result.tail,hasDraft:()=>!manual&&!!textarea.value.trim(),text:()=>manual?inputs.map(i=>i.value).join('\n'):textarea.value,onChange:fn=>{notify=fn;},sync:(allowed,transition,sending)=>{textarea.readOnly=transition;textarea.disabled=sending||!allowed&&!transition;},focus:()=>manual?inputs[0].focus():textarea.focus(),clear:()=>{textarea.value='';read();}};
}};
(()=>{
 const create=document.querySelector('.quick-create form');
 if(create){const random=document.getElementById('random-title'),titles=['Ein ganz normaler Dienstag','Das verschwundene Käsebrot','Als die Oma den Mond kaufte','Der Pinguin im Fahrstuhl','Eine Nachricht aus dem Kühlschrank','Der seltsamste Urlaub der Welt','Ein Unfall mit Kartoffelsalat','Niemand hatte damit gerechnet'];random.hidden=false;random.addEventListener('click',()=>{const options=titles.filter(t=>t!==create.elements.title.value);create.elements.title.value=options[Math.floor(Math.random()*options.length)];create.elements.title.dispatchEvent(new Event('input',{bubbles:true}));});
 const sync=()=>{document.getElementById('round-name').hidden=create.elements.play_mode.value!=='remote';document.getElementById('prompt-deck').hidden=create.elements.game_mode.value!=='dice';};create.addEventListener('change',sync);sync();}
 const copy=document.getElementById('copy-recovery');if(copy){copy.hidden=false;copy.addEventListener('click',async()=>{try{await navigator.clipboard.writeText(copy.closest('details').querySelector('code').textContent);document.getElementById('recovery-status').textContent='Code kopiert.';}catch{document.getElementById('recovery-status').textContent='Markiere und kopiere den Code manuell.';}});}
 const lobby=document.getElementById('round-lobby');
 if(lobby&&document.getElementById('lobby-count')){let busy=false;setInterval(async()=>{if(busy||document.hidden||!navigator.onLine)return;busy=true;try{const r=await fetch(lobby.dataset.stateUrl,{credentials:'same-origin',cache:'no-store',signal:AbortSignal.timeout(8000)});if(!r.ok)return;const state=await r.json();if(state.status!=='lobby'){location.reload();return;}if(!state.round)return;const p=state.round.players,el=document.getElementById('lobby-players');document.getElementById('lobby-count').textContent=p.length+' von '+state.round.slots+' dabei';if(el.textContent!==p.map(x=>x.name).join(''))el.replaceChildren(...p.map(x=>{const li=document.createElement('li');li.textContent=x.name;return li;}));const start=document.getElementById('lobby-start');if(start)start.disabled=p.length!==state.round.slots;}catch{}finally{busy=false;}},2500);}
 const stage=document.getElementById('reveal-stage'),start=document.getElementById('reveal-start');
 if(stage&&start){const sentences=Array.from(document.getElementById('reveal-sentences').content.querySelectorAll('span'),s=>s.textContent),next=document.getElementById('reveal-next'),back=document.getElementById('reveal-back'),text=document.getElementById('reveal-text'),counter=document.getElementById('reveal-counter'),close=document.getElementById('reveal-close');let i=0;const book=document.getElementById('reading-book');
 const show=()=>{counter.textContent=(i+1)+' / '+sentences.length;text.textContent=sentences[i]||'';back.disabled=i===0;next.textContent=i===sentences.length-1?'Alles lesen':'Nächster Satz →';text.classList.remove('reveal-in');void text.offsetWidth;text.classList.add('reveal-in');};
 const end=()=>{stage.hidden=true;book.hidden=false;start.focus();};start.hidden=!sentences.length;start.addEventListener('click',()=>{i=0;stage.hidden=false;book.hidden=true;show();next.focus();});next.addEventListener('click',()=>{if(i+1<sentences.length){i++;show();}else end();});back.addEventListener('click',()=>{if(i>0){i--;show();}});close.addEventListener('click',end);document.getElementById('read-all').addEventListener('click',()=>{stage.hidden=true;book.hidden=false;});document.querySelector('a[href="#speech-player"]')?.addEventListener('click',()=>{stage.hidden=true;book.hidden=false;});}
 document.querySelectorAll('.guess-form').forEach(form=>{form.addEventListener('change',()=>{form.querySelector('.guess-result').textContent='';});form.addEventListener('submit',async e=>{e.preventDefault();const button=form.querySelector('button'),result=form.querySelector('.guess-result');button.disabled=true;try{const r=await fetch(form.action,{method:'POST',credentials:'same-origin',body:new URLSearchParams(new FormData(form))});if(!r.ok)throw Error('Auflösung nicht verfügbar.');const data=await r.json();result.textContent=(data.correct?'Richtig! ':'Es war: ')+(data.name??data.answer);}catch(e){result.textContent=e.message;}finally{button.disabled=false;}});});
})();
