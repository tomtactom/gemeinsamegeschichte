'use strict';
(() => {
    const reduced=matchMedia('(prefers-reduced-motion: reduce)');
    const filter=document.getElementById('clear-filter');
    if(filter){
        const search=document.getElementById('story-search'),status=document.getElementById('status-filter');
        const sync=()=>{filter.hidden=!search.value&&!status?.value;};
        filter.addEventListener('click',()=>{search.value='';if(status)status.value='';search.dispatchEvent(new Event('input',{bubbles:true}));sync();search.focus();});
        search.addEventListener('input',sync);status?.addEventListener('change',sync);sync();
    }
    const card=document.querySelector('.hero-stage');
    if(card&&!reduced.matches&&matchMedia('(hover: hover) and (pointer: fine)').matches){
        // Only animate on pointer entry, no continuous scroll/hover work.
        card.addEventListener('pointerenter',()=>{window.GGArt?.play(card.querySelector('[data-story-art=book]'),'tilt');});
        card.addEventListener('animationend',()=>card.classList.remove('paper-flutter'));
    }
    if('IntersectionObserver' in window&&!reduced.matches){
        const observer=new IntersectionObserver(entries=>{
            for(const e of entries)if(e.isIntersecting){e.target.classList.add('in-view');observer.unobserve(e.target);}
        },{threshold:.12});
        document.querySelectorAll('.how-it-works li,.creation-step,.legal-section').forEach(el=>observer.observe(el));
    }
    // Quiet discoveries, entirely client-side; no storage or network request.
    const hero=document.querySelector('.landing-hero');
    if(!hero)return;
    const secret=document.createElement('dialog');secret.className='secret-dialog';
    const title=document.createElement('h2'),message=document.createElement('p'),close=document.createElement('button');
    title.id='secret-title';secret.setAttribute('aria-labelledby',title.id);
    close.type='button';close.textContent='Zurück zur Geschichte';secret.append(title,message,close);document.body.append(secret);
    const show=(heading,body)=>{if(secret.open)return;title.textContent=heading;message.textContent=body;secret.showModal?.();};
    close.addEventListener('click',()=>secret.close());
    document.getElementById('wax-seal')?.addEventListener('click',()=>show('Post für den Mond','Der Postbote fand im Briefkasten einen winzigen Zettel: Bitte heute nicht klingeln. Der Mond schläft noch.'));
    let keys='';
    document.addEventListener('keydown',event=>{
        if(event.ctrlKey||event.metaKey||event.altKey||event.target.closest('input,textarea,select,[contenteditable],dialog'))return;
        if(event.key.length!==1)return;
        keys=(keys+event.key.toLowerCase()).slice(-8);
        if(keys==='eswarauf'||keys.endsWith('tinte')){keys='';show('Die Tinte erinnert sich','Jeder Satz ist eine Tür. Welche öffnest du als Nächstes?');}
    });
    // No repeated clicking or unlock mechanic: the illustrated envelope is directly explorable.
})();
