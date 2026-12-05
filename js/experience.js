'use strict';
(() => {
    const reduced=matchMedia('(prefers-reduced-motion: reduce)');
    const filter=document.getElementById('clear-filter');
    if(filter){
        const search=document.getElementById('story-search'),status=document.getElementById('status-filter');
        const sync=()=>{filter.hidden=!search.value&&!status.value;};
        filter.addEventListener('click',()=>{search.value='';status.value='';search.dispatchEvent(new Event('input',{bubbles:true}));sync();search.focus();});
        search.addEventListener('input',sync);status.addEventListener('change',sync);sync();
    }
    const card=document.querySelector('.hero-stage');
    if(card&&!reduced.matches&&matchMedia('(hover: hover) and (pointer: fine)').matches){
        // Only animate on pointer entry, no continuous scroll/hover work.
        card.addEventListener('pointerenter',()=>{card.classList.remove('paper-flutter');void card.offsetWidth;card.classList.add('paper-flutter');});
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
    let count=0,last=0;
    document.getElementById('wax-seal')?.addEventListener('click',()=>{const now=Date.now();count=now-last<1800?count+1:1;last=now;if(count===5){count=0;show('Der versiegelte Brief','Du hast eine geheime Seite entdeckt. Manche Geschichten beginnen dort, wo niemand mehr hinschaut.');}});
    let keys='';
    document.addEventListener('keydown',event=>{
        if(event.ctrlKey||event.metaKey||event.altKey||event.target.closest('input,textarea,select,[contenteditable],dialog'))return;
        if(event.key.length!==1)return;
        keys=(keys+event.key.toLowerCase()).slice(-8);
        if(keys==='eswarauf'||keys.endsWith('tinte')){keys='';show('Die Tinte erinnert sich','Jeder Satz ist eine Tür. Welche öffnest du als Nächstes?');}
    });
    let bookCount=0,bookTime=0;
    document.querySelector('.hero-back-paper')?.addEventListener('click',()=>{const now=Date.now();bookCount=now-bookTime<2200?bookCount+1:1;bookTime=now;if(bookCount===4){bookCount=0;show('Das vergessene Kapitel','In einem alten Buch lag ein Lesezeichen mit einem einzigen Wort: Weiter.');}});
})();
