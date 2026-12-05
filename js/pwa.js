'use strict';
(() => {
    const install=document.getElementById('pwa-install');
    const status=document.getElementById('install-status');
    const details=document.getElementById('app-install');
    const guide=document.getElementById('install-guide');
    const banner=document.getElementById('network-banner');
    const standalone=()=>window.matchMedia('(display-mode: standalone)').matches||navigator.standalone===true;
    let prompt=null;
    const sync=()=>{if(banner)banner.hidden=navigator.onLine;};
    window.addEventListener('online',sync);window.addEventListener('offline',sync);sync();
    if(standalone()&&details)details.hidden=true;
    window.addEventListener('beforeinstallprompt',event=>{
        event.preventDefault();prompt=event;
        if(install&&!standalone())install.hidden=false;
    });
    install?.addEventListener('click',async()=>{
        if(!prompt)return;
        const chosen=prompt;prompt=null;install.hidden=true;
        try{
            await chosen.prompt();const result=await chosen.userChoice;
            if(status)status.textContent=result.outcome==='accepted'?'Installation bestätigt.':'Du kannst die App später über das Browsermenü installieren.';
        }catch{if(status)status.textContent='Verwende die Installationsoption im Browsermenü.';}
    });
    window.addEventListener('appinstalled',()=>{prompt=null;if(details)details.hidden=true;});
    if(/iPad|iPhone|iPod/.test(navigator.userAgent)||(navigator.platform==='MacIntel'&&navigator.maxTouchPoints>1)){
        if(guide)guide.textContent='Safari öffnen, auf Teilen tippen und „Zum Home-Bildschirm“ auswählen.';
    }
    if('serviceWorker' in navigator&&window.isSecureContext){
        // Relative URL preserves app scope on subdirectory deployments.
        navigator.serviceWorker.register('./sw.js',{updateViaCache:'none'}).catch(()=>{});
    }
})();
