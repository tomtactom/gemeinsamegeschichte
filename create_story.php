<?php
declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';
$title = '';
$private = true;
$size = 2; $finish = true; $pixabay = false;
$game='classic'; $quorum=2; $mode='local'; $localCount=2; $noPassword=true;
$slots=2;$rounds=2;$deck='mixed';$titles=false;$name='';
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    rate_limit($conn, 'create', 10);
    $title = trim(input('title'));
    $quick=input('quick_round')==='1';
    if($quick&&$title==='')$title=random_story_title();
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
    if($quick){
        $slots=local_player_count(input('round_slots')?:'2');$rounds=filter_var(input('rounds')?:'2',FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>10]]);$deck=input('prompt_deck')?:'mixed';$titles=input('title_round_enabled')==='1';$name=clean_player_name(input('player_name')?:'Person 1');
        $generated=$admin==='';if($generated)$admin=bin2hex(random_bytes(16));
        if($slots===null||$rounds===false||$size===null||$name===null||!in_array($game,['classic','decision','reverse','dice','secret'],true)||!in_array($mode,['local','remote'],true)||!in_array($deck,['mixed','objects','absurd','emotion'],true)||!valid_title($title)||!valid_new_password($admin)||($participant!==''&&!valid_new_password($participant))||$participant===$admin){$error='Prüfe Titel, Personenzahl, Spielregeln und Zugang.';}
        else{
          $id=round_create($conn,['title'=>$title,'participant'=>$participant,'private'=>$private,'size'=>$size,'finish'=>$finish,'pixabay'=>$pixabay,'mode'=>$mode,'slots'=>$slots,'game'=>$game,'max'=>$slots*$rounds*$size,'every'=>$slots,'deck'=>$deck,'titles'=>$titles,'name'=>$name],$admin,$generated);
          redirect(story_url($id),'Deine Runde ist bereit.');
        }
    } elseif(!isset(game_modes()[$game])||$quorum===null){$error='Wähle eine Spielvariante.';}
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

<div class="page-intro creation-intro"><a class="back-link" href="index.php">← Zur Übersicht</a><div class="art-heading"><h1>Neue Spielrunde</h1><?php story_art('new-round','small'); ?></div></div>
<?php error_notice($error); ?>
<div class="creation-layout quick-create"><form method="post" action="create_story.php" class="panel create-form" id="create-story-form">
<?php csrf_field(); ?><input type="hidden" name="quick_round" value="1">

<div class="setup-group">
<div class="field-heading"><label for="title">Titel <span class="optional">(optional)</span></label><?php info_tip('Titel','Ohne Titel wird eine zufällige Idee ausgewählt.'); ?></div>
<div class="title-input"><input id="title" name="title" maxlength="255" placeholder="Ein ganz normaler Dienstag …" value="<?= escape($title) ?>"><button id="random-title" class="secondary action-icon" type="button" aria-label="Titel würfeln" title="Titel würfeln" hidden><?php story_art('dice','icon'); ?></button></div>
</div>
<div class="setup-group"><div class="field-heading"><span class="field-label">Wie spielt ihr?</span><?php info_tip('Spielumgebung','An einem Gerät reicht ihr das Handy weiter. Online erhält jede Person einen Einladungslink.'); ?></div><fieldset class="environment-options"><legend class="sr-only">Wie spielt ihr?</legend>
<div class="visibility-options play-options"><label class="choice"><input type="radio" name="play_mode" value="local" <?= $mode==='local'?'checked':'' ?>><span><strong>Ein Gerät</strong></span></label><label class="choice"><input type="radio" name="play_mode" value="remote" <?= $mode==='remote'?'checked':'' ?>><span><strong>Online</strong></span></label></div>
</fieldset></div>
<div class="setup-group setup-count"><label for="round-slots">Personen</label><div class="numeric-control"><button class="action-icon" type="button" data-step="-1" aria-label="Eine Person weniger" hidden>−</button><input id="round-slots" name="round_slots" type="number" inputmode="numeric" min="2" max="20" required value="<?= escape($slots??2) ?>"><button class="action-icon" type="button" data-step="1" aria-label="Eine Person mehr" hidden>+</button></div></div>
<div id="round-name" class="setup-group" <?= $mode==='remote'?'':'hidden' ?>><label for="player-name">Dein Spielname <span class="optional">(optional)</span></label><input id="player-name" name="player_name" maxlength="40" placeholder="Person 1" value="<?= escape($name??'') ?>"></div>
<details class="mode-disclosure" <?= $game!=='classic'?'open':'' ?>><summary><span>Spielvariante</span><strong id="preview-game"><?= escape(game_modes()[$game][0]??'Stille Post') ?></strong></summary>
<fieldset class="game-picker"><legend class="sr-only">Spielvariante</legend><div class="game-mode-grid"><?php foreach(game_modes() as $key=>[$label,$description,$symbol]): if($key==='emotion')continue; ?><label class="choice game-mode-card"><input type="radio" name="game_mode" data-game-label="<?= escape($label) ?>" value="<?= escape($key) ?>" <?= $game===$key?'checked':'' ?>><span class="illustrated-option"><?php story_art(game_art($key),'icon'); ?><strong><?= escape($label) ?></strong><small><?= escape($description) ?></small></span></label><?php endforeach; ?></div></fieldset>
<div id="prompt-deck" class="setup-group" <?= $game==='dice'?'':'hidden' ?>><label for="deck">Würfelstapel</label><select name="prompt_deck" id="deck"><option value="mixed" <?= $deck==='mixed'?'selected':'' ?>>Bunt gemischt</option><option value="objects" <?= $deck==='objects'?'selected':'' ?>>Gegenstände, Orte und Ereignisse</option><option value="absurd" <?= $deck==='absurd'?'selected':'' ?>>Absurd und alltäglich</option><option value="emotion" <?= $deck==='emotion'?'selected':'' ?>>Emotionen</option></select></div>
<p id="decision-quorum-field" class="hint" <?= $game==='decision'?'':'hidden' ?>>Nach einem Durchlauf entscheidet ihr gemeinsam über die Richtung.</p>
</details>
<div id="local-count-field" hidden><input type="hidden" name="local_count" value="2"></div>
<details class="quick-advanced" <?= $error!==''?'open':'' ?>><summary>Weitere Einstellungen</summary>
<section class="creation-step" id="create-rules"><div class="field-heading"><h3>Rundenlänge</h3><?php info_tip('Rundenlänge','Ein Durchlauf bedeutet: Jede Person schreibt einmal. Die Geschichte endet automatisch nach der gewählten Anzahl.'); ?></div><label for="rounds">Durchläufe pro Person</label><input id="rounds" type="number" name="rounds" min="1" max="10" value="<?= escape($rounds??2) ?>" required><label for="turn-size">Sätze pro Zug</label><div class="numeric-control"><button type="button" data-step="-1" aria-label="Einen Satz weniger" hidden>−</button><input id="turn-size" name="sentences_per_turn" type="number" min="1" max="20" required value="<?= escape($size??2) ?>"><button type="button" data-step="1" aria-label="Einen Satz mehr" hidden>+</button></div><label class="check"><input type="checkbox" name="participant_finish" value="1" <?= $finish?'checked':'' ?>> Früher gemeinsam beenden</label><label class="check"><input type="checkbox" name="title_round_enabled" value="1" <?= $titles?'checked':'' ?>> Verdeckte Titelrunde vor dem Lesen</label></section>
<section class="creation-step" id="create-visibility"><div class="field-heading"><h3>Sichtbarkeit</h3><?php info_tip('Sichtbarkeit','Private Geschichten sind nur mit Einladungslink oder Passwort zugänglich. Öffentliche Geschichten erscheinen in der Bibliothek.'); ?></div><div class="visibility-options"><label class="choice"><input type="radio" name="is_private" value="1" <?= $private?'checked':'' ?>><span><strong>Privat</strong><small>Nur mit Einladungslink oder Passwort.</small></span></label><label class="choice"><input type="radio" name="is_private" value="0" <?= !$private?'checked':'' ?>><span><strong>Öffentlich</strong><small>Die fertige Geschichte ist für alle lesbar.</small></span></label></div><label class="check" id="pixabay-setting"><input type="checkbox" name="use_pixabay" value="1" <?= $pixabay?'checked':'' ?>> Pixabay-Cover suchen (öffentlich)</label></section>
<section class="creation-step" id="create-access"><div class="field-heading"><h3>Zugang</h3><?php info_tip('Verwaltung','Ohne Verwaltungspasswort erhältst du einen zufälligen Wiederherstellungscode. Sichere ihn in der Lobby.'); ?></div><label for="participation">Teilnahme-Passwort (optional)</label><input id="participation" name="participation_password" type="password" autocomplete="new-password"><label for="admin">Verwaltungs-Passwort (optional)</label><input id="admin" name="admin_password" type="password" autocomplete="new-password"><p id="password-match" class="error" hidden>Die beiden Passwörter sind identisch.</p></section>
</details><div class="creation-submit"><p class="hint" id="quick-summary">Privat · 2 Sätze pro Zug · 2 Durchläufe</p><button id="create-submit" class="action-primary" type="submit">Losspielen →</button></div></form>
</div>
<?php page_end(); ?>
