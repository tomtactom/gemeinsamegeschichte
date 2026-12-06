'use strict';
(()=>{
 const names={reading:'gg_reading_v1',speed:'gg_speed_v1'},consent='gg_consent_v1',path=new URL('./',location.href).pathname;
 const allowedValues={reading:['normal','large'],speed:['0.75','1','1.25','1.5','2']};
 const read=name=>{try{const entry=document.cookie.split(';').map(s=>s.trim()).find(s=>s.startsWith(name+'='));return entry?decodeURIComponent(entry.slice(name.length+1)):null;}catch{return null;}};
 const write=(name,value,age)=>{try{document.cookie=name+'='+encodeURIComponent(value)+'; Max-Age='+age+'; Path='+path+'; SameSite=Lax'+(location.protocol==='https:'?'; Secure':'');}catch{}};
 let choice=read(consent);if(choice!=='yes'&&choice!=='no')choice=null;
 const allowed=()=>choice==='yes'&&read(consent)==='yes';
 const removeOptional=()=>{Object.values(names).forEach(name=>{if(read(name)!==null)write(name,'',0);});};
 // Remove the previous unconsented persistent reading preference without using it.
 try{localStorage.removeItem('gg-reading-size');}catch{}
 if(!allowed())removeOptional();
 window.GGPreferences={allowed,get:key=>{if(!allowed()||!names[key])return null;const value=read(names[key]);return allowedValues[key].includes(value)?value:null;},set:(key,value)=>{if(allowed()&&names[key]&&allowedValues[key].includes(String(value)))write(names[key],String(value),90*86400);}};
 const banner=document.getElementById('cookie-banner'),settings=document.getElementById('cookie-settings');
 if(!banner||!settings)return;
 const reject=document.getElementById('cookie-reject'),accept=document.getElementById('cookie-accept');
 let opened=false;
 const show=()=>{banner.hidden=false;};
 const decide=value=>{choice=value;write(consent,value,180*86400);if(value==='no')removeOptional();banner.hidden=true;document.dispatchEvent(new CustomEvent('gg-preferences-change',{detail:{allowed:allowed()}}));if(opened)settings.focus({preventScroll:true});opened=false;};
 reject.addEventListener('click',()=>decide('no'));accept.addEventListener('click',()=>decide('yes'));settings.hidden=false;
 settings.addEventListener('click',()=>{opened=true;show();banner.scrollIntoView({block:'nearest',behavior:'auto'});reject.focus({preventScroll:true});});
 const sync=()=>{const saved=read(consent);const current=saved==='yes'||saved==='no'?saved:null;if(current===choice)return;choice=current;if(!allowed())removeOptional();banner.hidden=current!==null&&!opened;document.dispatchEvent(new CustomEvent('gg-preferences-change',{detail:{allowed:allowed()}}));};
 window.addEventListener('focus',sync);document.addEventListener('visibilitychange',()=>{if(!document.hidden)sync();});
 if(choice===null)show();
})();
