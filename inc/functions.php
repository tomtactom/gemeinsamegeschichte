<?php
declare(strict_types=1);

function escape(string|int|null $value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function fail(int $status, string $message): never {
    http_response_code($status);
    header('Content-Type: text/plain; charset=UTF-8');
    exit($message);
}

function redirect(string $url, string $message = ''): never {
    if ($message !== '') {
        $_SESSION['flash'] = $message;
    }
    header('Location: ' . $url, true, 303);
    exit;
}

function input(string $name): string {
    $value = $_POST[$name] ?? '';
    if (!is_string($value) || !preg_match('//u', $value) || str_contains($value, "\0")) {
        fail(400, 'Ungültige Eingabe.');
    }
    return $value;
}

function csrf_check(): void {
    if (!hash_equals($_SESSION['csrf'], input('csrf'))) {
        fail(403, 'Ungültige Formularanfrage. Bitte lade die Seite erneut.');
    }
}

function csrf_field(): void {
    echo '<input type="hidden" name="csrf" value="' . escape($_SESSION['csrf']) . '">';
}

function story_id(): int {
    $id = filter_input(INPUT_GET, 'story_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
    if ($id === false || $id === null) {
        fail(400, 'Ungültige Geschichten-ID.');
    }
    return $id;
}

function story_url(int $id, bool $admin = false): string {
    return ($admin ? 'admin.php' : 'story.php') . '?story_id=' . $id;
}

function find_story(mysqli $db, int $id, bool $lock = false): array {
    $row = $db->execute_query('SELECT * FROM stories WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''), [$id])->fetch_assoc();
    if (!$row) {
        if ($lock) {
            $db->rollback();
        }
        fail(404, 'Geschichte nicht gefunden.');
    }
    return $row;
}

function grant(array $story, string $role): void {
    session_regenerate_id(true);
    $_SESSION['grants'][$role][(int)$story['id']] = [
        'proof' => hash('sha256', $story[$role . '_password_hash']),
        'expires' => time() + ($role === 'admin' ? 7200 : 604800),
    ];
}

function authorized(array $story, string $role): bool {
    if(link_round($story))return $role==='admin'&&round_owner($story);
    $entry = $_SESSION['grants'][$role][(int)$story['id']] ?? null;
    return is_array($entry) && $entry['expires'] >= time()
        && hash_equals($entry['proof'], hash('sha256', $story[$role . '_password_hash']));
}

function can_read(array $story): bool {
    return (!(bool)$story['is_private']&&(!link_round($story)||story_revealed($story))) || can_write($story);
}

function can_write(array $story): bool {
    return authorized($story, 'admin') || authorized($story, 'participation') || open_story_access($story);
}

// Fixed-window counters are shared across sessions, not stored in client cookies.
// REMOTE_ADDR is intentionally used rather than untrusted X-Forwarded-For.
function rate_limit(mysqli $db, string $scope, int $limit, int $seconds = 900, bool $global = false): void {
    $bucket = hash('sha256', $scope . '|' . ($global ? 'installation' : ($_SERVER['REMOTE_ADDR'] ?? 'unknown')));
    $window = intdiv(time(), $seconds) * $seconds;
    $db->begin_transaction();
    try {
        $db->execute_query('INSERT INTO rate_limits (bucket, window_start, attempts) VALUES (?, ?, 1)
            ON DUPLICATE KEY UPDATE attempts = LEAST(attempts + 1, 1000000)', [$bucket, $window]);
        $row = $db->execute_query('SELECT attempts FROM rate_limits WHERE bucket = ? AND window_start = ?', [$bucket, $window])->fetch_assoc();
        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
    if (random_int(1, 100) === 1) {
        $db->execute_query('DELETE FROM rate_limits WHERE window_start < ? LIMIT 1000', [time() - 86400]);
    }
    if ((int)$row['attempts'] > $limit) {
        header('Retry-After: ' . max(1, $window + $seconds - time()));
        fail(429, 'Zu viele Anfragen. Bitte versuche es später erneut.');
    }
}

function login(mysqli $db, array $story, string $role, string $password): bool {
    if(link_round($story))return false;
    rate_limit($db, 'login:' . $role, 30);
    rate_limit($db, 'login:' . $role . ':' . $story['id'], 8);
    if (!verify_story_password($password, $story[$role . '_password_hash'])) {
        return false;
    }
    grant($story, $role);
    return true;
}

function valid_title(string $title): bool {
    return $title !== '' && mb_strlen($title, 'UTF-8') <= 255;
}

function valid_new_password(string $password): bool {
    return $password !== '' && preg_match('//u', $password) === 1 && !str_contains($password, "\0");
}

// Versioned prehash preserves all password bytes before the password KDF.
// Base64 SHA-384 is 64 ASCII bytes, below bcrypt's 72-byte input boundary.
function hash_story_password(string $password): string {
    return 'v2:' . password_hash(base64_encode(hash('sha384', $password, true)), PASSWORD_DEFAULT);
}

function verify_story_password(string $password, string $stored): bool {
    if (!valid_new_password($password)) {
        return false;
    }
    if (str_starts_with($stored, 'v2:')) {
        return password_verify(base64_encode(hash('sha384', $password, true)), substr($stored, 3));
    }
    // Old installations trimmed passwords and used bcrypt with at most 72 bytes.
    $legacy = trim($password);
    return $legacy !== '' && strlen($legacy) <= 72 && password_verify($legacy, $stored);
}

function normalize_sentence(string $text): ?string {
    $text = trim($text);
    if ($text === '' || mb_strlen($text, 'UTF-8') > 300) {
        return null;
    }
    if (!preg_match('/[.!?…]["»”’)]*$/u', $text)) {
        $text .= '.';
    }
    return mb_strlen($text, 'UTF-8') <= 300 ? $text : null;
}

function contribution_count(mysqli $db, int $id): int {
    return (int)$db->execute_query('SELECT COUNT(*) AS n FROM sentences WHERE story_id = ?', [$id])->fetch_assoc()['n'];
}

function status_label(string $status): string {
    return match ($status) {
        'ongoing' => 'Im Spiel', 'lobby'=>'Wartet auf Mitspielende', 'decision'=>'Entscheidungsrunde', 'titles' => 'Titelrunde', 'completed' => 'Abgeschlossen', 'locked' => 'Pausiert', default => 'Unbekannt',
    };
}

// Never send private story text or load images from arbitrary external hosts.
// External image lookup is opt-in via environment configuration.
function safe_image_url(mixed $url): ?string {
    if (!is_string($url) || strlen($url) > 2048 || filter_var($url, FILTER_VALIDATE_URL) === false) {
        return null;
    }
    $parts = parse_url($url);
    if (($parts['scheme'] ?? '') !== 'https' || !in_array(strtolower($parts['host'] ?? ''), ['cdn.pixabay.com', 'pixabay.com'], true)
        || isset($parts['user'], $parts['pass']) || isset($parts['user']) || isset($parts['port'])) {
        return null;
    }
    return $url;
}

function analyze_and_set_background(mysqli $db, int $id, bool $force = false): void {
    $key = service_setting('STORY_PIXABAY_KEY');
    if (!$key || !function_exists('curl_init')) {
        return;
    }
    try {
        $story = find_story($db, $id);
        if ($story['is_private'] || !$story['use_pixabay'] || !story_revealed($story)) {
            return;
        }
        // One automatic lookup per story per six hours, including failed lookups.
        $db->execute_query('UPDATE stories SET image_attempt_at=? WHERE id=? AND (image_attempt_at<? OR ?=1)',[time(),$id,time()-21600,(int)$force]);
        if ($db->affected_rows!==1) return;
        $result = $db->execute_query('SELECT sentence FROM sentences WHERE story_id = ? ORDER BY id', [$id]);
        $words = []; $pairs = [];
        $stop = explode(' ', 'einen einem einer diese dieser hatte waren wurde konnte haben werden nicht seine ihren ihrem durch immer etwas plötzlich sagte fragte antwortete dachte gerade wieder selbst beiden danach damals bevor während einfach würde sollte wollte konnte bereits nichts alles ihnen einer einem schließlich dieser dieses damit ihnen genau zurück menschen geschichte');
        while ($row = $result->fetch_assoc()) {
            preg_match_all('/\p{L}{4,35}/u', mb_strtolower($row['sentence'], 'UTF-8'), $matches);
            $tokens = array_values(array_unique(array_filter($matches[0], static fn($w) => !in_array($w, $stop, true))));
            foreach ($tokens as $word) $words[$word] = ($words[$word] ?? 0) + 1;
            for ($i=0; $i < min(12,count($tokens)); $i++) {
                for ($j=$i+1; $j < min(12,count($tokens)); $j++) {
                    $pair = [$tokens[$i],$tokens[$j]]; sort($pair);
                    $keyPair = implode(' ', $pair);
                    $pairs[$keyPair] = ($pairs[$keyPair] ?? 0) + 1;
                }
            }
        }
        arsort($words); arsort($pairs);
        [,,$themeQuery] = story_theme(story_full_text($db,$id));
        $queries = array_map(static fn($q)=>[$q,'de'],array_slice(array_keys($words),0,3));
        if ($themeQuery!=='') array_unshift($queries,[$themeQuery,'en']);
        // A broad illustration search is only used when specific results are unavailable.
        $queries[]=['open book story','en'];
        $queries = array_slice($queries,0,5);
        $candidates=[];
        foreach ($queries as [$query,$lang]) {
            $cacheKey = hash('sha256','pixabay-photo-v3:' . hash('sha256',$key) . ':' . $lang . ':' . $query);
            $cached = $db->execute_query('SELECT response FROM pixabay_cache WHERE cache_key=? AND expires_at>?',[$cacheKey,time()])->fetch_assoc();
            if ($cached) { $response = $cached['response']; }
            else {
                $url = 'https://pixabay.com/api/?' . http_build_query(['key'=>$key, 'q'=>$query, 'lang'=>$lang, 'image_type'=>'photo', 'per_page'=>20, 'safesearch'=>'true','orientation'=>'horizontal']);
                $response = bounded_https_get($url,2000000,6);
                if ($response === null) continue;
                $decoded = json_decode($response,true);
                if (!is_array($decoded['hits'] ?? null)) continue;
                $db->execute_query('INSERT INTO pixabay_cache(cache_key,response,expires_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE response=VALUES(response),expires_at=VALUES(expires_at)',[$cacheKey,$response,time()+86400]);
                $db->execute_query('DELETE FROM pixabay_cache WHERE expires_at<? LIMIT 100',[time()]);
            }
            $data = json_decode($response, true);
            foreach (($data['hits'] ?? []) as $rank=>$hit) {
                $image = safe_image_url($hit['webformatURL'] ?? null) ?? safe_image_url($hit['largeImageURL'] ?? null) ?? safe_image_url($hit['previewURL'] ?? null);
                if ($image === null) continue;
                preg_match_all('/\p{L}{4,35}/u', mb_strtolower((string)($hit['tags'] ?? ''), 'UTF-8'), $tags);
                $score = 0; $matched = 0;
                foreach (array_unique($tags[0]) as $tag) {
                    if (isset($words[$tag])) { $score += min(5,$words[$tag]); $matched++; }
                }
                // Pixabay's tag language is not guaranteed to match German prose.
                // The curated setting query is a reliable fallback; exact words still improve ranking.
                $queryTags=explode(' ',mb_strtolower($query,'UTF-8'));
                $queryMatch=count(array_intersect($queryTags,$tags[0]));
                $score=$score*4+$queryMatch*3+($lang==='en'?6:0)+max(0,3-(int)$rank);
                if ($query==='open book story') $score=1;
                if ($matched>=1 || $queryMatch>=1 || ($lang==='en' && $rank<3)) {
                    $candidate=['url'=>$image,'alternate'=>safe_image_url($hit['largeImageURL'] ?? null),'source'=>safe_image_url($hit['pageURL'] ?? null),'score'=>$score];
                    if (!isset($candidates[$image]) || $score>$candidates[$image]['score']) $candidates[$image]=$candidate;
                }
            }
        }
        usort($candidates,static fn($a,$b)=>$b['score']<=>$a['score']);
        foreach(array_slice($candidates,0,4) as $candidate) {
            $bytes = bounded_https_get($candidate['url'], 2500000, 5);
            if ($bytes===null && !empty($candidate['alternate']) && $candidate['alternate']!==$candidate['url']) $bytes=bounded_https_get($candidate['alternate'],2500000,5);
            $info = $bytes === null ? false : @getimagesizefromstring($bytes);
            $mime = $info['mime'] ?? '';
            if (in_array($mime,['image/jpeg','image/png','image/webp'],true) && $info[0] <= 4096 && $info[1] <= 4096) {
                $db->execute_query('INSERT INTO story_images(story_id,mime,image,source_url) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE mime=VALUES(mime),image=VALUES(image),source_url=VALUES(source_url)',[$id,$mime,$bytes,$candidate['source']]);
                break;
            }
        }
    } catch (Throwable $e) {
        error_log('Story image lookup failed: ' . get_class($e));
    }
}

function info_tip(string $label,string $message):void{
    echo '<details class="info-tip"><summary aria-label="Hinweis: '.escape($label).'" title="'.escape($label).'"><span aria-hidden="true">i</span></summary><p class="info-content">'.escape($message).'</p></details>';
}

// Static artwork never contains private story data.
function story_art(string $name,string $size='small'):void{
    $names=['book','new-round','envelope','clue','lobby','decision','reverse','dice','mission','titles','finale','guide','admin','privacy','offline','contact'];
    if(!in_array($name,$names,true))return;
    if(!in_array($size,['small','medium','large','icon'],true))$size='small';
    echo '<img class="story-art art-'.$size.'" data-story-art="'.escape($name).'" src="assets/story-art/'.escape($name).'.svg?v='.(int)filemtime(__DIR__.'/../assets/story-art/'.$name.'.svg').'" width="240" height="176" alt="" aria-hidden="true" decoding="async">';
}
function game_art(string $mode):string{return match($mode){'decision'=>'decision','reverse'=>'reverse','dice','emotion'=>'dice','secret'=>'mission',default=>'envelope'};}

function page_start(string $title,array $seo=[]): void {
    $indexable=!empty($seo['index']) && ($_SERVER['REQUEST_METHOD']??'GET')==='GET';
    if($indexable) header_remove('X-Robots-Tag');
    $description=$indexable?($seo['description']??'Gemeinsam Geschichten schreiben, Satz für Satz.'): 'Gemeinsame Geschichte – kreatives Schreiben.';
    $canonical=$indexable?public_url($seo['path']??'index.php'):null;
    $socialImage=$indexable?public_url($seo['image']??'assets/icon-512.png'):null;
    $documentTitle=$title.' · Gemeinsame Geschichte';
    $flash = $_SESSION['flash'] ?? '';
    unset($_SESSION['flash']);
    ?>
<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= escape($documentTitle) ?></title>
<meta name="description" content="<?= escape($description) ?>">
<meta name="robots" content="<?= $indexable?'index, follow':'noindex, nofollow' ?>">
<meta name="theme-color" content="#245d49">
<meta name="theme-color" content="#14271f" media="(prefers-color-scheme: dark)">
<meta name="application-name" content="Gemeinsame Geschichte">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<link rel="manifest" href="manifest.webmanifest">
<link rel="icon" href="favicon.ico" sizes="16x16 32x32 48x48 256x256">
<link rel="icon" href="assets/icon-16.png" sizes="16x16" type="image/png">
<link rel="icon" href="assets/icon-32.png" sizes="32x32" type="image/png">
<link rel="icon" href="assets/icon-96.png" sizes="96x96" type="image/png">
<link rel="icon" href="assets/icon.svg" type="image/svg+xml">
<link rel="mask-icon" href="assets/safari-pinned-tab.svg" color="#245d49">
<link rel="apple-touch-icon" sizes="180x180" href="assets/icon-180.png">
<meta name="msapplication-TileImage" content="assets/icon-144.png">
<meta name="msapplication-TileColor" content="#245d49">
<meta name="msapplication-config" content="browserconfig.xml">
<?php if($indexable): ?>
<?php if($canonical!==null): ?><link rel="canonical" href="<?= escape($canonical) ?>"><meta property="og:url" content="<?= escape($canonical) ?>"><?php endif; ?>
<meta property="og:type" content="<?= escape($seo['type']??'website') ?>">
<meta property="og:locale" content="de_DE">
<meta property="og:site_name" content="Gemeinsame Geschichte">
<meta property="og:title" content="<?= escape($documentTitle) ?>">
<meta property="og:description" content="<?= escape($description) ?>">
<?php if($socialImage!==null): ?><meta property="og:image" content="<?= escape($socialImage) ?>"><?php endif; ?>
<meta name="twitter:card" content="summary_large_image">
<?php endif; ?>
<link rel="stylesheet" href="css/styles.css?v=<?= (int)filemtime(__DIR__.'/../css/styles.css') ?>">
<link rel="stylesheet" href="css/preferences.css?v=<?= (int)filemtime(__DIR__.'/../css/preferences.css') ?>">
<script src="js/preferences.js?v=<?= (int)filemtime(__DIR__.'/../js/preferences.js') ?>" defer></script>
<script src="js/rounds.js?v=<?= (int)filemtime(__DIR__.'/../js/rounds.js') ?>" defer></script>
<script src="js/main.js?v=<?= (int)filemtime(__DIR__.'/../js/main.js') ?>" defer></script>
<script src="js/pwa.js?v=<?= (int)filemtime(__DIR__.'/../js/pwa.js') ?>" defer></script>
<script src="js/experience.js?v=<?= (int)filemtime(__DIR__.'/../js/experience.js') ?>" defer></script>
<script src="js/player.js?v=<?= (int)filemtime(__DIR__.'/../js/player.js') ?>" defer></script>
<script src="js/guide.js?v=<?= (int)filemtime(__DIR__.'/../js/guide.js') ?>" defer></script>
<link rel="stylesheet" href="css/game-modes.css?v=<?= (int)filemtime(__DIR__.'/../css/game-modes.css') ?>">
<script src="js/game-modes.js?v=<?= (int)filemtime(__DIR__.'/../js/game-modes.js') ?>" defer></script>
<?php if(!empty($seo['story_studio'])): ?>
<link rel="stylesheet" href="css/story-studio.css?v=<?= (int)filemtime(__DIR__.'/../css/story-studio.css') ?>">
<script src="js/story-studio.js?v=<?= (int)filemtime(__DIR__.'/../js/story-studio.js') ?>" defer></script>
<?php endif; ?>
<link rel="stylesheet" href="css/story-art.css?v=<?= (int)filemtime(__DIR__.'/../css/story-art.css') ?>">
<script src="js/story-art.js?v=<?= (int)filemtime(__DIR__.'/../js/story-art.js') ?>" defer></script>
</head>
<body>
<a class="skip-link" href="#main">Zum Inhalt</a>
<header class="site-header"><nav aria-label="Hauptnavigation"><a class="brand" href="index.php"><span class="brand-mark" aria-hidden="true"><img src="assets/icon.svg" alt="" width="42" height="42"></span><span>Gemeinsame<br>Geschichte</span></a><div class="nav-actions"><a class="nav-link help-link" href="how-to.php" aria-label="Spielhilfe und FAQ">Hilfe</a><?php if(empty($seo['story_studio'])&&!in_array($seo['path']??'',['index.php','create_story.php'],true)): ?><a class="button nav-create" href="create_story.php">Neue Runde</a><?php endif; ?></div></nav></header>
<div id="network-banner" class="network-banner" role="status" hidden>Keine Verbindung. Deine aktuelle Seite bleibt geöffnet. Verbinde dich erneut, bevor du Beiträge absendest.</div>
<section id="cookie-banner" class="cookie-banner" aria-labelledby="cookie-title" hidden><div class="cookie-copy"><h2 id="cookie-title">Deine Cookie-Einstellungen</h2><p>Notwendige Cookies merken deine Spielrunde und deinen Zugang. Komfort-Cookies für Schriftgröße und Vorlesetempo sind freiwillig. Keine Werbung oder Analyse.</p><a href="datenschutz.php#betrieb">Mehr zum Datenschutz</a> <details><summary>Details</summary><p>Notwendig: Sitzung, Browserkennung beim Mitspielen und deine Cookie-Auswahl. Optional: Lesegröße und Vorlesetempo. Du kannst die Auswahl jederzeit im Footer ändern.</p></details></div><div class="cookie-actions"><button type="button" class="secondary" id="cookie-reject">Nur notwendige</button><button type="button" class="secondary" id="cookie-accept">Komfort erlauben</button></div></section>
<main id="main" tabindex="-1">
<?php if ($flash !== ''): ?><p class="notice" role="status"><?= escape($flash) ?></p><?php endif;
}

function page_end(): void {
    echo '</main><footer class="app-footer"><span>Gemeinsame Geschichte</span><div class="footer-actions"><a href="index.php">Übersicht</a><a href="how-to.php">Spielhilfe &amp; FAQ</a><a href="impressum.php">Impressum</a><a href="datenschutz.php">Datenschutz</a><button type="button" id="cookie-settings" class="cookie-link" hidden>Cookie-Einstellungen</button><a href="setup.php">Setup</a><details id="app-install" class="install-details"><summary>App installieren</summary><div class="install-content"><p>Öffne Gemeinsame Geschichte als eigene App auf deinem Gerät.</p><button id="pwa-install" type="button" hidden>Jetzt installieren</button><p class="hint" id="install-guide">Im Browsermenü „App installieren“ oder „Zum Startbildschirm hinzufügen“ wählen. Auf iPhone und iPad: in Safari über Teilen → Zum Home-Bildschirm.</p><p id="install-status" role="status" class="hint"></p></div></details></div></footer></body></html>';
}

function error_notice(string $error): void {
    if ($error !== '') {
        echo '<p class="error" role="alert">' . escape($error) . '</p>';
    }
}


// Stable for this browser session, including login/logout session-ID rotation.
// A bearer secret in a host-only HttpOnly cookie; only its SHA-256 digest is stored with rounds.
function player_secret_valid(mixed $value):bool{
    return is_string($value)&&preg_match('/\A[a-f0-9]{64}\z/D',$value)===1;
}
function player_cookie_name():string{return 'gg_player_v1';}
function player_cookie_path():string{
    $dir=str_replace('\\','/',dirname((string)($_SERVER['SCRIPT_NAME']??'/index.php')));
    return rtrim($dir,'/').'/';
}
function restore_player_identity():void{
    $secret=$_COOKIE[player_cookie_name()]??null;
    if(!player_secret_valid($secret))return;
    if(isset($_SESSION['writer_key'])&&!hash_equals((string)$_SESSION['writer_key'],$secret)){
        // A replaced identity cannot inherit the previous identity's access grants or handoff state.
        $_SESSION=[];session_regenerate_id(true);
    }
    $_SESSION['writer_key']=$secret;
}
function remember_player():void{
    if(!player_secret_valid($_SESSION['writer_key']??null))$_SESSION['writer_key']=bin2hex(random_bytes(32));
    $secure=isset($_SERVER['HTTPS'])&&strtolower((string)$_SERVER['HTTPS'])!=='off'&&$_SERVER['HTTPS']!=='';
    setcookie(player_cookie_name(),$_SESSION['writer_key'],['expires'=>time()+365*86400,'path'=>player_cookie_path(),'secure'=>$secure,'httponly'=>true,'samesite'=>'Lax']);
    // Also available during this request; never expose the value to frontend scripts.
    $_COOKIE[player_cookie_name()]=$_SESSION['writer_key'];
}
function remembered_player():bool{return player_secret_valid($_COOKIE[player_cookie_name()]??null);}
function writer_key(): string {
    if(!player_secret_valid($_SESSION['writer_key']??null))$_SESSION['writer_key']=bin2hex(random_bytes(32));
    return hash('sha256', $_SESSION['writer_key']);
}
function link_round(array $story):bool{return !empty($story['owner_writer']);}
function round_owner(array $story):bool{return link_round($story)&&hash_equals((string)$story['owner_writer'],writer_key());}
function owner_backup_url(array $story,string $secret):string{
    return story_url((int)$story['id'],true).'#recover='.rawurlencode($secret);
}

// One field represents one explicitly closed sentence. Decimal dots and a
// small set of common German abbreviations are allowed inside the sentence.
function turn_sentence(string $text): ?string {
    $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    if (mb_strlen($text, 'UTF-8') > 300 || !preg_match('/[\p{L}\p{N}]/u', $text)) {
        return null;
    }
    // Quoted punctuation does not close the surrounding sentence.
    $outside = preg_replace('/„[^“]*“|“[^”]*”|»[^«]*«|«[^»]*»|"[^"]*"|‚[^‘]*‘/u', 'Q', $text);
    if ($outside === null || preg_match('/[„“”»«"‚‘]/u', $outside)) {
        return null;
    }
    if (!preg_match('/^(.+?)(?:[.!?]+|…)$/u', $outside, $match)) {
        // Standalone quoted statements ending in a period, e.g. „Hallo.“
        return $outside === 'Q' && preg_match('/[.!?…][“”«»"‘]$/u', $text) ? $text : null;
    }
    $body = preg_replace('/(?<=\d)\.(?=\d)|\b(?:Dr|Prof|bzw|ca|usw|z|B|d|h|u|a)\.(?=\s|$)/u', '', $match[1]);
    return $body !== null && !preg_match('/[.!?…]/u', $body) ? $text : null;
}

function turn_size(string|int $value): ?int {
    $n = filter_var($value, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>20]]);
    return $n === false ? null : $n;
}
function has_written(mysqli $db, int $id, ?string $writer = null): bool {
    return (bool)$db->execute_query('SELECT 1 FROM story_writers WHERE story_id=? AND writer=?', [$id, $writer ?? writer_key()])->fetch_row();
}
function eleven_setup_setting(string $name): bool {
    return in_array($name,['STORY_ELEVENLABS_KEY','STORY_ELEVENLABS_VOICE','STORY_ELEVENLABS_MODEL'],true);
}
function service_setting_info(string $name,string $default=''): array {
    $env=getenv($name);
    $row=null;
    // The setup is the explicit configuration source for ElevenLabs. A saved
    // empty key disables the integration; do not resurrect an old env key.
    if(!eleven_setup_setting($name)&&$env!==false&&$env!=='')return ['value'=>$env,'source'=>'environment'];
    if(($GLOBALS['conn']??null) instanceof mysqli){
        $row=$GLOBALS['conn']->execute_query('SELECT value FROM service_settings WHERE name=?',[$name])->fetch_assoc();
        if($row!==null)return ['value'=>(string)$row['value'],'source'=>'setup'];
    }
    if($env!==false&&$env!=='')return ['value'=>$env,'source'=>'environment'];
    $config=database_config();
    if(array_key_exists($name,$config))return ['value'=>(string)$config[$name],'source'=>'config'];
    return ['value'=>$default,'source'=>'default'];
}
function service_setting(string $name,string $default=''): string {
    return service_setting_info($name,$default)['value'];
}
function service_source_label(string $name): string {
    return match(service_setting_info($name)['source']){
        'setup'=>'Setup / Datenbank','environment'=>'Serverumgebung (Plesk)','config'=>'Installationsdatei','default'=>'Standardwert / nicht konfiguriert'
    };
}
// Accept pasted raw keys, quoted values and a copied xi-api-key header.
// Trim only wrappers and invisible edge characters. Never guess or change the secret itself.
function eleven_normalize_key(string $value): string {
    $trim=static fn(string $s):string=>preg_replace('/^[\s\p{Z}\x{FEFF}\x{200B}]+|[\s\p{Z}\x{FEFF}\x{200B}]+$/u','',$s)??'';
    $value=$trim($value);
    for($i=0;$i<2;$i++){
        if(strlen($value)>=2&&in_array($value[0],['"',"'"],true)&&$value[0]===substr($value,-1))$value=$trim(substr($value,1,-1));
        $value=$trim(preg_replace('/^xi-api-key\s*:\s*/i','',$value,1)??'');
    }
    return $value;
}
function eleven_key_problem(string $key,string $voice=''): ?string {
    if($key==='')return 'Kein ElevenLabs API-Schlüssel hinterlegt.';
    if($voice!==''&&hash_equals($key,$voice))return 'API-Schlüssel und Voice-ID sind identisch. Verwende den vollständigen API-Schlüssel aus dem Entwicklerbereich.';
    if(strlen($key)<16||strlen($key)>512||!preg_match('/^[A-Za-z0-9_-]+$/D',$key))return 'Das Format des ElevenLabs API-Schlüssels ist ungültig. Kopiere den vollständigen Schlüssel ohne Leerzeichen, URL oder Bearer-Präfix.';
    return null;
}
function speech_enabled(): bool {
    return function_exists('curl_init') && eleven_normalize_key(service_setting('STORY_ELEVENLABS_KEY'))!=='';
}
function story_text_parts(mysqli $db, int $id): array {
    return story_parts_from_rows(story_ordered_rows($db,$id));
}
function story_parts_from_rows(iterable $rows):array{
    $parts = []; $part = '';
    foreach ($rows as $row) {
        $sentence = $row['sentence'];
        // Existing legacy rows can be longer than a modern sentence.
        while (mb_strlen($sentence, 'UTF-8') > 2400) {
            if ($part !== '') { $parts[] = $part; $part = ''; }
            $parts[] = mb_substr($sentence, 0, 2400, 'UTF-8');
            $sentence = mb_substr($sentence, 2400, null, 'UTF-8');
        }
        if (mb_strlen($part . ' ' . $sentence, 'UTF-8') > 2400) {
            $parts[] = $part; $part = '';
        }
        $part = trim($part . ' ' . $sentence);
    }
    if ($part !== '') $parts[] = $part;
    return $parts;
}
// A single consistent database snapshot for both page rendering and polling.
// The full story is never included in the live state response.
function story_snapshot(mysqli $db, int $id): array {
    $row = $db->execute_query('SELECT s.*, t.id AS last_id, t.sentence AS last_sentence
        FROM stories s LEFT JOIN sentences t ON t.id = (
            SELECT x.id FROM sentences x WHERE x.story_id = s.id ORDER BY x.id DESC LIMIT 1
        ) WHERE s.id = ?', [$id])->fetch_assoc();
    if (!$row) {
        fail(404, 'Geschichte nicht gefunden.');
    }
    return $row;
}

function turn_state(array $story): array {
    $read = can_read($story);
    $write = $read && can_write($story);
    $local = local_mode($story);
    $ready = !$local || ($write && local_ready($story,(int)($story['last_id'] ?? 0)));
    $waiting = $write && !$local && !round_can_take_turn($story);
    return [
        'read' => $read,
        'title' => $read ? $story['title'] : null,
        'status' => $read ? story_phase($story) : null,
        'version' => $read ? (int)($story['last_id'] ?? 0) : null,
        'last' => $read && $ready && $story['status'] !== 'completed' ? ($story['last_sentence'] ?? null) : null,
        'waiting' => $waiting && story_phase($story) === 'ongoing',
        'size' => $read ? (int)$story['sentences_per_turn'] : null,
        'local' => $read && $local,
        'handoff' => $read && $local && !$ready && story_phase($story) === 'ongoing',
        'canSubmit' => $write && $ready && !$waiting && story_phase($story) === 'ongoing',
    ];
}


// Download only fixed-service URLs selected by server logic; bounded in memory.
function bounded_https_get(string $url, int $limit, int $seconds): ?string {
    $buffer = '';
    $ch = curl_init($url);
    curl_setopt_array($ch,[CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>$seconds,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS_STR=>'https',CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk) use (&$buffer,$limit): int {
        if (strlen($buffer)+strlen($chunk)>$limit) return 0;
        $buffer .= $chunk; return strlen($chunk);
    }]);
    $ok=curl_exec($ch);
    $code=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
    if ($ok===false || $code!==200) {
        error_log('Pixabay request failed: HTTP '.(int)$code.' curl '.curl_errno($ch));
        return null;
    }
    return $buffer;
}
function story_image_source(mysqli $db,int $id): ?array {
    $row=$db->execute_query('SELECT source_url,mime,image FROM story_images WHERE story_id=?',[$id])->fetch_assoc();
    if (!$row || !in_array($row['mime'],['image/jpeg','image/png','image/webp'],true) || !@getimagesizefromstring($row['image'])) return null;
    return ['source_url'=>$row['source_url']];
}


function no_participation_password(array $story): bool {
    return $story['participation_password_hash'] === '';
}
function open_story_access(array $story): bool {
    if(link_round($story)){
        if(round_owner($story))return true;
        if(!local_mode($story)&&round_member($story,writer_key())!==null)return true;
        if(local_mode($story)&&local_device_matches($story))return true;
        $key=$story['access_key']??null;$proof=$_SESSION['open_story'][(int)$story['id']]??null;
        return is_string($key)&&$key!==''&&is_string($proof)&&hash_equals($key,$proof);
    }
    if (!no_participation_password($story)) return false;
    if (!$story['is_private']) return true;
    $key = $story['access_key'] ?? null;
    $proof = $_SESSION['open_story'][(int)$story['id']] ?? '';
    return is_string($key) && $key !== '' && is_string($proof) && hash_equals($key,$proof);
}
function accept_story_link(array $story): void {
    $provided = $_GET['key'] ?? null;
    if (no_participation_password($story) && (link_round($story)||$story['is_private']) && is_string($provided) &&
        is_string($story['access_key']) && hash_equals($story['access_key'],$provided)) {
        if(link_round($story)){
            remember_player();
            $_SESSION['open_story'][(int)$story['id']]=$provided;
            // Keep the secret out of the visible address and subsequent navigation.
            if(($_SERVER['REQUEST_METHOD']??'')==='GET'&&!isset($_GET['view']))redirect(story_url((int)$story['id']));
        }
        $_SESSION['open_story'][(int)$story['id']] = $provided;
    }
}
function share_story_url(array $story): string {
    $url = story_url((int)$story['id']);
    if ((link_round($story)||$story['is_private']) && no_participation_password($story) && can_write($story) && !empty($story['access_key'])) {
        $url .= '&key='.rawurlencode($story['access_key']);
    }
    return $url;
}
function local_mode(array $story): bool {
    return ($story['play_mode'] ?? 'remote') === 'local';
}
function local_player_count(string|int $value): ?int {
    $n = filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>2,'max_range'=>20]]);
    return $n === false ? null : $n;
}
function local_device_matches(array $story): bool {
    return local_mode($story) && ($story['local_device'] ?? null) === writer_key();
}
function local_seat_writer(array $story,int $seat): string {
    // Stable logical seats survive an admin-authorized device transfer.
    return hash('sha256','local-seat:'.$story['id'].':'.$seat);
}
function local_ready(array $story,int $version): bool {
    return local_device_matches($story) && ($_SESSION['local_ready'][(int)$story['id']] ?? null) === $version;
}
function contribution_writer(array $story): string {
    return local_mode($story) ? local_seat_writer($story,(int)$story['local_next']) : writer_key();
}


function story_phase(array $story): string {
    if($story['status']==='completed' && !empty($story['title_pending']))return 'titles';
    if($story['status']==='ongoing' && empty($story['round_started']) && quick_round($story))return 'lobby';
    if($story['status']==='ongoing' && !empty($story['decision_pending']))return 'decision';
    return $story['status'];
}
function story_revealed(array $story): bool { return story_phase($story)==='completed'; }
function title_round_counts(mysqli $db,int $id): array {
    $row=$db->execute_query('SELECT COUNT(*) AS total, COUNT(t.writer) AS submitted FROM story_writers w LEFT JOIN title_suggestions t ON t.story_id=w.story_id AND t.writer=w.writer WHERE w.story_id=?',[$id])->fetch_assoc();
    return [(int)$row['total'],(int)$row['submitted']];
}
function pending_local_title(mysqli $db,array $story): ?int {
    for ($i=1;$i<=(int)$story['local_count'];$i++) {
        $row=$db->execute_query('SELECT w.writer,t.writer AS submitted FROM story_writers w LEFT JOIN title_suggestions t ON t.story_id=w.story_id AND t.writer=w.writer WHERE w.story_id=? AND w.writer=?',[(int)$story['id'],local_seat_writer($story,$i)])->fetch_assoc();
        if ($row && $row['submitted']===null) return $i;
    }
    return null;
}
function title_round_needed(mysqli $db,int $id): int {
    if(!(bool)(find_story($db,$id)['title_round_enabled']??true))return 0;
    [$total,$submitted]=title_round_counts($db,$id);
    return (int)($submitted<$total);
}
function story_theme(string $text): array {
    $text=mb_strtolower($text,'UTF-8');
    $themes=[
        'forest'=>['Wald & Natur','forest','wald|bäum|baum|moos|wiese|blum|dschungel|natur|fuchs|reh|vogel'],
        'ocean'=>['Wasser & Weite','ocean coast','meer|ozean|strand|welle|insel|schiff|hafen|segel|wasser|fluss|seeufer'],
        'night'=>['Nacht & Geheimnis','dark forest night','nacht|mond|dunkel|schatten|geheimnis|gespenst|grusel|unheimlich|nebel'],
        'city'=>['Stadt & Begegnung','city street','stadt|straße|strasse|bahnhof|café|kaffee|bus|verkehr|haus|wohnung|fenster'],
        'space'=>['Kosmos & Fantasie','galaxy stars','weltall|planet|raket|galax|universum|stern|astronaut|raumschiff'],
        'journey'=>['Reise & Abenteuer','mountain landscape','berg|gipfel|wander|reise|abenteuer|pfad|weg|tal|wüste|schnee'],
        'warm'=>['Nähe & Wärme','warm sunlight','freund|liebe|herz|umarm|lächel|glück|sonne|geborgen|familie'],
        'magic'=>['Magie & Märchen','fantasy castle','zauber|magie|magisch|drache|schloss|burg|könig|fee|hexe|märchen'],
    ];
    $scores=[];
    foreach ($themes as $name=>$theme) $scores[$name]=preg_match_all('/(?:'.$theme[2].')/u',$text);
    arsort($scores);
    $name=array_key_first($scores);
    if (!$scores[$name]) return ['paper','Geschichtenbuch',''];
    return [$name,$themes[$name][0],$themes[$name][1]];
}
function story_full_text(mysqli $db,int $id): string { return implode(' ',story_text_parts($db,$id)); }
function narration_allowed(mysqli $db,array $story): bool {
    return story_revealed($story) && can_read($story) && (!$story['is_private'] || !empty($story['private_narration']));
}
function setup_secret(): string {
    $secret=getenv('STORY_SETUP_PASSWORD');
    if (is_string($secret) && $secret!=='') return $secret;
    $config=database_config();
    if (!empty($config['STORY_SETUP_PASSWORD'])) return (string)$config['STORY_SETUP_PASSWORD'];
    $dbpass=getenv('STORY_DB_PASSWORD');
    return is_string($dbpass) && $dbpass!=='' ? $dbpass : (string)($config['STORY_DB_PASSWORD'] ?? '');
}
function setup_service_authorized(): bool {
    $secret=setup_secret();
    $grant=$_SESSION['setup_service_grant'] ?? [];
    return $secret!=='' && ($grant['expires'] ?? 0)>=time() && hash_equals(hash('sha256',$secret),(string)($grant['proof'] ?? ''));
}


// The fallback is an original, deterministic vector cover, never an external request.
function story_cover_svg(string $theme,int $id): string {
    $palettes=[
        'forest'=>['#d5e5bb','#66866b','#284e43'],
        'ocean'=>['#bee5e8','#5f9ba8','#214c69'],
        'night'=>['#626b96','#383953','#181a31'],
        'city'=>['#f5cda8','#ab7772','#514963'],
        'space'=>['#8d88c8','#504775','#272444'],
        'journey'=>['#edc99c','#ab8268','#534b55'],
        'warm'=>['#fbd9ad','#d99078','#8a565f'],
        'magic'=>['#e1c5e9','#9373a7','#46375f'],
        'paper'=>['#f3dfb7','#c5a77f','#70634e'],
    ];
    [$sky,$mid,$dark]=$palettes[$theme]??$palettes['paper'];
    $sun=280+($id%7)*104;
    $art='';
    if(in_array($theme,['night','space','magic'],true)) {
        for($i=0;$i<30;$i++){ $x=($i*173+$id*31)%1200; $y=($i*67+$id*13)%300; $art.='<circle cx="'.$x.'" cy="'.$y.'" r="'.(1+$i%3).'" fill="#fff5da" opacity=".8"/>'; }
    }
    if($theme==='forest'){
        for($i=0;$i<13;$i++){ $x=$i*104-40; $h=95+(($id+$i*37)%140); $y=405-$h; $art.='<path d="M'.$x.' 430 l60 -'.$h.' 60 '.$h.'Z" fill="'.$dark.'" opacity=".83"/><path d="M'.($x+60).' '.$y.'v'.($h+25).'" stroke="'.$dark.'" stroke-width="8"/>'; }
    } elseif($theme==='ocean'){
        $art.='<path d="M0 350 Q150 300 300 350T600 350T900 350T1200 350V560H0Z" fill="'.$mid.'"/><path d="M0 420 Q150 365 300 420T600 420T900 420T1200 420V560H0Z" fill="'.$dark.'"/><path d="M765 318l74 -90v90Z" fill="#fff5dc"/><path d="M755 325h108l-18 17h-75Z" fill="'.$dark.'"/>';
    } elseif($theme==='city'){
        for($i=0;$i<12;$i++){ $x=$i*110; $h=80+(($id+$i*47)%180); $art.='<rect x="'.$x.'" y="'.(430-$h).'" width="83" height="'.$h.'" rx="3" fill="'.$dark.'"/>'; for($j=0;$j<3;$j++) $art.='<rect x="'.($x+15+$j*20).'" y="'.(446-$h).'" width="8" height="15" fill="#f3d9a8" opacity=".8"/>'; }
    } elseif($theme==='space'){
        $art.='<circle cx="850" cy="170" r="95" fill="'.$mid.'"/><ellipse cx="850" cy="170" rx="150" ry="31" transform="rotate(-20 850 170)" fill="none" stroke="#f3dfcb" stroke-width="8" opacity=".65"/>';
    } elseif($theme==='magic'){
        $art.='<path d="M410 430V255h55v-65l38-55 38 55v65h92v-85l42-55 42 55v85h55v175Z" fill="'.$dark.'"/><path d="M565 430v-75q35-75 70 0v75Z" fill="'.$sky.'"/>';
    } elseif($theme==='paper'||$theme==='warm'){
        $art.='<path d="M600 375 Q465 280 300 320V440Q470 406 600 485Q730 406 900 440V320Q735 280 600 375Z" fill="#fff1d3" opacity=".9"/><path d="M600 375v110M335 351q120-20 230 41M635 392q115-61 230-41" stroke="'.$mid.'" stroke-width="5" fill="none"/>';
    } else {
        $art.='<path d="M0 435L275 150l128 160 147-100 220 225Z M430 435L810 100l390 335Z" fill="'.$dark.'" opacity=".82"/><path d="M740 175l70-75 80 74-46-10-33 20-30-20Z" fill="#f7eadb" opacity=".9"/>';
    }
    return '<svg xmlns="http://www.w3.org/2000/svg" width="1200" height="560" viewBox="0 0 1200 560"><defs><linearGradient id="sky" x2="0" y2="1"><stop stop-color="'.$sky.'"/><stop offset="1" stop-color="'.$mid.'"/></linearGradient></defs><rect width="1200" height="560" fill="url(#sky)"/><circle cx="'.$sun.'" cy="130" r="74" fill="#fff1cf" opacity=".77"/><path d="M0 385Q210 230 430 365T820 330T1200 355V560H0Z" fill="'.$mid.'" opacity=".85"/>'.$art.'<path d="M0 470Q260 400 510 480T1200 445V560H0Z" fill="'.$dark.'" opacity=".9"/></svg>';
}

// Only allow known identifiers and never surface arbitrary upstream text or secrets.
function eleven_identifier(string $value): bool { return preg_match('/^[a-zA-Z0-9_-]{1,80}$/D',$value)===1; }
function eleven_error_code(string $body): string {
    $data=json_decode($body,true);
    $detail=$data['detail']??null;
    if (!is_array($detail)) return '';
    foreach (['code','status','type'] as $field) {
        $value=$detail[$field]??null;
        if (is_string($value) && preg_match('/^[a-zA-Z0-9_]{1,80}$/D',$value)) {
            if (in_array($value,['invalid_request','validation_error','not_found','permission_denied'],true)) continue;
            return strtolower($value);
        }
    }
    foreach (['code','status','type'] as $field) {
        $value=$detail[$field]??null;
        if (is_string($value) && preg_match('/^[a-zA-Z0-9_]{1,80}$/D',$value)) return strtolower($value);
    }
    return '';
}
function eleven_error_kind(int $http,string $code): string {
    if (in_array($code,['quota_exceeded','insufficient_credits','credit_limit_exceeded','subscription_required','paid_plan_required','free_tier_usage_exceeded','detected_unusual_activity'],true)||$http===402) return 'quota';
    if (in_array($code,['invalid_api_key','missing_api_key','invalid_credentials','missing_permissions','missing_permission','unauthorized','authentication_error','authorization_error','invalid_authorization_header','ip_not_allowed','ip_not_allowlisted','sign_in_required'],true)||$http===401) return 'auth';
    if (in_array($code,['voice_not_found','invalid_voice_id','voice_access_denied','voice_not_available','voice_not_allowed','voice_requires_subscription','voice_not_fine_tuned','voice_not_verified','voice_permission_denied','voice_not_available_for_free_users','voice_not_available_for_model','voice_not_supported_for_model','voice_not_in_library'],true)) return 'voice';
    if (in_array($code,['model_not_found','invalid_model_id','model_access_denied','model_not_supported','invalid_model','unsupported_model','model_not_available','model_requires_subscription','model_can_not_do_text_to_speech','model_cannot_do_text_to_speech','model_not_allowed'],true)) return 'model';
    if (in_array($code,['invalid_output_format','unsupported_output_format','output_format_not_supported'],true)) return 'format';
    if (in_array($code,['max_character_limit_exceeded','text_too_long','character_limit_exceeded'],true)) return 'length';
    if (in_array($code,['too_many_concurrent_requests','system_busy','rate_limit_exceeded','too_many_requests'],true)||$http===429) return 'busy';
    if ($http===404) return 'voice';
    if ($http===400||$http===422) return 'request';
    if ($http===403) return 'auth';
    if ($http===0||$http>=500) return 'network';
    return 'unknown';
}
function eleven_error(int $status,string $code=''): string {
    $specific=match($code){
        'invalid_api_key'=>'ElevenLabs hat den gesendeten API-Schlüssel als ungültig abgelehnt. Vollständigen, aktiven Schlüssel aus Developers → API Keys im Setup speichern und testen.',
        'missing_api_key'=>'ElevenLabs hat keinen API-Schlüssel empfangen. Konfiguration und Server prüfen.',
        'missing_permissions','missing_permission','authorization_error'=>'ElevenLabs verweigert die Berechtigung. Text to Speech für diesen Schlüssel freigeben; Voices Read ist für die Stimmensuche hilfreich.',
        'ip_not_allowed','ip_not_allowlisted'=>'ElevenLabs verweigert die Server-IP. IP-Freigaben des API-Schlüssels prüfen.',
        default=>null,
    };
    $message=$specific??match(eleven_error_kind($status,$code)) {
        'quota'=>'ElevenLabs: Guthaben, Freikontingent oder Tarifbeschränkung. Bitte im ElevenLabs-Konto prüfen.',
        'auth'=>'ElevenLabs: API-Schlüssel oder Text-to-Speech-Berechtigung fehlt. Bitte im Setup prüfen.',
        'voice'=>'ElevenLabs: Keine der versuchten Stimmen ist für diesen Schlüssel verfügbar.',
        'model'=>'ElevenLabs: Kein kompatibles Sprachmodell ist für diesen Schlüssel verfügbar.',
        'format'=>'ElevenLabs: Kein unterstütztes MP3-Ausgabeformat gefunden.',
        'length'=>'ElevenLabs: Das Zeichenlimit des Kontos ist zu niedrig für diesen Audioabschnitt.',
        'busy'=>'ElevenLabs ist gerade ausgelastet. Erneut auf Play drücken.',
        'network'=>'ElevenLabs ist derzeit vom Server aus nicht erreichbar oder antwortet nicht zuverlässig.',
        default=>'ElevenLabs hat die Anfrage auch mit kompatiblen Alternativen abgelehnt.',
    };
    return $message.' (HTTP '.$status.($code!==''?', '.$code:'').')';
}
function eleven_config(): array {
    $key=eleven_normalize_key(service_setting('STORY_ELEVENLABS_KEY'));
    $voice=trim(service_setting('STORY_ELEVENLABS_VOICE','JBFqnCBsd6RMkjVDRZzb'));
    $model=trim(service_setting('STORY_ELEVENLABS_MODEL','eleven_multilingual_v2'));
    if (!eleven_identifier($voice)) $voice='JBFqnCBsd6RMkjVDRZzb';
    if (!in_array($model,['eleven_multilingual_v2','eleven_flash_v2_5','eleven_turbo_v2_5'],true)) $model='eleven_multilingual_v2';
    return [$key,$voice,$model];
}
function eleven_profile_key(string $key,string $voice,string $model): string {
    return hash('sha256','eleven-profile-v3:'.$key."\n".$voice."\n".$model);
}
function eleven_http(string $path,string $key,?array $payload=null,int $timeout=18): array {
    $buffer='';
    $ch=curl_init('https://api.elevenlabs.io'.$path);
    curl_setopt_array($ch,[CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>$timeout,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS_STR=>'https',
        CURLOPT_HTTPHEADER=>['xi-api-key: '.$key,'Content-Type: application/json','Accept: '.($payload===null?'application/json':'audio/mpeg')],
        CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk) use (&$buffer): int { if(strlen($buffer)+strlen($chunk)>8000000)return 0;$buffer.=$chunk;return strlen($chunk); }]);
    if ($payload!==null) curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
    $ok=curl_exec($ch);
    return [$ok===false?0:(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE),(string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE),$buffer];
}
function eleven_available_voices(array $data): array {
    $voices=[];
    foreach (($data['voices']??[]) as $item) {
        $id=$item['voice_id']??'';
        // Never automatically choose a personal or cloned voice.
        if (!is_string($id)||!eleven_identifier($id)||($item['category']??'')!=='premade') continue;
        $voices[]=$id;
    }
    return array_values(array_unique($voices));
}
// Bounded recovery state machine. HTTP transport is injectable for offline tests.
function eleven_generate(string $text,string $voice,string $model,callable $send,callable $discover,?array $remembered=null): array {
    $initial=[$voice,$model,'mp3_44100_128'];
    $queue=[];
    if (is_array($remembered)&&count($remembered)===3&&eleven_identifier((string)$remembered[0])&&in_array($remembered[1],['eleven_multilingual_v2','eleven_flash_v2_5','eleven_turbo_v2_5'],true)&&in_array($remembered[2],['mp3_44100_128','mp3_22050_32'],true)) $queue[]=$remembered;
    $queue[]=$initial;
    $seen=[];$last=[400,''];$discovered=false;$attempts=0;$busyRetry=false;$deadline=microtime(true)+45;
    while ($queue && $attempts<5 && microtime(true)<$deadline) {
        $profile=array_shift($queue); [$v,$m,$format]=$profile;
        $signature=implode(':',$profile);
        if (isset($seen[$signature])) continue;
        $seen[$signature]=true;$attempts++;
        [$http,$type,$body]=$send($v,$m,$format,$text);
        if ($http===200&&str_starts_with($type,'audio/')&&$body!=='') return [$body,null,$profile];
        $code=eleven_error_code($body);$last=[$http,$code];$kind=eleven_error_kind($http,$code);
        // No paid retry after an ambiguous timeout or server error.
        if (in_array($kind,['auth','quota','length','network','unknown'],true)) break;
        if ($kind==='busy') {
            if (!$busyRetry&&$code==='too_many_concurrent_requests') {$busyRetry=true;usleep(800000);unset($seen[$signature]);array_unshift($queue,$profile);continue;}
            break;
        }
        if ($kind==='voice'||$kind==='request') {
            $alternatives=['JBFqnCBsd6RMkjVDRZzb','EXAVITQu4vr4xnSDxMaL'];
            if (!$discovered&&$kind==='voice') {$discovered=true;$alternatives=array_merge($discover(),$alternatives);}
            $voiceProfiles=[];
            foreach(array_slice(array_values(array_unique($alternatives)),0,3) as $alt) if ($alt!==$v) $voiceProfiles[]=[$alt,$m,$format];
            if($kind==='voice') $queue=array_merge($voiceProfiles,$queue);
            else $queue=array_merge($queue,$voiceProfiles);
        }
        if (in_array($kind,['model','request'],true)) {
            $other=$m==='eleven_flash_v2_5'?'eleven_multilingual_v2':'eleven_flash_v2_5';
            array_unshift($queue,[$v,$other,$format]);
            $queue[]=[$v,'eleven_turbo_v2_5',$format];
        }
        if ($kind==='format'||$kind==='request') if ($format!=='mp3_22050_32') {
            if ($kind==='format') array_unshift($queue,[$v,$m,'mp3_22050_32']);
            else $queue[]=[$v,$m,'mp3_22050_32'];
        }
    }
    return [null,eleven_error($last[0],$last[1]),null];
}
function eleven_audio(string $text): array {
    [$key,$voice,$model]=eleven_config();
    if(!function_exists('curl_init'))return [null,'PHP-cURL ist nicht verfügbar. Serverumgebung prüfen.',null];
    if(($problem=eleven_key_problem($key,$voice))!==null)return [null,$problem,null];
    $db=$GLOBALS['conn']??null;$fingerprint=eleven_profile_key($key,$voice,$model);$remembered=null;
    if ($db instanceof mysqli) {
        $row=$db->execute_query("SELECT value FROM service_settings WHERE name='ELEVEN_RESOLVED_PROFILE'")->fetch_assoc();
        $saved=json_decode($row['value']??'',true);
        if (($saved['fingerprint']??null)===$fingerprint) $remembered=$saved['profile']??null;
    }
    $deadline=microtime(true)+45;
    $send=static function($v,$m,$format,$text)use($key,$deadline):array{
        $remaining=(int)floor($deadline-microtime(true));
        if($remaining<2)return [0,'',''];
        return eleven_http('/v1/text-to-speech/'.rawurlencode($v).'?output_format='.rawurlencode($format),$key,['text'=>$text,'model_id'=>$m],min(25,$remaining));
    };
    $discover=static function()use($key,$deadline):array {
        $remaining=(int)floor($deadline-microtime(true));
        if($remaining<2)return [];
        [$http,,$body]=eleven_http('/v2/voices?page_size=30',$key,null,min(6,$remaining));
        return $http===200?eleven_available_voices(json_decode($body,true)??[]):[];
    };
    [$audio,$error,$profile]=eleven_generate($text,$voice,$model,$send,$discover,$remembered);
    if($db instanceof mysqli){
        try{
            $status=['fingerprint'=>$fingerprint,'ok'=>$audio!==null,'time'=>time(),'message'=>$audio!==null?'Text-to-Speech-Anfrage erfolgreich.':$error,'voice'=>$profile[0]??null,'model'=>$profile[1]??null];
            $db->execute_query("INSERT INTO service_settings(name,value) VALUES ('ELEVEN_LAST_CHECK',?) ON DUPLICATE KEY UPDATE value=VALUES(value)",[json_encode($status,JSON_THROW_ON_ERROR)]);
        }catch(Throwable $e){error_log('ElevenLabs check status unavailable');}
    }
    if ($audio!==null && $db instanceof mysqli) {
        try {$db->execute_query("INSERT INTO service_settings(name,value) VALUES ('ELEVEN_RESOLVED_PROFILE',?) ON DUPLICATE KEY UPDATE value=VALUES(value)",[json_encode(['fingerprint'=>$fingerprint,'profile'=>$profile],JSON_THROW_ON_ERROR)]);}
        catch(Throwable $e){error_log('ElevenLabs profile cache unavailable');}
    } elseif ($error!==null) error_log('ElevenLabs synthesis failed: '.$error);
    return [$audio,$error,$profile];
}
function audio_cache_key(string $voice,string $text,string $model='eleven_multilingual_v2',string $key=''): string {
    return hash('sha256','eleven-profile-audio-v3:'.eleven_profile_key($key,$voice,$model)."\n".$text);
}


// Optional fixed public base is recommended for reverse proxies and custom domains.
// Never reflect the invitation key, arbitrary query strings or forwarded headers.
function public_url(string $path=''): ?string {
    $configured=getenv('STORY_PUBLIC_URL');
    if($configured===false||trim($configured)===''){
        try{$configured=(string)(database_config()['STORY_PUBLIC_URL']??'');}catch(Throwable $e){$configured='';}
    }
    $base=trim($configured);
    if($base!==''){
        $parts=parse_url($base);
        if(!is_array($parts)||($parts['scheme']??'')!=='https'||empty($parts['host'])||isset($parts['user'])||isset($parts['pass'])||isset($parts['query'])||isset($parts['fragment'])||filter_var($base,FILTER_VALIDATE_URL)===false)return null;
    }else{
        $host=(string)($_SERVER['SERVER_NAME']??'');
        if(!preg_match('/^(?:[a-zA-Z0-9](?:[a-zA-Z0-9.-]*[a-zA-Z0-9])?|\[[0-9a-fA-F:]+\])$/D',$host))return null;
        $dev=PHP_SAPI==='cli-server'&&getenv('STORY_ALLOW_HTTP_DEV')==='1'&&in_array($host,['127.0.0.1','localhost','[::1]'],true);
        $port=(int)($_SERVER['SERVER_PORT']??443);
        $dir=str_replace('\\','/',dirname((string)($_SERVER['SCRIPT_NAME']??'/index.php')));
        if(!preg_match('~^/[a-zA-Z0-9_./%-]*$~D',$dir))return null;
        $base=($dev?'http':'https').'://'.$host.(($dev&&$port!==80)||(!$dev&&$port!==443&&$port>0&&$port!==80)?':'.$port:'').rtrim($dir,'/');
    }
    return rtrim($base,'/').'/'.ltrim($path,'/');
}


// Public legal information is deliberately separate from credentials.
function legal_fields(): array {
    return [
        'STORY_LEGAL_NAME'=>['Name / Firma der verantwortlichen Person',255,true],
        'STORY_LEGAL_ADDRESS'=>['Ladungsfähige Anschrift (Straße, Hausnummer, PLZ, Ort, Land)',1000,true],
        'STORY_LEGAL_EMAIL'=>['Kontakt-E-Mail',254,true],
        'STORY_LEGAL_PHONE'=>['Telefon / weiterer direkter Kontakt',120,false],
        'STORY_LEGAL_EXTRA'=>['Weitere Anbieterangaben (Vertretung, Register, Steuer-ID falls zutreffend, Medienverantwortung, Streitbeilegung)',4000,false],
        'STORY_LEGAL_HOST'=>['Hostingunternehmen, Sitz / Datenstandort',1500,true],
        'STORY_LEGAL_RETENTION'=>['Tatsächliche Aufbewahrung von Serverlogs, Sitzungen, Geschichten, Audio, Backups und Kontaktanfragen',4000,true],
        'STORY_LEGAL_TRANSFERS'=>['Vertragliche Rolle, Empfänger und Drittlandgarantien der verwendeten externen Dienste (auch Datenverwendung / Training)',4000,true],
        'STORY_LEGAL_AUTHORITY'=>['Zuständige Datenschutzaufsicht mit Kontakt',1000,true],
        'STORY_LEGAL_DPO'=>['Datenschutzbeauftragte Person (nur falls benannt)',1000,false],
    ];
}
function legal_value(string $name): string {
    if(!isset(legal_fields()[$name]))return '';
    try{return trim(service_setting($name));}catch(Throwable $e){return '';}
}
function legal_ready(): bool {
    foreach(legal_fields() as $key=>[$label,$limit,$required])if($required&&legal_value($key)==='')return false;
    return filter_var(legal_value('STORY_LEGAL_EMAIL'),FILTER_VALIDATE_EMAIL)!==false;
}
function legal_contact(): void {
    $name=legal_value('STORY_LEGAL_NAME');$address=legal_value('STORY_LEGAL_ADDRESS');$email=legal_value('STORY_LEGAL_EMAIL');$phone=legal_value('STORY_LEGAL_PHONE');
    if($name!=='')echo '<strong>'.escape($name).'</strong><br>';
    if($address!=='')echo nl2br(escape($address)).'<br>';
    if(filter_var($email,FILTER_VALIDATE_EMAIL))echo '<a href="mailto:'.escape($email).'">'.escape($email).'</a><br>';
    if($phone!=='')echo escape($phone);
}

function eleven_check_status(): ?array {
    if(!(($GLOBALS['conn']??null) instanceof mysqli))return null;
    [$key,$voice,$model]=eleven_config();
    $row=$GLOBALS['conn']->execute_query("SELECT value FROM service_settings WHERE name='ELEVEN_LAST_CHECK'")->fetch_assoc();
    $check=json_decode($row['value']??'',true);
    if(!is_array($check)||($check['fingerprint']??null)!==eleven_profile_key($key,$voice,$model))return null;
    return $check;
}

require_once __DIR__.'/game_modes.php';
require_once __DIR__.'/exports.php';

require_once __DIR__.'/rounds.php';
