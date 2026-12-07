'use strict';
(()=>{
 const quorum=document.getElementById('decision-quorum-field');if(quorum){const form=quorum.closest('form'),sync=()=>{const show=form.elements.game_mode.value==='decision';quorum.hidden=!show;const input=quorum.querySelector('input');if(input)input.disabled=!show;};form.addEventListener('change',sync);sync();}
 const prompt=document.getElementById('game-prompt');let lastPrompt=null;
 if(prompt)document.addEventListener('game-prompt',event=>{
    const data=event.detail,signature=JSON.stringify(data);if(signature===lastPrompt)return;lastPrompt=signature;
    prompt.replaceChildren();prompt.hidden=!data;if(!data)return;
    const label=document.createElement('p');label.className='eyebrow';label.textContent=data.label;const heading=document.createElement('div');heading.className='art-heading prompt-heading';heading.append(label);const art=window.GGArt?.image(prompt.dataset.artMode,'icon');if(art)heading.append(art);
    const items=document.createElement('div');items.className='prompt-items';for(const item of data.items){const el=document.createElement('strong');el.textContent=item;items.append(el);}
    const hint=document.createElement('details');hint.className='info-tip';const summary=document.createElement('summary');summary.setAttribute('aria-label','Hinweis: '+data.label);const symbol=document.createElement('span');symbol.textContent='i';symbol.setAttribute('aria-hidden','true');summary.append(symbol);const content=document.createElement('p');content.className='info-content';content.textContent=data.hint;hint.append(summary,content);prompt.append(heading,items,hint);
    if(Number.isInteger(data.rerolls)){const button=document.createElement('button');button.type='button';button.className='secondary dice-reroll';button.dataset.version=String(data.version);button.disabled=data.rerolls===0;button.textContent='Neu würfeln ('+data.rerolls+' übrig)';prompt.append(button);}
 });
 if(prompt)prompt.addEventListener('click',async e=>{const button=e.target.closest('.dice-reroll');if(!button||button.disabled)return;const form=document.getElementById('turn-form');if(!form)return;button.disabled=true;try{const r=await fetch(form.action,{method:'POST',credentials:'same-origin',body:new URLSearchParams({action:'dice_reroll',csrf:form.elements.csrf.value,version:button.dataset.version})});if(!r.ok)throw Error('Wurf nicht verfügbar.');const data=await r.json();if(form.elements.version.value!==String(data.version)||document.getElementById('turn-fields').disabled)return;document.dispatchEvent(new CustomEvent('game-prompt',{detail:data}));window.GGArt?.play(prompt.querySelector('.story-art'),'dice');window.GGArt?.play(prompt.querySelector('.prompt-items'),'arrive');}catch(e){if(button.isConnected){button.textContent=e.message;button.disabled=false;}}});
 const round=document.getElementById('decision-round');
 if(round){let busy=false;setInterval(async()=>{if(busy||document.hidden||!navigator.onLine)return;busy=true;try{const r=await fetch(round.dataset.stateUrl,{cache:'no-store',credentials:'same-origin',signal:AbortSignal.timeout(8000)});if(!r.ok)return;const state=await r.json();if(state.status!=='decision'){location.reload();return;}const p=state.decisionProgress,el=document.getElementById('decision-progress'),meter=document.getElementById('decision-meter');if(p&&el){const text=p.submitted+' von '+p.total+' Stimmen';if(el.textContent!==text)el.textContent=text;if(meter){meter.max=p.total;meter.value=p.submitted;}}}catch{}finally{busy=false;}},3000);}
 const motif=document.getElementById('motif-review-form');
 if(motif){const output=document.getElementById('motif-reveal'),hide=document.getElementById('motif-hide'),button=motif.querySelector('button');let generation=0;
 const conceal=()=>{generation++;output.textContent='';output.hidden=true;hide.hidden=true;button.disabled=false;};
 hide.addEventListener('click',conceal);motif.elements.seat?.addEventListener('change',conceal);window.addEventListener('pagehide',conceal);
 motif.addEventListener('submit',async e=>{if(e.submitter?.value==='mission_share'){if(!window.confirm('Deine Mission als Ratespiel freigeben?'))e.preventDefault();return;}e.preventDefault();const run=++generation;button.disabled=true;output.hidden=false;output.textContent='Mission wird geöffnet …';try{const r=await fetch(motif.action,{method:'POST',credentials:'same-origin',body:new URLSearchParams(new FormData(motif))});if(!r.ok)throw Error('Motiv nicht verfügbar.');const data=await r.json();if(run!==generation)return;output.textContent=data.motif;hide.hidden=false;window.GGArt?.play(output,'flip');}catch(e){if(run===generation)output.textContent=e.message;}finally{if(run===generation)button.disabled=false;}});
 }
 const share=document.getElementById('share-story');
 if(share){const url=new URL(share.dataset.shareUrl,location.href).href,title=share.dataset.shareTitle,box=document.getElementById('share-fallback'),status=document.getElementById('share-status');
 document.getElementById('share-whatsapp').href='https://wa.me/?text='+encodeURIComponent(title+' '+url);
 document.getElementById('share-facebook').href='https://www.facebook.com/sharer/sharer.php?u='+encodeURIComponent(url);
 document.getElementById('share-bluesky').href='https://bsky.app/intent/compose?text='+encodeURIComponent(title+' '+url);
 document.getElementById('share-email').href='mailto:?subject='+encodeURIComponent(title)+'&body='+encodeURIComponent(url);
 share.addEventListener('click',async()=>{if(navigator.share){try{await navigator.share({title,url});return;}catch(e){if(e.name==='AbortError')return;}}box.hidden=!box.hidden;});
 document.getElementById('share-copy').addEventListener('click',async()=>{try{await navigator.clipboard.writeText(url);status.textContent='Link kopiert.';}catch{status.textContent=url;}});
 }
 const download=document.getElementById('mp3-download');
 if(download){const status=document.getElementById('mp3-status'),cancel=document.getElementById('mp3-cancel');let controller=null;
 cancel.addEventListener('click',()=>controller?.abort());
 download.addEventListener('click',async()=>{
    if(controller||!window.confirm('Geschichtentext bei Bedarf an ElevenLabs übertragen und alle Audioabschnitte herunterladen? Dies kann Kontingent verbrauchen.'))return;
    controller=new AbortController();download.disabled=true;cancel.hidden=false;
    try{const chunks=[];let total=0,format=null;const count=Number(download.dataset.parts);if(count>100)throw Error('Diese Geschichte ist für einen einzelnen Download zu lang.');
    for(let i=0;i<count;i++){status.textContent='MP3: Abschnitt '+(i+1)+' von '+count+' …';
      const r=await fetch(download.dataset.url,{method:'POST',credentials:'same-origin',signal:controller.signal,body:new URLSearchParams({action:'speech',csrf:document.getElementById('speech-csrf').value,part:String(i),consent:'1'})});
      if(!r.ok){const msg=await r.text();throw Error(msg.slice(0,350));}if(!r.headers.get('Content-Type')?.startsWith('audio/'))throw Error('Keine MP3-Datei erhalten.');
      const bytes=new Uint8Array(await r.arrayBuffer());const result=mp3Frames(bytes);
      if(format!==null&&format!==result.format)throw Error('Die Audioabschnitte haben unterschiedliche Formate. Bitte prüfe Stimme und Modell im Setup.');
      format=result.format;total+=result.bytes.length;if(total>100*1024*1024)throw Error('Die MP3-Datei überschreitet 100 MB.');chunks.push(result.bytes);
    }
    const url=URL.createObjectURL(new Blob(chunks,{type:'audio/mpeg'}));const a=document.createElement('a');a.href=url;a.download='gemeinsame-geschichte.mp3';document.body.append(a);a.click();a.remove();setTimeout(()=>URL.revokeObjectURL(url),60000);status.textContent='MP3-Download gestartet.';
    }catch(e){status.textContent=e.name==='AbortError'?'Download abgebrochen.':e.message||'MP3-Download fehlgeschlagen.';}finally{controller=null;download.disabled=false;cancel.hidden=true;}
 });
 }
})();
 // Strip per-segment ID3 and VBR seek headers; concatenate only compatible MPEG Layer III frames.
function mp3Frames(bytes){
 let start=0,end=bytes.length;
 if(end>=10&&bytes[0]===73&&bytes[1]===68&&bytes[2]===51){start=10+((bytes[6]&127)<<21)+((bytes[7]&127)<<14)+((bytes[8]&127)<<7)+(bytes[9]&127)+((bytes[5]&16)?10:0);}
 if(end>=128&&bytes[end-128]===84&&bytes[end-127]===65&&bytes[end-126]===71)end-=128;
 let p=start,format=null,first=true,keptStart=start;
 while(p+4<=end){
    const b=bytes[p+1],c=bytes[p+2],d=bytes[p+3],version=(b>>3)&3,layer=(b>>1)&3,rateIndex=(c>>2)&3,bitIndex=c>>4;
    if(bytes[p]!==255||(b&224)!==224||version===1||layer!==1||rateIndex===3||bitIndex===0||bitIndex===15)throw Error('Ungültiger MP3-Audioabschnitt.');
    const rate=[44100,48000,32000][rateIndex]/(version===3?1:version===2?2:4);
    const kb=(version===3?[0,32,40,48,56,64,80,96,112,128,160,192,224,256,320]:[0,8,16,24,32,40,48,56,64,80,96,112,128,144,160])[bitIndex];
    const length=Math.floor((version===3?144:72)*kb*1000/rate)+((c>>1)&1);
    const mode=(d>>6)===3?1:2,key=version+':'+rate+':'+mode;
    if(format!==null&&key!==format)throw Error('Uneinheitliches MP3-Format.');format=key;
    if(length<4||p+length>end)throw Error('Unvollständiger MP3-Audioabschnitt.');
    if(first){const side=version===3?(mode===1?17:32):(mode===1?9:17),at=p+4+((b&1)?0:2)+side;const tag=String.fromCharCode(...bytes.slice(at,at+4));const vbri=String.fromCharCode(...bytes.slice(p+36,p+40));if(tag==='Xing'||tag==='Info'||vbri==='VBRI')keptStart=p+length;first=false;}
    p+=length;
 }
 if(format===null||p!==end||keptStart>=end)throw Error('MP3-Abschnitt ist nicht vollständig.');
 return {format,bytes:bytes.slice(keptStart,end)};
}
