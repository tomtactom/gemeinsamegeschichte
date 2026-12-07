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
 return ['players'=>array_map(fn($p)=>['seat'=>(int)$p['seat'],'name'=>$p['name']],round_players($db,(int)$s['id'])),'next'=>(int)$s['local_next'],'slots'=>(int)$s['round_slots'],'turns'=>(int)$s['turn_count'],'goal'=>$s['max_sentences']===null?null:(int)ceil((int)$s['max_sentences']/(int)$s['sentences_per_turn']),'started'=>(bool)$s['round_started'],'skipRevision'=>(int)($s['round_skip_rev']??0)];
}
function round_recovery(array $s):?string{if(!authorized($s,'admin'))return null;$id=(int)$s['id'];$secret=$_SESSION['round_recovery'][$id]??null;unset($_SESSION['round_recovery'][$id]);return is_string($secret)?$secret:null;}
function random_story_title():string{$titles=['Ein ganz normaler Dienstag','Das verschwundene Käsebrot','Als die Oma den Mond kaufte','Der Pinguin im Fahrstuhl','Eine Nachricht aus dem Kühlschrank','Der seltsamste Urlaub der Welt','Das Geheimnis der letzten Straßenbahn','Ein Unfall mit Kartoffelsalat','Der Besuch um Mitternacht','Niemand hatte damit gerechnet'];return $titles[random_int(0,count($titles)-1)];}
function round_create(mysqli $db,array $s,string $admin,bool $remember,array $roster=[],?int $parent=null):int{
 remember_player();$owner=writer_key();
 $db->begin_transaction();try{
 if($parent!==null){$previous=find_story($db,$parent,true);if(!authorized($previous,'admin')){$db->rollback();fail(403,'Verwaltungszugang erforderlich.');}}
 $db->execute_query('INSERT INTO stories (title,participation_password_hash,admin_password_hash,is_private,sentences_per_turn,participant_finish,use_pixabay,play_mode,local_count,access_key,game_mode,game_seed,decision_quorum,round_slots,round_started,max_sentences,decision_every,prompt_deck,title_round_enabled) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,0,?,?,?,?)',[$s['title'],$s['participant']===''?'':hash_story_password($s['participant']),hash_story_password($admin),(int)$s['private'],(int)$s['size'],(int)$s['finish'],(int)$s['pixabay'],$s['mode'],(int)$s['slots'],$s['private']&&$s['participant']===''?bin2hex(random_bytes(32)):null,$s['game'],bin2hex(random_bytes(32)),(int)$s['slots'],(int)$s['slots'],$s['max'],(int)$s['every'],$s['deck'],(int)$s['titles']]);
 $id=(int)$db->insert_id;
 $db->execute_query('UPDATE stories SET owner_writer=?,access_key=?,participation_password_hash=\'\',consent_managed=1,is_private=1,use_pixabay=0 WHERE id=?',[$owner,bin2hex(random_bytes(32)),$id]);
 if($s['mode']==='remote'){
  if($roster)foreach($roster as $m)$db->execute_query('INSERT INTO round_players(story_id,seat,writer,name) VALUES (?,?,?,?)',[$id,$m['seat'],$m['writer'],$m['name']]);
  else $db->execute_query('INSERT INTO round_players(story_id,seat,writer,name) VALUES (?,1,?,?)',[$id,writer_key(),$s['name']]);
 }else if($roster){$new=find_story($db,$id);foreach($roster as $m)$db->execute_query('INSERT INTO round_players(story_id,seat,writer,name) VALUES (?,?,?,?)',[$id,$m['seat'],local_seat_writer($new,(int)$m['seat']),$m['name']]);}
 if($parent!==null)$db->execute_query('UPDATE stories SET next_round_id=? WHERE id=?',[$id,$parent]);
 $db->commit();}catch(Throwable $e){$db->rollback();throw $e;}
 $story=find_story($db,$id);$_SESSION['open_story'][$id]=$story['access_key'];$_SESSION['round_recovery'][$id]=$admin;return $id;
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

function round_finale_access(array $story):bool{
 return quick_round($story)&&!local_mode($story)&&story_revealed($story)&&can_write($story)
  &&(authorized($story,'admin')||round_member($story,writer_key())!==null);
}
function round_finale_state(array $story):array{
 return ['position'=>(int)$story['reveal_position'],'revision'=>(int)$story['reveal_revision'],
 'rematch'=>!empty($story['next_round_id']),'host'=>authorized($story,'admin')];
}
function round_finale_move(mysqli $db,int $id,string $move,int $revision):array{
 $db->begin_transaction();
 try{
  $story=find_story($db,$id,true);
  if(!round_finale_access($story)||!authorized($story,'admin')){$db->rollback();fail(403,'Nur die Spielleitung steuert das gemeinsame Aufdecken.');}
  if((int)$story['reveal_revision']!==$revision){$db->rollback();fail(409,'Die Ansicht hat sich geändert.');}
  $count=contribution_count($db,$id);$current=(int)$story['reveal_position'];
  if($count<1||!in_array($move,['start','next','back','end'],true)){$db->rollback();fail(422,'Aktion nicht verfügbar.');}
  if($move==='start')$position=0;
  elseif($move==='end')$position=-1;
  elseif($current<0){$db->rollback();fail(409,'Starte zuerst das gemeinsame Aufdecken.');}
  elseif($move==='next')$position=min($count-1,$current+1);
  else $position=max(0,$current-1);
  $db->execute_query('UPDATE stories SET reveal_position=?,reveal_revision=reveal_revision+1 WHERE id=?',[$position,$id]);
  $story['reveal_position']=$position;$story['reveal_revision']=$revision+1;$db->commit();return round_finale_state($story);
 }catch(Throwable $e){$db->rollback();throw $e;}
}

/** Every registered seat, including those who have not written yet, participates. */
function finale_preferences_managed(array $story):bool{return !empty($story['consent_managed']);}
function finale_preference_seats(mysqli $db,array $story):array{
 if(!finale_preferences_managed($story)||!story_revealed($story)||!can_write($story))return [];
 if(local_mode($story))return local_device_matches($story)?round_players($db,(int)$story['id']):[];
 $member=round_member($story,writer_key());return $member!==null?[$member]:[];
}
function finale_preferences_state(mysqli $db,array $story):array{
 $id=(int)$story['id'];$total=(int)$story['round_slots'];
 $rows=$db->execute_query('SELECT kind,COUNT(*) AS submitted, SUM(choice=1) AS approved FROM finale_preferences WHERE story_id=? GROUP BY kind',[$id])->fetch_all(MYSQLI_ASSOC);
 $state=['total'=>$total,'revision'=>(int)$story['consent_revision'],'public'=>!$story['is_private'],'cover'=>(bool)$story['use_pixabay'],'publication'=>['submitted'=>0,'approved'=>0],'coverVote'=>['submitted'=>0,'approved'=>0]];
 foreach($rows as $row){$key=$row['kind']==='publication'?'publication':'coverVote';$state[$key]=['submitted'=>(int)$row['submitted'],'approved'=>(int)$row['approved']];}
 $eligible=finale_preference_seats($db,$story);
 $state['own']=[];
 foreach($eligible as $p){$seat=(int)$p['seat'];$values=['publication'=>0,'cover'=>0];foreach($db->execute_query('SELECT kind,choice FROM finale_preferences WHERE story_id=? AND seat=?',[$id,$seat]) as $row)$values[$row['kind']]=(int)$row['choice'];$state['own'][(string)$seat]=$values;}
 return $state;
}
function finale_preference_vote(mysqli $db,int $id):void{
 $publication=input('publication');$cover=input('cover');
 if(!in_array($publication,['','0','1'],true)||!in_array($cover,['','0','1'],true)||($publication===''&&$cover===''))fail(422,'Wähle mindestens eine Option.');
 $db->begin_transaction();try{
  $story=find_story($db,$id,true);$seats=finale_preference_seats($db,$story);
  if(!$seats){$db->rollback();fail(403,'Nur Mitspielende können entscheiden.');}
  $seat=local_mode($story)?filter_var(input('seat'),FILTER_VALIDATE_INT):((int)$seats[0]['seat']);
  if(!in_array($seat,array_map(fn($p)=>(int)$p['seat'],$seats),true)){$db->rollback();fail(403,'Spielposition nicht verfügbar.');}
  foreach(['publication'=>$publication,'cover'=>$cover] as $kind=>$value)if($value!=='')$db->execute_query('INSERT INTO finale_preferences(story_id,seat,kind,choice) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE choice=VALUES(choice)',[$id,$seat,$kind,(int)$value]);
  $state=finale_preferences_state($db,$story);
  $all=count(round_players($db,$id))===$state['total']&&$state['total']>=2;
  $public=$all&&$state['publication']['approved']===$state['total'];
  $enabled=$all&&$state['coverVote']['approved']===$state['total'];
  $reset=(bool)$story['use_pixabay']!==$enabled;
  $db->execute_query('UPDATE stories SET is_private=?,use_pixabay=?,consent_revision=consent_revision+?,image_attempt_at=IF(?=1,0,image_attempt_at) WHERE id=?',[(int)!$public,(int)$enabled,(int)$reset,(int)$reset,$id]);
  if(!$enabled)$db->execute_query('DELETE FROM story_images WHERE story_id=?',[$id]);
  $db->commit();
 }catch(Throwable $e){$db->rollback();throw $e;}
}
