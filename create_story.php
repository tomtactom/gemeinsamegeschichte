<?php
declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';
$title = '';
$private = false;
$size = 2; $finish = false; $pixabay = true;
$game='classic'; $quorum=2; $mode='remote'; $localCount=2; $noPassword=false;
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    rate_limit($conn, 'create', 10);
    $title = trim(input('title'));
    $participant = input('participation_password');
    $noPassword = $participant === '';
    $game=input('game_mode')?:'classic';
    $mode = input('play_mode') ?: 'remote';
    $quorum=$game==='decision'&&$mode==='remote'?local_player_count(input('decision_quorum')?:'2'):2;
    $localCount = $mode==='remote'?2:local_player_count(input('local_count') ?: '2');
    $admin = input('admin_password');
    $private = input('is_private') === '1';
    $size = turn_size(input('sentences_per_turn') ?: '2');
    $finish = input('participant_finish') === '1';
    $pixabay = input('use_pixabay') === '1';
    if(!isset(game_modes()[$game])||$quorum===null){$error='Wähle eine Spielvariante.';}
    elseif (!in_array($mode,['local','remote'],true) || $localCount === null) {
        $error = 'Wähle einen Spielmodus und 2 bis 20 Personen.';
    } elseif ($size === null) {
        $error = 'Wähle zwischen 1 und 20 Sätzen pro Zug.';
    } elseif (!valid_title($title)) {
        $error = 'Der Titel enthält 1 bis 255 Zeichen.';
    } elseif ((!$noPassword && !valid_new_password($participant)) || !valid_new_password($admin)) {
        $error = 'Gib ein gültiges Verwaltungs-Passwort ein.';
    } elseif ($participant === $admin) {
        $error = 'Wähle zwei unterschiedliche Passwörter.';
    } else {
        $ph = $noPassword ? '' : hash_story_password($participant);
        $accessKey = $private && $noPassword ? bin2hex(random_bytes(32)) : null;
        $ah = hash_story_password($admin);
        $conn->execute_query('INSERT INTO stories (title, participation_password_hash, admin_password_hash, is_private, sentences_per_turn, participant_finish, use_pixabay, play_mode, local_count, access_key, game_mode,game_seed,decision_quorum) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [$title, $ph, $ah, (int)$private, $size, (int)$finish, (int)$pixabay, $mode, $localCount, $accessKey,$game,bin2hex(random_bytes(32)),$quorum]);
        $id = (int)$conn->insert_id;
        $story = find_story($conn, $id);
        grant($story, 'admin');
        redirect(story_url($id, true), 'Geschichte erstellt. Hier findest du den Link zum Teilen.');
    }
}
page_start('Neue Geschichte erstellen',['index'=>true,'path'=>'create_story.php','description'=>'Erstelle eine gemeinsame Geschichte für dein Schreibspiel. Wähle den Multiplayer-Modus, die Anzahl der Sätze je Zug und euren Zugang.']);
?>
<div class="page-intro creation-intro"><a class="back-link" href="index.php">← Zur Bibliothek</a><p class="eyebrow">Ein neuer Anfang</p><h1>Wie beginnt eure Geschichte?</h1><p class="lede">Eine Idee genügt. Gestaltet eure eigene Schreibreise.</p><a class="hero-help" href="how-to.php#spielmodi">Noch Fragen zum Spielmodus?</a></div>
<?php error_notice($error); ?>
<nav class="chapter-nav" aria-label="Abschnitte des Formulars"><a href="#create-idea">01 Idee</a><a href="#create-mode">02 Modus</a><a href="#create-access">03 Zugang</a><a href="#create-visibility">04 Sichtbarkeit</a><a href="#create-rules">05 Regeln</a></nav>
<div class="creation-layout"><form method="post" action="create_story.php" class="panel create-form" id="create-story-form">
<?php csrf_field(); ?>
<section class="creation-step" id="create-idea"><div class="step-heading"><span class="creation-number">01</span><div><h2>Die Idee</h2><p class="hint">Jede Geschichte beginnt mit einer Idee.</p></div></div>
<label for="title">Titel</label>
<input id="title" name="title" required maxlength="255" placeholder="z. B. Der Schlüssel im Regen" value="<?= escape($title) ?>">
</section><section class="creation-step" id="create-mode"><div class="step-heading"><span class="creation-number">02</span><div><h2>Wie spielt ihr?</h2><p class="hint">Wählt eure gemeinsame Spielumgebung.</p></div></div>
<fieldset class="game-picker"><legend>Spielvariante</legend><div class="game-mode-grid"><?php foreach(game_modes() as $key=>[$label,$description,$symbol]): ?><label class="choice game-mode-card"><input type="radio" name="game_mode" data-game-label="<?= escape($label) ?>" value="<?= escape($key) ?>" <?= $game===$key?'checked':'' ?>><span><span class="game-symbol" aria-hidden="true"><?= escape($symbol) ?></span><strong><?= escape($label) ?></strong><small><?= escape($description) ?></small></span></label><?php endforeach; ?></div></fieldset><h3>Spielumgebung</h3>
<div class="visibility-options play-options">
<label class="choice"><input type="radio" name="play_mode" value="local" <?= $mode==='local'?'checked':'' ?>><span><strong>An einem Gerät</strong><small>Reicht das Gerät nach jedem Zug weiter. Der nächste Satz erscheint erst nach der Übergabe.</small></span></label>
<label class="choice"><input type="radio" name="play_mode" value="remote" <?= $mode==='remote'?'checked':'' ?>><span><strong>An mehreren Geräten</strong><small>Jede Person öffnet den Einladungslink auf dem eigenen Gerät.</small></span></label>
</div>
<div id="decision-quorum-field"><label for="decision-quorum">Stimmen pro Online-Entscheidung</label><input id="decision-quorum" name="decision_quorum" type="number" min="2" max="20" value="<?= escape($quorum??2) ?>"><p class="hint">Bei Erreichen dieser Stimmenzahl beginnt der nächste Zug. Am gemeinsamen Gerät entscheidet die gesamte Runde.</p></div><div id="local-count-field"><label for="local-count">Anzahl der Personen am gemeinsamen Gerät</label><input id="local-count" name="local_count" type="number" min="2" max="20" required value="<?= escape($localCount ?? 2) ?>"><p class="hint">Die Reihenfolge bleibt gleich: Person 1, Person 2 usw.</p></div>
</section><section class="creation-step" id="create-access"><div class="step-heading"><span class="creation-number">03</span><div><h2>Eure Zugänge</h2><p class="hint">Entscheidet, wer schreiben und verwalten kann.</p></div></div>
<label for="participation">Teilnahme-Passwort (optional)</label>
<p class="hint">Leer lassen für einen Zugang ohne Passwort. Bei privaten Geschichten erhältst du dann einen geheimen Einladungslink.</p>
<input id="participation" name="participation_password" type="password" autocomplete="new-password">
<label for="admin">Verwaltungs-Passwort</label>
<p class="hint">Damit kannst du die Geschichte verwalten und abschließen.</p>
<input id="admin" name="admin_password" type="password" required autocomplete="new-password">
<p class="hint">Verwende zwei unterschiedliche Passwörter. Für den Schutz der Verwaltung und privater Geschichten empfiehlt sich ein langes, einzigartiges Passwort.</p>
<p id="password-match" class="error" hidden>Die beiden Passwörter sind identisch.</p>
</section><section class="creation-step" id="create-visibility"><div class="step-heading"><span class="creation-number">04</span><div><h2>Sichtbarkeit</h2><p class="hint">Wer kann eure Geschichte entdecken?</p></div></div>
<div class="visibility-options">
<label class="choice"><input type="radio" name="is_private" value="0" <?= !$private ? 'checked' : '' ?>><span><strong>Öffentlich</strong><small>In der Übersicht sichtbar; Schreiben mit oder ohne Teilnahme-Passwort.</small></span></label>
<label class="choice"><input type="radio" name="is_private" value="1" <?= $private ? 'checked' : '' ?>><span><strong>Privat</strong><small>Nicht in der Übersicht; Zugang mit Passwort oder geheimem Einladungslink.</small></span></label>
</div>
</section><section class="creation-step" id="create-rules"><div class="step-heading"><span class="creation-number">05</span><div><h2>Spielregeln</h2><p class="hint">Gestaltet die Regeln eurer Runde.</p></div></div>
<label for="turn-size">Sätze pro Zug</label><div class="numeric-control"><button type="button" data-step="-1" aria-label="Einen Satz weniger" hidden>−</button><input id="turn-size" name="sentences_per_turn" type="number" inputmode="numeric" min="1" max="20" required value="<?= escape($size ?? 2) ?>"><button type="button" data-step="1" aria-label="Einen Satz mehr" hidden>+</button></div>
<label class="check"><input type="checkbox" name="participant_finish" value="1" <?= $finish ? 'checked' : '' ?>> Teilnehmende dürfen mit ihrem Zug die Geschichte abschließen.</label>
<label class="check"><input type="checkbox" name="use_pixabay" value="1" <?= $pixabay ? 'checked' : '' ?>> Passendes Pixabay-Bild im Finale suchen (nur öffentlich, falls eingerichtet).</label>
</section><div class="creation-submit"><p class="hint">Danach erhältst du den Einladungslink und Zugang zur Verwaltung. Öffentliche Geschichten sind nach der Auflösung für alle lesbar. Informationen zur Verarbeitung findest du im <a href="datenschutz.php" target="_blank" rel="noopener noreferrer">Datenschutz</a>.</p><button type="submit" id="create-submit">Geschichte erstellen <span aria-hidden="true">→</span></button></div>
</form><aside class="creation-preview panel" aria-label="Vorschau der Spielregeln"><p class="eyebrow">Eure Schreibreise</p><div class="preview-paper"><span>Eine gemeinsame Geschichte</span><h2 id="preview-title">Noch ohne Titel</h2><span class="preview-rule" id="preview-game"><?= escape(game_modes()[$game][0]??game_modes()['classic'][0]) ?></span><span class="preview-rule" id="preview-mode">Mehrere Geräte</span></div><dl class="preview-details"><div><dt>Sätze je Zug</dt><dd id="preview-size">2</dd></div><div><dt>Sichtbarkeit</dt><dd id="preview-access">Öffentlich</dd></div><div><dt>Teilnahme</dt><dd id="preview-password">Ohne Passwort</dd></div><div><dt>Abschluss</dt><dd id="preview-finish">Verwaltung</dd></div></dl><p class="hint">Das Finale enthält die verdeckten Titelperspektiven, die Geschichte und ihr eigenes Cover.</p></aside></div>
<?php page_end(); ?>
