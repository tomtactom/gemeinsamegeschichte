'use strict';

// Keep the same deliberately conservative sentence rule as PHP.
function validTurnSentence(value) {
    const text = value.replace(/\s+/gu, ' ').trim();
    const match = text.match(/^(.+?)[.!?…]+["»”’)\x27\]]*$/u);
    if (!match || Array.from(text).length > 300 || !/[\p{L}\p{N}]/u.test(match[1])) return false;
    const body = match[1].replace(/(?<=\d)\.(?=\d)|\b(?:Dr|Prof|bzw|ca|usw|z|B|d|h|u|a)\.(?=\s|$)/gu, '');
    return !/[.!?…]/u.test(body);
}

const live = document.getElementById('live-story');
const form = document.getElementById('turn-form');
if (live) {
    const last = document.getElementById('last-sentence');
    const title = document.getElementById('story-title');
    const status = document.getElementById('story-status');
    const connection = document.getElementById('connection-status');
    const version = form?.elements.version;
    const fields = document.getElementById('turn-fields');
    const inputs = form ? [form.elements.sentence, form.elements.sentence2] : [];
    const submit = document.getElementById('turn-submit');
    const progress = document.getElementById('turn-progress');
    const turnStatus = document.getElementById('turn-status');
    const conflict = document.getElementById('turn-conflict');
    const accept = document.getElementById('accept-context');
    const reload = document.getElementById('turn-reload');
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
            return ok;
        });
        const progressText = valid.filter(Boolean).length + ' von 2 Sätzen fertig';
        if (progress.textContent !== progressText) progress.textContent = progressText;
        fields.disabled = sending || !allowed;
        submit.disabled = sending || !allowed || stale || !valid.every(Boolean);
        conflict.hidden = !stale;
        accept.hidden = !stale || !allowed || sending;
        reload.hidden = !authLost && currentStatus !== 'completed';
        const message = authLost ? 'Deine Anmeldung ist abgelaufen. Öffne die Geschichte erneut.' :
            currentStatus === 'completed' ? 'Die Geschichte ist fertig. Du kannst sie jetzt lesen.' :
            currentStatus === 'locked' ? 'Die Geschichte ist pausiert.' :
            waiting ? 'Eine andere Person ist jetzt an der Reihe.' :
            sending ? 'Deine Sätze werden gespeichert …' : stale ? 'Ein neuer Hinweis ist verfügbar.' :
            allowed ? 'Du bist dran. Schreibe zwei Sätze.' : 'Zum Schreiben erneut anmelden.';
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
        sending = true;
        submit.disabled = true;
        turnStatus.textContent = 'Deine Sätze werden gespeichert …';
    });
    window.addEventListener('pageshow', event => {
        if (event.persisted) {
            sending = false;
            updateForm();
            poll();
        }
    });
    async function poll() {
        if (polling || sending || authLost || document.hidden) return;
        polling = true;
        try {
            const response = await fetch(live.dataset.stateUrl, {cache:'no-store', credentials:'same-origin'});
            if (response.status === 403) {
                authLost = true;
                allowed = false;
                updateForm();
                connection.firstChild.textContent = 'Anmeldung abgelaufen. ';
                return;
            }
            if (!response.ok) throw new Error('state');
            const state = await response.json();
            if (sending) return;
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
            status.textContent = ({ongoing:'Laufend', locked:'Gesperrt', completed:'Abgeschlossen'})[state.status] ?? '';
            connection.firstChild.textContent = state.status === 'completed' ? 'Die ganze Geschichte ist jetzt verfügbar. ' : 'Live verbunden. ';
            updateForm();
        } catch {
            connection.firstChild.textContent = 'Verbindung unterbrochen. Dein Entwurf bleibt erhalten; erneuter Versuch folgt. ';
        } finally {
            polling = false;
        }
    }
    updateForm();
    poll();
    setInterval(poll, 3000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) poll(); });
}
