<?php
declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';
$id = story_id();
$story = find_story($conn, $id);
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = input('action');
    if ($action === 'recover_owner') {
        if(!link_round($story))fail(403,'Verwaltungslink nicht verfügbar.');
        rate_limit($conn,'owner-recovery:'.$id,8,900);
        $secret=input('recovery');
        if(!player_secret_valid($secret)||!verify_story_password($secret,$story['admin_password_hash']))fail(403,'Verwaltungslink ungültig oder bereits verwendet.');
        remember_player();$newSecret=bin2hex(random_bytes(32));
        $conn->begin_transaction();
        try{
            $locked=find_story($conn,$id,true);
            if(!link_round($locked)||!hash_equals($story['admin_password_hash'],$locked['admin_password_hash'])){$conn->rollback();fail(409,'Der Verwaltungslink wurde bereits geändert.');}
            $conn->execute_query('UPDATE stories SET owner_writer=?,admin_password_hash=? WHERE id=?',[writer_key(),hash_story_password($newSecret),$id]);
            $conn->commit();
        }catch(Throwable $e){$conn->rollback();throw $e;}
        $_SESSION['round_recovery'][$id]=$newSecret;
        redirect(story_url($id,true),'Verwaltung wiederhergestellt. Sichere den neuen privaten Verwaltungslink.');
    } elseif ($action === 'renew_recovery') {
        if(!link_round($story)||!round_owner($story))fail(403,'Nur die Spielleitung.');
        $secret=bin2hex(random_bytes(32));
        $conn->begin_transaction();try{
            $locked=find_story($conn,$id,true);if(!round_owner($locked)){$conn->rollback();fail(403,'Verwaltungszugang erforderlich.');}
            $conn->execute_query('UPDATE stories SET admin_password_hash=? WHERE id=?',[hash_story_password($secret),$id]);$conn->commit();
        }catch(Throwable $e){$conn->rollback();throw $e;}
        $_SESSION['round_recovery'][$id]=$secret;redirect(story_url($id,true));
    } elseif ($action === 'delete_story') {
        if(!authorized($story,'admin'))fail(403,'Nur die Spielleitung kann die Geschichte löschen.');
        if(input('confirm_delete')!=='1')fail(422,'Bestätige die endgültige Löschung.');
        $conn->begin_transaction();try{
            $locked=find_story($conn,$id,true);if(!authorized($locked,'admin')){$conn->rollback();fail(403,'Verwaltungszugang erforderlich.');}
            $conn->execute_query('UPDATE stories SET next_round_id=NULL WHERE next_round_id=?',[$id]);
            $conn->execute_query('DELETE FROM stories WHERE id=?',[$id]);$conn->commit();
        }catch(Throwable $e){$conn->rollback();throw $e;}
        unset($_SESSION['open_story'][$id],$_SESSION['grants']['admin'][$id],$_SESSION['grants']['participation'][$id],$_SESSION['round_recovery'][$id],$_SESSION['local_ready'][$id],$_SESSION['dice_rolls'][$id]);
        redirect('index.php','Geschichte gelöscht.');
    } elseif ($action === 'login') {
        if (login($conn, $story, 'admin', input('admin_password'))) {
            redirect(story_url($id, true));
        }
        $error = 'Admin-Passwort nicht korrekt.';
    } elseif ($action === 'logout') {
        if(link_round($story))fail(403,'Die Verwaltung ist an diesen Browser gebunden.');
        unset($_SESSION['grants']['admin'][$id]);
        session_regenerate_id(true);
        redirect(story_url($id, true));
    } elseif ($action === 'refresh_image') {
        if (!authorized($story,'admin') || !story_revealed($story) || !$story['use_pixabay']) fail(403,'Bildsuche nicht verfügbar.');
        rate_limit($conn,'image-retry:'.$id,5,3600);
        analyze_and_set_background($conn,$id,true);
        redirect(story_url($id,true),story_image_source($conn,$id)?'Ein Pixabay-Bild ist verfügbar.':'Die lokale Illustration bleibt aktiv. Prüfe den Pixabay-Schlüssel im Setup.');
    } elseif ($action === 'reset_device') {
        if (!authorized($story,'admin') || !local_mode($story)) fail(403,'Verwaltungszugang erforderlich.');
        $conn->begin_transaction();
        try {
            $locked=find_story($conn,$id,true);
            if (!authorized($locked,'admin') || !local_mode($locked)) { $conn->rollback(); fail(403,'Verwaltungszugang erforderlich.'); }
            $conn->execute_query('UPDATE stories SET local_device=NULL WHERE id=?',[$id]);
            $conn->commit();
        } catch(Throwable $e) { $conn->rollback(); throw $e; }
        unset($_SESSION['local_ready'][$id]);
        redirect(story_url($id,true),'Gerätebindung aufgehoben. Das nächste bestätigte Gerät übernimmt.');
    } elseif ($action === 'resolve_decision' || $action === 'reveal_titles') {
        if(!authorized($story,'admin'))fail(403,'Verwaltungszugang erforderlich.');
        $conn->begin_transaction();
        try{
            $locked=find_story($conn,$id,true);
            if(!authorized($locked,'admin')){$conn->rollback();fail(403,'Verwaltungszugang erforderlich.');}
            if($action==='resolve_decision'){
                $choice=input('choice');
                if(story_phase($locked)!=='decision'||!in_array($choice,['1','2'],true)||(string)story_snapshot($conn,$id)['last_id']!==input('version')){$conn->rollback();fail(409,'Entscheidung nicht mehr verfügbar.');}
                $winner=$choice==='1'?$locked['decision_a']:$locked['decision_b'];
                $conn->execute_query('UPDATE stories SET decision_pending=0,decision_choice=?,decision_a=NULL,decision_b=NULL WHERE id=?',[$winner,$id]);
            }else{
                if(story_phase($locked)!=='titles'){$conn->rollback();fail(409,'Titelrunde nicht mehr verfügbar.');}
                $conn->execute_query('UPDATE stories SET title_pending=0 WHERE id=?',[$id]);
            }
            $conn->commit();
        }catch(Throwable $e){$conn->rollback();throw $e;}
        redirect(story_url($id,true),$action==='resolve_decision'?'Entscheidung abgeschlossen.':'Titelrunde vorzeitig aufgelöst.');
    } elseif ($action === 'restart_round') {
        if(!authorized($story,'admin')||!story_revealed($story)||!quick_round($story))fail(403,'Neue Runde nicht verfügbar.');
        $lock=hash('sha256','gg-rematch:'.$id);
        if((int)$conn->execute_query('SELECT GET_LOCK(?,5) AS acquired',[$lock])->fetch_assoc()['acquired']!==1)fail(409,'Eine neue Runde wird bereits erstellt.');
        try{
            $story=find_story($conn,$id);if(!authorized($story,'admin'))fail(403,'Verwaltungszugang erforderlich.');$new=(int)($story['next_round_id']??0);
            if(!$new){
                rate_limit($conn,'create',10);$admin=bin2hex(random_bytes(32));
                $new=round_create($conn,['title'=>random_story_title(),'participant'=>'','private'=>true,'size'=>(int)$story['sentences_per_turn'],'finish'=>(bool)$story['participant_finish'],'pixabay'=>false,'mode'=>$story['play_mode'],'slots'=>(int)$story['round_slots'],'game'=>game_mode($story),'max'=>$story['max_sentences'],'every'=>(int)$story['decision_every'],'deck'=>$story['prompt_deck'],'titles'=>(bool)$story['title_round_enabled'],'name'=>'Person 1'],$admin,true,round_players($conn,$id),$id);
            }
        }finally{$conn->execute_query('SELECT RELEASE_LOCK(?)',[$lock]);}
        $target=find_story($conn,$new);
        if(!authorized($target,'admin')){if(link_round($target))fail(403,'Verwaltungszugang zur Folgerunde erforderlich.');grant($target,'admin');}
        if(no_participation_password($target))$_SESSION['open_story'][$new]=$target['access_key'];
        redirect(story_url($new),'Neue Runde bereit. Die bisherige Online-Gruppe findet den Einstieg im Finale.');
    } elseif ($action === 'update') {
        if (!authorized($story, 'admin')) {
            fail(403, 'Admin-Anmeldung erforderlich.');
        }
        $title = trim(input('title'));
        $rawMax = trim(input('max_sentences'));
        $max = $rawMax === '' ? null : filter_var($rawMax, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>2147483647]]);
        $requested = input('status');
        $size = turn_size(input('sentences_per_turn') ?: (string)$story['sentences_per_turn']);
        $finish = isset($_POST['game_rules']) ? input('participant_finish') === '1' : (bool)$story['participant_finish'];
        $pixabay = finale_preferences_managed($story)?(bool)$story['use_pixabay']:(isset($_POST['game_rules']) ? input('use_pixabay') === '1' : (bool)$story['use_pixabay']);
        $privateNarration = isset($_POST['game_rules']) ? input('private_narration')==='1' && (bool)$story['is_private'] : (bool)$story['private_narration'];
        if ($size === null || !valid_title($title) || $max === false || !in_array($requested, ['ongoing','locked','completed'], true)) {
            $error = 'Prüfe Titel, Beitragsgrenze und Status.';
        } else {
            $conn->begin_transaction();
            try {
                $story = find_story($conn, $id, true);
                if (!authorized($story, 'admin')) {
                    $conn->rollback();
                    fail(403, 'Admin-Anmeldung erforderlich.');
                }
                if(finale_preferences_managed($story)){$pixabay=(bool)$story['use_pixabay'];if(story_revealed($story)&&$title!==$story['title']){$conn->rollback();fail(409,'Der Titel der fertigen Geschichte bleibt unverändert.');}}
                $count = contribution_count($conn, $id);
                $status = $story['status'] === 'completed' || $requested === 'completed' || ($max !== null && $count >= $max) ? 'completed' : $requested;
                $newlyComplete = $status === 'completed' && $story['status'] !== 'completed';
                $pending=$newlyComplete?title_round_needed($conn,$id):(int)$story['title_pending'];
                $conn->execute_query('UPDATE stories SET title = ?, max_sentences = ?, status = ?, title_pending=?, sentences_per_turn=?, participant_finish=?, use_pixabay=?, private_narration=? WHERE id = ?', [$title, $max, $status, $pending, $size, (int)$finish, (int)$pixabay, (int)$privateNarration, $id]);
                if(!finale_preferences_managed($story)&&$pixabay!==(bool)$story['use_pixabay']){$conn->execute_query('UPDATE stories SET consent_revision=consent_revision+1,image_attempt_at=0 WHERE id=?',[$id]);if(!$pixabay)$conn->execute_query('DELETE FROM story_images WHERE story_id=?',[$id]);}
                if ($story['is_private'] && !$privateNarration) $conn->execute_query('DELETE FROM story_audio WHERE story_id=?',[$id]);
                $conn->commit();
            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }
            // Revealed covers upgrade lazily from the reading page.
            redirect(story_url($id, true), 'Einstellungen gespeichert.');
        }
    } else {
        fail(400, 'Unbekannte Aktion.');
    }
}
$authorized = authorized($story, 'admin');
page_start($authorized ? 'Verwaltung: ' . $story['title'] : 'Geschichte verwalten');
?>
<div class="page-intro art-heading"><div><p class="eyebrow">Rundenverwaltung</p><h1><?= escape($authorized ? $story['title'] : 'Geschichte verwalten') ?></h1></div><?php story_art('admin','small'); ?></div>
<?php error_notice($error); ?>
<?php if (!$authorized&&link_round($story)): ?>
<section class="panel"><h2>Diese Runde gehört einem anderen Browser.</h2><p>Öffne deinen privaten Verwaltungslink, falls du die Runde erstellt hast.</p><form method="post" id="owner-recovery-form" action="<?= escape(story_url($id,true)) ?>" hidden><?php csrf_field(); ?><input type="hidden" name="action" value="recover_owner"><input type="hidden" name="recovery" id="owner-recovery-token"><p>Damit überträgst du die Verwaltung auf diesen Browser. Der alte Verwaltungslink wird ungültig.</p><button type="submit">Verwaltung wiederherstellen</button></form></section>
<?php elseif (!$authorized): ?>
<form method="post" action="<?= escape(story_url($id, true)) ?>" class="panel">
<?php csrf_field(); ?><input type="hidden" name="action" value="login">
<label for="admin-password">Admin-Passwort</label>
<input id="admin-password" name="admin_password" type="password" required autocomplete="current-password">
<button type="submit">Anmelden</button>
</form>
<?php else: ?>
<div class="admin-layout"><div class="admin-primary">
<section class="panel admin-overview">
<h2>Übersicht</h2><?php if(link_round($story)): ?><p class="hint">Du leitest diese Spielrunde. Dein Browser merkt sich den Zugang.</p><?php endif; ?>
<div class="admin-stats"><div><span>Status</span><strong><?= escape(status_label(story_phase($story))) ?></strong></div><div><span>Sichtbarkeit</span><strong><?= $story['is_private']?'Privat':'Öffentlich' ?></strong></div><div><span>Gespeicherte Sätze</span><strong><?= contribution_count($conn,$id) ?></strong></div></div>
<p>Spielvariante: <strong><?= escape(game_modes()[game_mode($story)][0]) ?></strong><?php if(game_mode($story)==='decision'): ?> · <?= game_vote_target($story) ?> Stimmen je Entscheidung<?php endif; ?></p><p><?= local_mode($story) ? 'Ein gemeinsames Gerät · '.(int)$story['local_count'].' Personen' : 'Mehrere Geräte · Online-Multiplayer' ?></p>
<p><?= link_round($story)?'Mitspielen über den Einladungslink.':(no_participation_password($story) ? ($story['is_private'] ? 'Der geheime Link gewährt Zugang. Teile ihn nur mit eingeladenen Personen.' : 'Teilnahme ohne Passwort möglich.') : 'Teile den Link und das Teilnahme-Passwort getrennt.') ?></p>
<div class="inline-actions"><a class="button" href="<?= escape(link_round($story)?story_url($id):share_story_url($story)) ?>">Zur Schreibseite →</a><button type="button" class="button secondary" data-share-invite data-copy-link="<?= escape(share_story_url($story)) ?>" hidden>Mitspielende einladen</button></div><p class="hint copy-feedback" role="status"></p>
</section>
<?php if (story_phase($story)==='titles'): ?><section class="panel"><h2>Titelrunde läuft</h2><p>Der Volltext bleibt bis zur letzten Titelabgabe verborgen.</p></section><?php endif; ?>
<?php if (story_revealed($story) && $story['use_pixabay']): ?><form method="post" class="panel" action="<?= escape(story_url($id,true)) ?>"><?php csrf_field(); ?><input type="hidden" name="action" value="refresh_image"><h2>Illustration</h2><p class="hint">Pixabay-Bild anhand des Geschichtentextes erneut suchen.</p><button type="submit" class="secondary">Bild suchen / aktualisieren</button></form><?php endif; ?>
<?php if (local_mode($story) && $story['local_device'] !== null): ?>
<form method="post" class="panel" action="<?= escape(story_url($id,true)) ?>"><?php csrf_field(); ?><input type="hidden" name="action" value="reset_device"><h2>Gemeinsames Gerät wechseln</h2><p class="hint">Bei Geräte- oder Sitzungsverlust kannst du die Bindung aufheben. Beiträge, Reihenfolge und Titelperspektiven bleiben erhalten.</p><button class="action-caution" type="submit" data-confirm="Gerätebindung aufheben?">Gerätebindung aufheben</button></form>
<?php endif; ?>
<?php if(story_phase($story)==='decision'): $snapshot=story_snapshot($conn,$id);[$a,$b]=decision_tally($conn,$id,(int)$snapshot['last_id']); ?>
<section class="panel"><h2>Entscheidungsrunde abschließen</h2><p class="hint">Wenn Personen fehlen, kannst du die Runde nach Absprache fortsetzen. Aktuell: <?= $a+$b ?> von <?= game_vote_target($story) ?> Stimmen.</p><form method="post" action="<?= escape(story_url($id,true)) ?>"><?php csrf_field(); ?><input type="hidden" name="action" value="resolve_decision"><input type="hidden" name="version" value="<?= (int)$snapshot['last_id'] ?>"><label for="resolve-choice">Handlungsrichtung</label><select id="resolve-choice" name="choice"><option value="1" <?= $a>=$b?'selected':'' ?>><?= escape($story['decision_a']) ?> (<?= $a ?> Stimmen)</option><option value="2" <?= $b>$a?'selected':'' ?>><?= escape($story['decision_b']) ?> (<?= $b ?> Stimmen)</option></select><button class="action-caution" type="submit" data-confirm="Entscheidung vorzeitig abschließen?">Entscheidung abschließen</button></form></section>
<?php elseif(story_phase($story)==='titles'): ?>
<section class="panel"><h2>Fehlende Titel überspringen</h2><p class="hint">Wenn eine Person ihre Browsersitzung verloren hat oder nicht mehr teilnehmen kann, lässt sich die Geschichte nach Absprache auflösen. Bereits abgegebene Titel bleiben erhalten.</p><form method="post" action="<?= escape(story_url($id,true)) ?>"><?php csrf_field(); ?><button class="action-caution" name="action" value="reveal_titles" data-confirm="Geschichte jetzt für alle berechtigten Personen auflösen?">Titelrunde vorzeitig auflösen</button></form></section>
<?php endif; ?>
<form method="post" action="<?= escape(story_url($id, true)) ?>" class="panel admin-settings">
<?php csrf_field(); ?><input type="hidden" name="action" value="update">
<h2>Geschichte &amp; Einstellungen</h2>
<label for="title">Titel</label>
<input id="title" name="title" maxlength="255" required value="<?= escape($story['title']) ?>" <?= finale_preferences_managed($story)&&story_revealed($story)?'readonly':'' ?>>
<label for="max">Maximale Anzahl von Sätzen</label>
<input id="max" type="number" name="max_sentences" min="1" max="2147483647" value="<?= escape($story['max_sentences']) ?>">
<p class="hint">Leer lassen für unbegrenzt. Die Geschichte endet nach einem vollständigen Zug, auch wenn dieser die Grenze überschreitet.</p>
<h2>Spielregeln</h2><input type="hidden" name="game_rules" value="1">
<label for="turn-size">Sätze pro Zug</label><input id="turn-size" name="sentences_per_turn" type="number" min="1" max="20" required value="<?= escape($story['sentences_per_turn']) ?>">
<label class="check"><input type="checkbox" name="participant_finish" value="1" <?= $story['participant_finish'] ? 'checked' : '' ?>> Teilnehmende dürfen die Geschichte mit ihrem Zug abschließen.</label>
<?php if(!finale_preferences_managed($story)): ?><label class="check"><input type="checkbox" name="use_pixabay" value="1" <?= $story['use_pixabay'] ? 'checked' : '' ?>> Pixabay-Cover suchen (freiwillig, auch privat). Nur ein allgemeiner Themenbegriff wird übertragen.</label><?php else: ?><p class="hint">Veröffentlichung und Pixabay-Cover werden im Finale gemeinsam entschieden.</p><?php endif; ?>
<?php if ($story['is_private']): ?><label class="check"><input type="checkbox" name="private_narration" value="1" <?= $story['private_narration']?'checked':'' ?>> Private Geschichte für ElevenLabs-Vorlesen freigeben. Der Text wird beim ausdrücklich bestätigten Vorlesen an ElevenLabs übertragen.</label><?php endif; ?>
<label for="status">Status</label>
<select id="status" name="status">
<?php foreach (['ongoing','locked','completed'] as $status): ?>
<?php if ($story['status'] !== 'completed' || $status === 'completed'): ?>
<option value="<?= escape($status) ?>" <?= $story['status'] === $status ? 'selected' : '' ?>><?= escape(status_label($status)) ?></option>
<?php endif; endforeach; ?>
</select>
<p class="hint">Abgeschlossene Geschichten bleiben abgeschlossen.</p>
<p id="finish-warning" class="notice" hidden>Beim Abschließen beginnt die verdeckte Titelrunde. Danach kann die Geschichte nicht weitergeschrieben werden.</p>
<button type="submit">Änderungen speichern</button>
</form>
<section class="panel"><details id="delete-story"><summary>Geschichte löschen</summary><p>Alle Sätze, Titel, Abstimmungen, Bilder und gespeicherten Audiodaten dieser Geschichte werden aus der Anwendungsdatenbank entfernt. Das kann nicht rückgängig gemacht werden.</p><form method="post" action="<?= escape(story_url($id,true)) ?>"><?php csrf_field(); ?><input type="hidden" name="action" value="delete_story"><label class="check"><input type="checkbox" name="confirm_delete" value="1" required>Geschichte endgültig löschen</label><button type="submit" class="action-caution">Jetzt löschen</button></form></details></section>
<?php if(link_round($story)): $recovery=round_recovery($story); ?><section class="panel"><details class="recovery-code" <?= $recovery!==null?'open':'' ?>><summary>Privaten Verwaltungslink sichern</summary><p>Nur für dich. Ein neuer Link ersetzt den bisherigen.</p><?php if($recovery!==null): ?><code><?= escape(public_url(owner_backup_url($story,$recovery))??owner_backup_url($story,$recovery)) ?></code><button type="button" class="secondary" id="copy-recovery" hidden>Verwaltungslink kopieren</button><p id="recovery-status" role="status"></p><?php endif; ?><form method="post" action="<?= escape(story_url($id,true)) ?>"><?php csrf_field(); ?><button type="submit" class="secondary" name="action" value="renew_recovery">Neuen Verwaltungslink erzeugen</button></form></details></section><?php endif; ?>
</div><aside class="panel admin-aside"><p class="eyebrow">Alles im Blick</p><h2>Deine Runde begleiten</h2><p>Teile den Einladungslink, passe die Spielregeln an und starte die Titelrunde, wenn eure Geschichte fertig ist.</p><a href="how-to.php#faq">Hilfe zur Verwaltung →</a><?php if(!link_round($story)): ?><form method="post" action="<?= escape(story_url($id, true)) ?>"><?php csrf_field(); ?><button class="action-quiet" type="submit" name="action" value="logout">Verwaltung abmelden</button></form><?php endif; ?></aside></div>
<?php endif; ?>
<p><a href="<?= escape(story_url($id)) ?>">Zur Geschichte</a></p>
<?php page_end(); ?>
