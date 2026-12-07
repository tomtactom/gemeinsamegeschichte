<?php
declare(strict_types=1);
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/schema.php';

ini_set('display_errors', '0');
ini_set('log_errors', '1');
set_exception_handler(static function(Throwable $e): void {
    if ($e instanceof StartupException) {
        $cause = $e->getPrevious();
        error_log('Geschichtenplattform startup: ' . $e->diagnostic . ($cause ? ' [' . get_class($cause) . ':' . $cause->getCode() . ']' : ''));
        if (!headers_sent()) {
            if ($e->diagnostic === 'DB-CONFIG' && !defined('STORY_SETUP_MODE') && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
                header('Location: setup.php', true, 303);
                exit;
            }
            http_response_code(503);
            echo '<!doctype html><html lang="de"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Einrichtung</title><link rel="stylesheet" href="css/styles.css"><main><h1>Die Anwendung ist derzeit nicht verfügbar</h1><p>' . escape($e->getMessage()) . ' (Fehlercode: ' . escape($e->diagnostic) . ')</p><p><a href="setup.php">Einrichtungsassistent öffnen</a></p></main></html>';
            exit;
        }
    }
    error_log('Geschichtenplattform: ' . get_class($e) . ' code=' . $e->getCode() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
    if (!headers_sent()) {
        fail(500, 'Ein interner Fehler ist aufgetreten. (Fehlercode: APP-500)');
    }
    exit;
});
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; media-src 'self' blob:; img-src 'self' https://cdn.pixabay.com https://pixabay.com; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
$https = isset($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off' && $_SERVER['HTTPS'] !== '';
$local = PHP_SAPI === 'cli-server' && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true) && getenv('STORY_ALLOW_HTTP_DEV') === '1';
if (!$https && !$local) {
    fail(403, 'Diese Anwendung benötigt HTTPS.');
}
if ($https) {
    header('Strict-Transport-Security: max-age=31536000');
}
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'POST', 'HEAD'], true)) {
    header('Allow: GET, POST, HEAD');
    fail(405, 'Diese Anfragemethode ist nicht verfügbar.');
}
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.use_trans_sid', '0');
ini_set('session.gc_maxlifetime', '604800');
session_name('gemeinsamegeschichte_session');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','domain'=>'','secure'=>!$local,'httponly'=>true,'samesite'=>'Lax']);
if (!session_start()) {
    fail(500, 'Sitzung konnte nicht gestartet werden.');
}
restore_player_identity();
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
}
if (!defined('STORY_SETUP_MODE')) {
    $conn = connect_database();
    ensure_schema($conn);
}
