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
    $entry = $_SESSION['grants'][$role][(int)$story['id']] ?? null;
    return is_array($entry) && $entry['expires'] >= time()
        && hash_equals($entry['proof'], hash('sha256', $story[$role . '_password_hash']));
}

function can_read(array $story): bool {
    return !(bool)$story['is_private'] || can_write($story);
}

function can_write(array $story): bool {
    return authorized($story, 'admin') || authorized($story, 'participation') || open_story_access($story);
}

// Fixed-window counters are shared across sessions, not stored in client cookies.
// REMOTE_ADDR is intentionally used rather than untrusted X-Forwarded-For.
function rate_limit(mysqli $db, string $scope, int $limit, int $seconds = 900): void {
    $bucket = hash('sha256', $scope . '|' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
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
        'ongoing' => 'Laufend', 'titles' => 'Titelrunde', 'completed' => 'Abgeschlossen', 'locked' => 'Gesperrt', default => 'Unbekannt',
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

function analyze_and_set_background(mysqli $db, int $id): void {
    $key = service_setting('STORY_PIXABAY_KEY');
    if (!$key || !function_exists('curl_init')) {
        return;
    }
    try {
        $story = find_story($db, $id);
        if ($story['is_private'] || !$story['use_pixabay'] || !story_revealed($story)) {
            return;
        }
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
        $queries = array_map(static fn($q)=>[$q,'de'],array_slice(array_keys($words),0,4));
        if ($themeQuery!=='') array_unshift($queries,[$themeQuery,'en']);
        $queries = array_slice($queries,0,4);
        $candidates=[];
        foreach ($queries as [$query,$lang]) {
            $cacheKey = hash('sha256','pixabay-photo-v2:' . hash('sha256',$key) . ':' . $lang . ':' . $query);
            $cached = $db->execute_query('SELECT response FROM pixabay_cache WHERE cache_key=? AND expires_at>?',[$cacheKey,time()])->fetch_assoc();
            if ($cached) { $response = $cached['response']; }
            else {
                $url = 'https://pixabay.com/api/?' . http_build_query(['key'=>$key, 'q'=>$query, 'lang'=>$lang, 'image_type'=>'photo', 'per_page'=>20, 'safesearch'=>'true','orientation'=>'horizontal']);
                $response = bounded_https_get($url,2000000,4);
                if ($response === null) continue;
                $decoded = json_decode($response,true);
                if (!is_array($decoded['hits'] ?? null)) continue;
                $db->execute_query('INSERT INTO pixabay_cache(cache_key,response,expires_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE response=VALUES(response),expires_at=VALUES(expires_at)',[$cacheKey,$response,time()+86400]);
                $db->execute_query('DELETE FROM pixabay_cache WHERE expires_at<? LIMIT 100',[time()]);
            }
            $data = json_decode($response, true);
            foreach (($data['hits'] ?? []) as $rank=>$hit) {
                $image = safe_image_url($hit['webformatURL'] ?? null) ?? safe_image_url($hit['largeImageURL'] ?? null);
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
                if ($matched>=1 || $queryMatch>=1 || ($lang==='en' && $rank<3)) {
                    $candidate=['url'=>$image,'source'=>safe_image_url($hit['pageURL'] ?? null),'score'=>$score];
                    if (!isset($candidates[$image]) || $score>$candidates[$image]['score']) $candidates[$image]=$candidate;
                }
            }
        }
        usort($candidates,static fn($a,$b)=>$b['score']<=>$a['score']);
        foreach(array_slice($candidates,0,3) as $candidate) {
            $bytes = bounded_https_get($candidate['url'], 2500000, 5);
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

function page_start(string $title): void {
    $flash = $_SESSION['flash'] ?? '';
    unset($_SESSION['flash']);
    ?>
<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= escape($title) ?> · Geschichtenplattform</title>
<link rel="stylesheet" href="css/styles.css">
<script src="js/main.js" defer></script>
</head>
<body>
<a class="skip-link" href="#main">Zum Inhalt</a>
<header class="site-header"><nav aria-label="Hauptnavigation"><a class="brand" href="index.php"><span class="brand-mark" aria-hidden="true">G.</span><span>Gemeinsame<br>Geschichte</span></a><div class="nav-actions"><a class="nav-link" href="index.php">Entdecken</a><a class="button" href="create_story.php">＋ Neue Geschichte</a></div></nav></header>
<main id="main" tabindex="-1">
<?php if ($flash !== ''): ?><p class="notice" role="status"><?= escape($flash) ?></p><?php endif;
}

function page_end(): void {
    echo '</main><footer><span>Ein Satz führt zum nächsten.</span> <a href="index.php">Zur Übersicht</a></footer></body></html>';
}

function error_notice(string $error): void {
    if ($error !== '') {
        echo '<p class="error" role="alert">' . escape($error) . '</p>';
    }
}


// Stable for this browser session, including login/logout session-ID rotation.
function writer_key(): string {
    $_SESSION['writer_key'] ??= bin2hex(random_bytes(32));
    return hash('sha256', $_SESSION['writer_key']);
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
    if (!preg_match('/^(.+)\.$/u', $outside, $match)) {
        // Standalone quoted statements ending in a period, e.g. „Hallo.“
        return $outside === 'Q' && preg_match('/\.[“”«»"‘]$/u', $text) ? $text : null;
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
function service_setting(string $name, string $default = ''): string {
    $env = getenv($name);
    if ($env !== false && $env !== '') return $env;
    if (($GLOBALS['conn'] ?? null) instanceof mysqli) {
        $row = $GLOBALS['conn']->execute_query('SELECT value FROM service_settings WHERE name=?',[$name])->fetch_assoc();
        if ($row !== null) return $row['value'];
    }
    return (string)(database_config()[$name] ?? $default);
}
function speech_enabled(): bool {
    return function_exists('curl_init') && service_setting('STORY_ELEVENLABS_KEY') !== '' &&
        preg_match('/^[a-zA-Z0-9_-]{1,80}$/D', service_setting('STORY_ELEVENLABS_VOICE', 'JBFqnCBsd6RMkjVDRZzb')) === 1;
}
function story_text_parts(mysqli $db, int $id): array {
    $rows = $db->execute_query('SELECT sentence FROM sentences WHERE story_id=? ORDER BY id', [$id]);
    $parts = []; $part = '';
    while ($row = $rows->fetch_assoc()) {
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
    $waiting = $write && !$local && $story['last_writer'] === writer_key();
    return [
        'read' => $read,
        'title' => $read ? $story['title'] : null,
        'status' => $read ? story_phase($story) : null,
        'version' => $read ? (int)($story['last_id'] ?? 0) : null,
        'last' => $read && $ready && $story['status'] !== 'completed' ? ($story['last_sentence'] ?? null) : null,
        'waiting' => $waiting && $story['status'] === 'ongoing',
        'size' => $read ? (int)$story['sentences_per_turn'] : null,
        'local' => $read && $local,
        'handoff' => $read && $local && !$ready && $story['status'] === 'ongoing',
        'canSubmit' => $write && $ready && !$waiting && $story['status'] === 'ongoing',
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
    return $ok !== false && curl_getinfo($ch,CURLINFO_RESPONSE_CODE)===200 ? $buffer : null;
}
function story_image_source(mysqli $db,int $id): ?array {
    return $db->execute_query('SELECT source_url FROM story_images WHERE story_id=?',[$id])->fetch_assoc() ?: null;
}


function no_participation_password(array $story): bool {
    return $story['participation_password_hash'] === '';
}
function open_story_access(array $story): bool {
    if (!no_participation_password($story)) return false;
    if (!$story['is_private']) return true;
    $key = $story['access_key'] ?? null;
    $proof = $_SESSION['open_story'][(int)$story['id']] ?? '';
    return is_string($key) && $key !== '' && is_string($proof) && hash_equals($key,$proof);
}
function accept_story_link(array $story): void {
    $provided = $_GET['key'] ?? null;
    if (no_participation_password($story) && $story['is_private'] && is_string($provided) &&
        is_string($story['access_key']) && hash_equals($story['access_key'],$provided)) {
        $_SESSION['open_story'][(int)$story['id']] = $provided;
    }
}
function share_story_url(array $story): string {
    $url = story_url((int)$story['id']);
    if ($story['is_private'] && no_participation_password($story) && can_write($story) && !empty($story['access_key'])) {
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
    return $story['status']==='completed' && !empty($story['title_pending']) ? 'titles' : $story['status'];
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
    if (!story_revealed($story) || $story['is_private'] || !can_write($story)) return false;
    return !no_participation_password($story) || authorized($story,'admin') || local_device_matches($story) || (!local_mode($story) && has_written($db,(int)$story['id']));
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
