'use strict';

// Keep the same deliberately conservative sentence rule as PHP.
function validTurnSentence(value) {
    const text = value.replace(/\s+/gu,' ').trim();
    if (Array.from(text).length > 300 || !/[\p{L}\p{N}]/u.test(text)) return false;
    const outside = text.replace(/„[^“]*“|“[^”]*”|»[^«]*«|«[^»]*»|"[^"]*"|‚[^‘]*‘/gu,'Q');
    if (/[„“”»«"‚‘]/u.test(outside)) return false;
    const match = outside.match(/^(.+?)(?:[.!?]+|…)$/u);
    if (!match) return outside === 'Q' && /[.!?…][“”«»"‘]$/u.test(text);
    const body = match[1].replace(/(?<=\d)\.(?=\d)|\b(?:Dr|Prof|bzw|ca|usw|z|B|d|h|u|a)\.(?=\s|$)/gu,'');
    return !/[.!?…]/u.test(body);
}

const live = document.getElementById('live-story');
const form = document.getElementById('turn-form');
if (live) {
    const last = document.getElementById('last-sentence');
    const title = document.getElementById('story-title');
    const status = document.getElementById('story-status');
    const connection = document.getElementById('connection-text');
    const waitingPanel = document.getElementById('waiting-panel');
    const progressWrap = document.getElementById('turn-progress-wrap');
    const version = form?.elements.version;
    const fields = document.getElementById('turn-fields');
    const inputs = form ? Array.from(form.querySelectorAll('textarea')) : [];
    const editor=window.GGTurnEditor?.mount(form,inputs,live,validTurnSentence)||null;
    const steps = form ? Array.from(form.querySelectorAll('.progress-track span')) : [];
    const submit = document.getElementById('turn-submit');
    const progress = document.getElementById('turn-progress');
    const turnStatus = document.getElementById('turn-status');
    const conflict = document.getElementById('turn-conflict');
    const accept = document.getElementById('accept-context');
    const reload = document.getElementById('turn-reload');
    const isLocal = live.dataset.local === '1';
    let decisionNeeded=live.dataset.decisionNeedsOptions==='1';
    let currentVersion = Number(live.dataset.version);
    let allowed = !!fields && !fields.disabled;
    let stale = false, sending = false, polling = false, authLost = false, transitionPending=false, failures=0;
    let currentStatus = live.dataset.status;
    let lastTitle = title.textContent;
    let waiting = !!fields && fields.disabled && currentStatus === 'ongoing';
    const draft = () => !!editor?.hasDraft()||inputs.some(input => input.value.trim() !== '')||!!(form?.elements.decision_a?.value.trim()||form?.elements.decision_b?.value.trim());
    function updateForm() {
        if (!form) return;
        const valid = inputs.map((input, i) => {
            const ok = validTurnSentence(input.value);
            const feedback = document.getElementById(input.id + '-feedback');
            const count = Array.from(input.value).length;
            const feedbackText=count + '/300 Zeichen' + (ok ? ' · Satz fertig' : input.value.trim() ? ' · Ein vollständiger Satz mit Satzzeichen' : '');
            if(feedback.textContent!==feedbackText)feedback.textContent=feedbackText;
            if(feedback.dataset.ready!==String(ok))feedback.dataset.ready=String(ok);
            if(input.dataset.ready!==String(ok))input.dataset.ready=String(ok);
            steps[i].classList.toggle('ready', ok);
            return ok;
        });
        const progressText = valid.filter(Boolean).length + ' von ' + inputs.length + ' Sätzen fertig';
        if (progress.textContent !== progressText) progress.textContent = progressText;
        const preserve=!allowed&&draft()&&!isLocal;
        fields.disabled = sending || (!allowed&&!transitionPending&&!preserve);
        editor?.sync(allowed,transitionPending||preserve,sending);
        inputs.forEach(input=>input.readOnly=transitionPending||preserve);
        // A waiting player sees a focused waiting view, unless a draft needs to remain visible.
        fields.hidden = !allowed && !draft();
        progressWrap.hidden = fields.hidden;
        waitingPanel.hidden = !waiting || currentStatus !== 'ongoing';
        const options=document.getElementById('decision-options');
        const needsOptions=!!options&&decisionNeeded&&!form.elements.finish?.checked;
        if(options){options.hidden=!needsOptions&&!transitionPending&&!(preserve&&(form.elements.decision_a?.value||form.elements.decision_b?.value));options.disabled=(!needsOptions||!allowed||sending)&&!transitionPending&&!preserve;options.querySelectorAll('input').forEach(input=>input.readOnly=transitionPending||preserve);}
        const a=form.elements.decision_a?.value.trim()||'',b=form.elements.decision_b?.value.trim()||'';
        submit.disabled = sending || !navigator.onLine || !allowed || stale || !valid.every(Boolean)||(editor&&!editor.valid())||(needsOptions&&(!a||!b||a.toLocaleLowerCase('de')===b.toLocaleLowerCase('de')));
        conflict.hidden = !stale;
        accept.hidden = !stale || !allowed || sending;
        reload.hidden = !authLost && !transitionPending && currentStatus !== 'completed';
        const copyDraft=document.getElementById('copy-draft');if(copyDraft)copyDraft.hidden=!draft()||!(transitionPending||authLost||!allowed||stale||!navigator.onLine);
        const message = transitionPending?'Die Spielphase hat gewechselt. Kopiere bei Bedarf deinen Entwurf und öffne dann die nächste Runde.':authLost ? 'Deine Anmeldung ist abgelaufen. Öffne die Geschichte erneut.' :
            currentStatus === 'completed' ? 'Die Geschichte ist fertig. Du kannst sie jetzt lesen.' :
            currentStatus === 'locked' ? 'Die Geschichte ist pausiert.' :
            waiting ? 'Warte auf deinen Zug.' :
            sending ? 'Deine Sätze werden gespeichert …' : stale ? 'Ein neuer Hinweis ist verfügbar.' :
            allowed ? 'Du bist dran.' : 'Zum Schreiben erneut anmelden.';
        if (turnStatus.textContent !== message) turnStatus.textContent = message;
    }
    document.getElementById('copy-draft')?.addEventListener('click',async()=>{
        const text=[...(editor?[editor.text()]:inputs.map(i=>i.value)),form.elements.decision_a?.value,form.elements.decision_b?.value].filter(Boolean).join('\n');
        try{await navigator.clipboard.writeText(text);document.getElementById('draft-copy-status').textContent='Entwurf kopiert.';}catch{document.getElementById('draft-copy-status').textContent='Kopieren nicht verfügbar. Markiere den Entwurf manuell.';}
    });
    inputs.forEach(input => input.addEventListener('input', updateForm));
    editor?.onChange(updateForm);
    if(form){['decision_a','decision_b','finish'].forEach(name=>{form.elements[name]?.addEventListener('input',updateForm);form.elements[name]?.addEventListener('change',updateForm);});}
    accept?.addEventListener('click', () => {
        version.value = String(currentVersion);
        stale = false;
        updateForm();
        if(editor)editor.focus();else inputs[0].focus();
    });
    window.addEventListener('beforeunload',event=>{if(form&&!sending&&draft()){event.preventDefault();event.returnValue='';}});
    form?.addEventListener('submit', event => {
        if (sending || !navigator.onLine || !allowed || stale || submit.disabled || !inputs.every(input => validTurnSentence(input.value))) {
            event.preventDefault();
            updateForm();
            return;
        }
        // Keep successful form controls enabled until the browser serializes them.
        if (form.elements.finish?.checked && !window.confirm('Die Geschichte nach diesem Zug beenden?')) {
            event.preventDefault(); return;
        }
        sending = true;
        submit.disabled = true;
        turnStatus.textContent = 'Deine Sätze werden gespeichert …';
    });
    window.addEventListener('pageshow', event => {
        if (event.persisted) {
            if (isLocal) { location.reload(); return; }
            sending = false;
            updateForm();
            poll();
        }
    });
    async function poll() {
        if (polling || sending || authLost || transitionPending || document.hidden || !navigator.onLine) return;
        polling = true;
        try {
            const response = await fetch(live.dataset.stateUrl, {cache:'no-store', credentials:'same-origin', signal: AbortSignal.timeout(10000)});
            if (response.status === 403) {
                authLost = true;
                allowed = false;
                updateForm();
                connection.textContent = 'Anmeldung abgelaufen. ';
                return;
            }
            if (!response.ok) throw new Error('state');
            const state = await response.json();
            if (sending) return;
            const justReady=!allowed&&state.canSubmit&&!isLocal;
            failures=0;
            if (state.status === 'lobby' || state.status === 'titles' || state.status === 'decision' || state.status==='completed' || (isLocal && (state.handoff || state.version !== currentVersion))) {
                if(!isLocal&&form&&draft()){
                    transitionPending=true;allowed=false;waiting=false;currentStatus=state.status;
                    document.dispatchEvent(new CustomEvent('game-prompt',{detail:null}));
                    connection.textContent='Neue Spielphase verfügbar. ';updateForm();return;
                }
                last.textContent = '';
                if (form) { editor?.clear(); inputs.forEach(input=>{input.value='';});['decision_a','decision_b'].forEach(name=>{if(form.elements[name])form.elements[name].value='';}); fields.disabled=true; form.hidden=true; }
                location.reload(); return;
            }
            if (form && state.size !== inputs.length && state.status !== 'completed') {
                allowed = false; authLost = true; transitionPending=!!draft();
                updateForm();
                turnStatus.textContent = 'Die Satzanzahl wurde geändert. Kopiere bei Bedarf deinen Entwurf und aktualisiere die Seite.';
                return;
            }
            if (form && (state.version !== currentVersion || state.title !== lastTitle || (allowed&&!state.canSubmit&&!isLocal))) {
                if (draft()) stale = true;
                else {
                    version.value = String(state.version);
                    stale = false;
                }
            }
            decisionNeeded=state.decisionNeedsOptions===true;
            if(state.round){const p=state.round.players.find(p=>p.seat===state.round.next),name=document.getElementById('round-current-name'),label=document.getElementById('round-turn-label');if(name&&p&&name.textContent!==p.name+' ist dran')name.textContent=p.name+' ist dran';const skipSeat=document.getElementById('skip-seat'),skipTurn=document.getElementById('skip-turn');if(skipSeat)skipSeat.value=String(state.round.next);if(skipTurn)skipTurn.value=String(state.round.turns);const skipRevision=document.getElementById('skip-revision');if(skipRevision)skipRevision.value=String(state.round.skipRevision);if(label)label.textContent='Zug '+Math.min(state.round.turns+1,state.round.goal??Infinity)+(state.round.goal?' von '+state.round.goal:'');}
            currentVersion = state.version;
            lastTitle = state.title;
            currentStatus = state.status;
            allowed = state.canSubmit;
            waiting = state.waiting;
            if(title.textContent!==state.title)title.textContent = state.title;
            const nextClue=state.status === 'completed' ? 'Die Geschichte ist abgeschlossen.' : state.last ?? 'Noch kein Satz. Hier beginnt eure Geschichte.';
            if(last.textContent!==nextClue){last.textContent=nextClue;if(state.canSubmit)window.GGArt?.play(last.closest('.clue-paper'),'unfold');}
            const phaseText=({ongoing:'Im Spiel', locked:'Pausiert', completed:'Abgeschlossen'})[state.status] ?? '';
            if(status.textContent!==phaseText)status.textContent=phaseText;
            if(status.dataset.status!==state.status)status.dataset.status = state.status;
            if(connection.textContent!=='Live verbunden. ')connection.textContent='Live verbunden. ';
            updateForm();
            if(justReady&&document.visibilityState==='visible'&&!draft()){const cue=document.getElementById('turn-status');window.GGArt?.play(cue,'arrive');}
            if(state.canSubmit)document.dispatchEvent(new CustomEvent('game-prompt',{detail:state.prompt??null}));
            else document.dispatchEvent(new CustomEvent('game-prompt',{detail:null}));
        } catch {
            failures=Math.min(4,failures+1);
            if(connection.textContent!=='Verbindung unterbrochen. Dein Entwurf bleibt erhalten; erneuter Versuch folgt. ')connection.textContent = 'Verbindung unterbrochen. Dein Entwurf bleibt erhalten; erneuter Versuch folgt. ';
        } finally {
            polling = false;
        }
    }
    if (isLocal) window.addEventListener('pagehide',()=>{ editor?.clear();inputs.forEach(input=>{input.value='';});['decision_a','decision_b'].forEach(name=>{if(form?.elements[name])form.elements[name].value='';});last.textContent='';document.getElementById('game-prompt')?.replaceChildren(); });
    updateForm();
    poll();
    let pollTimer;
    const schedule=()=>{clearTimeout(pollTimer);if(document.hidden||transitionPending||authLost||!navigator.onLine)return;pollTimer=setTimeout(async()=>{await poll();schedule();},failures?Math.min(30000,3000*2**failures):(allowed?6000:3000));};
    schedule();
    window.addEventListener('online',()=>{updateForm();poll();schedule();});
    window.addEventListener('offline',()=>{clearTimeout(pollTimer);connection.textContent='Verbindung unterbrochen. Dein Entwurf bleibt erhalten.';updateForm();});
    document.addEventListener('visibilitychange',()=>{if(!document.hidden)poll();schedule();});
}


// Progressive enhancement: never hide basic forms when JavaScript is unavailable.
document.querySelectorAll('input[type="password"]').forEach(input => {
    const wrap = document.createElement('div');
    wrap.className = 'password-wrap';
    input.before(wrap);
    wrap.append(input);
    const toggle = document.createElement('button');
    toggle.type = 'button';
    toggle.className = 'password-toggle';
    toggle.textContent = 'Anzeigen';
    toggle.setAttribute('aria-controls', input.id);
    toggle.setAttribute('aria-pressed', 'false');
    toggle.setAttribute('aria-label', (input.labels?.[0]?.textContent || 'Passwort') + ' anzeigen');
    toggle.addEventListener('click', () => {
        const show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        toggle.textContent = show ? 'Verbergen' : 'Anzeigen';
        toggle.setAttribute('aria-pressed', String(show));
        toggle.setAttribute('aria-label', (input.labels?.[0]?.textContent || 'Passwort') + (show ? ' verbergen' : ' anzeigen'));
    });
    wrap.append(toggle);
});
const createForm = document.querySelector('.create-form');
if (createForm?.elements.participation_password && createForm?.elements.admin_password) {
    const a = createForm.elements.participation_password;
    const b = createForm.elements.admin_password;
    const warning = document.getElementById('password-match');
    const check = () => {
        const same = a.value !== '' && a.value === b.value;
        warning.hidden = !same;
        b.setCustomValidity(same ? 'Wähle zwei unterschiedliche Passwörter.' : '');
    };
    a.addEventListener('input', check);
    b.addEventListener('input', check);
    check();
}

document.querySelectorAll('[data-copy-link]').forEach(button => {
    const share=button.hasAttribute('data-share-invite');
    button.hidden = false;
    const feedback = button.parentElement.querySelector('.copy-feedback') ||
        button.parentElement.parentElement.querySelector('.copy-feedback');
    const setMessage=text=>{if(feedback)feedback.textContent=text;};
    const fallback=url=>{
        const details=button.closest('.invite-panel')?.querySelector('.invite-details');
        if(details){details.open=true;const input=details.querySelector('input');input.focus();input.select();}
        setMessage('Einladungslink: '+url);
    };
    button.addEventListener('click', async () => {
        const url=new URL(button.dataset.copyLink,location.href).href;
        if(share&&typeof navigator.share==='function'){
            try{await navigator.share({title:'Gemeinsame Geschichte',text:'Spiel mit uns!',url});return;}
            catch(e){if(e.name==='AbortError')return;}
        }
        try {
            await navigator.clipboard.writeText(url);
            setMessage('Einladungslink kopiert.');
        } catch {fallback(url);}
    });
});
const filter = document.getElementById('story-filter');
if (filter) {
    const cards = Array.from(document.querySelectorAll('.story-card'));
    const search = document.getElementById('story-search');
    const status = document.getElementById('status-filter');
    const count = document.getElementById('filter-count');
    const empty = document.getElementById('no-results');
    filter.hidden = cards.length < 4;
    function apply() {
        const query = search.value.trim().toLocaleLowerCase('de');
        let visible = 0;
        cards.forEach(card => {
            const match = (!status || !status.value || card.dataset.storyStatus === status.value) &&
                card.querySelector('h3').textContent.toLocaleLowerCase('de').includes(query);
            card.hidden = !match;
            if (match) visible++;
        });
        count.textContent = visible + ' von ' + cards.length + ' Geschichten';
        empty.hidden = visible !== 0;
    }
    search.addEventListener('input', apply);
    status?.addEventListener('change', apply);
    apply();
}
const adminStatus = document.getElementById('status');
const finishWarning = document.getElementById('finish-warning');
if (adminStatus && finishWarning) {
    const initiallyComplete = adminStatus.value === 'completed';
    const update = () => { finishWarning.hidden = initiallyComplete || adminStatus.value !== 'completed'; };
    adminStatus.addEventListener('change', update);
    update();
}


const cover=document.getElementById('reading-cover-image'), upgrade=document.getElementById('cover-upgrade');
if(cover){
    const fallback=()=>{if(!cover.src.endsWith('&fallback=1'))cover.src=cover.dataset.fallback;};
    cover.addEventListener('error',fallback);
    if(cover.complete&&!cover.naturalWidth)fallback();
}
if(cover&&upgrade){
    (async()=>{try{
        const r=await fetch(upgrade.dataset.url,{method:'POST',credentials:'same-origin',body:new URLSearchParams({action:'cover_refresh',csrf:upgrade.dataset.csrf})});
        if(!r.ok){const status=document.getElementById('cover-status');if(status)status.textContent='Pixabay derzeit nicht verfügbar. Das lokale Cover bleibt.';return;}const data=await r.json();if(!data.available){const status=document.getElementById('cover-status');if(status)status.textContent='Noch kein Pixabay-Cover verfügbar. Das lokale Cover bleibt.';return;}
        const candidate=new Image();candidate.onload=()=>{if(document.getElementById('finale-preferences')?.dataset.currentCover==='0')return;cover.src=candidate.src;const status=document.getElementById('cover-status');if(status)status.hidden=true;const credit=document.getElementById('cover-credit');credit.textContent='Pixabay-Illustration';if(data.source){const link=document.createElement('a');link.href=data.source;link.rel='noopener noreferrer';link.textContent='Bildquelle: Pixabay';credit.replaceChildren(link);}};
        candidate.onerror=()=>{const status=document.getElementById('cover-status');if(status)status.textContent='Lokales Cover bleibt aktiv.';};candidate.src=upgrade.dataset.url+'&view=image&pixabay=1&refresh='+Date.now();
    }catch{}})();
}
const integrations=document.getElementById('integration-tests');
if(integrations){
    const audio=document.getElementById('test-audio'),status=document.getElementById('integration-status');let url=null;
    const buttons=Array.from(integrations.querySelectorAll('[data-integration-test]'));
    buttons.forEach(button=>button.addEventListener('click',async()=>{
        buttons.forEach(b=>b.disabled=true);status.textContent='Verbindung wird geprüft …';
        try{
            const r=await fetch('setup.php',{method:'POST',credentials:'same-origin',body:new URLSearchParams({csrf:integrations.dataset.csrf,action:button.dataset.integrationTest})});
            if(!r.ok){const message=await r.text();throw Error(message.length<400?message:'Test fehlgeschlagen (HTTP '+r.status+').');}
            if(r.headers.get('Content-Type')?.startsWith('audio/')){
                if(url)URL.revokeObjectURL(url);url=URL.createObjectURL(await r.blob());audio.src=url;audio.hidden=false;status.textContent='ElevenLabs liefert Audio · '+(r.headers.get('X-Narration-Model')||'kompatibles Modell')+' · Voice-ID '+(r.headers.get('X-Narration-Voice')||'konfiguriert');await audio.play().catch(()=>{});
            }else status.textContent=await r.text();
        }catch(e){status.textContent=e.message;}finally{buttons.forEach(b=>b.disabled=false);}
    }));
    window.addEventListener('pagehide',()=>{if(url)URL.revokeObjectURL(url);});
}

const modeOptions = document.querySelectorAll('input[name="play_mode"]');
const localCountField = document.getElementById('local-count-field');
if (localCountField && modeOptions.length && !document.querySelector('.quick-create')) {
    const updateMode = () => { const local=document.querySelector('input[name="play_mode"][value="local"]').checked;localCountField.hidden=!local;const count=localCountField.querySelector('input');count.disabled=!local; };
    modeOptions.forEach(input=>input.addEventListener('change',updateMode)); updateMode();
}
document.querySelectorAll('[data-confirm]').forEach(button=>button.addEventListener('click',event=>{if(!window.confirm(button.dataset.confirm))event.preventDefault();}));

const titleRound=document.getElementById('title-round');
if(titleRound){
    let checking=false;
    setInterval(async()=>{if(checking||document.hidden||!navigator.onLine)return;checking=true;try{
        const r=await fetch(titleRound.dataset.stateUrl,{cache:'no-store',credentials:'same-origin',signal:AbortSignal.timeout(8000)});
        if(!r.ok)return;
        const state=await r.json();
        if(state.status==='completed'){location.reload();return;}
        const meter=document.getElementById('studio-title-meter'),label=document.getElementById('studio-title-count'),p=state.titleProgress;
        if(meter&&label&&p&&Number.isInteger(p.total)&&Number.isInteger(p.submitted)&&p.total>=0&&p.submitted>=0&&p.submitted<=p.total){
            meter.max=Math.max(1,p.total);meter.value=p.submitted;
            const text=p.submitted+' von '+p.total+' Titeln abgegeben';
            if(label.textContent!==text)label.textContent=text;
        }
    }catch{}finally{checking=false;}},3000);
    window.addEventListener('pageshow',e=>{if(e.persisted)location.reload();});
}

const creator=document.getElementById('create-story-form');
if(creator){
    const summary=()=>{
        const e=creator.elements;
        document.getElementById('preview-game').textContent=creator.querySelector('input[name="game_mode"]:checked')?.dataset.gameLabel||'Stille Post';
        const q=document.getElementById('quick-summary');if(q)q.textContent=e.sentences_per_turn.value+' Sätze pro Zug · '+e.rounds.value+' Durchläufe';
    };
    creator.addEventListener('input',summary);creator.addEventListener('change',summary);summary();
    creator.addEventListener('submit',()=>{const button=document.getElementById('create-submit');button.disabled=true;button.textContent='Geschichte wird erstellt …';});
    window.addEventListener('pageshow',()=>{const button=document.getElementById('create-submit');button.disabled=false;button.textContent='Losspielen →';summary();});
}


// Progressive enhancement: accessible numeric stepper and reading controls.
document.querySelectorAll('.numeric-control').forEach(group=>{
    const input=group.querySelector('input'),buttons=Array.from(group.querySelectorAll('button[data-step]'));
    const sync=()=>buttons.forEach(b=>{b.disabled=Number(b.dataset.step)<0?Number(input.value)<=Number(input.min):Number(input.value)>=Number(input.max);});
    buttons.forEach(b=>{b.hidden=false;b.addEventListener('click',()=>{
        const delta=Number(b.dataset.step),next=Math.max(Number(input.min),Math.min(Number(input.max),(Number(input.value)||Number(input.min))+delta));
        input.value=String(next);input.dispatchEvent(new Event('input',{bubbles:true}));sync();
    });});input.addEventListener('input',sync);sync();
});
const readingBook=document.getElementById('reading-book');
const readingProgress=document.getElementById('reading-progress');
if(readingBook&&readingProgress){
    const choices=Array.from(document.querySelectorAll('[data-reading-size]'));
    const setSize=value=>{
        readingBook.dataset.readingSize=value;
        choices.forEach(button=>button.setAttribute('aria-pressed',String(button.dataset.readingSize===value)));
    };
    let saved=window.GGPreferences?.get('reading')==='large'?'large':'normal';
    setSize(saved);
    choices.forEach(button=>{button.hidden=false;button.addEventListener('click',()=>{
        setSize(button.dataset.readingSize);window.GGPreferences?.set('reading',button.dataset.readingSize);
    });});
    document.addEventListener('gg-preferences-change',()=>{if(!window.GGPreferences?.allowed())setSize('normal');});
    readingProgress.hidden=false;
    if(!document.getElementById('story-studio')){
    let scheduled=false;
    const update=()=>{scheduled=false;const rect=readingBook.getBoundingClientRect();const distance=Math.max(1,rect.height-window.innerHeight*.65);readingProgress.value=Math.max(0,Math.min(100,(window.innerHeight*.25-rect.top)/distance*100));};
    const requestUpdate=()=>{if(!scheduled){scheduled=true;requestAnimationFrame(update);}};
    window.addEventListener('scroll',requestUpdate,{passive:true});window.addEventListener('resize',requestUpdate,{passive:true});
    if('ResizeObserver' in window)new ResizeObserver(requestUpdate).observe(readingBook);
    update();
    }
}
const chapterNav=document.querySelector('.chapter-nav');
if(chapterNav&&'IntersectionObserver' in window){
    const links=Array.from(chapterNav.querySelectorAll('a'));
    const observer=new IntersectionObserver(entries=>{
        const current=entries.filter(e=>e.isIntersecting).sort((a,b)=>a.boundingClientRect.top-b.boundingClientRect.top)[0];
        if(current)links.forEach(link=>{if(link.hash==='#'+current.target.id)link.setAttribute('aria-current','location');else link.removeAttribute('aria-current');});
    },{rootMargin:'-10% 0px -65% 0px',threshold:0});
    document.querySelectorAll('.creation-step').forEach(section=>observer.observe(section));
}

/* Native details remain usable without JavaScript; keep only one hint open. */
document.addEventListener('toggle',event=>{const tip=event.target;if(tip.matches?.('.info-tip[open]'))document.querySelectorAll('.info-tip[open]').forEach(other=>{if(other!==tip)other.open=false;});},true);
document.addEventListener('click',event=>{document.querySelectorAll('.info-tip[open]').forEach(tip=>{if(!tip.contains(event.target))tip.open=false;});});
document.addEventListener('keydown',event=>{if(event.key!=='Escape')return;const tip=document.querySelector('.info-tip[open]');if(tip){tip.open=false;tip.querySelector('summary').focus();event.stopPropagation();}});
