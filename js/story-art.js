'use strict';
(()=>{
 const names=new Set(['book','new-round','envelope','clue','lobby','decision','reverse','dice','mission','titles','finale','guide','admin','privacy','offline','contact']);
 const sizes=new Set(['small','medium','large','icon']);
 const motion=window.matchMedia('(prefers-reduced-motion: reduce)'),active=new Map();
 const frames={
   arrive:[{opacity:.55,transform:'translateY(5px)'},{opacity:1,transform:'translateY(0)'}],
   unfold:[{opacity:.65,transform:'translateY(5px) rotate(-1.5deg) scale(.98)'},{opacity:1,transform:'translateY(0) rotate(0) scale(1)'}],
   dice:[{transform:'rotate(-10deg) scale(.95)'},{transform:'rotate(12deg) scale(1.05)',offset:.45},{transform:'rotate(0) scale(1)'}],
   flip:[{opacity:.6,transform:'perspective(400px) rotateY(-26deg)'},{opacity:1,transform:'perspective(400px) rotateY(0)'}],
   tilt:[{transform:'rotate(0)'},{transform:'rotate(-2deg)',offset:.45},{transform:'rotate(0)'}],
   open:[{opacity:.75,transform:'scale(.94) rotate(-2deg)'},{opacity:1,transform:'scale(1) rotate(0)'}]
 };
 function play(el,kind='arrive'){
   if(!el||motion.matches||document.hidden||!el.animate||!frames[kind])return;
   active.get(el)?.cancel();const a=el.animate(frames[kind],{duration:kind==='dice'?420:kind==='open'?520:280,easing:'ease-out'});
   active.set(el,a);const done=()=>{if(active.get(el)===a)active.delete(el);};a.onfinish=done;a.oncancel=done;
 }
 function image(name,size='small'){
   if(!names.has(name))return null;
   const el=document.createElement('img');el.className='story-art art-'+(sizes.has(size)?size:'small');el.dataset.storyArt=name;el.src='assets/story-art/'+name+'.svg';el.width=240;el.height=176;el.alt='';el.setAttribute('aria-hidden','true');el.decoding='async';return el;
 }
 const stop=()=>{for(const a of active.values())a.cancel();active.clear();};motion.addEventListener?.('change',()=>{if(motion.matches)stop();});document.addEventListener('visibilitychange',()=>{if(document.hidden)stop();});
 window.GGArt={play,image};
 const studio=document.getElementById('story-studio');
 if(studio){
   const el=studio.querySelector('.studio-handoff .story-art,#round-lobby .story-art,#title-round .story-art,#shared-finale .story-art,#decision-round .story-art');
   if(el)play(el,el.dataset.storyArt==='finale'?'open':'unfold');
   ['reveal-start','sync-join','read-all'].forEach(id=>document.getElementById(id)?.addEventListener('click',()=>play(studio.querySelector('#shared-finale .story-art'),'open')));
 }
})();
