<?php
declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';
$id = story_id();
$story = find_story($conn, $id);
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = input('action');
    if ($action === 'login') {
        if (login($conn, $story, 'admin', input('admin_password'))) {
            redirect(story_url($id, true));
        }
        $error = 'Admin-Passwort nicht korrekt.';
    } elseif ($action === 'logout') {
        unset($_SESSION['grants']['admin'][$id]);
        session_regenerate_id(true);
        redirect(story_url($id, true));
    } elseif ($action === 'update') {
        if (!authorized($story, 'admin')) {
            fail(403, 'Admin-Anmeldung erforderlich.');
        }
        $title = trim(input('title'));
        $rawMax = trim(input('max_sentences'));
        $max = $rawMax === '' ? null : filter_var($rawMax, FILTER_VALIDATE_INT, ['options'=>['min_range'=>2,'max_range'=>2147483647]]);
        $requested = input('status');
        if (!valid_title($title) || $max === false || !in_array($requested, ['ongoing','locked','completed'], true)) {
            $error = 'Prüfe Titel, Beitragsgrenze und Status.';
        } else {
            $conn->begin_transaction();
            try {
                $story = find_story($conn, $id, true);
                if (!authorized($story, 'admin')) {
                    $conn->rollback();
                    fail(403, 'Admin-Anmeldung erforderlich.');
                }
                $count = contribution_count($conn, $id);
                $status = $story['status'] === 'completed' || $requested === 'completed' || ($max !== null && $count >= $max) ? 'completed' : $requested;
                $newlyComplete = $status === 'completed' && $story['status'] !== 'completed';
                $conn->execute_query('UPDATE stories SET title = ?, max_sentences = ?, status = ? WHERE id = ?', [$title, $max, $status, $id]);
                $conn->commit();
            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }
            if ($newlyComplete) {
                analyze_and_set_background($conn, $id);
            }
            redirect(story_url($id, true), 'Einstellungen gespeichert.');
        }
    } else {
        fail(400, 'Unbekannte Aktion.');
    }
}
$authorized = authorized($story, 'admin');
page_start($authorized ? 'Verwaltung: ' . $story['title'] : 'Geschichte verwalten');
?>
<div class="page-intro"><p class="eyebrow">Geschichtenverwaltung</p><h1><?= escape($authorized ? $story['title'] : 'Geschichte verwalten') ?></h1></div>
<?php error_notice($error); ?>
<?php if (!$authorized): ?>
<form method="post" action="<?= escape(story_url($id, true)) ?>" class="panel">
<?php csrf_field(); ?><input type="hidden" name="action" value="login">
<label for="admin-password">Admin-Passwort</label>
<input id="admin-password" name="admin_password" type="password" required autocomplete="current-password">
<button type="submit">Anmelden</button>
</form>
<?php else: ?>
<section class="panel">
<h2>Übersicht</h2>
<p><?= $story['is_private'] ? 'Privat' : 'Öffentlich' ?> · <?= escape(status_label($story['status'])) ?> · <?= contribution_count($conn, $id) ?> gespeicherte Sätze</p>
<p>Teile den Link und das Teilnahme-Passwort getrennt.</p>
<div class="inline-actions"><a class="button" href="<?= escape(story_url($id)) ?>">Zur Schreibseite →</a><button type="button" class="button secondary" data-copy-link="<?= escape(story_url($id)) ?>" hidden>Einladungslink kopieren</button></div><p class="hint copy-feedback" role="status"></p>
</section>
<form method="post" action="<?= escape(story_url($id, true)) ?>" class="panel">
<?php csrf_field(); ?><input type="hidden" name="action" value="update">
<label for="title">Titel</label>
<input id="title" name="title" maxlength="255" required value="<?= escape($story['title']) ?>">
<label for="max">Maximale Anzahl von Sätzen</label>
<input id="max" type="number" name="max_sentences" min="2" max="2147483647" value="<?= escape($story['max_sentences']) ?>">
<p class="hint">Leer lassen für unbegrenzt. Wähle möglichst eine gerade Satzanzahl. Ein Zug umfasst zwei Sätze; bei einer ungeraden Grenze endet die Geschichte nach dem vollständigen Zug.</p>
<label for="status">Status</label>
<select id="status" name="status">
<?php foreach (['ongoing','locked','completed'] as $status): ?>
<?php if ($story['status'] !== 'completed' || $status === 'completed'): ?>
<option value="<?= escape($status) ?>" <?= $story['status'] === $status ? 'selected' : '' ?>><?= escape(status_label($status)) ?></option>
<?php endif; endforeach; ?>
</select>
<p class="hint">Abgeschlossene Geschichten bleiben abgeschlossen.</p>
<p id="finish-warning" class="notice" hidden>Beim Abschließen wird die gesamte Geschichte sichtbar. Danach kann sie nicht weitergeschrieben werden.</p>
<button type="submit">Änderungen speichern</button>
</form>
<form method="post" action="<?= escape(story_url($id, true)) ?>"><?php csrf_field(); ?><button type="submit" name="action" value="logout">Admin abmelden</button></form>
<?php endif; ?>
<p><a href="<?= escape(story_url($id)) ?>">Zur Geschichte</a></p>
<?php page_end(); ?>
