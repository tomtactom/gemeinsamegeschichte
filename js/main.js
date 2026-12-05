'use strict';

// Keep the same deliberately conservative sentence rule as PHP.
function validTurnSentence(value) {
    const text = value.replace(/\s+/gu,' ').trim();
    if (Array.from(text).length > 300 || !/[\p{L}\p{N}]/u.test(text)) return false;
    const outside = text.replace(/„[^“]*“|“[^”]*”|»[^«]*«|«[^»]*»|"[^"]*"|‚[^‘]*‘/gu,'Q');
    if (/[„“”»«"‚‘]/u.test(outside)) return false;
    const match = outside.match(/^(.+)\.$/u);
    if (!match) return outside === 'Q' && /\.[“”«»"‘]$/u.test(text);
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
    const steps = form ? Array.from(form.querySelectorAll('.progress-track span')) : [];
    const submit = document.getElementById('turn-submit');
    const progress = document.getElementById('turn-progress');
    const turnStatus = document.getElementById('turn-status');
    const conflict = document.getElementById('turn-conflict');
    const accept = document.getElementById('accept-context');
    const reload = document.getElementById('turn-reload');
    const isLocal = live.dataset.local === '1';
    let currentVersion = Number(live.dataset.version);
    let allowed = !!fields && !fields.disabled;
    let stale = false, sending = false, polling = false, authLost = false;
    let currentStatus = live.dataset.status;
    let lastTitle = title.textContent;
    let waiting = !!fields && fields.disabled && currentStatus === 'ongoing';
    const draft = () => inputs.some(input => input.value.trim() !== '');
    function updateForm() {
        if (!form) return;
        const valid = inputs.map((input, i) => {
            const ok = validTurnSentence(input.value);
            const feedback = document.getElementById(input.id + '-feedback');
            const count = Array.from(input.value).length;
            feedback.textContent = count + '/300 Zeichen' + (ok ? ' · Satz fertig' : input.value.trim() ? ' · Ein vollständiger Satz mit Satzzeichen' : '');
            feedback.dataset.ready = String(ok);
            input.dataset.ready = String(ok);
            steps[i].classList.toggle('ready', ok);
            return ok;
        });
        const progressText = valid.filter(Boolean).length + ' von ' + inputs.length + ' Sätzen fertig';
        if (progress.textContent !== progressText) progress.textContent = progressText;
        fields.disabled = sending || !allowed;
        // A waiting player sees a focused waiting view, unless a draft needs to remain visible.
        fields.hidden = !allowed && !draft();
        progressWrap.hidden = fields.hidden;
        waitingPanel.hidden = !waiting || currentStatus !== 'ongoing';
        submit.disabled = sending || !allowed || stale || !valid.every(Boolean);
        conflict.hidden = !stale;
        accept.hidden = !stale || !allowed || sending;
        reload.hidden = !authLost && currentStatus !== 'completed';
        const message = authLost ? 'Deine Anmeldung ist abgelaufen. Öffne die Geschichte erneut.' :
            currentStatus === 'completed' ? 'Die Geschichte ist fertig. Du kannst sie jetzt lesen.' :
            currentStatus === 'locked' ? 'Die Geschichte ist pausiert.' :
            waiting ? 'Eine andere Person ist jetzt an der Reihe.' :
            sending ? 'Deine Sätze werden gespeichert …' : stale ? 'Ein neuer Hinweis ist verfügbar.' :
            allowed ? 'Du bist dran. Schreibe deinen Zug.' : 'Zum Schreiben erneut anmelden.';
        if (turnStatus.textContent !== message) turnStatus.textContent = message;
    }
    inputs.forEach(input => input.addEventListener('input', updateForm));
    accept?.addEventListener('click', () => {
        version.value = String(currentVersion);
        stale = false;
        updateForm();
        inputs[0].focus();
    });
    form?.addEventListener('submit', event => {
        if (sending || !allowed || stale || !inputs.every(input => validTurnSentence(input.value))) {
            event.preventDefault();
            updateForm();
            return;
        }
        // Keep successful form controls enabled until the browser serializes them.
        if (form.elements.finish?.checked && !window.confirm('Schreiben endgültig beenden und die verdeckte Titelrunde starten?')) {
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
        if (polling || sending || authLost || document.hidden) return;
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
            if (state.status === 'titles' || (isLocal && (state.handoff || state.version !== currentVersion || state.status === 'completed'))) {
                last.textContent = '';
                if (form) { inputs.forEach(input=>{input.value='';}); fields.disabled=true; form.hidden=true; }
                location.reload(); return;
            }
            if (form && state.size !== inputs.length && state.status !== 'completed') {
                allowed = false; authLost = true;
                updateForm();
                turnStatus.textContent = 'Die Satzanzahl wurde geändert. Kopiere bei Bedarf deinen Entwurf und aktualisiere die Seite.';
                return;
            }
            if (form && (state.version !== currentVersion || state.title !== lastTitle)) {
                if (draft()) stale = true;
                else {
                    version.value = String(state.version);
                    stale = false;
                }
            }
            currentVersion = state.version;
            lastTitle = state.title;
            currentStatus = state.status;
            allowed = state.canSubmit;
            waiting = state.waiting;
            title.textContent = state.title;
            last.textContent = state.status === 'completed' ? 'Die Geschichte ist abgeschlossen.' :
                state.last ?? 'Noch kein Satz. Hier beginnt eure Geschichte.';
            status.textContent = ({ongoing:'Laufend', locked:'Pausiert', completed:'Abgeschlossen'})[state.status] ?? '';
            status.dataset.status = state.status;
            connection.textContent = state.status === 'completed' ? 'Die ganze Geschichte ist jetzt verfügbar. ' : 'Live verbunden. ';
            updateForm();
        } catch {
            connection.textContent = 'Verbindung unterbrochen. Dein Entwurf bleibt erhalten; erneuter Versuch folgt. ';
        } finally {
            polling = false;
        }
    }
    if (isLocal) window.addEventListener('pagehide',()=>{ if (sending) { inputs.forEach(input=>{input.value='';}); last.textContent=''; } });
    updateForm();
    poll();
    setInterval(poll, 3000);
    window.addEventListener('online', poll);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) poll(); });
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
if (createForm) {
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
    if (!navigator.clipboard?.writeText) return;
    button.hidden = false;
    const feedback = button.parentElement.querySelector('.copy-feedback') ||
        button.parentElement.parentElement.querySelector('.copy-feedback');
    button.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(new URL(button.dataset.copyLink, location.href).href);
            feedback.textContent = 'Einladungslink kopiert.';
        } catch {
            feedback.textContent = 'Kopieren nicht verfügbar. Öffne die Schreibseite und kopiere ihre Adresse.';
        }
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
            const match = (!status.value || card.dataset.storyStatus === status.value) &&
                card.querySelector('h3').textContent.toLocaleLowerCase('de').includes(query);
            card.hidden = !match;
            if (match) visible++;
        });
        count.textContent = visible + ' von ' + cards.length + ' Geschichten';
        empty.hidden = visible !== 0;
    }
    search.addEventListener('input', apply);
    status.addEventListener('change', apply);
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

const player = document.getElementById('speech-player');
if (player) {
    const start = document.getElementById('speech-start'), stop = document.getElementById('speech-stop');
    const audio = document.getElementById('speech-audio'), status = document.getElementById('speech-status');
    let index = 0, active = false, generation = 0, url = null, controller;
    const clear = () => { audio.pause(); audio.removeAttribute('src'); audio.load(); if (url) URL.revokeObjectURL(url); url=null; };
    const reset = () => { generation++; active=false; controller?.abort(); clear(); start.disabled=false; stop.hidden=true; };
    async function playPart() {
        const run = generation;
        if (!active) return;
        if (index >= Number(player.dataset.parts)) { reset(); status.textContent='Geschichte vollständig vorgelesen.'; return; }
        status.textContent='Audioabschnitt '+(index+1)+' von '+player.dataset.parts+' wird erstellt …';
        controller = new AbortController();
        try {
            const response = await fetch(player.dataset.url,{method:'POST',credentials:'same-origin',signal:controller.signal,body:new URLSearchParams({action:'speech',csrf:document.getElementById('speech-csrf').value,part:String(index)})});
            if (!response.ok) throw Error('speech');
            const blob=await response.blob();
            if (!active || generation!==run) return;
            clear(); url=URL.createObjectURL(blob); audio.src=url; audio.hidden=false;
            status.textContent='Abschnitt '+(index+1)+' von '+player.dataset.parts;
            try { await audio.play(); } catch { status.textContent+=' · Wiedergabe im Audioplayer starten.'; }
        } catch { if (generation===run) { reset(); status.textContent='Sprachdienst momentan nicht verfügbar. Du kannst die Geschichte weiter lesen.'; } }
    }
    start.hidden=false;
    start.addEventListener('click',()=>{ if(active)return; index=0;active=true;generation++;start.disabled=true;stop.hidden=false;playPart(); });
    stop.addEventListener('click',()=>{reset();status.textContent='Wiedergabe beendet.';});
    audio.addEventListener('ended',()=>{if(active){index++;playPart();}});
    window.addEventListener('pagehide',reset);
}

const modeOptions = document.querySelectorAll('input[name="play_mode"]');
const localCountField = document.getElementById('local-count-field');
if (localCountField && modeOptions.length) {
    const updateMode = () => { localCountField.hidden = !document.querySelector('input[name="play_mode"][value="local"]').checked; };
    modeOptions.forEach(input=>input.addEventListener('change',updateMode)); updateMode();
}
document.querySelectorAll('[data-confirm]').forEach(button=>button.addEventListener('click',event=>{if(!window.confirm(button.dataset.confirm))event.preventDefault();}));

const titleRound=document.getElementById('title-round');
if(titleRound){
    let checking=false;
    setInterval(async()=>{if(checking||document.hidden)return;checking=true;try{
        const r=await fetch(titleRound.dataset.stateUrl,{cache:'no-store',credentials:'same-origin',signal:AbortSignal.timeout(8000)});
        if(r.ok&&(await r.json()).status==='completed')location.reload();
    }catch{}finally{checking=false;}},3000);
    window.addEventListener('pageshow',e=>{if(e.persisted)location.reload();});
}
const browserSpeech=document.getElementById('browser-speech');
const browserStop=document.getElementById('browser-stop');
if(browserSpeech && 'speechSynthesis' in window){
    browserSpeech.hidden=false;browserSpeech.addEventListener('click',()=>{
        speechSynthesis.cancel();browserStop.hidden=false;
        const voice=browserSpeech.dataset.private==='1' ? speechSynthesis.getVoices().find(v=>v.localService&&v.lang.toLowerCase().startsWith('de')) : null;
        if(browserSpeech.dataset.private==='1'&&!voice){browserStop.hidden=true;window.alert('Auf diesem Gerät ist keine lokale deutsche Stimme verfügbar.');return;}
        const paragraphs=document.querySelectorAll('#reading-text p');let n=0;
        const next=()=>{if(n>=paragraphs.length){browserStop.hidden=true;return;}const utterance=new SpeechSynthesisUtterance(paragraphs[n++].textContent);utterance.lang='de-DE';if(voice)utterance.voice=voice;utterance.onend=next;utterance.onerror=()=>{browserStop.hidden=true;};speechSynthesis.speak(utterance);};next();
    });browserStop.addEventListener('click',()=>{speechSynthesis.cancel();browserStop.hidden=true;});window.addEventListener('pagehide',()=>speechSynthesis.cancel());
}
