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
    return !(bool)$story['is_private'] || authorized($story, 'participation') || authorized($story, 'admin');
}

function can_write(array $story): bool {
    return authorized($story, 'participation') || authorized($story, 'admin');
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
        'ongoing' => 'Laufend', 'completed' => 'Abgeschlossen', 'locked' => 'Gesperrt', default => 'Unbekannt',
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
    $key = getenv('STORY_PIXABAY_KEY');
    if (!$key) {
        $key = database_config()['STORY_PIXABAY_KEY'] ?? '';
    }
    if (!$key || !function_exists('curl_init')) {
        return;
    }
    try {
        $story = find_story($db, $id);
        if ($story['is_private'] || $story['status'] !== 'completed') {
            return;
        }
        $result = $db->execute_query('SELECT sentence FROM sentences WHERE story_id = ? ORDER BY id DESC LIMIT 100', [$id]);
        $words = [];
        while ($row = $result->fetch_assoc()) {
            preg_match_all('/\p{L}{5,40}/u', mb_strtolower($row['sentence'], 'UTF-8'), $matches);
            foreach ($matches[0] as $word) {
                if (!in_array($word, ['einen','einem','einer','diese','dieser','hatte','waren','wurde','konnte','haben','werden','nicht','seine','ihren','ihrem','durch','immer','etwas'], true)) {
                    $words[$word] = ($words[$word] ?? 0) + 1;
                }
            }
        }
        arsort($words);
        foreach (array_slice(array_keys($words), 0, 3) as $word) {
            $url = 'https://pixabay.com/api/?' . http_build_query(['key'=>$key, 'q'=>$word, 'image_type'=>'photo', 'per_page'=>3, 'safesearch'=>'true']);
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_CONNECTTIMEOUT=>2, CURLOPT_TIMEOUT=>3, CURLOPT_FOLLOWLOCATION=>false, CURLOPT_PROTOCOLS_STR=>'https']);
            $response = curl_exec($ch);
            $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            unset($ch);
            if (!is_string($response) || $status !== 200 || strlen($response) > 1000000) {
                continue;
            }
            $data = json_decode($response, true);
            $image = safe_image_url($data['hits'][0]['largeImageURL'] ?? null);
            if ($image !== null) {
                $db->execute_query("UPDATE stories SET background_image_url = ? WHERE id = ? AND is_private = 0 AND status = 'completed'", [$image, $id]);
                return;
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
    if (mb_strlen($text, 'UTF-8') > 300 ||
        !preg_match('/^(.+?)[.!?…]+["»”’)\x27\]]*$/u', $text, $match) ||
        !preg_match('/[\p{L}\p{N}]/u', $match[1])) {
        return null;
    }
    $body = preg_replace('/(?<=\d)\.(?=\d)|\b(?:Dr|Prof|bzw|ca|usw|z|B|d|h|u|a)\.(?=\s|$)/u', '', $match[1]);
    return $body !== null && !preg_match('/[.!?…]/u', $body) ? $text : null;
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
    $waiting = $write && $story['last_writer'] === writer_key();
    return [
        'read' => $read,
        'title' => $read ? $story['title'] : null,
        'status' => $read ? $story['status'] : null,
        'version' => $read ? (int)($story['last_id'] ?? 0) : null,
        'last' => $read && $story['status'] !== 'completed' ? ($story['last_sentence'] ?? null) : null,
        'waiting' => $waiting && $story['status'] === 'ongoing',
        'canSubmit' => $write && !$waiting && $story['status'] === 'ongoing',
    ];
}
