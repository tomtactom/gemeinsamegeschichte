<?php
declare(strict_types=1);

// Environment variables or an explicitly configured PHP file outside the webroot.
function connect_database(): mysqli {
    $config = [];
    $path = getenv('STORY_CONFIG_FILE');
    if ($path !== false && $path !== '') {
        $real = realpath($path);
        $root = realpath(dirname(__DIR__));
        if ($real === false || $root === false || str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Invalid external configuration path');
        }
        $config = require $real;
        if (!is_array($config)) {
            throw new RuntimeException('Invalid configuration');
        }
    }
    $read = static function(string $name, string $default = '') use ($config): string {
        $value = getenv($name);
        return $value !== false ? $value : (string)($config[$name] ?? $default);
    };
    $user = $read('STORY_DB_USER');
    $name = $read('STORY_DB_NAME');
    if ($user === '' || $name === '') {
        throw new RuntimeException('Database not configured');
    }
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new mysqli($read('STORY_DB_HOST', 'localhost'), $user, $read('STORY_DB_PASSWORD'), $name, (int)$read('STORY_DB_PORT', '3306'));
    $db->set_charset('utf8mb4');
    return $db;
}
