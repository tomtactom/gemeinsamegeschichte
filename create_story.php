<?php
declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';
$title = '';
$private = false;
$size = 2; $finish = false; $pixabay = true;
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    rate_limit($conn, 'create', 10);
    $title = trim(input('title'));
    $participant = input('participation_password');
    $admin = input('admin_password');
    $private = input('is_private') === '1';
    $size = turn_size(input('sentences_per_turn') ?: '2');
    $finish = input('participant_finish') === '1';
    $pixabay = input('use_pixabay') === '1';
    if ($size === null) {
        $error = 'Wähle zwischen 1 und 20 Sätzen pro Zug.';
    } elseif (!valid_title($title)) {
        $error = 'Der Titel enthält 1 bis 255 Zeichen.';
    } elseif (!valid_new_password($participant) || !valid_new_password($admin)) {
        $error = 'Gib für Teilnahme und Verwaltung jeweils ein Passwort ein.';
    } elseif ($participant === $admin) {
        $error = 'Wähle zwei unterschiedliche Passwörter.';
    } else {
        $ph = hash_story_password($participant);
        $ah = hash_story_password($admin);
        $conn->execute_query('INSERT INTO stories (title, participation_password_hash, admin_password_hash, is_private, sentences_per_turn, participant_finish, use_pixabay) VALUES (?, ?, ?, ?, ?, ?, ?)', [$title, $ph, $ah, (int)$private, $size, (int)$finish, (int)$pixabay]);
        $id = (int)$conn->insert_id;
        $story = find_story($conn, $id);
        grant($story, 'admin');
        redirect(story_url($id, true), 'Geschichte erstellt. Hier findest du den Link zum Teilen.');
    }
}
page_start('Neue Geschichte');
?>
<div class="page-intro"><p class="eyebrow">Ein neuer Anfang</p><h1>Wie beginnt eure Geschichte?</h1><p class="lede">Wähle einen Titel, lege den Zugang fest und lade andere zum Weiterschreiben ein.</p></div>
<?php error_notice($error); ?>
<form method="post" action="create_story.php" class="panel create-form">
<?php csrf_field(); ?>
<h2>1. Die Idee</h2>
<label for="title">Titel</label>
<input id="title" name="title" required maxlength="255" placeholder="z. B. Der Schlüssel im Regen" value="<?= escape($title) ?>">
<h2>2. Eure Zugänge</h2>
<label for="participation">Teilnahme-Passwort</label>
<p class="hint">Damit können eingeladene Personen schreiben.</p>
<input id="participation" name="participation_password" type="password" required autocomplete="new-password">
<label for="admin">Verwaltungs-Passwort</label>
<p class="hint">Damit kannst du die Geschichte verwalten und abschließen.</p>
<input id="admin" name="admin_password" type="password" required autocomplete="new-password">
<p class="hint">Auch ein Zeichen ist möglich. Verwende unterschiedliche Passwörter. Für private Geschichten und die Verwaltung bieten längere Passwörter mehr Schutz.</p>
<p id="password-match" class="error" hidden>Die beiden Passwörter sind identisch.</p>
<h2>3. Sichtbarkeit</h2>
<div class="visibility-options">
<label class="choice"><input type="radio" name="is_private" value="0" <?= !$private ? 'checked' : '' ?>><span><strong>Öffentlich</strong><small>In der Übersicht sichtbar; Schreiben mit Passwort.</small></span></label>
<label class="choice"><input type="radio" name="is_private" value="1" <?= $private ? 'checked' : '' ?>><span><strong>Privat</strong><small>Nur über Link und Passwort lesbar.</small></span></label>
</div>
<h2>4. Spielregeln</h2>
<label for="turn-size">Sätze pro Zug</label><input id="turn-size" name="sentences_per_turn" type="number" min="1" max="20" required value="<?= escape($size ?? 2) ?>">
<label class="check"><input type="checkbox" name="participant_finish" value="1" <?= $finish ? 'checked' : '' ?>> Teilnehmende dürfen mit ihrem Zug die Geschichte abschließen.</label>
<label class="check"><input type="checkbox" name="use_pixabay" value="1" <?= $pixabay ? 'checked' : '' ?>> Passendes Pixabay-Bild im Finale suchen (nur öffentlich, falls eingerichtet).</label>
<button type="submit">Geschichte erstellen <span aria-hidden="true">→</span></button>
</form>
<?php page_end(); ?>
