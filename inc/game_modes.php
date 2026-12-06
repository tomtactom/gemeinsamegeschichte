<?php
declare(strict_types=1);
function game_modes():array {
    return [
        'classic'=>['Stille Post','Nur der letzte Satz bleibt sichtbar.','✉'],
        'decision'=>['Entscheidungsgeschichte','Nach jedem nicht abschließenden Zug wählt ihr zwischen zwei möglichen Handlungsrichtungen.','⑂'],
        'reverse'=>['Rückwärtsgeschichte','Beginnt am Ende und schreibt jeweils die Vorgeschichte. Das Finale erscheint chronologisch.','↶'],
        'dice'=>['Story Dice','Drei Impulse, freie Wahl: Greife auf, was zu deiner Idee passt.','⚄'],
        'secret'=>['Das geheime Motiv','Jede Person erhält ein persönliches, geheimes erzählerisches Ziel.','◈'],
        'emotion'=>['Emotionsroulette','Eine wechselnde emotionale Stimmung inspiriert jeden Zug.','♡'],
    ];
}
function game_mode(array $story):string { $mode=$story['game_mode']??'classic';return isset(game_modes()[$mode])?$mode:'classic'; }
function story_ordered_rows(mysqli $db,int $id):mysqli_result {
    $mode=game_mode(find_story($db,$id));
    return $db->execute_query('SELECT sentence FROM sentences WHERE story_id=? ORDER BY id '.($mode==='reverse'?'DESC':'ASC'),[$id]);
}
function game_insert_order(array $story,array $sentences):array { return game_mode($story)==='reverse'?array_reverse($sentences):$sentences; }
function game_pick(string $seed,string $scope,array $items):string {
    $n=hexdec(substr(hash_hmac('sha256',$scope,$seed),0,7));
    return $items[$n%count($items)];
}
function game_prompt(array $story,array $state):?array {
    if(empty($state['canSubmit']))return null;
    $mode=game_mode($story);$seed=(string)($story['game_seed']??'');
    if($seed==='')return null;
    $scope=(string)($state['version']??0).':'.contribution_writer($story);
    if($mode==='dice'){
        return ['label'=>'Deine Story Dice','items'=>[
            game_pick($seed,$scope.':object',['Schlüssel','Uhr','Spiegel','Feder','Kompass','Brief','Maske','Koffer','Kerze','Muschel','Karte','Glas','Ring','Buch','Schirm','Kamera']),
            game_pick($seed,$scope.':place',['Wald','Bahnhof','Dach','Insel','Bibliothek','Keller','Mond','Brücke','Markt','Garten','Leuchtturm','Höhle','Zug','Museum','Theater','Wüste']),
            game_pick($seed,$scope.':event',['Begegnung','Verwandlung','Fund','Reise','Geheimnis','Versprechen','Verwechslung','Sturm','Rätsel','Abschied','Rückkehr','Überraschung','Flucht','Einladung','Entdeckung','Wunder'])
        ],'hint'=>'Wähle einen Begriff, kombiniere mehrere oder lass einen unpassenden Impuls weg. Der Spielzug bleibt frei.'];
    }
    if($mode==='emotion')return ['label'=>'Deine emotionale Stimmung','items'=>[game_pick($seed,$scope.':emotion',['Neugier','Freude','Sehnsucht','Trauer','Wut','Erleichterung','Staunen','Angst','Zuneigung','Scham','Hoffnung','Überraschung','Ekel','Dankbarkeit','Nostalgie','Geborgenheit','Enttäuschung','Stolz','Mitgefühl','Unruhe'])],'hint'=>'Lass die Stimmung im Verhalten, im Umfeld oder im Erleben einer Figur spürbar werden. Du kannst sie auch als Kontrast zur bisherigen Handlung verwenden.'];
    if($mode==='secret')return ['label'=>'Dein geheimes Motiv','items'=>[game_secret_motif($story,contribution_writer($story))],'hint'=>'Dein Motiv begleitet dich durch die Runde. Im Finale kannst du es für dich aufdecken und mit der Gruppe besprechen.'];
    if($mode==='reverse')return ['label'=>'Schreibe in die Vergangenheit','items'=>['Was geschah unmittelbar davor?'],'hint'=>'Schreibe deine eigenen Sätze in normaler zeitlicher Reihenfolge. Dein erster Satz wird zum nächsten Hinweis.'];
    if($mode==='decision'&&!empty($story['decision_choice']))return ['label'=>'Eure gewählte Richtung','items'=>[$story['decision_choice']],'hint'=>'Greife die gemeinsam gewählte Handlungsrichtung in deinem Zug auf.'];
    return null;
}
function decision_options(string $a,string $b):?array {
    $a=trim($a);$b=trim($b);
    if($a===''||$b===''||mb_strlen($a)>300||mb_strlen($b)>300||mb_strtolower($a)===mb_strtolower($b))return null;
    return [$a,$b];
}
function decision_tally(mysqli $db,int $id,int $version):array {
    $row=$db->execute_query('SELECT COALESCE(SUM(choice=1),0) a,COALESCE(SUM(choice=2),0) b FROM decision_votes WHERE story_id=? AND version=?',[$id,$version])->fetch_assoc();
    return [(int)$row['a'],(int)$row['b']];
}
function game_vote_target(array $story):int {return local_mode($story)?(int)$story['local_count']:max(2,min(20,(int)($story['decision_quorum']??2)));}
function decision_voter(mysqli $db,array $story,int $version):?string {
    if(!can_write($story))return null;
    if(!local_mode($story))return writer_key();
    if(!local_device_matches($story))return null;
    for($i=1;$i<=(int)$story['local_count'];$i++){
        $v=local_seat_writer($story,$i);
        if(!$db->execute_query('SELECT 1 FROM decision_votes WHERE story_id=? AND version=? AND voter=?',[(int)$story['id'],$version,$v])->fetch_row())return $v;
    }
    return null;
}
function title_vote_token(int $id,string $writer):string{return hash('sha256','title-choice:'.$id.':'.$writer);}
function title_vote_voter(mysqli $db,array $story):?string {
    if(!can_write($story))return null;$id=(int)$story['id'];
    if(!local_mode($story))return has_written($db,$id,writer_key())?writer_key():null;
    if(!local_device_matches($story))return null;
    for($i=1;$i<=(int)$story['local_count'];$i++){
        $v=local_seat_writer($story,$i);
        if(has_written($db,$id,$v)&&!$db->execute_query('SELECT 1 FROM title_votes WHERE story_id=? AND voter=?',[$id,$v])->fetch_row())return $v;
    }
    return null;
}
function title_vote_candidates(mysqli $db,int $id):array {
    return $db->execute_query('SELECT t.writer,t.title,COUNT(v.voter) votes FROM title_suggestions t LEFT JOIN title_votes v ON v.story_id=t.story_id AND v.candidate=t.writer WHERE t.story_id=? GROUP BY t.writer,t.title ORDER BY t.title,t.writer',[$id])->fetch_all(MYSQLI_ASSOC);
}

function decision_needs_options(mysqli $db,array $story):bool{
    if(game_mode($story)!=='decision'||story_phase($story)!=='ongoing')return false;
    return $story['max_sentences']===null||contribution_count($db,(int)$story['id'])+(int)$story['sentences_per_turn']<(int)$story['max_sentences'];
}
function local_voter_seat(array $story,string $voter):int{
    for($i=1;$i<=(int)$story['local_count'];$i++)if(hash_equals(local_seat_writer($story,$i),$voter))return $i;
    return 0;
}

function game_secret_motif(array $story,string $writer):string{return game_pick((string)$story['game_seed'],'secret:'.$writer,['Ein scheinbar unwichtiges Detail gewinnt Bedeutung.','Eine Figur sucht Zugehörigkeit.','Etwas Verlorenes taucht unerwartet wieder auf.','Eine Figur schützt ein Geheimnis.','Zwei Gegensätze finden eine Verbindung.','Eine Figur entdeckt einen neuen Handlungsspielraum.','Ein ungewöhnliches Objekt verbindet Ereignisse.','Eine unerwartete Begegnung verändert die Geschichte.','Eine Figur findet Mut, etwas auszusprechen.','Ein Missverständnis eröffnet eine neue Möglichkeit.','Eine Erinnerung beeinflusst eine Entscheidung.','Ein Versprechen verbindet zwei Figuren.']);}
