'use strict';
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
class Node {
    constructor(){this.listeners={};this.attributes={};this.dataset={};this.children=[];this.value='';this.textContent='';this.disabled=false;this.hidden=false;}
    addEventListener(name,fn){(this.listeners[name]??=[]).push(fn);}
    emit(name){for(const fn of this.listeners[name]??[])fn({target:this});}
    setAttribute(name,value){this.attributes[name]=String(value);}
    append(child){this.children.push(child);}
    removeAttribute(name){delete this.attributes[name];}
}
const ids=['speech-player','speech-enabled','speech-start','speech-stop','play-symbol','speech-audio','speech-status','speech-seek','speech-fill','speech-elapsed','speech-duration','speech-part-label','speech-segments','speech-speed','speech-volume','speech-mute','speech-csrf'];
const nodes=Object.fromEntries(ids.map(id=>[id,new Node()]));
const n=id=>nodes[id];n('speech-player').dataset={parts:'2',url:'story.php?story_id=1',state:'idle'};n('speech-csrf').value='fixture-csrf';n('speech-speed').value='1';
const audio=n('speech-audio');
Object.assign(audio,{paused:true,ended:false,duration:NaN,currentTime:0,volume:1,muted:false,error:null,playbackRate:1,src:''});
audio.pause=function(){this.paused=true;this.emit('pause');};
audio.load=function(){this.duration=NaN;this.currentTime=0;this.ended=false;this.emit('durationchange');};
audio.removeAttribute=function(name){if(name==='src')this.src='';};
audio.play=async function(){this.paused=false;this.ended=false;this.emit('play');};
const document={getElementById:id=>nodes[id]??null,createElement:()=>new Node()};
const window=new Node();let approved=false;window.confirm=()=>approved;
let pending=[],revoked=[],nextBlob=0;
const fetch=(path,options)=>new Promise(resolve=>pending.push({path,options,resolve}));
const respond=(entry,ok=true)=>entry.resolve({ok,status:ok?200:502,headers:{get:key=>key==='Content-Type'?'audio/mpeg':'eleven_multilingual_v2'},blob:async()=>({}),text:async()=> 'Provider error'});
const tick=()=>new Promise(resolve=>setImmediate(resolve));
vm.runInNewContext(fs.readFileSync('js/player.js','utf8'),{document,window,fetch,AbortController,URLSearchParams,URL:{createObjectURL:()=> 'blob:'+(++nextBlob),revokeObjectURL:url=>revoked.push(url)}});
(async()=>{
assert.equal(n('speech-player').dataset.state,'idle');
assert.equal(n('speech-segments').children.length,2);
n('speech-start').emit('click');assert.equal(pending.length,0);
approved=true;n('speech-start').emit('click');assert.equal(n('speech-player').dataset.state,'loading');
assert.equal(pending[0].options.body.get('consent'),'1');assert.equal(pending[0].options.body.get('part'),'0');
respond(pending.shift());await tick();assert.equal(n('speech-player').dataset.state,'playing');
audio.duration=120;audio.currentTime=24;audio.emit('loadedmetadata');assert.equal(n('speech-elapsed').textContent,'0:24');assert.equal(n('speech-duration').textContent,'2:00');assert.equal(n('speech-seek').value,'200');
n('speech-seek').value='500';n('speech-seek').emit('input');n('speech-seek').emit('change');assert.equal(audio.currentTime,60);
n('speech-speed').value='1.5';n('speech-speed').emit('change');assert.equal(audio.playbackRate,1.5);
n('speech-start').emit('click');assert.equal(n('speech-player').dataset.state,'paused');n('speech-start').emit('click');await tick();assert.equal(n('speech-player').dataset.state,'playing');
audio.ended=true;audio.emit('ended');assert.equal(pending[0].options.body.get('part'),'1');assert.equal(n('speech-player').dataset.state,'loading');
const canceled=pending.shift();n('speech-stop').emit('click');assert.equal(canceled.options.signal.aborted,true);respond(canceled);await tick();assert.equal(n('speech-player').dataset.state,'idle');assert.equal(audio.src,'');assert.equal(nextBlob,1);
n('speech-segments').children[1].emit('click');assert.equal(pending[0].options.body.get('part'),'1');respond(pending.shift());await tick();audio.ended=true;audio.emit('ended');assert.equal(n('speech-player').dataset.state,'finished');
n('speech-start').emit('click');respond(pending.shift(),false);await tick();assert.equal(n('speech-player').dataset.state,'error');assert.equal(n('speech-status').textContent,'Provider error');assert.equal(n('speech-start').disabled,false);
assert.deepEqual(revoked,['blob:1','blob:2']);
console.log('Player consent, playback, seek, speed, segment, cancellation and error handling passed (mock media)');
})().catch(err=>{console.error(err);process.exitCode=1;});
