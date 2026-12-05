<?php
declare(strict_types=1);

// Browser-only first installation: anyone with access before installation can claim it.
// Accept literal IP addresses and localhost on the MySQL port only; never overwrite existing configuration.
function setup_valid_host(string $host): bool {
    return strtolower($host) === 'localhost' || filter_var($host, FILTER_VALIDATE_IP) !== false;
}

function setup_external_environment(): bool {
    foreach (['STORY_CONFIG_FILE','STORY_DB_HOST','STORY_DB_PORT','STORY_DB_USER','STORY_DB_NAME','STORY_DB_PASSWORD'] as $name) {
        $value = getenv($name);
        if ($value !== false && $value !== '') {
            return true;
        }
    }
    return false;
}

function setup_private_directory(): ?string {
    $candidate = dirname(__DIR__, 2) . '/private';
    $root = realpath(dirname(__DIR__));
    $documentRoot = !empty($_SERVER['DOCUMENT_ROOT']) ? realpath($_SERVER['DOCUMENT_ROOT']) : $root;
    if ($root !== false && $documentRoot !== false && !@file_exists($candidate) && !@is_link($candidate)) {
        $parent = @realpath(dirname($candidate));
        if ($parent !== false && $parent !== $documentRoot && !str_starts_with($parent, $documentRoot . DIRECTORY_SEPARATOR)) {
            @mkdir($candidate, 0700);
        }
    }
    $dir = @realpath($candidate);
    if ($dir === false || $root === false || $documentRoot === false || !is_dir($dir) || @is_link($candidate)) {
        return null;
    }
    foreach ([$root, $documentRoot] as $protected) {
        if ($dir === $protected || str_starts_with($dir, $protected . DIRECTORY_SEPARATOR)) {
            return null;
        }
    }
    return $dir;
}

function setup_directory(): ?string {
    $private = setup_private_directory();
    if ($private !== null && is_writable($private)) {
        return $private;
    }
    // Plesk open_basedir may forbid access outside httpdocs. The fixed fallback
    // is executable PHP, guarded against direct requests and denied by Apache.
    $local = realpath(__DIR__);
    if ($local !== false && !is_link(__DIR__) && is_writable($local)) {
        return $local;
    }
    return null;
}

function setup_save_config(string $dir, array $config): void {
    // All installations use the same lock when inc is writable, even if the
    // preferred private directory becomes available during another request.
    $local = realpath(__DIR__);
    $target = $dir . DIRECTORY_SEPARATOR . ($dir === $local ? 'database.local.php' : 'gemeinsamegeschichte.php');
    $lockDir = $local !== false && is_writable($local) ? $local : $dir;
    $lockPath = $lockDir . DIRECTORY_SEPARATOR . '.gemeinsamegeschichte-setup.lock';
    if (is_link($lockPath) || is_link($target)) {
        throw new StartupException('SETUP-STORAGE', 'Die Konfigurationsdatei oder Sperrdatei ist eine symbolische Verknüpfung.');
    }
    $lock = @fopen($lockPath, 'c');
    if ($lock === false) {
        throw new StartupException('SETUP-STORAGE', 'Der private Ordner ist nicht beschreibbar.');
    }
    @chmod($lockPath, 0600);
    $temp = null;
    try {
        if (!flock($lock, LOCK_EX)) {
            throw new StartupException('SETUP-STORAGE', 'Die Einrichtung konnte nicht gesperrt werden.');
        }
        clearstatcache(true, $target);
        if (file_exists($target) || is_link($target) || setup_external_environment() || database_config() !== []) {
            throw new StartupException('SETUP-LOCKED', 'Die Anwendung wurde bereits eingerichtet.');
        }
        // Hold the deployment lock through connection, migration and publication.
        $connection = connect_database($config);
        try {
            ensure_schema($connection);
        } finally {
            $connection->close();
        }
        // Keep even temporary credential files PHP executable. Never create
        // a raw .tmp or .bak containing credentials in the public directory.
        $temp = $dir . DIRECTORY_SEPARATOR . '.geschichte-' . bin2hex(random_bytes(16)) . '.local.php';
        $handle = @fopen($temp, 'xb');
        if ($handle === false) {
            throw new StartupException('SETUP-STORAGE', 'Die geschützte Konfigurationsdatei konnte nicht erstellt werden.');
        }
        try {
            if (!@chmod($temp, 0600)) {
                throw new StartupException('SETUP-STORAGE', 'Die Dateirechte konnten nicht abgesichert werden.');
            }
            $data = "<?php\nif (realpath(\$_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }\nreturn " . var_export($config, true) . ";\n";
            if (fwrite($handle, $data) !== strlen($data) || !fflush($handle)) {
                throw new StartupException('SETUP-STORAGE', 'Die Konfigurationsdatei konnte nicht vollständig gespeichert werden.');
            }
        } finally {
            fclose($handle);
        }
        if (!@rename($temp, $target)) {
            throw new StartupException('SETUP-STORAGE', 'Die Konfiguration konnte nicht gespeichert werden. Die bisherige Datei bleibt unverändert.');
        }
        $temp = null;
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($target, true);
        }
    } finally {
        if (is_string($temp) && is_file($temp)) {
            @unlink($temp);
        }
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
