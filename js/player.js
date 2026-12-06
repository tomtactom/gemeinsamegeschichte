'use strict';
(() => {
    const byId=id=>document.getElementById(id);
    const player=byId('speech-player');
    if(!player)return;
    const start=byId('speech-start'),stop=byId('speech-stop'),symbol=byId('play-symbol'),audio=byId('speech-audio'),status=byId('speech-status');
    const seek=byId('speech-seek'),fill=byId('speech-fill'),elapsed=byId('speech-elapsed'),duration=byId('speech-duration'),partLabel=byId('speech-part-label'),segments=byId('speech-segments'),speed=byId('speech-speed'),volume=byId('speech-volume'),mute=byId('speech-mute');
    const count=Math.max(0,Number(player.dataset.parts)||0),enabled=!!byId('speech-enabled')&&count>0;
    let index=0,active=false,loading=false,generation=0,url=null,controller=null,consent=false,seeking=false,internal=false,model='';
    const time=value=>Number.isFinite(value)&&value>=0?Math.floor(value/60)+':'+String(Math.floor(value%60)).padStart(2,'0'):'–:–';
    const segmentButtons=[];
    const state=value=>{player.dataset.state=value;symbol.setAttribute('d',value==='playing'?'M7 5h4v14H7z M14 5h4v14h-4z':'M8 5v14l11-7z');start.setAttribute('aria-label',value==='playing'?'Wiedergabe pausieren':value==='loading'?'Audio wird vorbereitet':'Wiedergabe starten');start.disabled=!enabled||value==='loading';stop.disabled=!active;};
    const updateTime=()=>{
        const valid=!!url&&Number.isFinite(audio.duration)&&audio.duration>0;
        const percentage=valid?Math.max(0,Math.min(1,audio.currentTime/audio.duration)):0;
        if(!seeking)seek.value=String(Math.round(percentage*1000));
        fill.value=seeking?Number(seek.value)/10:percentage*100;
        elapsed.textContent=time(seeking&&valid?Number(seek.value)/1000*audio.duration:(valid?audio.currentTime:0));
        duration.textContent=valid?time(audio.duration):'–:–';
        seek.disabled=!valid||loading;
        seek.setAttribute('aria-valuetext',elapsed.textContent+' von '+duration.textContent);
    };
    const updatePart=()=>{
        partLabel.textContent=count?'Abschnitt '+(index+1)+' / '+count:'–';
        segmentButtons.forEach((button,i)=>{button.setAttribute('aria-pressed',String(i===index));button.disabled=!enabled;});
        const select=byId('speech-part-select');if(select)select.value=String(index);
    };
    const clear=()=>{
        internal=true;audio.pause();audio.removeAttribute('src');audio.load();
        if(url)URL.revokeObjectURL(url);url=null;internal=false;seeking=false;updateTime();
    };
    const reset=(message,visual='idle')=>{
        generation++;active=false;loading=false;controller?.abort();controller=null;clear();index=0;updatePart();state(visual);if(message)status.textContent=message;
    };
    const approve=()=>{
        if(consent)return true;
        consent=window.confirm('Geschichtentext bei Bedarf an ElevenLabs übertragen, um die KI-Erzählstimme zu erzeugen? Weitere Informationen findest du unter Datenschutz.');
        return consent;
    };
    async function playPart(next){
        if(!enabled||next<0||next>=count)return;
        controller?.abort();const run=++generation;active=true;loading=true;index=next;model='';clear();updatePart();state('loading');
        status.textContent='Audio für Abschnitt '+(index+1)+' wird vorbereitet …';
        controller=new AbortController();
        try{
            const r=await fetch(player.dataset.url,{method:'POST',credentials:'same-origin',signal:controller.signal,body:new URLSearchParams({action:'speech',csrf:byId('speech-csrf').value,part:String(index),consent:'1'})});
            if(!r.ok){const msg=await r.text();throw Error(msg.length<400?msg:'ElevenLabs-Anfrage fehlgeschlagen (HTTP '+r.status+').');}
            if(!r.headers.get('Content-Type')?.startsWith('audio/'))throw Error('ElevenLabs hat keine Audiodatei geliefert.');
            const blob=await r.blob();if(!active||run!==generation)return;
            url=URL.createObjectURL(blob);audio.src=url;audio.playbackRate=Number(speed.value);model=r.headers.get('X-Narration-Model')||'';
            loading=false;state('paused');status.textContent='Abschnitt '+(index+1)+' von '+count+(model?' · '+model.replaceAll('_',' '):'');
            try{await audio.play();}catch{if(run===generation){state('paused');status.textContent='Audio bereit. Drücke auf Wiedergabe.';}}
        }catch(e){if(run===generation)reset(e.message||'ElevenLabs momentan nicht verfügbar.','error');}
    }
    start.addEventListener('click',()=>{
        if(loading||!enabled)return;
        if(active&&url){if(audio.paused)audio.play().catch(()=>{status.textContent='Wiedergabe konnte nicht starten. Versuche es erneut.';});else audio.pause();return;}
        if(approve())playPart(index);
    });
    stop.addEventListener('click',()=>reset('Wiedergabe beendet.'));
    const choose=next=>{if(enabled&&approve())playPart(next);};
    if(count>1&&count<=8){
        for(let i=0;i<count;i++){
            const button=document.createElement('button');button.type='button';button.className='segment-button';button.textContent=String(i+1);button.setAttribute('aria-label','Abschnitt '+(i+1)+' abspielen');button.addEventListener('click',()=>choose(i));segments.append(button);segmentButtons.push(button);
        }
    }else if(count>8){
        const label=document.createElement('label');label.textContent='Abschnitt ';const select=document.createElement('select');select.id='speech-part-select';select.setAttribute('aria-label','Audioabschnitt');
        for(let i=0;i<count;i++){const option=document.createElement('option');option.value=String(i);option.textContent=String(i+1);select.append(option);}
        select.disabled=!enabled;select.addEventListener('change',()=>{choose(Number(select.value));updatePart();});label.append(select);segments.append(label);
    }else segments.hidden=true;
    seek.addEventListener('input',()=>{seeking=true;updateTime();});
    seek.addEventListener('change',()=>{if(url&&Number.isFinite(audio.duration)&&audio.duration>0)audio.currentTime=Number(seek.value)/1000*audio.duration;seeking=false;updateTime();});
    seek.addEventListener('blur',()=>{seeking=false;updateTime();});
    const storedSpeed=window.GGPreferences?.get('speed');if(storedSpeed&&Array.from(speed.options||[]).some(option=>option.value===storedSpeed))speed.value=storedSpeed;
    speed.addEventListener('change',()=>{audio.playbackRate=Number(speed.value);window.GGPreferences?.set('speed',speed.value);});
    document.addEventListener?.('gg-preferences-change',()=>{if(!window.GGPreferences?.allowed()){speed.value='1';audio.playbackRate=1;}});
    volume.addEventListener('input',()=>{audio.volume=Number(volume.value);if(audio.volume>0)audio.muted=false;});
    mute.addEventListener('click',()=>{audio.muted=!audio.muted;if(!audio.muted&&audio.volume===0)audio.volume=.75;});
    audio.addEventListener('volumechange',()=>{const muted=audio.muted||audio.volume===0;mute.setAttribute('aria-pressed',String(muted));mute.setAttribute('aria-label',muted?'Ton einschalten':'Ton stummschalten');volume.value=String(audio.volume);});
    ['timeupdate','durationchange','loadedmetadata','seeked'].forEach(event=>audio.addEventListener(event,updateTime));
    audio.addEventListener('play',()=>{if(active&&url&&!loading&&!internal)state('playing');});
    audio.addEventListener('pause',()=>{if(active&&url&&!loading&&!internal&&!audio.ended)state('paused');});
    audio.addEventListener('ended',()=>{if(active&&url&&!loading){if(index+1<count)playPart(index+1);else reset('Geschichte vollständig vorgelesen.','finished');}});
    audio.addEventListener('error',()=>{if(active&&url&&!loading&&!internal&&audio.error)reset('Die Audiodatei konnte nicht abgespielt werden.','error');});
    window.addEventListener('pagehide',()=>{if(enabled)reset('Bereit zum Vorlesen');consent=false;});
    if(!enabled){speed.disabled=true;mute.disabled=true;volume.disabled=true;}
    updatePart();updateTime();state('idle');
})();
