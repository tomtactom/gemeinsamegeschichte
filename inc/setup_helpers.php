<?php
declare(strict_types=1);

// The installation cannot be claimed by the first arbitrary web visitor.
// Proof of control of a private server directory is required before any DB connection.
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

function setup_challenge(): array {
    $challenge = $_SESSION['setup_challenge'] ?? null;
    if (!is_array($challenge) || $challenge['expires'] < time()) {
        $challenge = ['id'=>bin2hex(random_bytes(12)), 'code'=>bin2hex(random_bytes(24)), 'expires'=>time()+1200];
        $_SESSION['setup_challenge'] = $challenge;
    }
    return $challenge;
}

function setup_proof_name(array $challenge): string {
    return 'geschichte-setup-' . $challenge['id'] . '.txt';
}

function setup_authorized(): bool {
    return isset($_SESSION['setup_verified_until']) && $_SESSION['setup_verified_until'] >= time();
}

function setup_verify(string $dir, array $challenge): bool {
    $path = $dir . DIRECTORY_SEPARATOR . setup_proof_name($challenge);
    if (is_link($path) || !is_file($path) || !is_readable($path) || filesize($path) > 1024) {
        return false;
    }
    $content = @file_get_contents($path, false, null, 0, 1024);
    if (!is_string($content) || !hash_equals($challenge['code'], trim($content))) {
        return false;
    }
    // Consume this one-time proof. The unique filename also prevents replay.
    if (!@unlink($path)) {
        throw new StartupException('SETUP-PERMISSIONS', 'Die Bestätigungsdatei kann nicht entfernt werden. Prüfe die Schreibrechte des privaten Ordners.');
    }
    session_regenerate_id(true);
    unset($_SESSION['setup_challenge']);
    $_SESSION['setup_verified_until'] = time()+1200;
    return true;
}

function setup_save_config(string $dir, array $config, bool $repair): void {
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
        if ((!$repair && file_exists($target)) || is_link($target)) {
            throw new StartupException('SETUP-LOCKED', 'Die Anwendung wurde bereits eingerichtet. Öffne bei Bedarf die Reparatur.');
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
