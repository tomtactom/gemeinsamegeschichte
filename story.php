<?php
declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';
$id = story_id();
$story = story_snapshot($conn, $id);
accept_story_link($story);
$error = '';
$size = (int)$story['sentences_per_turn'];
$drafts = []; $finish = false;
if ($_SERVER['REQUEST_METHOD']==='GET' && ($_GET['view']??'')==='preferences_state') {
    if(!finale_preference_seats($conn,$story))fail(403,'Abstimmung nicht verfügbar.');
    header('Content-Type: application/json; charset=UTF-8');echo json_encode(finale_preferences_state($conn,$story),JSON_THROW_ON_ERROR);exit;
}
if ($_SERVER['REQUEST_METHOD']==='GET' && ($_GET['view']??'')==='finale_state') {
    if(!round_finale_access($story))fail(403,'Gemeinsames Finale nicht verfügbar.');
    header('Content-Type: application/json; charset=UTF-8');echo json_encode(round_finale_state($story),JSON_THROW_ON_ERROR);exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['view'] ?? '') === 'state') {
    if (!can_read($story)) {
        fail(403, 'Anmeldung erforderlich.');
    }
    header('Content-Type: application/json; charset=UTF-8');
    $liveState=turn_state($story);
    $liveState['prompt']=game_prompt($story,$liveState);
    $liveState['round']=round_info($conn,$story);
    $liveState['decisionNeedsOptions']=decision_needs_options($conn,$story);
    if($liveState['status']==='decision'&&can_write($story)&&(!local_mode($story)||local_device_matches($story))){
        [$a,$b]=decision_tally($conn,$id,(int)$liveState['version']);
        $liveState['decisionProgress']=['submitted'=>$a+$b,'total'=>game_vote_target($story)];
    }
    if($liveState['status']==='titles'){
        [$titleTotal,$titleSubmitted]=title_round_counts($conn,$id);
        $liveState['titleProgress']=['total'=>$titleTotal,'submitted'=>$titleSubmitted];
    }
    echo json_encode($liveState, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    exit;
}
if (in_array($_SERVER['REQUEST_METHOD'],['GET','HEAD'],true) && ($_GET['view'] ?? '') === 'image') {
    if (!can_read($story) || !story_revealed($story)) fail(404,'Bild nicht verfügbar.');
    if ($story['use_pixabay'] && !isset($_GET['fallback'])) {
        $image = $conn->execute_query('SELECT mime,image FROM story_images WHERE story_id=?',[$id])->fetch_assoc();
        if ($image && in_array($image['mime'],['image/jpeg','image/png','image/webp'],true) && @getimagesizefromstring($image['image'])) {
            header('Content-Type: '.$image['mime']); echo $image['image']; exit;
        }
    }
    if(isset($_GET['pixabay']))fail(404,'Pixabay-Cover nicht verfügbar.');
    [$theme]=story_theme(story_full_text($conn,$id));
    header('Content-Type: image/svg+xml; charset=UTF-8'); echo story_cover_svg($theme,$id); exit;
}
if ($_SERVER['REQUEST_METHOD']==='GET' && in_array($_GET['view']??'',['pdf','epub'],true)){
    if(!can_read($story)||!story_revealed($story))fail(403,'Geschichte noch nicht verfügbar.');
    export_story($conn,$story,$_GET['view']);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['view'] ?? '') === 'text') {
    if (!can_read($story) || !story_revealed($story)) fail(403,'Geschichte noch nicht verfügbar.');
    header('Content-Type: text/plain; charset=UTF-8');
    header('Content-Disposition: attachment; filename="geschichte-'.$id.'.txt"');
    echo $story['title']."\n\n".implode("\n",story_text_parts($conn,$id)); exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = input('action');
    if ($action === 'finale_preferences') {
        rate_limit($conn,'finale-preferences:'.$id.':'.writer_key(),120,900);
        finale_preference_vote($conn,$id);
        redirect(story_url($id).'&preferences=1#finale-preferences','Deine Auswahl wurde gespeichert.');
    } elseif ($action === 'cover_refresh') {
        if (!can_read($story) || !story_revealed($story) || !$story['use_pixabay']) fail(403,'Bildsuche nicht verfügbar.');
        rate_limit($conn,'cover-refresh',30,3600);
        session_write_close();
        if (!story_image_source($conn,$id) && (int)$story['image_attempt_at']<time()-21600 && service_setting('STORY_PIXABAY_KEY')!=='') {
            rate_limit($conn,'cover-installation',60,3600,true);
            analyze_and_set_background($conn,$id);
        }
        $current=$conn->execute_query('SELECT * FROM stories WHERE id=?',[$id])->fetch_assoc();
        $source=$current&&$current['use_pixabay']&&can_read($current)?story_image_source($conn,$id):null;
        if(input('return')==='story')redirect(story_url($id).'#reading-book',$source?'Pixabay-Cover gefunden.':'Lokales Cover bleibt aktiv.');
        header('Content-Type: application/json; charset=UTF-8');echo json_encode(['available'=>$source!==null,'source'=>$source?safe_image_url($source['source_url']):null]);exit;
    } elseif ($action === 'speech') {
        if (!narration_allowed($conn,$story)) fail(403,'Vorlesen für diese Geschichte nicht freigegeben.');
        if ($story['is_private'] && input('consent')!=='1') fail(403,'Bestätige die Übertragung an ElevenLabs.');
        if (!speech_enabled()) fail(503,'ElevenLabs ist noch nicht eingerichtet. API-Schlüssel und Voice-ID im Setup prüfen.');
        if(input('consent')!=='1')fail(403,'Bestätige die Textübertragung an ElevenLabs.');
        $part=filter_var(input('part'),FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        $parts=story_text_parts($conn,$id);
        if ($part===false || !isset($parts[$part])) fail(400,'Ungültiger Audioabschnitt.');
        [$apiKey,$voice,$model]=eleven_config();
        $cacheKey=audio_cache_key($voice,$parts[$part],$model,$apiKey);
        $cached=$conn->execute_query('SELECT audio FROM story_audio WHERE story_id=? AND cache_key=?',[$id,$cacheKey])->fetch_assoc();
        if ($cached) { header('Content-Type: audio/mpeg'); echo $cached['audio']; exit; }
        rate_limit($conn,'speech-generation',30,3600);
        session_write_close();
        $lock=hash('sha256','story-audio:'.$id.':'.$cacheKey);
        $acquired=$conn->execute_query('SELECT GET_LOCK(?,2) AS locked',[$lock])->fetch_assoc();
        if ((int)$acquired['locked']!==1) fail(409,'Dieser Audioabschnitt wird gerade erstellt. Erneut auf Play drücken.');
        $audio=null;$problem=null;
        try {
            $cached=$conn->execute_query('SELECT audio FROM story_audio WHERE story_id=? AND cache_key=?',[$id,$cacheKey])->fetch_assoc();
            if ($cached) $audio=$cached['audio'];
            else {
                rate_limit($conn,'speech-installation',100,86400,true);
                [$audio,$problem,$usedProfile]=eleven_audio($parts[$part]);
                if ($audio!==null) {
                    try {
                        $conn->begin_transaction();
                        $latest=find_story($conn,$id,true);
                        if (!narration_allowed($conn,$latest)) { $audio=null;$problem='Vorlesefreigabe wurde geändert.'; }
                        else $conn->execute_query('INSERT INTO story_audio(story_id,cache_key,audio) VALUES (?,?,?) ON DUPLICATE KEY UPDATE audio=VALUES(audio)',[$id,$cacheKey,$audio]);
                        $conn->commit();
                    } catch(Throwable $e) { $conn->rollback();error_log('Audio cache write failed: '.get_class($e)); }
                }
            }
        } finally { $conn->execute_query('SELECT RELEASE_LOCK(?)',[$lock]); }
        if ($audio===null) fail(502,$problem??'ElevenLabs konnte kein Audio erzeugen.');
        if (isset($usedProfile)&&is_array($usedProfile)) header('X-Narration-Model: '.$usedProfile[1]);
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
    } elseif ($action==='finale_move') {
        $revision=filter_var(input('revision'),FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        if($revision===false)fail(422,'Ungültige Ansichtsrevision.');
        $result=round_finale_move($conn,$id,input('move'),$revision);
        header('Content-Type: application/json; charset=UTF-8');echo json_encode($result,JSON_THROW_ON_ERROR);exit;
    } elseif ($action==='join_rematch') {
        if(!round_finale_access($story)||empty($story['next_round_id']))fail(403,'Neue Runde nicht verfügbar.');
        $new=find_story($conn,(int)$story['next_round_id']);
        if(!quick_round($new)||local_mode($new)||round_member($new,writer_key())===null)fail(403,'Kein Platz in der neuen Runde.');
        if(link_round($new)||($new['is_private']&&no_participation_password($new)))$_SESSION['open_story'][(int)$new['id']]=$new['access_key'];
        elseif(!can_write($new))fail(403,'Zugang zur neuen Runde erforderlich.');
        redirect(story_url((int)$new['id']));
    } elseif ($action==='dice_reroll') {
        $diceState=turn_state($story);dice_reroll($story,$diceState);header('Content-Type: application/json; charset=UTF-8');echo json_encode(game_prompt($story,$diceState),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);exit;
    } elseif (in_array($action,['round_join','round_start','round_skip'],true)) {
        if(!can_write($story)||!quick_round($story))fail(403,'Rundenzugang erforderlich.');
        $conn->begin_transaction();try{
            $locked=find_story($conn,$id,true);
            if(!can_write($locked)||!quick_round($locked)){$conn->rollback();fail(403,'Rundenzugang erforderlich.');}
            if($action==='round_skip'){
                if(!authorized($locked,'admin')||story_phase($locked)!=='ongoing'||local_mode($locked)){$conn->rollback();fail(403,'Überspringen nicht verfügbar.');}
                if((string)$locked['local_next']!==input('expected_seat')||(string)$locked['turn_count']!==input('expected_turn')||(string)$locked['round_skip_rev']!==input('expected_skip')){$conn->rollback();fail(409,'Der aktuelle Zug hat gewechselt.');}
                $conn->execute_query('UPDATE stories SET local_next=?,round_skip_rev=round_skip_rev+1 WHERE id=?',[((int)$locked['local_next']%(int)$locked['round_slots'])+1,$id]);
            }elseif(story_phase($locked)!=='lobby'){$conn->rollback();fail(409,'Die Runde hat bereits begonnen.');}
            elseif($action==='round_join'){
                if(local_mode($locked)){$conn->rollback();fail(403,'Gemeinsames Gerät.');}
                $name=clean_player_name(input('player_name'));if($name===null){$conn->rollback();fail(422,'Gib einen Spielnamen mit bis zu 40 Zeichen ein.');}
                $member=round_member($locked,writer_key());$players=round_players($conn,$id);
                foreach($players as $p)if($p['writer']!==writer_key()&&mb_strtolower($p['name'])===mb_strtolower($name)){$conn->rollback();fail(422,'Dieser Spielname ist bereits vergeben.');}
                if($member!==null)$conn->execute_query('UPDATE round_players SET name=? WHERE story_id=? AND writer=?',[$name,$id,writer_key()]);
                elseif(count($players)<(int)$locked['round_slots'])$conn->execute_query('INSERT INTO round_players(story_id,seat,writer,name) VALUES (?,?,?,?)',[$id,count($players)+1,writer_key(),$name]);
                else{$conn->rollback();fail(409,'Die Runde ist voll.');}
            }else{
                if(!authorized($locked,'admin')){$conn->rollback();fail(403,'Nur die Verwaltung startet die Runde.');}
                if(local_mode($locked)){
                    $names=[];for($i=1;$i<=(int)$locked['round_slots'];$i++){
                        $name=clean_player_name(input('player_'.$i)?:'Person '.$i);if($name===null||in_array(mb_strtolower($name),$names,true)){$conn->rollback();fail(422,'Verwende unterschiedliche Spielnamen mit bis zu 40 Zeichen.');}$names[]=mb_strtolower($name);
                        $conn->execute_query('INSERT INTO round_players(story_id,seat,writer,name) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE name=VALUES(name)',[$id,$i,local_seat_writer($locked,$i),$name]);
                    }
                    $conn->execute_query('UPDATE stories SET round_started=1,local_device=? WHERE id=?',[writer_key(),$id]);
                }else{
                    $players=round_players($conn,$id);$n=count($players);if($n<2||($n!==(int)$locked['round_slots']&&input('start_smaller')!=='1')){$conn->rollback();fail(409,'Warte auf alle eingeladenen Personen oder starte mit der kleineren Gruppe.');}
                    if($n!==(int)$locked['round_slots']){$goal=$locked['max_sentences']===null?null:(int)ceil((int)$locked['max_sentences']/(int)$locked['round_slots'])*$n;$conn->execute_query('UPDATE stories SET round_started=1,round_slots=?,local_count=?,decision_quorum=?,decision_every=?,max_sentences=? WHERE id=?',[$n,$n,$n,$n,$goal,$id]);}else $conn->execute_query('UPDATE stories SET round_started=1 WHERE id=?',[$id]);
                }
            }$conn->commit();
        }catch(Throwable $e){$conn->rollback();throw $e;}if(link_round($story))remember_player();redirect(story_url($id));
    } elseif ($action === 'author_guess') {
        if(!story_revealed($story)||!can_write($story)||!quick_round($story)||(local_mode($story)?!local_device_matches($story):round_member($story,writer_key())===null))fail(403,'Ratespiel nicht verfügbar.');
        $sentence=filter_var(input('sentence_id'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $row=$conn->execute_query('SELECT a.writer,p.name FROM sentence_authors a JOIN round_players p ON p.story_id=a.story_id AND p.writer=a.writer WHERE a.story_id=? AND a.sentence_id=?',[$id,$sentence?:0])->fetch_assoc();if(!$row)fail(404,'Satz nicht verfügbar.');
        header('Content-Type: application/json; charset=UTF-8');echo json_encode(['correct'=>hash_equals(round_guess_token($id,$row['writer']),input('guess')),'name'=>$row['name']],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);exit;
    } elseif ($action === 'mission_share' || $action === 'mission_guess') {
        if(!story_revealed($story)||game_mode($story)!=='secret'||!can_write($story))fail(403,'Mission nicht verfügbar.');
        if($action==='mission_share'){$writer=round_mission_owner($conn,$story);if($writer===null)fail(403,'Nur eigene Missionen teilen.');$conn->execute_query('INSERT IGNORE INTO mission_challenges(story_id,writer) VALUES (?,?)',[$id,$writer]);redirect(story_url($id),'Deine Mission ist zum Erraten freigegeben.');}
        $challenge=null;foreach($conn->execute_query('SELECT writer FROM mission_challenges WHERE story_id=?',[$id]) as $r)if(hash_equals(round_guess_token($id,$r['writer']),input('challenge')))$challenge=$r['writer'];
        if($challenge===null)fail(404,'Mission nicht verfügbar.');
        if(!in_array(input('guess'),mission_choices($story,$challenge),true))fail(422,'Wähle eine Mission.');
        $answer=game_secret_motif($story,$challenge);header('Content-Type: application/json; charset=UTF-8');echo json_encode(['correct'=>input('guess')===$answer,'answer'=>$answer],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);exit;
    } elseif ($action === 'ready') {
        if (!local_mode($story) || !can_write($story)) fail(403,'Zugang erforderlich.');
        $conn->begin_transaction();
        try {
            $locked=find_story($conn,$id,true);
            if (!local_mode($locked) || !can_write($locked) ||
                ($locked['local_device'] !== null && !local_device_matches($locked))) {
                $conn->rollback(); fail(409,'Diese Geschichte wird an einem anderen gemeinsamen Gerät gespielt.');
            }
            if (story_phase($locked)==='locked') { $conn->rollback(); fail(409,'Die Geschichte ist pausiert.'); }
            $last=$conn->execute_query('SELECT id FROM sentences WHERE story_id=? ORDER BY id DESC LIMIT 1',[$id])->fetch_assoc();
            $conn->execute_query('UPDATE stories SET local_device=? WHERE id=?',[writer_key(),$id]);
            $conn->commit();
            if(story_phase($locked)==='ongoing')$_SESSION['local_ready'][$id]=(int)($last['id'] ?? 0);
            else unset($_SESSION['local_ready'][$id]);
        } catch(Throwable $e) { $conn->rollback(); throw $e; }
        redirect(story_url($id));
    } elseif ($action === 'title_ready') {
        if (story_phase($story)!=='titles' || !can_write($story) || !local_device_matches($story)) fail(403,'Titelrunde nicht verfügbar.');
        $seat=pending_local_title($conn,$story);
        if ($seat===null) fail(409,'Kein Titel ausstehend.');
        $_SESSION['title_ready'][$id]=$seat;
        redirect(story_url($id));
    } elseif ($action === 'suggest') {
        rate_limit($conn,'suggest:'.$id,30);
        $suggestion=trim(input('suggestion'));
        $conn->begin_transaction();
        $revealed=false;
        try {
            $locked=find_story($conn,$id,true);
            $phase=story_phase($locked);
            if($phase==='completed'&&finale_preferences_managed($locked)&&!$locked['is_private']){$conn->rollback();fail(409,'Bei veröffentlichten Geschichten bleiben die Titel unverändert.');}
            if (!can_write($locked) || !in_array($phase,['titles','completed'],true)) { $conn->rollback(); fail(403,'Titelrunde nicht verfügbar.'); }
            $suggestWriter=writer_key();
            if (local_mode($locked)) {
                $seat=filter_var(input('seat'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>(int)$locked['local_count']]]);
                if ($seat===false || !local_device_matches($locked) || ($phase==='titles' && (pending_local_title($conn,$locked)!==$seat || ($_SESSION['title_ready'][$id] ?? null)!==$seat))) {
                    $conn->rollback(); fail(403,'Bestätige die Übergabe an die richtige Person.');
                }
                $suggestWriter=local_seat_writer($locked,$seat);
            }
            if (!has_written($conn,$id,$suggestWriter)) { $conn->rollback(); fail(403,'Nur Mitwirkende können Titel vorschlagen.'); }
            if (!valid_title($suggestion)) {
                $conn->rollback(); http_response_code(422); $error='Gib einen Titel mit 1 bis 255 Zeichen ein.';
            } else {
                if ($phase==='titles') {
                    $conn->execute_query('INSERT IGNORE INTO title_suggestions(story_id,writer,title) VALUES (?,?,?)',[$id,$suggestWriter,$suggestion]);
                    if (!title_round_needed($conn,$id)) {
                        $conn->execute_query('UPDATE stories SET title_pending=0 WHERE id=?',[$id]);
                        $revealed=true;
                    }
                } else {
                    $conn->execute_query('INSERT IGNORE INTO title_suggestions(story_id,writer,title) VALUES (?,?,?)',[$id,$suggestWriter,$suggestion]);
                    if($conn->affected_rows===1&&finale_preferences_managed($locked))$conn->execute_query("DELETE FROM finale_preferences WHERE story_id=? AND kind='publication'",[$id]);
                }
                $conn->commit();
                unset($_SESSION['title_ready'][$id]);
                // The reading cover upgrades lazily; revealing the text never waits for Pixabay.
                redirect(story_url($id),$revealed?'Alle Titel sind da. Eure Geschichte ist bereit!':'Dein Titel wurde gespeichert.');
            }
        } catch(Throwable $e) { $conn->rollback(); throw $e; }
    } elseif ($action === 'motif_review') {
        if(!story_revealed($story)||game_mode($story)!=='secret'||!can_write($story))fail(403,'Motiv nicht verfügbar.');
        $writer=writer_key();
        if(local_mode($story)){
            $seat=filter_var(input('seat'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>(int)$story['local_count']]]);
            if($seat===false||!local_device_matches($story))fail(403,'Gemeinsames Gerät erforderlich.');
            $writer=local_seat_writer($story,$seat);
        }
        if(!has_written($conn,$id,$writer))fail(403,'Du hast in dieser Runde noch nicht geschrieben.');
        header('Content-Type: application/json; charset=UTF-8');echo json_encode(['motif'=>game_secret_motif($story,$writer)],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);exit;
    } elseif ($action === 'decision_vote') {
        rate_limit($conn,'decision-vote:'.$id,60);
        $choice=filter_var(input('choice'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>2]]);
        $version=filter_var(input('version'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if($choice===false||$version===false)fail(422,'Wähle eine Richtung.');
        $conn->begin_transaction();
        try{
            $locked=find_story($conn,$id,true);
            $last=story_snapshot($conn,$id);
            if(!can_write($locked)||story_phase($locked)!=='decision'||(int)$last['last_id']!==$version){$conn->rollback();fail(409,'Diese Abstimmung ist nicht mehr verfügbar.');}
            $voter=decision_voter($conn,$locked,$version);
            if($voter===null){$conn->rollback();fail(403,'Keine weitere Stimme verfügbar.');}
            // A local vote explicitly binds to the displayed seat, preventing double submits.
            if(local_mode($locked)&&!hash_equals($voter,(string)input('seat_token'))){$conn->rollback();fail(409,'Die nächste Person ist an der Reihe.');}
            $conn->execute_query('INSERT IGNORE INTO decision_votes(story_id,version,voter,choice) VALUES (?,?,?,?)',[$id,$version,$voter,$choice]);
            [$a,$b]=decision_tally($conn,$id,$version);
            if($a+$b>=game_vote_target($locked)){
                $winner=$a>=$b?$locked['decision_a']:$locked['decision_b'];
                $conn->execute_query('UPDATE stories SET decision_pending=0,decision_choice=?,decision_a=NULL,decision_b=NULL WHERE id=?',[$winner,$id]);
            }
            $conn->commit();
        }catch(Throwable $e){$conn->rollback();throw $e;}
        redirect(story_url($id),'Deine Stimme wurde gespeichert.');
    } elseif ($action === 'title_vote') {
        rate_limit($conn,'title-vote:'.$id,60);
        $conn->begin_transaction();
        try{
            $locked=find_story($conn,$id,true);
            if(!story_revealed($locked)||!can_read($locked)){$conn->rollback();fail(403,'Titelabstimmung noch nicht verfügbar.');}
            $voter=title_vote_voter($conn,$locked);
            if($voter===null){$conn->rollback();fail(403,'Nur Mitwirkende können abstimmen.');}
            if(local_mode($locked)&&!hash_equals($voter,input('seat_token'))){$conn->rollback();fail(409,'Die nächste Person ist an der Reihe.');}
            $candidate=null;
            foreach(title_vote_candidates($conn,$id) as $entry)if(hash_equals(title_vote_token($id,$entry['writer']),input('candidate')))$candidate=$entry['writer'];
            if($candidate===null){$conn->rollback();fail(422,'Wähle einen gültigen Titel.');}
            $conn->execute_query('INSERT IGNORE INTO title_votes(story_id,voter,candidate) VALUES (?,?,?)',[$id,$voter,$candidate]);
            $conn->commit();
        }catch(Throwable $e){$conn->rollback();throw $e;}
        redirect(story_url($id),'Deine Titelstimme wurde gespeichert.');
    } elseif ($action === 'add') {
        if (!can_write($story)) {
            fail(403, 'Teilnahme-Passwort erforderlich.');
        }
        // A shared Wi-Fi or one physical device is not one player.
        if(quick_round($story)){
            rate_limit($conn,'round-contribution:'.$id,500);
            rate_limit($conn,'round-player:'.$id.':'.contribution_writer($story),40);
        }else rate_limit($conn, 'contribution:' . $id, 30);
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
            $error = 'Schreibe die vereinbarte Anzahl vollständiger Sätze mit Punkt, Frage- oder Ausrufezeichen (je maximal 300 Zeichen).';
        } else {
            $conn->begin_transaction();
            try {
                $locked = find_story($conn, $id, true);
                $last = $conn->execute_query('SELECT id FROM sentences WHERE story_id = ? ORDER BY id DESC LIMIT 1', [$id])->fetch_assoc();
                $current = (int)($last['id'] ?? 0);
                if (!can_write($locked) || story_phase($locked) !== 'ongoing') {
                    $error = 'Die Geschichte ist aktuell nicht beschreibbar.';
                } elseif ((int)$locked['sentences_per_turn'] !== $size || ($finish && !$locked['participant_finish'])) {
                    $error = 'Die Spielregeln haben sich geändert. Prüfe deinen Zug erneut.';
                } elseif (local_mode($locked) && !local_ready($locked,$current)) {
                    $error = 'Bestätige zuerst die Geräteübergabe.';
                } elseif (!local_mode($locked) && !round_can_take_turn($locked)) {
                    $error = 'Jetzt ist eine andere Person an der Reihe.';
                } elseif ($version !== $current) {
                    $error = 'Inzwischen hat jemand weitergeschrieben. Dein Entwurf ist erhalten. Lies den neuen letzten Satz und passe deinen Beitrag bei Bedarf an.';
                }
                $invalidOptions=$error===''&&!$finish&&decision_needs_options($conn,$locked)&&decision_options(input('decision_a'),input('decision_b'))===null;
                if($invalidOptions)$error='Gib zwei unterschiedliche Handlungsrichtungen ein. Dein Entwurf bleibt erhalten.';
                if ($error !== '') {
                    $conn->rollback();
                    http_response_code($invalidOptions?422:409);
                } else {
                    $count = contribution_count($conn, $id);
                    $max = $locked['max_sentences'];
                    if ($max !== null && $count >= (int)$max) {
                        $conn->execute_query("UPDATE stories SET status = 'completed',title_pending=? WHERE id = ?", [title_round_needed($conn,$id),$id]);
                        $conn->commit();
                        redirect(story_url($id), 'Die Geschichte ist abgeschlossen.');
                    }
                    $complete = $finish || ($max !== null && $count + $size >= (int)$max);
                    $decision=decision_needs_options($conn,$locked)&&!$complete;
                    $options=$decision?decision_options(input('decision_a'),input('decision_b')):null;
                    if($decision&&$options===null){$conn->rollback();fail(422,'Gib zwei unterschiedliche Handlungsrichtungen ein.');}
                    $writer=contribution_writer($locked);
                    foreach (game_insert_order($locked,$normalized) as $value) {
                        $conn->execute_query('INSERT INTO sentences (story_id,sentence) VALUES (?,?)', [$id,$value]);
                        if(quick_round($locked))$conn->execute_query('INSERT INTO sentence_authors(sentence_id,story_id,writer) VALUES (?,?,?)',[(int)$conn->insert_id,$id,$writer]);
                    }
                    $conn->execute_query('INSERT IGNORE INTO story_writers (story_id,writer) VALUES (?,?)', [$id,$writer]);
                    $next=quick_round($locked)?((int)$locked['local_next']%(int)$locked['round_slots'])+1:(local_mode($locked) ? ((int)$locked['local_next'] % (int)$locked['local_count'])+1 : 1);
                    $conn->execute_query('UPDATE stories SET last_writer=?, status=?, local_next=?,title_pending=?,turn_count=turn_count+1 WHERE id=?', [$writer,$complete?'completed':'ongoing',$next,$complete?title_round_needed($conn,$id):0,$id]);
                    if(game_mode($locked)==='decision'){
                        $conn->execute_query('UPDATE stories SET decision_pending=?,decision_a=?,decision_b=?,decision_choice=NULL WHERE id=?',[(int)$decision,$options[0]??null,$options[1]??null,$id]);
                    }
                    $conn->commit();
                    unset($_SESSION['local_ready'][$id]);
                    // Cover lookup is independent of writing and title submission.
                    redirect(story_url($id), $complete ? 'Eure Geschichte ist fertig!' : 'Dein Zug ist gespeichert. Jetzt schreibt eine andere Person weiter.');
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
$seo=[];
$readingRows=[];$readingParts=[];$readingImage=null;$full='';
if($read&&story_revealed($story)){
    $readingRows=story_ordered_rows($conn,$id)->fetch_all(MYSQLI_ASSOC);
    $readingParts=story_parts_from_rows($readingRows);
    $full=implode(' ',$readingParts);
    if($story['use_pixabay'])$readingImage=story_image_source($conn,$id);
}
if(!$story['is_private'] && story_revealed($story) && !isset($_GET['key']) && !isset($_GET['view'])){
    $excerpt=trim(preg_replace('/\s+/u',' ',$full)??'');
    $seo=['index'=>true,'path'=>story_url($id),'type'=>'article','description'=>$excerpt!==''?mb_strimwidth($excerpt,0,155,'…','UTF-8'):'Eine gemeinsam geschriebene Geschichte. Entdecke die individuellen Titel und das Finale.'];
    if($readingImage)$seo['image']=story_url($id).'&view=image';
}
$seo['story_studio']=true;
$phase=$read?story_phase($story):'access';
$scene=$phase==='lobby'?'lobby':($phase==='completed'?'finale':($phase==='titles'?'titles':($phase==='decision'?'decision':(!$read?'access':($phase==='locked'?'paused':(local_mode($story)&&!$state['canSubmit']?'handoff':'writing'))))));
page_start($read ? $story['title'] : 'Private Geschichte',$seo);
?>
<div class="story-studio" id="story-studio" data-scene="<?= escape($scene) ?>" data-focus="off" data-quick="<?= quick_round($story)?'1':'0' ?>">
<div class="studio-topbar"><a class="studio-back" href="index.php"><span aria-hidden="true">←</span> Übersicht</a><?php if($read): ?><button class="studio-quiet" id="studio-focus" type="button" aria-pressed="false" hidden><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="M8 3H3v5m13-5h5v5M3 16v5h5m13-5v5h-5"/></svg><span>Fokus</span></button><?php endif; ?></div>
<header class="studio-heading"><div><p class="studio-kicker"><span class="studio-star" aria-hidden="true">✦</span> <?= $phase==='completed'?'Eure fertige Geschichte':($phase==='titles'?'Eure Titel':($read?'Eure Spielrunde':'Private Geschichte')) ?></p><h1 id="story-title"><?= escape($read ? $story['title'] : 'Private Geschichte') ?></h1>
<?php if($read): ?><div class="studio-meta"><p class="story-badge" id="story-status" data-status="<?= escape($phase) ?>"><?= escape(status_label($phase)) ?></p><span><?= escape(game_modes()[game_mode($story)][0]) ?></span><?php info_tip('Spielrunde',(local_mode($story)?'Ein Gerät · '.(int)$story['local_count'].' Personen':'Online').' · '.($story['is_private']?'Privat':'Öffentlich')); ?></div><?php endif; ?></div>
<div class="studio-emblem" aria-hidden="true"><svg viewBox="0 0 120 120" fill="none"><circle cx="60" cy="60" r="52" stroke="currentColor" stroke-opacity=".23"/><circle cx="60" cy="60" r="39" stroke="currentColor" stroke-opacity=".2" stroke-dasharray="2 7"/><path d="M60 13 65 51 107 60 65 66 60 107 54 66 13 60 54 51Z" fill="currentColor" opacity=".18"/><path d="M60 36 66 54 84 60 66 66 60 84 54 66 36 60 54 54Z" fill="currentColor"/><circle cx="60" cy="60" r="6" fill="var(--studio-bg)"/></svg></div></header>
<?php error_notice($error); ?>
<?php if($error!==''&&$drafts&&!local_mode($story)&&$write&&($phase!=='ongoing'||!$state['canSubmit'])): ?>
<section class="panel recovered-draft"><h2>Dein nicht gespeicherter Entwurf</h2><p>Du kannst den Text kopieren und später weiterverwenden.</p><textarea readonly rows="5" aria-label="Nicht gespeicherter Entwurf"><?= escape(implode("\n",array_filter(array_merge($drafts,[input('decision_a'),input('decision_b')])))) ?></textarea></section>
<?php endif; ?>
<?php if ($read): ?>
<ol class="studio-journey" aria-label="Spielphase"><?php foreach(['writing'=>['01','Schreiben'],'titles'=>['02','Titelrunde'],'finale'=>['03','Finale']] as $step=>[$number,$name]): $current=$scene==='titles'?'titles':($scene==='finale'?'finale':'writing'); $done=($current==='titles'&&$step==='writing')||($current==='finale'&&$step!=='finale'); ?><li data-step="<?= $step ?>" <?= $current===$step?'aria-current="step"':'' ?> class="<?= $done?'journey-done':'' ?>"><span class="journey-number"><?= $done?'✓':$number ?></span><span><?= $name ?></span></li><?php endforeach; ?></ol>

<?php if (story_phase($story)==='lobby'): ?>
<?php $members=round_players($conn,$id);$member=local_mode($story)?null:round_member($story,writer_key());$host=authorized($story,'admin');$recovery=round_recovery($story); ?>
<section class="panel round-lobby" id="round-lobby" data-state-url="<?= escape(story_url($id).'&view=state') ?>">
<div class="field-heading art-heading"><h2><?= local_mode($story)?'Wer spielt mit?':'Wartet auf die anderen' ?></h2><?php story_art('lobby','small'); ?><?php info_tip('Spielstart',local_mode($story)?'Spielnamen sind optional. Reicht das Gerät nach jedem Zug weiter.':'Teile den Einladungslink. Wenn alle da sind, startet die Spielleitung die Runde.'); ?></div>
<?php if($recovery!==null): ?><details class="recovery-code"><summary>Privaten Verwaltungslink sichern</summary><p>Nur für dich. Damit kannst du die Verwaltung nach einem Browserwechsel wiederherstellen. Nicht an Mitspielende senden.</p><code><?= escape(link_round($story)?(public_url(owner_backup_url($story,$recovery))??owner_backup_url($story,$recovery)):$recovery) ?></code><button type="button" class="secondary" id="copy-recovery" hidden>Verwaltungslink kopieren</button><p id="recovery-status" role="status"></p></details><?php endif; ?>
<?php if(local_mode($story)): if($host): ?><form method="post" action="<?= escape(story_url($id)) ?>"><?php csrf_field(); ?><input type="hidden" name="action" value="round_start"><div class="lobby-names"><?php for($seat=1;$seat<=(int)$story['round_slots'];$seat++): ?><label>Person <?= $seat ?><input name="player_<?= $seat ?>" placeholder="Person <?= $seat ?>" value="<?= escape($members[$seat-1]['name']??'') ?>" maxlength="40" autocomplete="off"></label><?php endfor; ?></div><button type="submit">Erste Runde starten</button></form><?php else: ?><p>Die Person, die die Runde erstellt hat, startet das Spiel.</p><?php endif;
else: ?>
<p id="lobby-count" role="status"><?= count($members) ?> von <?= (int)$story['round_slots'] ?> dabei</p><ol id="lobby-players" class="lobby-players"><?php foreach($members as $p): ?><li><?= escape($p['name']) ?></li><?php endforeach; ?></ol>
<?php if($write&&(!$member||(!link_round($story)&&count($members)<(int)$story['round_slots']))): ?><form method="post" action="<?= escape(story_url($id)) ?>"><?php csrf_field(); ?><input type="hidden" name="action" value="round_join"><label for="join-name">Dein Spielname</label><input id="join-name" name="player_name" required maxlength="40" value="<?= escape($member['name']??'') ?>"><button type="submit"><?= $member?'Name ändern':'Mitspielen' ?></button></form><?php endif; ?>
<?php if($write&&(!link_round($story)||$host||$member)): ?><div class="invite-panel"><button type="button" class="<?= $host&&count($members)<(int)$story['round_slots']?'action-primary':'secondary' ?>" data-share-invite data-copy-link="<?= escape(share_story_url($story)) ?>" hidden><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="M12 16V3m-5 5 5-5 5 5M5 13v7h14v-7" stroke-linecap="round" stroke-linejoin="round"/></svg> Mitspielende einladen</button><p class="copy-feedback" role="status"></p><details class="invite-details"><summary>Einladungslink</summary><div class="invite-url"><input type="text" readonly aria-label="Einladungslink" value="<?= escape(public_url(share_story_url($story))??share_story_url($story)) ?>"><button type="button" class="secondary" data-copy-link="<?= escape(share_story_url($story)) ?>" hidden>Link kopieren</button></div><p class="copy-feedback" role="status"></p></details></div><?php endif; ?>
<?php if($host): ?><form method="post" action="<?= escape(story_url($id)) ?>"><?php csrf_field(); ?><button type="submit" id="lobby-start" name="action" value="round_start" <?= count($members)===(int)$story['round_slots']?'':'disabled' ?>>Gemeinsam starten</button></form><form method="post" action="<?= escape(story_url($id)) ?>"><?php csrf_field(); ?><input type="hidden" name="action" value="round_start"><input type="hidden" name="start_smaller" value="1"><button type="submit" class="secondary" id="lobby-small" <?= count($members)>=2&&count($members)<(int)$story['round_slots']?'':'hidden' ?> data-confirm="Mit den bereits anwesenden Personen starten?">Mit kleinerer Gruppe starten</button></form><?php endif; ?>
<?php endif; ?></section>
<?php elseif (story_phase($story)==='decision'): ?>
<?php $version=(int)$story['last_id'];$voter=decision_voter($conn,$story,$version);[$votesA,$votesB]=decision_tally($conn,$id,$version);$voted=$voter!==null&&$conn->execute_query('SELECT 1 FROM decision_votes WHERE story_id=? AND version=? AND voter=?',[$id,$version,$voter])->fetch_row(); ?>
<section class="panel game-decision" id="decision-round" data-state-url="<?= escape(story_url($id).'&view=state') ?>">
<div class="art-heading"><h2>Wie geht es weiter?</h2><?php story_art('decision','small'); ?></div>
<?php if($write&&(!local_mode($story)||local_device_matches($story))): ?>
<div class="decision-clue"><span class="eyebrow">Letzter gemeinsamer Hinweis</span><p><?= escape($story['last_sentence']??'') ?></p></div><p id="decision-progress" role="status"><?= $votesA+$votesB ?> von <?= game_vote_target($story) ?> Stimmen</p><progress id="decision-meter" class="decision-meter" value="<?= $votesA+$votesB ?>" max="<?= game_vote_target($story) ?>" aria-label="Abstimmungsfortschritt"></progress>
<?php if(local_mode($story)&&$voter!==null): ?><p>Reicht das Gerät an <?= escape(round_name($story,local_voter_seat($story,$voter))) ?> weiter. Die Stimme bleibt verdeckt.</p><?php endif; ?>
<?php if($voter!==null&&!$voted): ?><form method="post" class="decision-form" action="<?= escape(story_url($id)) ?>"><?php csrf_field(); ?><input type="hidden" name="action" value="decision_vote"><input type="hidden" name="version" value="<?= $version ?>"><?php if(local_mode($story)): ?><input type="hidden" name="seat_token" value="<?= escape($voter) ?>"><?php endif; ?>
<div class="decision-paths"><?php foreach([1=>$story['decision_a'],2=>$story['decision_b']] as $choice=>$direction): ?><button type="submit" name="choice" value="<?= $choice ?>"><span class="game-symbol"><?= $choice===1?'↖':'↗' ?></span><span>Weg <?= $choice ?></span><strong><?= escape($direction) ?></strong></button><?php endforeach; ?></div></form>
<?php else: ?><p>Deine Stimme ist abgegeben. Die nächste Runde beginnt nach der Entscheidung.</p><?php endif; ?>
<p class="hint">Online entscheiden <?= game_vote_target($story) ?> verschiedene Browsersitzungen, am gemeinsamen Gerät alle Plätze. Bei Gleichstand gewinnt Weg 1. Falls jemand fehlt, kann die Verwaltung die Entscheidung abschließen.</p>
<?php elseif($write&&local_mode($story)&&$story['local_device']===null): ?><form method="post" action="<?= escape(story_url($id)) ?>"><?php csrf_field(); ?><button name="action" value="ready">Gemeinsames Gerät verbinden</button></form>
<?php else: ?><p>Die Mitwirkenden stimmen gerade über den nächsten Handlungsverlauf ab.</p><?php endif; ?>
<a href="<?= escape(story_url($id)) ?>">Status aktualisieren</a></section>
<?php elseif (story_phase($story)==='titles'): ?>
<?php [$total,$submitted]=title_round_counts($conn,$id); ?>
<section class="panel title-round" id="title-round" data-state-url="<?= escape(story_url($id).'&view=state') ?>">
<?php story_art('titles','medium'); ?>
<h2>Wie würdest du die Geschichte nennen?</h2>
<p>Gib deiner Vorstellung einen eigenen Titel. Die Geschichte und alle anderen Titel bleiben bis zum Ende dieser Runde verborgen.</p>
<div class="round-count"><div class="round-meter-label"><p id="studio-title-count" aria-live="polite"><?= $submitted ?> von <?= $total ?> Titeln abgegeben</p><span aria-hidden="true">✦</span></div><progress id="studio-title-meter" aria-label="Fortschritt der Titelrunde" max="<?= max(1,$total) ?>" value="<?= $submitted ?>"><?= $submitted ?> / <?= $total ?></progress></div>
<?php if ($write && local_mode($story) && $story['local_device']===null): ?>
<form method="post" action="<?= escape(story_url($id)) ?>"><?php csrf_field(); ?><button name="action" value="ready">Gemeinsames Gerät verbinden</button></form>
<?php elseif ($write && local_device_matches($story) && ($seat=pending_local_title($conn,$story))!==null): ?>
<?php if (($_SESSION['title_ready'][$id] ?? null)!==$seat): ?>
<div class="handoff-panel"><h3><?= escape(round_name($story,$seat)) ?> ist an der Reihe.</h3><p>Reicht das Gerät weiter.</p><form method="post" action="<?= escape(story_url($id)) ?>"><?php csrf_field(); ?><button name="action" value="title_ready">Ich bin <?= escape(round_name($story,$seat)) ?> · Titel eingeben</button></form></div>
<?php else: ?>
<form method="post" class="suggest-form" action="<?= escape(story_url($id)) ?>"><?php csrf_field(); ?><input type="hidden" name="action" value="suggest"><input type="hidden" name="seat" value="<?= $seat ?>"><label for="suggestion"><?= escape(round_name($story,$seat)) ?> · Dein Titel</label><input id="suggestion" name="suggestion" maxlength="255" required autocomplete="off"><button type="submit">Titel verdeckt abgeben →</button></form>
<?php endif; ?>
<?php elseif ($write && !local_mode($story) && has_written($conn,$id) && !$conn->execute_query('SELECT 1 FROM title_suggestions WHERE story_id=? AND writer=?',[$id,writer_key()])->fetch_row()): ?>
<form method="post" class="suggest-form" action="<?= escape(story_url($id)) ?>"><?php csrf_field(); ?><input type="hidden" name="action" value="suggest"><label for="suggestion">Dein Titel</label><input id="suggestion" name="suggestion" maxlength="255" required autocomplete="off"><button type="submit">Titel verdeckt abgeben →</button></form>
<?php else: ?><p class="hint">Die anderen Mitwirkenden geben noch ihre Titel ab.</p><?php endif; ?>
<p><a href="<?= escape(story_url($id)) ?>">Status aktualisieren</a></p>
</section>
<?php elseif (story_revealed($story)): ?>
<?php [$theme,$themeLabel]=story_theme($full); $finalRows=$readingRows; ?>
<section class="panel shared-finale" id="shared-finale"><div class="art-heading"><h2>Eure Geschichte ist fertig!</h2><?php story_art('finale','small'); ?></div><p class="hint"><?= count($finalRows) ?> Sätze</p>
<?php if(round_finale_access($story)): $sync=round_finale_state($story); ?>
<section id="online-finale" class="online-finale" data-url="<?= escape(story_url($id)) ?>" data-state-url="<?= escape(story_url($id).'&view=finale_state') ?>" data-host="<?= $sync['host']?'1':'0' ?>" data-revision="<?= $sync['revision'] ?>">
<?php csrf_field(); ?>
<div class="field-heading live-read-heading"><span class="hint">Gemeinsam aufdecken</span><?php info_tip('Live lesen','Die Spielleitung blättert weiter. Alle Mitlesenden sehen denselben Satz und können jederzeit selbst weiterlesen.'); ?></div>
<button type="button" id="sync-join" class="action-primary" hidden><?= $sync['host']?'Gemeinsames Lesen starten':'Live mitlesen' ?></button>
<div id="sync-stage" hidden><p id="sync-counter" class="hint" role="status"></p><p id="sync-text" class="sync-text" aria-live="polite"></p>
<?php if($sync['host']): ?><div class="sync-controls"><button type="button" data-sync-move="back" class="secondary">Zurück</button><button type="button" data-sync-move="next">Nächster Satz →</button><button type="button" data-sync-move="end" class="action-quiet">Gemeinsam beenden</button></div><?php endif; ?>
<button type="button" id="sync-leave" class="action-quiet">Selbst weiterlesen</button></div><p id="sync-message" class="hint" role="status"></p>
<form method="post" id="rematch-join" action="<?= escape(story_url($id)) ?>" <?= $sync['rematch']?'':'hidden' ?>><?php csrf_field(); ?><button type="submit" name="action" value="join_rematch">Zur neuen Runde →</button></form>
</section>
<?php endif; ?>
<div class="finale-choices"><button type="button" id="reveal-start" class="<?= round_finale_access($story)?'secondary':'action-primary' ?>" hidden><?= round_finale_access($story)?'Für mich aufdecken':'Gemeinsam aufdecken' ?></button><a class="button action-outline" href="#reading-text" id="read-all">Alles lesen</a><a class="button action-outline" href="#speech-player"><?= narration_allowed($conn,$story)&&speech_enabled()?'Vorlesen lassen':'Vorlesen · Einstellungen' ?></a></div>
<div id="reveal-stage" hidden aria-live="polite"><p id="reveal-counter" class="hint"></p><p id="reveal-text"></p><button type="button" id="reveal-next">Nächster Satz →</button><button type="button" id="reveal-back" class="secondary">Zurück</button><button type="button" id="reveal-close" class="action-quiet">Beenden</button></div>
<template id="reveal-sentences"><?php foreach($finalRows as $r): ?><span><?= escape($r['sentence']) ?></span><?php endforeach; ?></template></section>
<?php if(quick_round($story)&&$write&&(local_mode($story)?local_device_matches($story):round_member($story,writer_key())!==null)): $guessRows=$conn->execute_query('SELECT s.id,s.sentence FROM sentences s JOIN sentence_authors a ON a.sentence_id=s.id AND a.story_id=s.story_id WHERE s.story_id=? ORDER BY s.id LIMIT 40',[$id])->fetch_all(MYSQLI_ASSOC);$guessOptions=round_players($conn,$id);if(count($guessOptions)>1&&$guessRows): ?>
<details class="panel party-guess"><summary>Wer hat das geschrieben?</summary><p>Erratet gemeinsam, von wem ein Satz stammt.</p><form class="guess-form" method="post" action="<?= escape(story_url($id)) ?>"><?php csrf_field(); ?><input type="hidden" name="action" value="author_guess"><label>Satz auswählen<select name="sentence_id"><?php foreach($guessRows as $r): ?><option value="<?= (int)$r['id'] ?>"><?= escape($r['sentence']) ?></option><?php endforeach; ?></select></label><label>Wer war es?<select name="guess"><?php foreach($guessOptions as $g): ?><option value="<?= escape(round_guess_token($id,$g['writer'])) ?>"><?= escape($g['name']) ?></option><?php endforeach; ?></select></label><button type="submit">Auflösen</button><p role="status" class="guess-result"></p></form></details>
<?php endif;endif; ?>

<div class="reading-tools studio-reader-tools"><div class="reading-size" role="group" aria-label="Schriftgröße"><button type="button" data-reading-size="normal" aria-pressed="true" aria-label="Normale Schriftgröße" hidden>A</button><button type="button" data-reading-size="large" aria-pressed="false" aria-label="Große Schrift" hidden>A+</button></div><div class="studio-reading-meter"><span id="studio-reading-percent">Lesefortschritt</span><progress id="reading-progress" aria-label="Lesefortschritt" max="100" value="0" hidden></progress></div><a class="studio-quiet" href="#reading-text">Zum Text ↓</a></div>
<article class="completed-story reading-book theme-<?= escape($theme) ?>" id="reading-book">
<?php $image=$readingImage; $canNarrate=narration_allowed($conn,$story); $audioParts=count($readingParts); ?>
<div class="reading-cover">
<img class="story-image" fetchpriority="high" decoding="async" width="1200" height="560" id="reading-cover-image" src="<?= escape(story_url($id).'&view=image') ?>" alt="" referrerpolicy="no-referrer" data-fallback="<?= escape(story_url($id).'&view=image&fallback=1') ?>">
<div class="cover-title"><span class="cover-edition">Eure Geschichte</span><h2><?= escape($story['title']) ?></h2><p><?= escape($themeLabel) ?> · Gemeinsam geschrieben</p></div>
</div>
<div class="cover-credit hint" id="cover-credit"><?php if ($image && ($source=safe_image_url($image['source_url']))!==null): ?><a href="<?= escape($source) ?>" rel="noopener noreferrer">Bildquelle: Pixabay</a><?php else: ?><?= $image?'Pixabay-Illustration':'Lokale Themenillustration' ?><?php endif; ?></div>
<?php if($story['use_pixabay']&&!$image): $pixabayReady=service_setting('STORY_PIXABAY_KEY')!==''&&function_exists('curl_init'); ?>
<p id="cover-status" class="hint" role="status"><?= !$pixabayReady?'Pixabay ist freigegeben. Ohne API-Verbindung bleibt das lokale Cover.':((int)$story['image_attempt_at']<time()-21600?'Pixabay-Cover wird gesucht.':'Noch kein Pixabay-Cover verfügbar. Das lokale Cover bleibt.') ?></p>
<?php if($pixabayReady&&(int)$story['image_attempt_at']<time()-21600): ?>
<div id="cover-upgrade" data-url="<?= escape(story_url($id)) ?>" data-csrf="<?= escape($_SESSION['csrf']) ?>" hidden></div>
<noscript><form method="post" action="<?= escape(story_url($id)) ?>"><?php csrf_field(); ?><input type="hidden" name="action" value="cover_refresh"><input type="hidden" name="return" value="story"><button type="submit" class="secondary">Pixabay-Cover suchen</button></form></noscript>
<?php endif;endif; ?>
<section class="reading-player" id="speech-player" aria-label="Geschichte anhören" data-url="<?= escape(story_url($id)) ?>" data-parts="<?= $audioParts ?>" data-private="<?= $story['is_private']?'1':'0' ?>" data-state="idle">
<input type="hidden" id="speech-csrf" value="<?= escape($_SESSION['csrf']) ?>">
<div class="player-top">
<div class="player-art" aria-hidden="true"><svg viewBox="0 0 64 64" fill="none" focusable="false"><path d="M12 38v-7a20 20 0 0 1 40 0v7M12 36h5a5 5 0 0 1 5 5v6a5 5 0 0 1-5 5h-2a5 5 0 0 1-5-5v-6a5 5 0 0 1 2-5ZM52 36h-5a5 5 0 0 0-5 5v6a5 5 0 0 0 5 5h2a5 5 0 0 0 5-5v-6a5 5 0 0 0-2-5Z" stroke="currentColor" stroke-width="3" stroke-linecap="round"/><path d="M28 34v9M32 29v19M36 34v9" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"/></svg></div>
<div class="player-details"><p class="player-kicker">Hörbuch · KI-Erzählstimme</p><h3>Geschichte anhören</h3><span class="player-provider">ElevenLabs</span></div>
<div class="player-wave" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i><i></i><i></i></div>
</div>
<p id="speech-status" role="status"><?= !$canNarrate?'Bei privaten Geschichten kann die Verwaltung ElevenLabs ausdrücklich freigeben.':(!speech_enabled()?'API-Schlüssel und Stimme in setup.php hinterlegen.':($audioParts?'Bereit zum Vorlesen':'Noch kein Text zum Vorlesen.')) ?></p>
<?php if ($canNarrate && speech_enabled() && $audioParts): ?><span id="speech-enabled" hidden></span><?php endif; ?>
<div class="player-controls">
<button class="round-play" id="speech-start" type="button" aria-label="Mit ElevenLabs vorlesen" disabled><svg class="player-glyph" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false"><path id="play-symbol" d="M8 5v14l11-7z"/></svg><span class="player-spinner" aria-hidden="true"></span></button>
<div class="player-position"><div class="player-time"><span id="speech-elapsed">0:00</span><span id="speech-part-label"><?= $audioParts?'Abschnitt 1 / '.$audioParts:'–' ?></span><span id="speech-duration">–:–</span></div>
<div class="player-seek"><progress id="speech-fill" max="100" value="0" aria-hidden="true"></progress><input id="speech-seek" type="range" min="0" max="1000" value="0" step="1" aria-label="Position im aktuellen Audioabschnitt" disabled></div></div>
<button id="speech-stop" class="player-icon-button stop-play" type="button" aria-label="Wiedergabe stoppen" title="Stopp" disabled><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><rect x="7" y="7" width="10" height="10" rx="1.5"/></svg></button>
</div>
<div class="player-bottom"><div id="speech-segments" class="player-segments" role="group" aria-label="Audioabschnitt wählen"></div><div class="player-settings">
<label class="player-speed">Tempo <select id="speech-speed" aria-label="Wiedergabegeschwindigkeit"><option value="0.75">0,75×</option><option value="1" selected>1×</option><option value="1.25">1,25×</option><option value="1.5">1,5×</option><option value="2">2×</option></select></label>
<button id="speech-mute" class="player-icon-button" type="button" aria-label="Ton stummschalten" aria-pressed="false" title="Ton"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 9h4l5-4v14l-5-4H3z"/><path class="volume-waves" d="M16 9a4 4 0 0 1 0 6m3-9a8 8 0 0 1 0 12"/><path class="volume-cross" d="m16 10 5 5m0-5-5 5"/></svg></button>
<input type="range" id="speech-volume" class="player-volume" min="0" max="1" step=".05" value="1" aria-label="Lautstärke">
</div></div>
<audio id="speech-audio" preload="none" hidden></audio>
<?php if (!$canNarrate || !speech_enabled()): ?><a class="player-config" href="<?= escape(!$canNarrate?story_url($id,true):'setup.php') ?>">Einrichten →</a><?php endif; ?>
<noscript><p class="hint">Zum Vorlesen aktiviere JavaScript in deinem Browser.</p></noscript>
</section>
<header class="reading-heading"><p class="eyebrow">Das Finale · <?= escape($themeLabel) ?></p><h2>Die gemeinsame Geschichte</h2><div class="edition-stats"><span><?= contribution_count($conn,$id) ?> Sätze</span><span><?= max(1,(int)ceil(str_word_count($full)/200)) ?> Min. Lesezeit (ca.)</span><span>Vollständig aufgelöst</span></div></header>
<div class="reading-text" id="reading-text"><?php $paragraph=[]; foreach($readingRows as $row): $paragraph[]=$row['sentence']; if(count($paragraph)>=5): ?><p><?= escape(implode(' ',$paragraph)) ?></p><?php $paragraph=[]; endif; endforeach; if($paragraph): ?><p><?= escape(implode(' ',$paragraph)) ?></p><?php endif; ?></div><div class="reading-end"><span aria-hidden="true">✦</span><p>Ende.</p></div>
</article>
<details class="panel finale-options studio-perspectives" <?= quick_round($story)?'':'open' ?>><summary>Eure Titel</summary>
<p class="hint">Der ursprüngliche Titel bleibt erhalten. Mitwirkende können ihre eigene Interpretation ergänzen.</p>
<?php $titles = $conn->execute_query('SELECT title,writer FROM title_suggestions WHERE story_id=? ORDER BY title',[$id]); $own=''; $byWriter=[]; ?>
<div class="title-suggestions"><?php while ($entry=$titles->fetch_assoc()): $byWriter[$entry['writer']]=$entry['title']; if ($entry['writer']===writer_key()) $own=$entry['title']; ?><p><?= escape($entry['title']) ?></p><?php endwhile; ?></div>
<?php if ($write && (!finale_preferences_managed($story)||$story['is_private']) && local_mode($story) && local_device_matches($story)): ?>
<div class="local-titles"><?php for($seat=1;$seat<=(int)$story['local_count'];$seat++): $seatWriter=local_seat_writer($story,$seat); if (!has_written($conn,$id,$seatWriter) || isset($byWriter[$seatWriter])) continue; ?>
<form method="post" class="suggest-form" action="<?= escape(story_url($id)) ?>"><?php csrf_field(); ?><input type="hidden" name="action" value="suggest"><input type="hidden" name="seat" value="<?= $seat ?>"><label for="suggestion-<?= $seat ?>"><?= escape(round_name($story,$seat)) ?> · eigener Titel</label><input id="suggestion-<?= $seat ?>" name="suggestion" maxlength="255" required value="<?= escape($byWriter[$seatWriter] ?? '') ?>"><button type="submit">Titel speichern</button></form>
<?php endfor; ?></div>
<?php elseif ($write && local_mode($story) && $story['local_device']===null): ?>
<form method="post" action="<?= escape(story_url($id)) ?>"><?php csrf_field(); ?><button name="action" value="ready" type="submit">Gemeinsames Gerät für Titelperspektiven verbinden</button></form>
<?php elseif ($write && (!finale_preferences_managed($story)||$story['is_private']) && !local_mode($story) && has_written($conn,$id) && $own===''): ?>
<form method="post" class="suggest-form" action="<?= escape(story_url($id)) ?>"><?php csrf_field(); ?><input type="hidden" name="action" value="suggest"><label for="suggestion">Dein alternativer Titel</label><input id="suggestion" name="suggestion" maxlength="255" required value="<?= escape($own) ?>"><button type="submit">Titelperspektive speichern</button></form>
<?php endif; ?>
</details>
<?php if(game_mode($story)==='secret'&&$write&&((!local_mode($story)&&has_written($conn,$id,writer_key()))||local_device_matches($story))): ?>
<section class="panel finale-options motif-review"><div class="art-heading"><h2>Deine geheime Mission</h2><?php story_art('mission','small'); ?></div><p>Decke deine eigene Mission auf und erzähle der Runde, wo du es im Text wiederfindest. Die Offenlegung bleibt freiwillig.</p><form id="motif-review-form" method="post" action="<?= escape(story_url($id)) ?>"><?php csrf_field(); ?><input type="hidden" name="action" value="motif_review"><?php if(local_mode($story)): ?><label for="motif-seat">Dein Platz</label><select name="seat" id="motif-seat"><?php for($seat=1;$seat<=(int)$story['local_count'];$seat++):if(has_written($conn,$id,local_seat_writer($story,$seat))): ?><option value="<?= $seat ?>"><?= escape(round_name($story,$seat)) ?></option><?php endif;endfor; ?></select><?php endif; ?><button type="submit" class="secondary">Meine Mission aufdecken</button><button type="submit" name="action" value="mission_share" class="secondary">Für die Gruppe zum Erraten freigeben</button></form><p id="motif-reveal" class="motif-reveal" role="status" hidden></p><button id="motif-hide" class="secondary" type="button" hidden>Mission wieder verbergen</button></section>
<?php endif; ?>
<?php if(game_mode($story)==='secret'&&$write): $challenges=$conn->execute_query('SELECT m.writer,p.name FROM mission_challenges m LEFT JOIN round_players p ON p.story_id=m.story_id AND p.writer=m.writer WHERE m.story_id=?',[$id])->fetch_all(MYSQLI_ASSOC);if($challenges): ?><section class="panel party-guess"><h2>Welche Mission war es?</h2><?php foreach($challenges as $i=>$challenge): ?><form class="guess-form" method="post" action="<?= escape(story_url($id)) ?>"><?php csrf_field(); ?><input type="hidden" name="action" value="mission_guess"><input type="hidden" name="challenge" value="<?= escape(round_guess_token($id,$challenge['writer'])) ?>"><label><?= escape($challenge['name']??('Mission '.($i+1))) ?><select name="guess"><?php foreach(mission_choices($story,$challenge['writer']) as $choice): ?><option><?= escape($choice) ?></option><?php endforeach; ?></select></label><button type="submit">Auflösen</button><p class="guess-result" role="status"></p></form><?php endforeach; ?></section><?php endif;endif; ?>
<?php $candidates=title_vote_candidates($conn,$id);$titleVoter=title_vote_voter($conn,$story);$alreadyVoted=$titleVoter!==null&&$conn->execute_query('SELECT 1 FROM title_votes WHERE story_id=? AND voter=?',[$id,$titleVoter])->fetch_row(); ?>
<?php if($candidates): ?><section class="panel finale-options title-ballot"><h2>Welcher Titel gefällt dir am besten?</h2><p class="hint">Eine Stimme je mitwirkender Person. Der Originaltitel bleibt unverändert.</p><?php if(local_mode($story)&&$titleVoter!==null): ?><p><?= escape(round_name($story,local_voter_seat($story,$titleVoter))) ?> ist an der Reihe.</p><?php endif; ?>
<?php if($write&&local_mode($story)&&$story['local_device']===null): ?><form method="post" action="<?= escape(story_url($id)) ?>"><?php csrf_field(); ?><button name="action" value="ready">Gemeinsames Gerät verbinden</button></form><?php elseif($titleVoter!==null&&!$alreadyVoted): ?><form method="post" action="<?= escape(story_url($id)) ?>"><?php csrf_field(); ?><input type="hidden" name="action" value="title_vote"><?php if(local_mode($story)): ?><input type="hidden" name="seat_token" value="<?= escape($titleVoter) ?>"><?php endif; ?><div class="title-ballot-grid"><?php foreach($candidates as $candidate): ?><button type="submit" class="secondary" name="candidate" value="<?= escape(title_vote_token($id,$candidate['writer'])) ?>"><?= escape($candidate['title']) ?></button><?php endforeach; ?></div></form><?php else: ?><p class="hint">Aktueller Stand der Abstimmung</p><?php endif; ?>
<div class="title-results"><?php $voteTotal=array_sum(array_column($candidates,'votes'));foreach($candidates as $candidate): ?><div><div class="result-line"><span><?= escape($candidate['title']) ?></span><strong><?= (int)$candidate['votes'] ?> <?= (int)$candidate['votes']===1?'Stimme':'Stimmen' ?></strong></div><progress max="<?= max(1,$voteTotal) ?>" value="<?= (int)$candidate['votes'] ?>" aria-label="<?= escape($candidate['title'].' – Stimmenanteil') ?>"></progress></div><?php endforeach; ?></div></section><?php endif; ?>
<?php $preferenceSeats=finale_preference_seats($conn,$story);if($preferenceSeats): $pref=finale_preferences_state($conn,$story);$ownVotes=[];foreach($conn->execute_query('SELECT seat,kind,choice FROM finale_preferences WHERE story_id=?',[$id]) as $vote)$ownVotes[(int)$vote['seat']][$vote['kind']]=(int)$vote['choice']; ?>
<details class="panel finale-preferences" id="finale-preferences" data-url="<?= escape(story_url($id).'&view=preferences_state') ?>" data-public="<?= $pref['public']?'1':'0' ?>" data-cover="<?= $pref['cover']?'1':'0' ?>" <?= (isset($_GET['preferences'])||$pref['publication']['submitted']<$pref['total']||$pref['coverVote']['submitted']<$pref['total'])?'open':'' ?>>
<summary>Privatsphäre &amp; Cover <span class="hint" id="publication-badge"><?= $pref['public']?'Öffentlich':'Privat' ?></span></summary>
<p>Ihr entscheidet gemeinsam. Bis alle zustimmen, bleibt die Geschichte privat. Die Cover-Suche ist davon unabhängig. Neue Titelvorschläge vor der Veröffentlichung setzen die Veröffentlichungsabstimmung zurück.</p>
<p class="hint" id="publication-progress" role="status"><?= $pref['public']?'Alle haben der Veröffentlichung zugestimmt.':($pref['publication']['submitted']===$pref['total']?'Die Geschichte bleibt privat.':$pref['publication']['submitted'].' von '.$pref['total'].' Entscheidungen zur Veröffentlichung') ?></p>
<p class="hint" id="cover-progress" role="status"><?= $pref['cover']?'Pixabay-Cover freigegeben':($pref['coverVote']['submitted']===$pref['total']?'Lokales Cover bleibt aktiv.':$pref['coverVote']['submitted'].' von '.$pref['total'].' Entscheidungen zum Cover') ?></p>
<p id="preferences-refresh" hidden><a href="<?= escape(story_url($id).'&preferences=1#finale-preferences') ?>">Ansicht aktualisieren</a></p>
<form method="post" action="<?= escape(story_url($id)) ?>"><?php csrf_field(); ?><input type="hidden" name="action" value="finale_preferences">
<?php $selected=(int)$preferenceSeats[0]['seat'];if(local_mode($story)): foreach($preferenceSeats as $p)if(!isset($ownVotes[(int)$p['seat']]['publication'],$ownVotes[(int)$p['seat']]['cover'])){$selected=(int)$p['seat'];break;} ?>
<label for="preference-seat">Wer entscheidet gerade?</label><select name="seat" id="preference-seat"><?php foreach($preferenceSeats as $p): ?><option value="<?= (int)$p['seat'] ?>" <?= (int)$p['seat']===$selected?'selected':'' ?>><?= escape($p['name']) ?><?= isset($ownVotes[(int)$p['seat']]['publication'],$ownVotes[(int)$p['seat']]['cover'])?' · entschieden':'' ?></option><?php endforeach; ?></select><p class="hint">Reicht das Gerät weiter, damit jede Person selbst entscheidet.</p>
<?php endif; ?>
<fieldset><legend>Geschichte veröffentlichen?</legend><p class="hint">Bei Zustimmung aller ist sie für jede Person im Internet lesbar. Kopien außerhalb der Website bleiben ggf. erhalten.</p><div class="preference-choices"><label><input type="radio" name="publication" value="0"> Privat lassen</label><label><input type="radio" name="publication" value="1"> Veröffentlichen</label></div></fieldset>
<fieldset><legend>Pixabay-Cover suchen?</legend><p class="hint">Nur ein allgemeines Thema wie Wald oder Meer wird an Pixabay gesendet. Keine Sätze oder Namen. Auch für private Geschichten möglich.</p><div class="preference-choices"><label><input type="radio" name="cover" value="0"> Lokales Cover</label><label><input type="radio" name="cover" value="1"> Pixabay-Cover</label></div></fieldset>
<?php if(!local_mode($story)&&isset($ownVotes[$selected])): ?><p class="hint">Deine bisherige Auswahl: <?= isset($ownVotes[$selected]['publication'])?($ownVotes[$selected]['publication']?'Veröffentlichen':'Privat lassen'):'Veröffentlichung offen' ?> · <?= isset($ownVotes[$selected]['cover'])?($ownVotes[$selected]['cover']?'Pixabay':'Lokales Cover'):'Cover offen' ?>. Eine neue Auswahl ersetzt die jeweilige Entscheidung.</p><?php endif; ?>
<button type="submit" class="secondary">Auswahl speichern</button></form></details>
<?php endif; ?>
<details class="panel finale-options studio-keepsake"><summary>Geschichte speichern oder teilen</summary><div class="studio-keepsake-actions"><a class="button action-outline" href="<?= escape(story_url($id).'&view=text') ?>">TXT ↓</a><a class="button secondary" href="<?= escape(story_url($id).'&view=pdf') ?>">PDF ↓</a><a class="button secondary" href="<?= escape(story_url($id).'&view=epub') ?>">EPUB ↓</a><?php if($canNarrate&&speech_enabled()&&$audioParts): ?><button id="mp3-download" class="secondary" type="button" data-parts="<?= $audioParts ?>" data-url="<?= escape(story_url($id)) ?>">MP3 ↓</button><button id="mp3-cancel" class="secondary" type="button" hidden>Abbrechen</button><p id="mp3-status" role="status" class="hint"></p><?php endif; ?><?php if(!$story['is_private']): ?><button id="share-story" type="button" class="secondary" data-share-url="<?= escape(public_url(story_url($id))??story_url($id)) ?>" data-share-title="<?= escape($story['title']) ?>">Geschichte teilen ↗</button><div id="share-fallback" hidden><a id="share-whatsapp" rel="noopener noreferrer" target="_blank">WhatsApp</a> · <a id="share-facebook" rel="noopener noreferrer" target="_blank">Facebook</a> · <a id="share-bluesky" rel="noopener noreferrer" target="_blank">Bluesky</a> · <a id="share-email">E-Mail</a> · <button class="secondary" type="button" id="share-copy">Link kopieren</button><p id="share-status" class="hint" role="status"></p></div><?php endif; ?><a class="button secondary" href="https://elevenreader.io/" rel="noopener noreferrer">ElevenReader ↗</a></div></details>
<?php elseif (local_mode($story) && !$state['canSubmit']): ?>
<section class="panel handoff-panel studio-handoff">
<?php story_art('envelope','medium'); ?><p class="studio-handoff-tag">Gib das Handy weiter.</p>
<?php if ($story['status']==='locked'): ?><h2>Die Geschichte ist pausiert.</h2><a href="<?= escape(story_url($id)) ?>">Aktualisieren</a>
<?php elseif (!$write): ?><h2>Gemeinsam an einem Gerät spielen</h2><p>Mit dem Teilnahme-Passwort kannst du das gemeinsame Gerät verbinden.</p>
<?php elseif ($story['local_device'] !== null && !local_device_matches($story)): ?><h2>Das gemeinsame Gerät ist bereits verbunden.</h2><p>Spielt dort weiter. Bei einem Gerätewechsel kann die Verwaltung die Bindung aufheben.</p>
<?php else: ?><span class="handoff-number" aria-hidden="true"><?= (int)$story['local_next'] ?></span><h2><?= escape(round_name($story,(int)$story['local_next'])) ?> ist an der Reihe.</h2><p>Reicht das Gerät weiter. Der letzte Satz bleibt bis zur Bestätigung verborgen.</p>
<form method="post" action="<?= escape(story_url($id)) ?>"><?php csrf_field(); ?><button name="action" value="ready" type="submit">Ich bin <?= escape(round_name($story,(int)$story['local_next'])) ?> · Zug beginnen →</button></form>
<?php endif; ?>
</section>
<?php else: ?>
<div class="studio-workspace" data-writable="<?= $write?'1':'0' ?>">
<aside class="studio-context">
<section class="panel context-panel" id="live-story" data-state-url="<?= escape(story_url($id) . '&view=state') ?>" data-version="<?= escape($state['version']) ?>" data-status="<?= escape($story['status']) ?>" data-size="<?= $size ?>" data-local="<?= local_mode($story)?'1':'0' ?>" data-decision-needs-options="<?= decision_needs_options($conn,$story)?'1':'0' ?>">
<div class="clue-top"><?php story_art(game_mode($story)==='reverse'?'reverse':'clue','icon'); ?><span id="round-turn-label"><?= escape(round_label($story)) ?></span><?php info_tip('Verdeckte Geschichte',game_mode($story)==='reverse'?'Dein erster Satz wird weitergegeben. Der Rest bleibt bis zum Finale verborgen.':'Nur dein letzter Satz wird weitergegeben. Der Rest bleibt bis zum Finale verborgen.'); ?></div>
<h2><?= game_mode($story)==='reverse'?'Das passiert danach':'Letzter Satz' ?></h2>
<div class="clue-paper"><span class="clue-quote" aria-hidden="true">„</span><p id="last-sentence" class="last-sentence"><?= escape($state['last'] ?? 'Noch kein Satz. Hier beginnt eure Geschichte.') ?></p><span class="clue-underline" aria-hidden="true"></span></div>

</section>
<p class="connection" id="connection-status" role="status"><span id="connection-text">Automatische Aktualisierung verfügbar.</span> <a href="<?= escape(story_url($id)) ?>">Aktualisieren</a></p>
<?php if($write): ?><div class="studio-context-note"><span class="studio-note-icon" aria-hidden="true">◈</span><div><strong>Dein Zug bleibt teilweise geheim.</strong><p><?= game_mode($story)==='reverse'?'Dein erster Satz erscheint bei der nächsten Person.':'Nur dein letzter Satz erscheint bei der nächsten Person.' ?></p></div></div><?php endif; ?>
</aside>
<?php if ($write): ?>
<form method="post" action="<?= escape(story_url($id)) ?>" class="panel turn-form" id="turn-form">
<?php csrf_field(); ?><input type="hidden" name="action" value="add">
<input type="hidden" name="version" value="<?= escape($state['version']) ?>">
<?php $prompt=game_prompt($story,$state); ?><div id="game-prompt" data-art-mode="<?= escape(game_art(game_mode($story))) ?>" class="game-prompt" <?= $prompt===null?'hidden':'' ?>><?php if($prompt): ?><div class="art-heading prompt-heading"><p class="eyebrow"><?= escape($prompt['label']) ?></p><?php story_art(game_art(game_mode($story)),'icon'); ?></div><div class="prompt-items"><?php foreach($prompt['items'] as $item): ?><strong><?= escape($item) ?></strong><?php endforeach; ?></div><?php info_tip($prompt['label'],$prompt['hint']); ?><?php if(isset($prompt['rerolls'])): ?><button type="button" class="secondary dice-reroll" data-version="<?= (int)$prompt['version'] ?>" <?= !$prompt['rerolls']?'disabled':'' ?>>Neu würfeln (<?= (int)$prompt['rerolls'] ?> übrig)</button><?php endif; ?><?php endif; ?></div><div class="atelier-heading"><h2 id="round-current-name"><?= quick_round($story)?escape(round_name($story,(int)$story['local_next']).' ist dran'):(local_mode($story)?'Person '.(int)$story['local_next'].' ist dran':'Dein Zug') ?></h2></div>
<p id="turn-status" role="status"><?= $state['waiting'] ? 'Eine andere Person ist jetzt an der Reihe.' : ($state['canSubmit'] ? 'Du kannst deinen Zug schreiben.' : 'Die Geschichte ist gerade pausiert.') ?></p>
<div id="waiting-panel" class="waiting-panel" <?= $state['canSubmit'] ? 'hidden' : '' ?>><div class="waiting-art" aria-hidden="true"><span>✦</span><i></i><i></i><i></i></div><p>Die Ansicht aktualisiert sich automatisch.</p><?php if(!quick_round($story)): ?><button type="button" class="button secondary" data-copy-link="<?= escape(share_story_url($story)) ?>" hidden>Einladungslink kopieren</button><p class="hint copy-feedback" role="status"></p><?php endif; ?></div>
<div id="turn-progress-wrap" class="progress-wrap"><div class="atelier-progress-top"><p id="turn-progress" class="turn-progress" aria-live="polite">0 von <?= $size ?> Sätzen fertig</p><span id="studio-progress-label" aria-hidden="true">Dein Beitrag</span></div><div class="progress-track" aria-hidden="true"><?php for($i=1;$i<=$size;$i++): ?><span></span><?php endfor; ?></div><div id="studio-sentence-nav" class="sentence-nav" role="group" aria-label="Zu einem Satz springen" hidden></div></div>
<fieldset id="turn-fields" <?= $state['canSubmit'] ? '' : 'disabled' ?>>
<legend class="hint"><?= $size ?> <?= $size===1?'Satz':'Sätze' ?></legend>
<?php for($i=1;$i<=$size;$i++): $name=$i===1?'sentence':'sentence'.$i; ?>
<div class="sentence-sheet" data-sentence="<?= $i ?>" data-last="<?= $i===(game_mode($story)==='reverse'?1:$size)?'1':'0' ?>">
<label for="<?= $name ?>" class="step-label"><span class="step-number"><?= $i ?></span><span>Satz <?= $i ?></span><span class="sentence-visibility"><?= $i===(game_mode($story)==='reverse'?1:$size)?'↗ Wird weitergegeben':'◈ Bleibt verborgen' ?></span></label>
<textarea id="<?= $name ?>" name="<?= $name ?>" rows="3" required maxlength="300" placeholder="<?= game_mode($story)==='reverse'?($i===1?'Was geschah davor?':'Was geschah unmittelbar vor dem Hinweis?'):($i===1?'Was passiert als Nächstes?':'Wie geht es weiter?') ?>" aria-describedby="sentence-help <?= $name ?>-feedback"><?= escape($drafts[$i] ?? '') ?></textarea>
<div class="sentence-footer"><p id="<?= $name ?>-feedback" class="hint sentence-feedback"></p><span class="sentence-check" aria-hidden="true">✓</span></div></div>
<?php endfor; ?>
<div class="field-heading sentence-rule"><span class="hint">Satzgrenzen</span><?php info_tip('Satzgrenzen','Punkt, Frage- oder Ausrufezeichen beenden einen Satz. Zeichen in wörtlicher Rede zählen nicht. Je Satz sind 300 Zeichen möglich.'); ?><span id="sentence-help" class="sr-only">Punkt, Frage- oder Ausrufezeichen; je Satz bis zu 300 Zeichen.</span></div>
<?php if ($story['participant_finish']||quick_round($story)): ?><details class="turn-options" <?= $finish?'open':'' ?>><summary>Weitere Zugoptionen</summary><?php if($story['participant_finish']): ?><label class="check finish-choice"><input type="checkbox" name="finish" value="1" <?= $finish?'checked':'' ?>> Nach diesem Zug beenden</label><?php endif; ?><div id="editor-options" class="editor-options"></div></details><?php endif; ?>
<?php if(game_mode($story)==='decision'): ?><fieldset id="decision-options" class="decision-options" <?= decision_needs_options($conn,$story)?'':'hidden disabled' ?>><legend>Zwei mögliche Fortsetzungen</legend><?php info_tip('Wendepunkt','Die Gruppe entscheidet, welche Richtung die Geschichte nimmt. Beim Abschluss sind keine Vorschläge nötig.'); ?><label for="decision-a">Weg 1</label><input id="decision-a" name="decision_a" maxlength="300" value="<?= escape(input('decision_a')) ?>"><label for="decision-b">Weg 2</label><input id="decision-b" name="decision_b" maxlength="300" value="<?= escape(input('decision_b')) ?>"></fieldset><?php endif; ?>
<div class="studio-submit"><button type="submit" id="turn-submit" class="action-primary"><span>Weitergeben</span><span aria-hidden="true">→</span></button></div>
</fieldset>
<p id="turn-conflict" class="notice" hidden>Ein neuer Satz ist angekommen. Dein Entwurf bleibt erhalten. Lies den Hinweis und prüfe, ob deine Sätze noch passen.</p>
<button type="button" id="accept-context" hidden>Mit dem neuen Satz weiterschreiben</button>
<button type="button" class="secondary" id="copy-draft" hidden>Entwurf kopieren</button><p id="draft-copy-status" role="status" class="hint"></p><p id="turn-reload" hidden><a href="<?= escape(story_url($id)) ?>">Geschichte öffnen / aktualisieren</a></p>
</form>
<?php else: ?><section class="panel studio-spectator"><p class="eyebrow">Ein Blick von außen</p><h2>Hier entsteht gerade eine Geschichte.</h2><p>Mit dem Teilnahmezugang kannst du selbst weiterschreiben. Die vollständige Geschichte bleibt bis zur Auflösung verborgen.</p></section><?php endif; ?></div><?php endif; endif; ?>
<?php if (!$read && no_participation_password($story)): ?>
<section class="panel studio-access"><?php story_art('envelope','small'); ?><h2>Einladungslink erforderlich</h2><p>Öffne den vollständigen geheimen Link, den du erhalten hast.</p></section>
<?php elseif (!$read || (in_array($story['status'],['ongoing','completed'],true) && !$write && !no_participation_password($story))): ?>
<form method="post" action="<?= escape(story_url($id)) ?>" class="panel studio-access">
<?php csrf_field(); ?><input type="hidden" name="action" value="login"><div class="access-seal" aria-hidden="true">✦</div>
<h2>Schreib mit</h2><p class="hint">Gib das Passwort ein, das du zur Teilnahme erhalten hast.</p><label for="password">Teilnahme-Passwort</label>
<input id="password" name="password" type="password" required autocomplete="current-password">
<button type="submit">Mitmachen →</button>
</form>
<?php endif; ?>
<div class="studio-endbar"><?php if($read&&quick_round($story)&&authorized($story,'admin')): ?><?php if(story_revealed($story)&&empty($story['next_round_id'])): ?><form method="post" action="<?= escape(story_url($id,true)) ?>"><?php csrf_field(); ?><button name="action" value="restart_round" class="action-primary" type="submit">Noch eine Runde!</button></form><?php elseif(story_revealed($story)&&!empty($story['next_round_id'])&&local_mode($story)): ?><a class="button" href="<?= escape(story_url((int)$story['next_round_id'])) ?>">Zur neuen Runde →</a><?php endif;endif; ?><details class="round-menu"><summary>Rundenoptionen</summary><div class="round-menu-actions"><?php if($read&&quick_round($story)&&authorized($story,'admin')&&story_phase($story)==='ongoing'&&!local_mode($story)): ?><form method="post" action="<?= escape(story_url($id)) ?>"><?php csrf_field(); ?><input type="hidden" name="expected_seat" id="skip-seat" value="<?= (int)$story['local_next'] ?>"><input type="hidden" name="expected_turn" id="skip-turn" value="<?= (int)$story['turn_count'] ?>"><input type="hidden" name="expected_skip" id="skip-revision" value="<?= (int)$story['round_skip_rev'] ?>"><button name="action" value="round_skip" type="submit" class="action-caution" data-confirm="Aktuellen Platz überspringen?">Zug überspringen</button></form><?php endif; ?>
<?php if (authorized($story, 'participation')): ?>
<form method="post" action="<?= escape(story_url($id)) ?>"><?php csrf_field(); ?><button class="studio-quiet" name="action" value="logout" type="submit">Teilnahme abmelden</button></form>
<?php endif; ?>
<?php if(!link_round($story)||authorized($story,'admin')): ?><a class="studio-quiet" href="<?= escape(story_url($id, true)) ?>">Geschichte verwalten ↗</a><?php endif; ?><?php if(link_round($story)&&authorized($story,'admin')): ?><a class="studio-quiet" href="<?= escape(story_url($id,true).'#delete-story') ?>">Geschichte löschen</a><?php endif; ?></div></details></div>
</div><?php page_end(); ?>
