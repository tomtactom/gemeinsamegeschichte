<?php
declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';
$id = story_id();
$story = story_snapshot($conn, $id);
$error = '';
$sentence = $sentence2 = '';
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['view'] ?? '') === 'state') {
    if (!can_read($story)) {
        fail(403, 'Anmeldung erforderlich.');
    }
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(turn_state($story), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = input('action');
    if ($action === 'login') {
        if (login($conn, $story, 'participation', input('password'))) {
            redirect(story_url($id));
        }
        $error = 'Teilnahme-Passwort nicht korrekt.';
    } elseif ($action === 'logout') {
        unset($_SESSION['grants']['participation'][$id]);
        session_regenerate_id(true);
        redirect(story_url($id));
    } elseif ($action === 'add') {
        if (!can_write($story)) {
            fail(403, 'Teilnahme-Passwort erforderlich.');
        }
        rate_limit($conn, 'contribution:' . $id, 30);
        $sentence = input('sentence');
        $sentence2 = input('sentence2');
        $first = turn_sentence($sentence);
        $second = turn_sentence($sentence2);
        $version = filter_var(input('version'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]);
        if ($first === null || $second === null || $version === false) {
            http_response_code(422);
            $error = 'Schreibe in jedes Feld genau einen Satz mit abschließendem Satzzeichen (je maximal 300 Zeichen).';
        } else {
            $conn->begin_transaction();
            try {
                $locked = find_story($conn, $id, true);
                $last = $conn->execute_query('SELECT id FROM sentences WHERE story_id = ? ORDER BY id DESC LIMIT 1', [$id])->fetch_assoc();
                $current = (int)($last['id'] ?? 0);
                if (!can_write($locked) || $locked['status'] !== 'ongoing') {
                    $error = 'Die Geschichte ist aktuell nicht beschreibbar.';
                } elseif ($locked['last_writer'] === writer_key()) {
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
                    $conn->execute_query('INSERT INTO sentences (story_id, sentence) VALUES (?, ?), (?, ?)', [$id, $first, $id, $second]);
                    $complete = $max !== null && $count + 2 >= (int)$max;
                    $conn->execute_query('UPDATE stories SET last_writer = ?, status = ? WHERE id = ?', [writer_key(), $complete ? 'completed' : 'ongoing', $id]);
                    $conn->commit();
                    if ($complete) {
                        analyze_and_set_background($conn, $id);
                    }
                    redirect(story_url($id), $complete ? 'Deine zwei Sätze sind gespeichert. Die Geschichte ist abgeschlossen.' : 'Deine zwei Sätze sind gespeichert. Jetzt schreibt eine andere Person weiter.');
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
$state = turn_state($story);
$read = $state['read'];
$write = can_write($story);
page_start($read ? $story['title'] : 'Private Geschichte');
?>
<div class="page-intro story-intro"><p class="eyebrow">Gemeinsames Schreiben</p><h1 id="story-title"><?= escape($read ? $story['title'] : 'Private Geschichte') ?></h1></div>
<?php error_notice($error); ?>
<?php if ($read): ?>
<p class="story-badge" id="story-status" data-status="<?= escape($story['status']) ?>"><?= escape(status_label($story['status'])) ?></p>
<?php if ($story['status'] === 'completed'): ?>
<article class="completed-story">
<?php if (!$story['is_private'] && ($image = safe_image_url($story['background_image_url'] ?? null)) !== null): ?>
<img class="story-image" src="<?= escape($image) ?>" alt="" referrerpolicy="no-referrer">
<?php endif; ?>
<p class="eyebrow">Das Finale</p><h2>Die gemeinsame Geschichte</h2><p class="hint">Viele einzelne Ideen. Ein gemeinsamer Text.</p>
<?php $rows = $conn->execute_query('SELECT sentence FROM sentences WHERE story_id = ? ORDER BY id ASC', [$id]); ?>
<p><?php while ($row = $rows->fetch_assoc()): ?><?= escape($row['sentence']) ?> <?php endwhile; ?></p>
</article>
<?php else: ?>
<section class="panel context-panel" id="live-story" data-state-url="<?= escape(story_url($id) . '&view=state') ?>" data-version="<?= escape($state['version']) ?>" data-status="<?= escape($story['status']) ?>">
<p class="eyebrow">Dein einziger Hinweis</p>
<h2>Der letzte Satz</h2>
<p id="last-sentence" class="last-sentence"><?= escape($state['last'] ?? 'Noch kein Satz. Hier beginnt eure Geschichte.') ?></p>
</section>
<p class="connection" id="connection-status" role="status"><span id="connection-text">Automatische Aktualisierung verfügbar.</span> <a href="<?= escape(story_url($id)) ?>">Aktualisieren</a></p>
<?php if ($write): ?>
<form method="post" action="<?= escape(story_url($id)) ?>" class="panel turn-form" id="turn-form">
<?php csrf_field(); ?><input type="hidden" name="action" value="add">
<input type="hidden" name="version" value="<?= escape($state['version']) ?>">
<h2>Dein Zug</h2>
<p id="turn-status" role="status"><?= $state['waiting'] ? 'Eine andere Person ist jetzt an der Reihe.' : ($state['canSubmit'] ? 'Du kannst zwei Sätze schreiben.' : 'Die Geschichte ist gerade pausiert.') ?></p>
<div id="waiting-panel" class="waiting-panel" <?= $state['canSubmit'] ? 'hidden' : '' ?>><p>Der nächste Hinweis erscheint automatisch, sobald jemand weitergeschrieben hat.</p><button type="button" class="button secondary" data-copy-link="<?= escape(story_url($id)) ?>" hidden>Person einladen · Link kopieren</button><p class="hint copy-feedback" role="status"></p></div>
<div id="turn-progress-wrap" class="progress-wrap"><div class="progress-track" aria-hidden="true"><span id="step-one"></span><span id="step-two"></span></div><p id="turn-progress" class="turn-progress" aria-live="polite">0 von 2 Sätzen fertig</p></div>
<fieldset id="turn-fields" <?= $state['canSubmit'] ? '' : 'disabled' ?>>
<legend class="hint">Zwei abgeschlossene Sätze · je bis zu 300 Zeichen</legend>
<label for="sentence" class="step-label"><span class="step-number">1</span> Dein erster Satz <span class="hint">· bleibt verborgen</span></label>
<textarea id="sentence" name="sentence" rows="3" required maxlength="300" placeholder="Was passiert als Nächstes?" aria-describedby="sentence-help sentence-feedback"><?= escape($sentence) ?></textarea>
<p id="sentence-feedback" class="hint sentence-feedback"></p>
<label for="sentence2" class="step-label"><span class="step-number">2</span> Dein zweiter Satz <span class="hint">· wird weitergegeben</span></label>
<textarea id="sentence2" name="sentence2" rows="3" required maxlength="300" placeholder="Wie geht es weiter?" aria-describedby="sentence-help sentence2-feedback"><?= escape($sentence2) ?></textarea>
<p id="sentence2-feedback" class="hint sentence-feedback"></p>
<p id="sentence-help" class="hint">Beende jeden Satz mit Punkt, Frage- oder Ausrufezeichen. Der zweite Satz ist der einzige Hinweis für die nächste Person.</p>
<button type="submit" id="turn-submit">Zwei Sätze weitergeben <span aria-hidden="true">→</span></button>
</fieldset>
<p id="turn-conflict" class="notice" hidden>Ein neuer Satz ist angekommen. Dein Entwurf bleibt erhalten. Lies den Hinweis und prüfe, ob deine Sätze noch passen.</p>
<button type="button" id="accept-context" hidden>Mit dem neuen Satz weiterschreiben</button>
<p id="turn-reload" hidden><a href="<?= escape(story_url($id)) ?>">Geschichte öffnen / aktualisieren</a></p>
</form>
<?php endif; endif; endif; ?>
<?php if (!$read || ($story['status'] === 'ongoing' && !$write)): ?>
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
