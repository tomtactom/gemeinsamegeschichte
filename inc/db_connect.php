<?php
declare(strict_types=1);

final class StartupException extends RuntimeException {
    public function __construct(public readonly string $diagnostic, string $message, ?Throwable $previous = null) {
        parent::__construct($message, 0, $previous);
    }
}

function database_config(): array {
    $root = realpath(dirname(__DIR__));
    $documentRoot = !empty($_SERVER['DOCUMENT_ROOT']) ? realpath($_SERVER['DOCUMENT_ROOT']) : false;
    $explicit = getenv('STORY_CONFIG_FILE');
    $paths = $explicit !== false && $explicit !== '' ? [$explicit] : [
        dirname(__DIR__, 2) . '/private/gemeinsamegeschichte.php',
        dirname(__DIR__, 2) . '/gemeinsamegeschichte.config.php',
        __DIR__ . '/database.local.php',
    ];
    foreach ($paths as $path) {
        if (!@is_file($path)) {
            continue;
        }
        $real = realpath($path);
        $local = $explicit === false || $explicit === '';
        $local = $local && $path === __DIR__ . '/database.local.php' && !is_link($path)
            && $real === realpath(__DIR__) . DIRECTORY_SEPARATOR . 'database.local.php';
        if ($real === false || $root === false || (!$local && (str_starts_with($real, $root . DIRECTORY_SEPARATOR)
            || ($documentRoot !== false && str_starts_with($real, $documentRoot . DIRECTORY_SEPARATOR))))) {
            throw new StartupException('DB-CONFIG', 'Die Datenbankkonfiguration liegt nicht außerhalb des Webverzeichnisses.');
        }
        if (!is_readable($real)) {
            throw new StartupException('DB-CONFIG', 'Die Datenbankkonfiguration ist nicht lesbar.');
        }
        $config = (static function(string $file): mixed {
            return require $file;
        })($real);
        if (!is_array($config)) {
            throw new StartupException('DB-CONFIG', 'Die Datenbankkonfiguration hat ein ungültiges Format.');
        }
        return $config;
    }
    if ($explicit !== false && $explicit !== '') {
        throw new StartupException('DB-CONFIG', 'Die konfigurierte Datenbankdatei wurde nicht gefunden.');
    }
    return [];
}

function connect_database(?array $provided = null): mysqli {
    if (PHP_VERSION_ID < 80200 || !extension_loaded('mysqli') || !extension_loaded('mbstring') || !method_exists('mysqli', 'execute_query')) {
        throw new StartupException('PHP-RUNTIME', 'Die PHP-Umgebung benötigt mindestens PHP 8.2 mit mysqli (mysqlnd) und mbstring.');
    }
    $config = $provided ?? database_config();
    $read = static function(string $name, string $default = '') use ($config, $provided): string {
        $value = $provided === null ? getenv($name) : false;
        return $value !== false && $value !== '' ? $value : (string)($config[$name] ?? $default);
    };
    $user = $read('STORY_DB_USER');
    $name = $read('STORY_DB_NAME');
    if ($user === '' || $name === '') {
        throw new StartupException('DB-CONFIG', 'Die Datenbankverbindung ist noch nicht konfiguriert. Öffne den Einrichtungsassistenten.');
    }
    $port = filter_var($read('STORY_DB_PORT', '3306'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>65535]]);
    if ($port === false) {
        throw new StartupException('DB-CONFIG', 'Der konfigurierte Datenbankport ist ungültig.');
    }
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    try {
        $db = mysqli_init();
        $db->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
        $db->real_connect($read('STORY_DB_HOST', 'localhost'), $user, $read('STORY_DB_PASSWORD'), $name, $port);
        $db->set_charset('utf8mb4');
        return $db;
    } catch (mysqli_sql_exception $e) {
        throw new StartupException('DB-CONNECT', 'Die Datenbank ist nicht erreichbar oder die Zugangsdaten sind ungültig.', $e);
    }
}
