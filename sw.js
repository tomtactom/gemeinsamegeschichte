'use strict';
// Deliberately cache static application resources only. Never cache PHP,
// story responses, authentication, invitation links, drafts, or audio.
const ROOT = new URL('./', self.location.href);
const PREFIX = 'gemeinsamegeschichte-static:'+ROOT.pathname+':';
const CACHE = PREFIX+'v2026-12-07-24';
const ASSETS = ['offline.html','css/styles.css','js/main.js','js/pwa.js','manifest.webmanifest','assets/icon.svg','assets/icon-192.png','assets/icon-512.png','assets/icon-180.png','assets/icon-16.png','assets/icon-32.png','assets/icon-48.png','assets/icon-96.png','assets/icon-144.png','assets/icon-256.png','assets/safari-pinned-tab.svg','favicon.ico','browserconfig.xml','js/experience.js','js/player.js','js/guide.js','js/story-studio.js','css/story-studio.css','css/game-modes.css','js/game-modes.js','css/preferences.css','js/preferences.js','js/rounds.js','css/story-art.css','js/story-art.js','assets/story-art/book.svg','assets/story-art/new-round.svg','assets/story-art/envelope.svg','assets/story-art/clue.svg','assets/story-art/lobby.svg','assets/story-art/decision.svg','assets/story-art/reverse.svg','assets/story-art/dice.svg','assets/story-art/mission.svg','assets/story-art/titles.svg','assets/story-art/finale.svg','assets/story-art/guide.svg','assets/story-art/admin.svg','assets/story-art/privacy.svg','assets/story-art/offline.svg','assets/story-art/contact.svg'];
const PATHS = new Map(ASSETS.map(path=>[new URL(path,ROOT).pathname,new URL(path,ROOT).href]));
self.addEventListener('install', event=>{
    event.waitUntil((async()=>{
        const cache=await caches.open(CACHE);
        await cache.addAll(ASSETS.map(path=>new Request(new URL(path,ROOT).href,{cache:'reload',credentials:'omit',redirect:'error'})));
    })());
});
self.addEventListener('activate',event=>{
    event.waitUntil((async()=>{
        for(const name of await caches.keys())if(name.startsWith(PREFIX)&&name!==CACHE)await caches.delete(name);
        await self.clients.claim();
    })());
});
self.addEventListener('fetch',event=>{
    const req=event.request,url=new URL(req.url);
    if(req.method!=='GET'||url.origin!==ROOT.origin||!url.pathname.startsWith(ROOT.pathname))return;
    if(req.mode==='navigate'){
        // Navigations are always live, even when previously visited.
        event.respondWith(fetch(req).catch(async()=>{
            const offline=await caches.match(new URL('offline.html',ROOT).href,{cacheName:CACHE});
            return offline||new Response('Keine Verbindung. Bitte erneut versuchen.',{status:503,headers:{'Content-Type':'text/plain; charset=utf-8','Cache-Control':'no-store'}});
        }));
        return;
    }
    const asset=PATHS.get(url.pathname);
    if(!asset||!(url.search===''||/^\?v=\d+$/.test(url.search)))return;
    event.respondWith((async()=>{
        // A filemtime-versioned asset is immutable for that version. Never
        // serve a different version from cache while online.
        if(url.search){const versioned=await caches.match(req,{cacheName:CACHE});if(versioned)return versioned;}
        try{
            const response=await fetch(req);
            if(response.ok&&!response.redirected&&response.type==='basic'){
                const cache=await caches.open(CACHE);
                try{await cache.put(url.search?req:asset,response.clone());}catch{}
            }
            return response;
        }catch{
            return await caches.match(asset,{cacheName:CACHE})||Response.error();
        }
    })());
});
