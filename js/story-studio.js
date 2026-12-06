'use strict';
(() => {
    const studio=document.getElementById('story-studio');
    if(!studio)return;
    const reduced=matchMedia('(prefers-reduced-motion: reduce)');
    const focus=document.getElementById('studio-focus');
    if(focus){
        focus.hidden=false;
        const setFocus=value=>{studio.dataset.focus=value?'on':'off';focus.setAttribute('aria-pressed',String(value));focus.querySelector('span').textContent=value?'Fokus beenden':'Fokus';};
        focus.addEventListener('click',()=>setFocus(studio.dataset.focus!=='on'));
        document.addEventListener('keydown',event=>{if(event.key==='Escape'&&studio.dataset.focus==='on'&&!document.querySelector('dialog[open]'))setFocus(false);});
    }
    const form=document.getElementById('turn-form'),last=document.getElementById('last-sentence'),status=document.getElementById('story-status'),connection=document.getElementById('connection-text');
    if(form){
        const nav=document.getElementById('studio-sentence-nav'),label=document.getElementById('studio-progress-label');
        const sheets=Array.from(form.querySelectorAll('.sentence-sheet')),inputs=sheets.map(s=>s.querySelector('textarea'));
        let focused=-1;
        const buttons=inputs.map((input,i)=>{
            const button=document.createElement('button');button.type='button';button.textContent=String(i+1);button.setAttribute('aria-label','Zu Satz '+(i+1)+' springen');
            button.addEventListener('click',()=>{if(!input.disabled&&!input.closest('fieldset').disabled)input.focus();});
            nav.append(button);return button;
        });
        function sync(){
            let done=0;
            inputs.forEach((input,i)=>{
                const ready=input.dataset.ready==='true';if(ready)done++;
                if(sheets[i].dataset.ready!==String(ready))sheets[i].dataset.ready=String(ready);
                buttons[i].dataset.ready=String(ready);
                buttons[i].disabled=input.closest('fieldset').disabled;
                buttons[i].setAttribute('aria-label','Zu Satz '+(i+1)+' springen'+(ready?' · fertig':''));
                if(focused===i)buttons[i].setAttribute('aria-current','true');else buttons[i].removeAttribute('aria-current');
            });
            label.textContent=done===inputs.length?'Bereit zum Weitergeben':done===0?'Dein Beitrag':Math.round(done/inputs.length*100)+' %';
        }
        inputs.forEach((input,i)=>{input.addEventListener('input',sync);input.addEventListener('focus',()=>{focused=i;sync();});input.addEventListener('keydown',event=>{
            // Explicit shortcut, never intercept ordinary Enter or IME input.
            if(event.key==='Enter'&&(event.ctrlKey||event.metaKey)&&!event.isComposing&&input.dataset.ready==='true'&&i<inputs.length-1&&!inputs[i+1].closest('fieldset').disabled){event.preventDefault();inputs[i+1].focus();}
        });});
        if(inputs.length>2&&studio.dataset.quick!=='1')nav.hidden=false;
        if('MutationObserver' in window){const observer=new MutationObserver(sync);inputs.forEach(input=>observer.observe(input,{attributes:true,attributeFilter:['data-ready']}));observer.observe(document.getElementById('turn-fields'),{attributes:true,attributeFilter:['disabled']});}
        sync();
    }
    if(last&&'MutationObserver' in window){
        let previous=last.textContent;
        const paper=last.closest('.clue-paper');
        new MutationObserver(()=>{
            const next=last.textContent;if(next===previous)return;previous=next;
            if(reduced.matches||!next)return;
            paper.classList.remove('clue-new');void paper.offsetWidth;paper.classList.add('clue-new');
        }).observe(last,{childList:true,characterData:true,subtree:true});
    }
    if(status&&'MutationObserver' in window){
        const sync=()=>{if(studio.dataset.scene==='writing'||studio.dataset.scene==='paused')studio.dataset.scene=status.dataset.status==='locked'?'paused':'writing';};
        new MutationObserver(sync).observe(status,{attributes:true,attributeFilter:['data-status']});sync();
    }
    if(connection){
        const sync=()=>{const text=connection.textContent;studio.dataset.connection=!navigator.onLine||text.includes('unterbrochen')||text.includes('abgelaufen')?'offline':text.includes('Live verbunden')?'live':'pending';};
        if('MutationObserver' in window)new MutationObserver(sync).observe(connection,{childList:true,characterData:true,subtree:true});
        window.addEventListener('online',sync);window.addEventListener('offline',sync);sync();
    }
    const meter=document.getElementById('reading-progress'),percent=document.getElementById('studio-reading-percent'),reading=document.getElementById('reading-text');
    if(meter&&percent&&reading){
        // Measure the actual story text, not the cover or audiobook interface.
        let queued=false;
        function update(){queued=false;if(reading.closest('[hidden]'))return;const rect=reading.getBoundingClientRect();const top=window.innerHeight*.24,bottom=window.innerHeight*.85;const range=Math.max(1,rect.height-(bottom-top));const value=rect.bottom<=bottom?100:Math.max(0,Math.min(100,Math.round((top-rect.top)/range*100)));meter.value=value;percent.textContent='Gelesen · '+value+' %';}
        const schedule=()=>{if(!queued){queued=true;requestAnimationFrame(update);}};
        window.addEventListener('scroll',schedule,{passive:true});window.addEventListener('resize',schedule,{passive:true});
        if('ResizeObserver' in window)new ResizeObserver(schedule).observe(reading);update();
    }
})();
