<?php
declare(strict_types=1);
function quick_round(array $s):bool{return (int)($s['round_slots']??0)>0;}
function round_players(mysqli $db,int $id):array{return $db->execute_query('SELECT seat,writer,name FROM round_players WHERE story_id=? ORDER BY seat',[$id])->fetch_all(MYSQLI_ASSOC);}
function round_member(array $s,string $writer):?array{
 if(!quick_round($s)||!(($GLOBALS['conn']??null) instanceof mysqli))return null;
 return $GLOBALS['conn']->execute_query('SELECT seat,name FROM round_players WHERE story_id=? AND writer=?',[(int)$s['id'],$writer])->fetch_assoc()?:null;
}
function round_can_take_turn(array $s):bool{
 if(local_mode($s))return true;
 if(!quick_round($s))return ($s['last_writer']??null)!==writer_key();
 $member=round_member($s,writer_key());
 return !empty($s['round_started'])&&$member!==null&&(int)$member['seat']===(int)$s['local_next'];
}
function round_name(array $s,int $seat):string{
 if(!quick_round($s)||!(($GLOBALS['conn']??null) instanceof mysqli))return 'Person '.$seat;
 $row=$GLOBALS['conn']->execute_query('SELECT name FROM round_players WHERE story_id=? AND seat=?',[(int)$s['id'],$seat])->fetch_assoc();
 return $row['name']??('Person '.$seat);
}
function clean_player_name(string $v):?string{$v=trim(preg_replace('/\s+/u',' ',$v)??'');return $v!==''&&mb_strlen($v)<=40&&!preg_match('/[\p{C}]/u',$v)?$v:null;}
function round_info(mysqli $db,array $s):?array{
 if(!quick_round($s)||!can_write($s))return null;
 return ['players'=>array_map(fn($p)=>['seat'=>(int)$p['seat'],'name'=>$p['name']],round_players($db,(int)$s['id'])),'next'=>(int)$s['local_next'],'slots'=>(int)$s['round_slots'],'turns'=>(int)$s['turn_count'],'goal'=>$s['max_sentences']===null?null:(int)ceil((int)$s['max_sentences']/(int)$s['sentences_per_turn']),'started'=>(bool)$s['round_started']];
}
function round_recovery(array $s):?string{if(!authorized($s,'admin'))return null;$id=(int)$s['id'];$secret=$_SESSION['round_recovery'][$id]??null;unset($_SESSION['round_recovery'][$id]);return is_string($secret)?$secret:null;}
function random_story_title():string{$titles=['Ein ganz normaler Dienstag','Das verschwundene Käsebrot','Als die Oma den Mond kaufte','Der Pinguin im Fahrstuhl','Eine Nachricht aus dem Kühlschrank','Der seltsamste Urlaub der Welt','Das Geheimnis der letzten Straßenbahn','Ein Unfall mit Kartoffelsalat','Der Besuch um Mitternacht','Niemand hatte damit gerechnet'];return $titles[random_int(0,count($titles)-1)];}
function round_create(mysqli $db,array $s,string $admin,bool $remember,array $roster=[]):int{
 $db->begin_transaction();try{
 $db->execute_query('INSERT INTO stories (title,participation_password_hash,admin_password_hash,is_private,sentences_per_turn,participant_finish,use_pixabay,play_mode,local_count,access_key,game_mode,game_seed,decision_quorum,round_slots,round_started,max_sentences,decision_every,prompt_deck,title_round_enabled) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,0,?,?,?,?)',[$s['title'],$s['participant']===''?'':hash_story_password($s['participant']),hash_story_password($admin),(int)$s['private'],(int)$s['size'],(int)$s['finish'],(int)$s['pixabay'],$s['mode'],(int)$s['slots'],$s['private']&&$s['participant']===''?bin2hex(random_bytes(32)):null,$s['game'],bin2hex(random_bytes(32)),(int)$s['slots'],(int)$s['slots'],$s['max'],(int)$s['every'],$s['deck'],(int)$s['titles']]);
 $id=(int)$db->insert_id;
 if($s['mode']==='remote'){
  if($roster)foreach($roster as $m)$db->execute_query('INSERT INTO round_players(story_id,seat,writer,name) VALUES (?,?,?,?)',[$id,$m['seat'],$m['writer'],$m['name']]);
  else $db->execute_query('INSERT INTO round_players(story_id,seat,writer,name) VALUES (?,1,?,?)',[$id,writer_key(),$s['name']]);
 }else if($roster){$new=find_story($db,$id);foreach($roster as $m)$db->execute_query('INSERT INTO round_players(story_id,seat,writer,name) VALUES (?,?,?,?)',[$id,$m['seat'],local_seat_writer($new,(int)$m['seat']),$m['name']]);}
 $db->commit();}catch(Throwable $e){$db->rollback();throw $e;}
 $story=find_story($db,$id);grant($story,'admin');if($story['is_private']&&no_participation_password($story))$_SESSION['open_story'][$id]=$story['access_key'];elseif(!no_participation_password($story))grant($story,'participation');if($remember)$_SESSION['round_recovery'][$id]=$admin;return $id;
}
function round_label(array $s):string{if(!quick_round($s))return '';$turn=(int)$s['turn_count']+1;$goal=$s['max_sentences']===null?null:(int)ceil((int)$s['max_sentences']/(int)$s['sentences_per_turn']);return $goal===null?'Zug '.$turn:'Zug '.min($turn,$goal).' von '.$goal;}
function round_guess_token(int $id,string $writer):string{return hash('sha256','guess:'.$id.':'.$writer);}
function round_mission_owner(mysqli $db,array $s):?string{
 if(!can_write($s)||!story_revealed($s)||game_mode($s)!=='secret')return null;$writer=writer_key();
 if(local_mode($s)){$seat=filter_var(input('seat'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>(int)$s['local_count']]]);if($seat===false||!local_device_matches($s))return null;$writer=local_seat_writer($s,$seat);}
 return has_written($db,(int)$s['id'],$writer)?$writer:null;
}
function mission_choices(array $s,string $writer):array{
 $answer=game_secret_motif($s,$writer);$other=array_values(array_filter(mission_deck($s),fn($x)=>$x!==$answer));usort($other,fn($a,$b)=>strcmp(hash('sha256',$writer.$a),hash('sha256',$writer.$b)));$choices=array_merge([$answer],array_slice($other,0,2));usort($choices,fn($a,$b)=>strcmp(hash('sha256','choice'.$writer.$a),hash('sha256','choice'.$writer.$b)));return $choices;
}

function dice_roll_count(array $s,array $state):int{
 $r=$_SESSION['dice_rolls'][(int)$s['id']]??[];
 return ($r['version']??null)===(int)$state['version']&&($r['writer']??null)===contribution_writer($s)?max(0,min(3,(int)($r['count']??0))):0;
}
function dice_reroll(array $s,array $state):void{
 if(!quick_round($s)||game_mode($s)!=='dice'||empty($state['canSubmit'])||(string)$state['version']!==input('version'))fail(409,'Dieser Zug hat sich geändert.');
 $count=dice_roll_count($s,$state);if($count>=3)fail(409,'Drei neue Würfe sind bereits genutzt.');
 $_SESSION['dice_rolls'][(int)$s['id']]=['version'=>(int)$state['version'],'writer'=>contribution_writer($s),'count'=>$count+1];
}
