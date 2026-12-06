'use strict';
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const manifest=JSON.parse(fs.readFileSync('manifest.webmanifest','utf8'));
assert.equal(manifest.display,'standalone');assert.equal(manifest.scope,'./');
for(const icon of manifest.icons){const bytes=fs.readFileSync(icon.src);assert.equal(bytes.subarray(1,4).toString(),'PNG');const size=Number(icon.sizes.split('x')[0]);assert.equal(bytes.readUInt32BE(16),size);assert.equal(bytes.readUInt32BE(20),size);}
const handlers={},writes=[];
const cache={addAll:async reqs=>{writes.push(...reqs.map(r=>r.url));},put:async(key)=>writes.push(key.url||key)};
let offline=false;const context={URL,Request,Response,caches:{open:async()=>cache,keys:async()=>[],match:async(key)=>typeof key==='string'&&key.endsWith('/offline.html')?new Response('offline'):undefined},self:{location:{href:'https://example.test/game/sw.js'},clients:{claim:async()=>{}},addEventListener:(name,fn)=>handlers[name]=fn},fetch:async()=>{if(offline)throw Error('offline');return {ok:true,redirected:false,type:'basic',clone(){return this;}};}};
vm.runInNewContext(fs.readFileSync('sw.js','utf8'),context);
(async()=>{
let pending;handlers.install({waitUntil:p=>pending=p});await pending;
assert(writes.every(url=>!url.includes('.php')&&!url.includes('?')));
function dispatch(url,method='GET',mode='cors'){let result;handlers.fetch({request:{url,method,mode},respondWith:p=>result=p});return result;}
assert.equal(dispatch('https://example.test/game/story.php?view=state'),undefined);
assert.equal(dispatch('https://example.test/game/story.php?key=SECRET'),undefined);
assert.equal(dispatch('https://example.test/game/story.php','POST'),undefined);
assert.equal(dispatch('https://example.test/game/story.php?view=image'),undefined);
assert.equal(dispatch('https://example.test/game/admin.php?story_id=1'),undefined);
assert.equal(dispatch('https://example.test/game/css/styles.css?key=SECRET'),undefined);
assert.equal(dispatch('https://example.test/other/css/styles.css'),undefined);
await dispatch('https://example.test/game/css/styles.css?v=123');
assert(writes.includes('https://example.test/game/css/styles.css?v=123'));
assert(writes.every(url=>!url.includes('.php')&&(!url.includes('?')||/\?v=\d+$/.test(url))));
offline=true;
const response=await dispatch('https://example.test/game/story.php?key=SECRET','GET','navigate');assert.equal(await response.text(),'offline');
assert(writes.every(url=>!url.includes('SECRET')));
console.log('PWA manifest, icon dimensions, static-only cache and offline privacy checks passed');
})().catch(err=>{console.error(err);process.exitCode=1;});

const ico=fs.readFileSync('favicon.ico');assert.equal(ico.readUInt16LE(2),1);assert.equal(ico.readUInt16LE(4),4);
for(let i=0;i<4;i++){const pos=6+i*16,offset=ico.readUInt32LE(pos+12);assert.equal(ico.subarray(offset+1,offset+4).toString(),'PNG');}
