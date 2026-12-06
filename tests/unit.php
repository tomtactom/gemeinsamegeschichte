<?php
declare(strict_types=1);
require_once __DIR__ . '/../inc/functions.php';
function check(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
check(escape('<script>') === '&lt;script&gt;', 'XSS escaping');
check(valid_title(str_repeat('ä', 255)), 'Unicode title');
check(!valid_title(str_repeat('ä', 256)), 'Title limit');
check(valid_new_password('a'), 'One-character password');
check(!valid_new_password(''), 'Empty password rejected');
$long = str_repeat('ä', 900) . 'a';
$hash = hash_story_password($long);
check(verify_story_password($long, $hash), 'Long password works');
check(!verify_story_password(str_repeat('ä', 900) . 'b', $hash), 'Long password suffix verified');
check(verify_story_password('1', hash_story_password('1')), 'One character login');
check(verify_story_password(' x ', hash_story_password(' x ')), 'Whitespace preserved');
check(!verify_story_password('x', hash_story_password(' x ')), 'Whitespace significant');
check(verify_story_password(' legacy ', password_hash('legacy', PASSWORD_DEFAULT)), 'Legacy compatibility');
check(normalize_sentence('Hallo!') === 'Hallo!', 'No duplicate punctuation');
check(normalize_sentence('Hallo') === 'Hallo.', 'Punctuation added');
check(normalize_sentence(str_repeat('ä', 299)) !== null, 'Unicode length');
check(normalize_sentence(str_repeat('ä', 300)) === null, 'Punctuation included in limit');
check(normalize_sentence(' ') === null, 'Empty input');
check(safe_image_url('javascript:alert(1)') === null, 'Unsafe scheme');
check(safe_image_url('https://cdn.pixabay.com.evil.example/a.jpg') === null, 'Host allowlist');
check(safe_image_url('https://cdn.pixabay.com/a.jpg') !== null, 'Allowed image');
$_SESSION = [];
$story = ['id'=>1,'is_private'=>1,'status'=>'completed','participation_password_hash'=>'hash','admin_password_hash'=>'admin'];
check(!can_read($story), 'Completed private story remains private');
check(!can_write($story), 'Anonymous writes denied');
$_SESSION['grants']['participation'][1] = ['expires'=>time()+60,'proof'=>hash('sha256','hash')];
check(can_read($story) && can_write($story), 'Authorized participant');
$story['participation_password_hash'] = 'changed';
check(!can_read($story), 'Changed password revokes grant');
echo "Unit tests passed\n";

require_once __DIR__ . '/../inc/setup_helpers.php';
foreach (['localhost','127.0.0.1','192.0.2.10','2001:db8::1','::1'] as $host) {
    if (!setup_valid_host($host)) { throw new RuntimeException('Valid database host rejected'); }
}
foreach (['https://192.0.2.10','192.0.2.10:3306','example.com','999.0.0.1','p:localhost',''] as $host) {
    if (setup_valid_host($host)) { throw new RuntimeException('Invalid database host accepted'); }
}

foreach (['Ein Satz.', '„Kommst du mit?“, fragte sie.', '„Hallo!“, rief er.', '„Hallo.“', 'Dr. Müller zählt 3.14 Euro.', 'Das ist z. B. möglich.', 'Wirklich?', 'Hallo!', '„Hallo!“'] as $s) {
    check(turn_sentence($s) === $s, 'Valid turn sentence: ' . $s);
}
foreach (['', 'Kein Ende', 'Zwei. Sätze.', 'Zwei.Sätze.', '„Offen. ', '...', str_repeat('ä', 300) . '.'] as $s) {
    check(turn_sentence($s) === null, 'Invalid turn sentence: ' . $s);
}

check(local_player_count('2')===2 && local_player_count('20')===20 && local_player_count('1')===null, 'Local seat count');
$open=['id'=>9,'is_private'=>0,'participation_password_hash'=>'','admin_password_hash'=>'hash'];
check(can_write($open), 'Public passwordless writing');
$open['is_private']=1; $open['access_key']=str_repeat('a',64);
check(!can_read($open), 'Private link requires secret');
$_GET['key']=$open['access_key']; accept_story_link($open);
check(can_read($open) && can_write($open), 'Secret link permits access');
unset($_GET['key']);

check(story_phase(['status'=>'completed','title_pending'=>1])==='titles','Hidden title phase');
check(!story_revealed(['status'=>'completed','title_pending'=>1]),'Reveal gate');
check(story_theme('Im Wald zwischen Bäumen lag Moos.')[0]==='forest','Forest theme');
check(story_theme('Das Schiff segelte über das Meer.')[0]==='ocean','Ocean theme');

foreach(['paper','forest','ocean','night','city','space','journey','warm','magic'] as $theme){
    $svg=story_cover_svg($theme,42);
    check(str_starts_with($svg,'<svg xmlns="http://www.w3.org/2000/svg"') && str_ends_with($svg,'</svg>') && !str_contains($svg,'<script'),'Safe fallback SVG '.$theme);
}
check(story_cover_svg('forest',42)!==story_cover_svg('ocean',42),'Distinct themes');
check(audio_cache_key('voice-a','Text.')!==audio_cache_key('voice-b','Text.'),'Voice cache isolation');
check(audio_cache_key('voice-a','Text.')!==audio_cache_key('voice-a','Other.'),'Text cache isolation');
check(str_contains(eleven_error(401),'API-Schlüssel'),'Meaningful service diagnostic');

check(eleven_error_code('{"detail":{"type":"validation_error","code":"voice_not_found","message":"secret"}}')==='voice_not_found','Provider error code parsed');
check(eleven_error_kind(400,'quota_exceeded')==='quota','Quota not mistaken for model error');
check(eleven_error_kind(400,'invalid_model_id')==='model','Model error classification');
$attempts=[];
[$audio,$err,$profile]=eleven_generate('Hallo.','oldvoice','eleven_multilingual_v2',function($v,$m,$fmt,$t)use(&$attempts){$attempts[]=[$v,$m,$fmt];return $m==='eleven_flash_v2_5'?[200,'audio/mpeg','MP3']:[400,'application/json','{"detail":{"status":"model_not_found"}}'];},fn()=>[]);
check($audio==='MP3'&&$err===null&&$profile[1]==='eleven_flash_v2_5'&&count($attempts)===2,'Automatically recover model');
$attempts=[];
[$audio,$err,$profile]=eleven_generate('Hallo.','removed','eleven_multilingual_v2',function($v,$m,$fmt,$t)use(&$attempts){$attempts[]=$v;return $v==='available'?[200,'audio/mpeg','MP3']:[404,'application/json','{"detail":{"code":"voice_not_found"}}'];},fn()=>['available']);
check($audio==='MP3'&&$profile[0]==='available'&&count($attempts)===2,'Automatically recover missing voice');
$attempts=0;
[$audio,$err]=eleven_generate('Hallo.','voice','eleven_multilingual_v2',function()use(&$attempts){$attempts++;return [400,'application/json','{"detail":{"status":"quota_exceeded","message":"DO NOT SHOW SECRET"}}'];},fn()=>[]);
check($audio===null&&$attempts===1&&str_contains($err,'Freikontingent')&&!str_contains($err,'SECRET'),'Stop on quota and redact upstream text');
check(eleven_available_voices(['voices'=>[['voice_id'=>'personal','category'=>'cloned'],['voice_id'=>'stock','category'=>'premade']]])===['stock'],'Never select cloned voice automatically');
check(audio_cache_key('v','Text.','eleven_flash_v2_5','a')!==audio_cache_key('v','Text.','eleven_multilingual_v2','a'),'Model isolation');

$attempts=[];
[$audio,$err,$profile]=eleven_generate('Hallo.','voice','eleven_multilingual_v2',function($v,$m,$fmt,$t)use(&$attempts){$attempts[]=$fmt;return $fmt==='mp3_22050_32'?[200,'audio/mpeg','MP3']:[400,'application/json','{"detail":{"code":"invalid_output_format"}}'];},fn()=>[]);
check($audio==='MP3'&&$profile[2]==='mp3_22050_32'&&count($attempts)===2,'Automatically recover output format');
$attempts=0;
[$audio,$err]=eleven_generate('Hallo.','voice','eleven_multilingual_v2',function()use(&$attempts){$attempts++;return [0,'',''];},fn()=>[]);
check($audio===null&&$attempts===1,'Do not repeat ambiguous network failure');
$attempts=0;
[$audio,$err]=eleven_generate('Hallo.','voice','eleven_multilingual_v2',function()use(&$attempts){$attempts++;return [401,'application/json','{"detail":{"code":"invalid_api_key"}}'];},fn()=>[]);
check($audio===null&&$attempts===1,'No repeated requests for invalid keys');
$attempts=[];
[$audio,$err]=eleven_generate('Hallo.','voice','eleven_multilingual_v2',function($v,$m,$f,$t)use(&$attempts){$attempts[]=$v;return $v==='available'?[200,'audio/mpeg','MP3']:[400,'application/json','{"detail":{"code":"voice_not_found"}}'];},fn()=>['available'],['available','eleven_flash_v2_5','mp3_22050_32']);
check($audio==='MP3'&&$attempts===['available'],'Use successful remembered combination first');

check(eleven_error_kind(403,'voice_not_found')==='voice','Voice error recognized independently of HTTP');

check(eleven_normalize_key("\xEF\xBB\xBF \t xi-api-key: \"sk_example_complete_key\" \r\n")==='sk_example_complete_key','Normalize pasted header and wrappers');
check(eleven_normalize_key("'sk_example_complete_key'")==='sk_example_complete_key','Normalize quotes');
check(eleven_key_problem('sk_example_complete_key','voice-id')===null,'Complete secret accepted');
check(eleven_key_problem('short')!==null,'Reject incomplete secret');
check(eleven_key_problem('sk_example complete_key')!==null,'Reject internal whitespace');
check(eleven_key_problem('sk_example_complete_key','sk_example_complete_key')!==null,'Reject swapped/equal key and voice ID');
check(str_contains(eleven_error(400,'invalid_api_key'),'gesendeten API-Schlüssel'),'Specific rejection diagnostic');
check(str_contains(eleven_error(403,'missing_permissions'),'Berechtigung'),'Permission distinct from key rejection');

check(game_mode(['game_mode'=>'bad'])==='classic','Unknown mode safely falls back');
check(game_insert_order(['game_mode'=>'reverse'],['a','b'])===['b','a'],'Reverse turn insertion order');
check(decision_options('a','A')===null && decision_options('a','b')===['a','b'],'Distinct decision options');
$epub=export_epub('Titel & Ä',['Text < & >.'],1);
check(str_starts_with($epub,"PK\x03\x04")&&str_contains($epub,'Text &lt; &amp; &gt;.'),'EPUB XML escaping');
check(str_starts_with(export_pdf('Titel',['Text.']),'%PDF-1.4'),'Valid PDF header');
