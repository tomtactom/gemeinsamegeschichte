<?php
declare(strict_types=1);

// Browser-only first installation: anyone with access before installation can claim it.
// Restrict connections to local MySQL and never overwrite an existing configuration.
function setup_external_environment(): bool {
    foreach (['STORY_CONFIG_FILE','STORY_DB_HOST','STORY_DB_PORT','STORY_DB_USER','STORY_DB_NAME','STORY_DB_PASSWORD'] as $name) {
        $value = getenv($name);
        if ($value !== false && $value !== '') {
            return true;
        }
    }
    return false;
}

function setup_directory(): ?string {
    $candidate = dirname(__DIR__, 2) . '/private';
    $root = realpath(dirname(__DIR__));
    $documentRoot = !empty($_SERVER['DOCUMENT_ROOT']) ? realpath($_SERVER['DOCUMENT_ROOT']) : $root;
    if ($root !== false && $documentRoot !== false && !file_exists($candidate) && !is_link($candidate)) {
        $parent = realpath(dirname($candidate));
        if ($parent !== false && $parent !== $documentRoot && !str_starts_with($parent, $documentRoot . DIRECTORY_SEPARATOR)) {
            @mkdir($candidate, 0700);
        }
    }
    $dir = @realpath($candidate);
    if ($dir === false || $root === false || $documentRoot === false || !is_dir($dir) || is_link($candidate)) {
        return null;
    }
    foreach ([$root, $documentRoot] as $protected) {
        if ($dir === $protected || str_starts_with($dir, $protected . DIRECTORY_SEPARATOR)) {
            return null;
        }
    }
    return $dir;
}

function setup_save_config(string $dir, array $config): void {
    $target = $dir . DIRECTORY_SEPARATOR . 'gemeinsamegeschichte.php';
    $lockPath = $dir . DIRECTORY_SEPARATOR . '.gemeinsamegeschichte-setup.lock';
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
        $temp = @tempnam($dir, '.geschichte-');
        if ($temp === false || dirname($temp) !== $dir || !@chmod($temp, 0600)) {
            throw new StartupException('SETUP-STORAGE', 'Die geschützte Konfigurationsdatei konnte nicht erstellt werden.');
        }
        $data = "<?php\nreturn " . var_export($config, true) . ";\n";
        if (@file_put_contents($temp, $data, LOCK_EX) !== strlen($data) || !@rename($temp, $target)) {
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
