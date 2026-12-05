<?php
declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';
$id = story_id();
$story = story_snapshot($conn, $id);
accept_story_link($story);
$error = '';
$size = (int)$story['sentences_per_turn'];
$drafts = []; $finish = false;
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['view'] ?? '') === 'state') {
    if (!can_read($story)) {
        fail(403, 'Anmeldung erforderlich.');
    }
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(turn_state($story), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['view'] ?? '') === 'image') {
    if ($story['is_private'] || !$story['use_pixabay'] || $story['status'] !== 'completed') fail(404,'Bild nicht verfügbar.');
    $image = $conn->execute_query('SELECT mime,image FROM story_images WHERE story_id=?',[$id])->fetch_assoc();
    if (!$image || !in_array($image['mime'],['image/jpeg','image/png','image/webp'],true)) fail(404,'Bild nicht verfügbar.');
    header('Content-Type: '.$image['mime']); echo $image['image']; exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['view'] ?? '') === 'text') {
    if (!can_read($story) || $story['status'] !== 'completed') fail(403,'Geschichte noch nicht verfügbar.');
    header('Content-Type: text/plain; charset=UTF-8');
    header('Content-Disposition: attachment; filename="geschichte-'.$id.'.txt"');
    echo $story['title']."\n\n".implode("\n",story_text_parts($conn,$id)); exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = input('action');
    if ($action === 'speech') {
        if ($story['status'] !== 'completed' || $story['is_private'] || !can_write($story) || (no_participation_password($story) && !authorized($story,'admin') && !local_device_matches($story)) || !speech_enabled()) fail(403,'Vorlesen nicht verfügbar.');
        $part = filter_var(input('part'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]);
        $parts = story_text_parts($conn,$id);
        if ($part === false || !isset($parts[$part])) fail(400,'Ungültiger Audioabschnitt.');
        rate_limit($conn,'speech-global',30,3600);
        rate_limit($conn,'speech:'.$id,20,3600);
        $key = service_setting('STORY_ELEVENLABS_KEY');
        if (preg_match('/[\r\n]/',$key)) fail(503,'Sprachdienst nicht verfügbar.');
        $voice = service_setting('STORY_ELEVENLABS_VOICE','JBFqnCBsd6RMkjVDRZzb');
        session_write_close();
        $ch = curl_init('https://api.elevenlabs.io/v1/text-to-speech/'.rawurlencode($voice).'?output_format=mp3_44100_128');
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>45,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS_STR=>'https',CURLOPT_POST=>true,CURLOPT_HTTPHEADER=>['xi-api-key: '.$key,'Content-Type: application/json','Accept: audio/mpeg'],CURLOPT_POSTFIELDS=>json_encode(['text'=>$parts[$part],'model_id'=>'eleven_multilingual_v2'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
        $audio=curl_exec($ch); $code=curl_getinfo($ch,CURLINFO_RESPONSE_CODE); $type=curl_getinfo($ch,CURLINFO_CONTENT_TYPE);
        if ($code!==200 || !is_string($audio) || !str_starts_with((string)$type,'audio/') || strlen($audio)>25000000) fail(502,'Vorlesen derzeit nicht verfügbar. Die Geschichte bleibt lesbar.');
        header('Content-Type: audio/mpeg'); echo $audio; exit;
    } elseif ($action === 'login') {
        if (login($conn, $story, 'participation', input('password'))) {
            redirect(story_url($id));
        }
        $error = 'Teilnahme-Passwort nicht korrekt.';
    } elseif ($action === 'logout') {
        unset($_SESSION['grants']['participation'][$id],$_SESSION['local_ready'][$id]);
        session_regenerate_id(true);
        redirect(story_url($id));
    } elseif ($action === 'ready') {
        if (!local_mode($story) || !can_write($story)) fail(403,'Zugang erforderlich.');
        $conn->begin_transaction();
        try {
            $locked=find_story($conn,$id,true);
            if (!local_mode($locked) || !can_write($locked) ||
                ($locked['local_device'] !== null && !local_device_matches($locked))) {
                $conn->rollback(); fail(409,'Diese Geschichte wird an einem anderen gemeinsamen Gerät gespielt.');
            }
            if ($locked['status'] === 'locked') { $conn->rollback(); fail(409,'Die Geschichte ist pausiert.'); }
            $last=$conn->execute_query('SELECT id FROM sentences WHERE story_id=? ORDER BY id DESC LIMIT 1',[$id])->fetch_assoc();
            $conn->execute_query('UPDATE stories SET local_device=? WHERE id=?',[writer_key(),$id]);
            $conn->commit();
            $_SESSION['local_ready'][$id]=(int)($last['id'] ?? 0);
        } catch(Throwable $e) { $conn->rollback(); throw $e; }
        redirect(story_url($id));
    } elseif ($action === 'suggest') {
        $suggestWriter=writer_key();
        if (local_mode($story)) {
            $seat=filter_var(input('seat'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>(int)$story['local_count']]]);
            if ($seat===false || !local_device_matches($story)) fail(403,'Gemeinsames Gerät erforderlich.');
            $suggestWriter=local_seat_writer($story,$seat);
        }
        if (!can_write($story) || $story['status'] !== 'completed' || !has_written($conn,$id,$suggestWriter)) fail(403,'Nur Mitwirkende können Titel vorschlagen.');
        rate_limit($conn, 'suggest:' . $id, 30);
        $suggestion = trim(input('suggestion'));
        if (!valid_title($suggestion)) { $error='Gib einen Titel mit 1 bis 255 Zeichen ein.'; }
        else {
            $conn->execute_query('INSERT INTO title_suggestions (story_id,writer,title) VALUES (?,?,?) ON DUPLICATE KEY UPDATE title=VALUES(title)', [$id,$suggestWriter,$suggestion]);
            redirect(story_url($id),'Deine Titelperspektive wurde gespeichert.');
        }
    } elseif ($action === 'add') {
        if (!can_write($story)) {
            fail(403, 'Teilnahme-Passwort erforderlich.');
        }
        rate_limit($conn, 'contribution:' . $id, 30);
        // Keep the first two field names compatible with existing clients.
        for ($i=1; $i<=20; $i++) {
            $name = $i===1 ? 'sentence' : 'sentence'.$i;
            if ($i <= $size || isset($_POST[$name])) $drafts[$i] = input($name);
        }
        $normalized = array_map('turn_sentence', $drafts);
        $finish = input('finish') === '1';
        $version = filter_var(input('version'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]);
        if (count($normalized) !== $size || in_array(null,$normalized,true) || $version === false) {
            http_response_code(422);
            $error = 'Schreibe in jedes Feld einen Satz mit abschließendem Punkt (je maximal 300 Zeichen).';
        } else {
            $conn->begin_transaction();
            try {
                $locked = find_story($conn, $id, true);
                $last = $conn->execute_query('SELECT id FROM sentences WHERE story_id = ? ORDER BY id DESC LIMIT 1', [$id])->fetch_assoc();
                $current = (int)($last['id'] ?? 0);
                if (!can_write($locked) || $locked['status'] !== 'ongoing') {
                    $error = 'Die Geschichte ist aktuell nicht beschreibbar.';
                } elseif ((int)$locked['sentences_per_turn'] !== $size || ($finish && !$locked['participant_finish'])) {
                    $error = 'Die Spielregeln haben sich geändert. Prüfe deinen Zug erneut.';
                } elseif (local_mode($locked) && !local_ready($locked,$current)) {
                    $error = 'Bestätige zuerst die Geräteübergabe.';
                } elseif (!local_mode($locked) && $locked['last_writer'] === writer_key()) {
                    $error = 'Jetzt ist eine andere Person an der Reihe.';
                } elseif ($version !== $current) {
                    $error = 'Inzwischen hat jemand weitergeschrieben. Dein Entwurf ist erhalten. Lies den neuen letzten Satz und passe deinen Beitrag bei Bedarf an.';
                }
                if ($error !== '') {
                    $conn->rollback();
                    http_response_code(409);
                } else {
                    $count = contribution_count($conn, $id);
                    $max = $locked['max_sentences'];
                    if ($max !== null && $count >= (int)$max) {
                        $conn->execute_query("UPDATE stories SET status = 'completed' WHERE id = ?", [$id]);
                        $conn->commit();
                        analyze_and_set_background($conn, $id);
                        redirect(story_url($id), 'Die Geschichte ist abgeschlossen.');
                    }
                    foreach ($normalized as $value) {
                        $conn->execute_query('INSERT INTO sentences (story_id,sentence) VALUES (?,?)', [$id,$value]);
                    }
                    $writer=contribution_writer($locked);
                    $conn->execute_query('INSERT IGNORE INTO story_writers (story_id,writer) VALUES (?,?)', [$id,$writer]);
                    $complete = $finish || ($max !== null && $count + $size >= (int)$max);
                    $next=local_mode($locked) ? ((int)$locked['local_next'] % (int)$locked['local_count'])+1 : 1;
                    $conn->execute_query('UPDATE stories SET last_writer=?, status=?, local_next=? WHERE id=?', [$writer,$complete?'completed':'ongoing',$next,$id]);
                    $conn->commit();
                    unset($_SESSION['local_ready'][$id]);
                    if ($complete) {
                        analyze_and_set_background($conn, $id);
                    }
                    redirect(story_url($id), $complete ? 'Dein Zug ist gespeichert. Die Geschichte ist abgeschlossen.' : 'Dein Zug ist gespeichert. Jetzt schreibt eine andere Person weiter.');
                }
            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }
        }
        $story = story_snapshot($conn, $id);
    } else {
        fail(400, 'Unbekannte Aktion.');
    }
}
$size = (int)$story['sentences_per_turn'];
$state = turn_state($story);
$read = $state['read'];
$write = can_write($story);
page_start($read ? $story['title'] : 'Private Geschichte');
?>
<div class="page-intro story-intro"><p class="eyebrow">Gemeinsames Schreiben</p><h1 id="story-title"><?= escape($read ? $story['title'] : 'Private Geschichte') ?></h1></div>
<?php error_notice($error); ?>
<?php if ($read): ?>
<p class="story-badge" id="story-status" data-status="<?= escape($story['status']) ?>"><?= escape(status_label($story['status'])) ?></p>
<p class="hint"><?= local_mode($story) ? 'An einem Gerät · '.(int)$story['local_count'].' Personen' : 'An mehreren Geräten' ?></p>
<?php if ($story['status'] === 'completed'): ?>
<article class="completed-story">
<?php if (!$story['is_private'] && $story['use_pixabay'] && ($image = story_image_source($conn,$id)) !== null): ?>
<img class="story-image" src="<?= escape(story_url($id).'&view=image') ?>" alt="" referrerpolicy="no-referrer">
<?php if (($source = safe_image_url($image['source_url'])) !== null): ?><p class="hint"><a href="<?= escape($source) ?>" rel="noopener noreferrer">Bildquelle: Pixabay</a></p><?php endif; ?>
<?php endif; ?>
<p class="eyebrow">Das Finale</p><h2>Die gemeinsame Geschichte</h2><p class="hint">Viele einzelne Ideen. Ein gemeinsamer Text.</p>
<?php $rows = $conn->execute_query('SELECT sentence FROM sentences WHERE story_id = ? ORDER BY id ASC', [$id]); ?>
<p><?php while ($row = $rows->fetch_assoc()): ?><?= escape($row['sentence']) ?> <?php endwhile; ?></p>
</article>
<section class="panel finale-options">
<h2>Eine Geschichte, viele Perspektiven</h2><p class="hint">Der ursprüngliche Titel bleibt erhalten. Mitwirkende können ihre eigene Interpretation ergänzen.</p>
<?php $titles = $conn->execute_query('SELECT title,writer FROM title_suggestions WHERE story_id=? ORDER BY title',[$id]); $own=''; $byWriter=[]; ?>
<div class="title-suggestions"><?php while ($entry=$titles->fetch_assoc()): $byWriter[$entry['writer']]=$entry['title']; if ($entry['writer']===writer_key()) $own=$entry['title']; ?><p><?= escape($entry['title']) ?></p><?php endwhile; ?></div>
<?php if ($write && local_mode($story) && local_device_matches($story)): ?>
<div class="local-titles"><?php for($seat=1;$seat<=(int)$story['local_count'];$seat++): $seatWriter=local_seat_writer($story,$seat); if (!has_written($conn,$id,$seatWriter)) continue; ?>
<form method="post" class="suggest-form" action="<?= escape(story_url($id)) ?>"><?php csrf_field(); ?><input type="hidden" name="action" value="suggest"><input type="hidden" name="seat" value="<?= $seat ?>"><label for="suggestion-<?= $seat ?>">Person <?= $seat ?> · eigener Titel</label><input id="suggestion-<?= $seat ?>" name="suggestion" maxlength="255" required value="<?= escape($byWriter[$seatWriter] ?? '') ?>"><button type="submit">Titel speichern</button></form>
<?php endfor; ?></div>
<?php elseif ($write && local_mode($story) && $story['local_device']===null): ?>
<form method="post" action="<?= escape(story_url($id)) ?>"><?php csrf_field(); ?><button name="action" value="ready" type="submit">Gemeinsames Gerät für Titelperspektiven verbinden</button></form>
<?php elseif ($write && !local_mode($story) && has_written($conn,$id)): ?>
<form method="post" class="suggest-form" action="<?= escape(story_url($id)) ?>"><?php csrf_field(); ?><input type="hidden" name="action" value="suggest"><label for="suggestion">Dein alternativer Titel</label><input id="suggestion" name="suggestion" maxlength="255" required value="<?= escape($own) ?>"><button type="submit">Titelperspektive speichern</button></form>
<?php endif; ?>
</section>
<section class="panel finale-options"><h2>Geschichte hören</h2>
<p><a href="<?= escape(story_url($id).'&view=text') ?>">Als Textdatei speichern</a> · <a href="https://elevenreader.io/" rel="noopener noreferrer">ElevenReader öffnen</a></p>
<?php if (!$story['is_private'] && $write && (!no_participation_password($story) || authorized($story,'admin') || local_device_matches($story)) && speech_enabled()): ?>
<p class="hint">Beim Start wird der öffentliche Geschichtentext zur Sprachsynthese an ElevenLabs übertragen. API-Kontingent kann verbraucht werden.</p>
<div id="speech-player" data-url="<?= escape(story_url($id)) ?>" data-parts="<?= count(story_text_parts($conn,$id)) ?>"><input type="hidden" id="speech-csrf" value="<?= escape($_SESSION['csrf']) ?>"><button id="speech-start" type="button" hidden>Vorlesen starten</button><button id="speech-stop" class="secondary" type="button" hidden>Stoppen</button><audio id="speech-audio" controls hidden></audio><p id="speech-status" role="status"></p></div>
<?php endif; ?>
</section>
<?php elseif (local_mode($story) && !$state['canSubmit']): ?>
<section class="panel handoff-panel">
<p class="eyebrow">Geräteübergabe</p>
<?php if ($story['status']==='locked'): ?><h2>Die Geschichte ist pausiert.</h2><a href="<?= escape(story_url($id)) ?>">Aktualisieren</a>
<?php elseif (!$write): ?><h2>Gemeinsam an einem Gerät spielen</h2><p>Mit dem Teilnahme-Passwort kannst du das gemeinsame Gerät verbinden.</p>
<?php elseif ($story['local_device'] !== null && !local_device_matches($story)): ?><h2>Das gemeinsame Gerät ist bereits verbunden.</h2><p>Spielt dort weiter. Bei einem Gerätewechsel kann die Verwaltung die Bindung aufheben.</p>
<?php else: ?><span class="handoff-number" aria-hidden="true"><?= (int)$story['local_next'] ?></span><h2>Person <?= (int)$story['local_next'] ?> ist an der Reihe.</h2><p>Reicht das Gerät weiter. Der letzte Satz bleibt bis zur Bestätigung verborgen.</p>
<form method="post" action="<?= escape(story_url($id)) ?>"><?php csrf_field(); ?><button name="action" value="ready" type="submit">Ich bin Person <?= (int)$story['local_next'] ?> · Zug beginnen →</button></form>
<?php endif; ?>
</section>
<?php else: ?>
<section class="panel context-panel" id="live-story" data-state-url="<?= escape(story_url($id) . '&view=state') ?>" data-version="<?= escape($state['version']) ?>" data-status="<?= escape($story['status']) ?>" data-size="<?= $size ?>" data-local="<?= local_mode($story)?'1':'0' ?>">
<p class="eyebrow">Dein einziger Hinweis</p>
<h2>Der letzte Satz</h2>
<p id="last-sentence" class="last-sentence"><?= escape($state['last'] ?? 'Noch kein Satz. Hier beginnt eure Geschichte.') ?></p>
</section>
<p class="connection" id="connection-status" role="status"><span id="connection-text">Automatische Aktualisierung verfügbar.</span> <a href="<?= escape(story_url($id)) ?>">Aktualisieren</a></p>
<?php if ($write): ?>
<form method="post" action="<?= escape(story_url($id)) ?>" class="panel turn-form" id="turn-form">
<?php csrf_field(); ?><input type="hidden" name="action" value="add">
<input type="hidden" name="version" value="<?= escape($state['version']) ?>">
<h2><?= local_mode($story) ? 'Person '.(int)$story['local_next'].' · Dein Zug' : 'Dein Zug' ?></h2>
<p id="turn-status" role="status"><?= $state['waiting'] ? 'Eine andere Person ist jetzt an der Reihe.' : ($state['canSubmit'] ? 'Du kannst deinen Zug schreiben.' : 'Die Geschichte ist gerade pausiert.') ?></p>
<div id="waiting-panel" class="waiting-panel" <?= $state['canSubmit'] ? 'hidden' : '' ?>><p>Der nächste Hinweis erscheint automatisch, sobald jemand weitergeschrieben hat.</p><button type="button" class="button secondary" data-copy-link="<?= escape(share_story_url($story)) ?>" hidden>Person einladen · Link kopieren</button><p class="hint copy-feedback" role="status"></p></div>
<div id="turn-progress-wrap" class="progress-wrap"><div class="progress-track" aria-hidden="true"><?php for($i=1;$i<=$size;$i++): ?><span></span><?php endfor; ?></div><p id="turn-progress" class="turn-progress" aria-live="polite">0 von <?= $size ?> Sätzen fertig</p></div>
<fieldset id="turn-fields" <?= $state['canSubmit'] ? '' : 'disabled' ?>>
<legend class="hint"><?= $size ?> Sätze · je bis zu 300 Zeichen</legend>
<?php for($i=1;$i<=$size;$i++): $name=$i===1?'sentence':'sentence'.$i; ?>
<label for="<?= $name ?>" class="step-label"><span class="step-number"><?= $i ?></span> Satz <?= $i ?> <span class="hint">· <?= $i===$size?'wird weitergegeben':'bleibt verborgen' ?></span></label>
<textarea id="<?= $name ?>" name="<?= $name ?>" rows="3" required maxlength="300" placeholder="Was passiert als Nächstes?" aria-describedby="sentence-help <?= $name ?>-feedback"><?= escape($drafts[$i] ?? '') ?></textarea>
<p id="<?= $name ?>-feedback" class="hint sentence-feedback"></p>
<?php endfor; ?>
<p id="sentence-help" class="hint">Beende jeden Satz mit einem Punkt. Satzzeichen innerhalb wörtlicher Rede zählen nicht als Satzende. Beispiel: „Kommst du mit?“, fragte sie.</p>
<?php if ($story['participant_finish']): ?><label class="check finish-choice"><input type="checkbox" name="finish" value="1" <?= $finish?'checked':'' ?>> Mit diesem Zug die Geschichte abschließen und vollständig zeigen.</label><?php endif; ?>
<button type="submit" id="turn-submit"><?= $size ?> <?= $size===1?'Satz':'Sätze' ?> weitergeben <span aria-hidden="true">→</span></button>
</fieldset>
<p id="turn-conflict" class="notice" hidden>Ein neuer Satz ist angekommen. Dein Entwurf bleibt erhalten. Lies den Hinweis und prüfe, ob deine Sätze noch passen.</p>
<button type="button" id="accept-context" hidden>Mit dem neuen Satz weiterschreiben</button>
<p id="turn-reload" hidden><a href="<?= escape(story_url($id)) ?>">Geschichte öffnen / aktualisieren</a></p>
</form>
<?php endif; endif; endif; ?>
<?php if (!$read && no_participation_password($story)): ?>
<section class="panel"><h2>Einladungslink erforderlich</h2><p>Öffne den vollständigen geheimen Link, den du erhalten hast.</p></section>
<?php elseif (!$read || (in_array($story['status'],['ongoing','completed'],true) && !$write && !no_participation_password($story))): ?>
<form method="post" action="<?= escape(story_url($id)) ?>" class="panel">
<?php csrf_field(); ?><input type="hidden" name="action" value="login">
<h2>Schreib mit</h2><p class="hint">Gib das Passwort ein, das du zur Teilnahme erhalten hast.</p><label for="password">Teilnahme-Passwort</label>
<input id="password" name="password" type="password" required autocomplete="current-password">
<button type="submit">Mitmachen →</button>
</form>
<?php endif; ?>
<?php if (authorized($story, 'participation')): ?>
<form method="post" action="<?= escape(story_url($id)) ?>"><?php csrf_field(); ?><button name="action" value="logout" type="submit">Teilnahme abmelden</button></form>
<?php endif; ?>
<p><a href="<?= escape(story_url($id, true)) ?>">Geschichte verwalten</a></p>
<?php page_end(); ?>
