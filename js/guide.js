'use strict';
(() => {
    const demo=document.getElementById('story-demo');
    if(demo){
        const scenes=Array.from(demo.querySelectorAll('.demo-scene')),toolbar=document.getElementById('demo-toolbar'),controls=document.getElementById('demo-controls'),prev=document.getElementById('demo-prev'),next=document.getElementById('demo-next'),auto=document.getElementById('demo-auto'),dots=document.getElementById('demo-dots'),count=document.getElementById('demo-count'),progress=document.getElementById('demo-progress'),status=document.getElementById('demo-status');
        const reduced=matchMedia('(prefers-reduced-motion: reduce)');
        let index=0,timer=null;const steps=[];
        function stop(){if(timer!==null)clearInterval(timer);timer=null;auto.setAttribute('aria-pressed','false');auto.textContent='Automatisch abspielen';}
        function show(n){
            index=Math.max(0,Math.min(scenes.length-1,n));scenes.forEach((scene,i)=>{scene.hidden=i!==index;scene.classList.toggle('demo-active',i===index);});window.GGArt?.play(scenes[index].querySelector('.story-art'),'unfold');
            steps.forEach((button,i)=>{if(i===index)button.setAttribute('aria-current','step');else button.removeAttribute('aria-current');});
            count.textContent='Kapitel '+(index+1)+' von '+scenes.length;progress.max=scenes.length;progress.value=index+1;
            status.textContent=count.textContent+' · '+scenes[index].querySelector('h3').textContent;prev.disabled=index===0;next.textContent=index===scenes.length-1?'Neu beginnen ↻':'Weiter →';
            if(index===scenes.length-1)stop();
        }
        scenes.forEach((scene,i)=>{const button=document.createElement('button');button.type='button';button.textContent=String(i+1);button.setAttribute('aria-label','Kapitel '+(i+1));button.addEventListener('click',()=>{stop();show(i);});dots.append(button);steps.push(button);});
        prev.addEventListener('click',()=>{stop();show(index-1);});next.addEventListener('click',()=>{stop();show(index===scenes.length-1?0:index+1);});
        auto.addEventListener('click',()=>{if(timer!==null){stop();return;}if(index===scenes.length-1)show(0);auto.setAttribute('aria-pressed','true');auto.textContent='Automatik pausieren';timer=setInterval(()=>show(index+1),11000);});
        demo.addEventListener('keydown',event=>{if(event.target.matches('input,select,textarea'))return;if(event.key==='ArrowRight'||event.key==='ArrowLeft'){event.preventDefault();stop();show(index+(event.key==='ArrowRight'?1:-1));}});
        document.addEventListener('visibilitychange',()=>{if(document.hidden)stop();});
        reduced.addEventListener?.('change',()=>{if(reduced.matches)stop();});
        toolbar.hidden=false;controls.hidden=false;show(0);
    }
    const search=document.getElementById('faq-search');
    if(search){
        const groups=Array.from(document.querySelectorAll('.faq-group')),items=Array.from(document.querySelectorAll('.faq-item')),clear=document.getElementById('faq-clear'),count=document.getElementById('faq-count'),empty=document.getElementById('faq-empty');
        const normalize=value=>value.toLocaleLowerCase('de').trim().normalize('NFD').replace(/\p{Diacritic}/gu,'');
        function apply(){const terms=normalize(search.value).split(/\s+/).filter(Boolean);let visible=0;items.forEach(item=>{const match=terms.every(term=>normalize(item.textContent).includes(term));item.hidden=!match;if(match)visible++;});groups.forEach(group=>group.hidden=!group.querySelector('.faq-item:not([hidden])'));count.textContent=visible+' von '+items.length+' Fragen';empty.hidden=visible!==0;clear.disabled=!search.value;}
        search.addEventListener('input',apply);clear.addEventListener('click',()=>{search.value='';apply();search.focus();});document.getElementById('faq-search-box').hidden=false;apply();
    }
})();
