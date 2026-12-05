<?php
declare(strict_types=1);
define('STORY_SETUP_MODE', true);
require_once __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/setup_helpers.php';

$error = '';
$external = setup_external_environment();
$dir = setup_directory();
$runtime = PHP_VERSION_ID >= 80200 && extension_loaded('mysqli') && extension_loaded('mbstring') && method_exists('mysqli', 'execute_query');
$configured = false;
$configError = false;
try {
    $existing = database_config();
    $configured = $existing !== [];
    unset($existing);
} catch (Throwable $e) {
    $configError = true;
}
$installed = $configured || $configError || $external;
$fields = ['host'=>'localhost','port'=>'3306','name'=>'','user'=>''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = input('action');
    if ($installed || !$runtime || $dir === null || !is_writable($dir)) {
        fail(403, 'Die Einrichtung ist gesperrt oder die Voraussetzungen sind nicht erfüllt.');
    }
    if ($action === 'install') {
        foreach ($fields as $key => $default) {
            $fields[$key] = trim(input($key));
        }
        $password = input('password');
        $pixabay = trim(input('pixabay'));
        $port = filter_var($fields['port'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>65535]]);
        if (!in_array($fields['host'], ['localhost', '127.0.0.1', '::1'], true) || $port !== 3306
            || $fields['name'] === '' || strlen($fields['name']) > 64 || $fields['user'] === '' || strlen($fields['user']) > 128
            || strlen($password) > 1024 || strlen($pixabay) > 256 || input('backup') !== '1') {
            $error = 'Prüfe die Datenbankangaben und bestätige den Hinweis zur Datensicherung.';
        } else {
            $config = [
                'STORY_DB_HOST'=>$fields['host'], 'STORY_DB_PORT'=>(string)$port,
                'STORY_DB_NAME'=>$fields['name'], 'STORY_DB_USER'=>$fields['user'],
                'STORY_DB_PASSWORD'=>$password, 'STORY_PIXABAY_KEY'=>$pixabay,
            ];
            try {
                setup_save_config($dir, $config);
                unset($_SESSION['setup_verified_until'], $_SESSION['setup_challenge'], $_SESSION['grants']);
                session_regenerate_id(true);
                $_SESSION['csrf'] = bin2hex(random_bytes(32));
                redirect('setup.php?done=1', 'Installation erfolgreich. Die Datenbank ist verbunden und die Anwendung eingerichtet.');
            } catch (StartupException $e) {
                $error = $e->getMessage() . ' (' . $e->diagnostic . ')';
            } catch (Throwable $e) {
                error_log('Setup error: ' . get_class($e) . ' code=' . $e->getCode());
                $error = 'Die Installation konnte nicht abgeschlossen werden. Prüfe die Datenbank- und Dateirechte.';
            } finally {
                unset($password, $pixabay, $config);
            }
        }
    } else {
        fail(400, 'Unbekannte Aktion.');
    }
}

page_start('Einrichtungsassistent');
?>
<div class="setup-shell">
<h1>Gemeinsame Geschichte einrichten</h1>
<p>Der Assistent verbindet die Website mit deiner Datenbank und richtet die Tabellen automatisch ein.</p>
<?php error_notice($error); ?>
<section class="panel">
<h2>1. Server überprüfen</h2>
<ul class="setup-checks">
<li>PHP <?= escape(PHP_VERSION) ?> · <?= PHP_VERSION_ID >= 80200 ? 'Bereit' : 'PHP 8.2 oder neuer auswählen' ?></li>
<li>MySQLi (mysqlnd) · <?= extension_loaded('mysqli') && method_exists('mysqli','execute_query') ? 'Bereit' : 'In Plesk aktivieren' ?></li>
<li>mbstring · <?= extension_loaded('mbstring') ? 'Bereit' : 'In Plesk aktivieren' ?></li>
<li>Privater Ordner · <?= $dir !== null && is_writable($dir) ? 'Beschreibbar' : 'Noch nicht verfügbar oder nicht beschreibbar' ?></li>
</ul>
<?php if ($dir === null || !is_writable($dir)): ?>
<p>Öffne in Plesk <strong>Dateien</strong>. Lege neben dem Website-Verzeichnis (meist <code>httpdocs</code>) einen Ordner namens <code>private</code> an. Er liegt außerhalb aller öffentlich erreichbaren Webverzeichnisse. Gib dem PHP-Prozess Schreibrechte auf diesen Ordner. Wenn Plesk den Zugriff über open_basedir verhindert, passe die Einstellung in Plesk an. Lade anschließend diese Seite neu.</p>
<?php endif; ?>
</section>
<?php if ($external): ?>
<section class="panel"><h2>Serverkonfiguration aktiv</h2><p>Diese Installation verwendet externe Server-Einstellungen. Der Assistent überschreibt sie nicht. Für die Einrichtung über dieses Formular entferne zunächst die betreffenden STORY_DB- bzw. STORY_CONFIG_FILE-Einstellungen in Plesk.</p><a class="button" href="index.php">Zur Website</a></section>
<?php elseif ($installed): ?>
<section class="panel"><h2><?= $configError ? 'Konfiguration überprüfen' : 'Bereits eingerichtet' ?></h2>
<p>Die Einrichtung ist abgeschlossen und gegen erneute Installation gesperrt.</p>
<p><a class="button" href="index.php">Website öffnen</a></p>
<p class="hint">Bei geänderten Zugangsdaten kann die Konfiguration im privaten Serverordner aktualisiert werden.</p>
</section>
<?php elseif ($runtime && $dir !== null && is_writable($dir)): ?>
<p class="notice" role="status">Die Erstinstallation ist öffentlich erreichbar, bis sie abgeschlossen ist. Richte die Website direkt nach der Bereitstellung ein.</p>
<form class="panel" action="setup.php" method="post">
<h2>2. Datenbank verbinden</h2>
<p>Öffne in Plesk den Bereich <strong>Datenbanken</strong>. Wähle die bisherige Datenbank aus, um vorhandene Geschichten zu erhalten. Für eine neue Installation lege dort über „Datenbank hinzufügen“ eine Datenbank und einen Datenbankbenutzer an.</p>
<?php csrf_field(); ?>
<input type="hidden" name="action" value="install">
<label for="host">Datenbankserver</label><select id="host" name="host"><?php foreach (['localhost','127.0.0.1','::1'] as $host): ?><option value="<?= escape($host) ?>" <?= $fields['host'] === $host ? 'selected' : '' ?>><?= escape($host) ?></option><?php endforeach; ?></select>
<p class="hint">Für die Browserinstallation stehen lokale Datenbankserver zur Verfügung. Externe Datenbanken können über die Serverkonfiguration eingebunden werden.</p>
<label for="port">Port</label><input id="port" name="port" type="number" min="3306" max="3306" value="3306" readonly required>
<label for="name">Datenbankname</label><input id="name" name="name" value="<?= escape($fields['name']) ?>" required maxlength="64">
<label for="user">Datenbankbenutzer</label><input id="user" name="user" value="<?= escape($fields['user']) ?>" required maxlength="128" autocomplete="off">
<label for="password">Datenbankpasswort</label><input id="password" name="password" type="password" maxlength="1024" autocomplete="off">
<details><summary>Optionale Hintergrundbilder (Pixabay)</summary><p class="hint">Nur öffentliche abgeschlossene Geschichten können für eine Stichwortsuche verwendet werden. Ohne Schlüssel bleibt das lokale Design aktiv.</p><label for="pixabay">Pixabay-API-Schlüssel</label><input id="pixabay" name="pixabay" type="password" maxlength="256" autocomplete="off"></details>
<label class="check"><input type="checkbox" name="backup" value="1" required> Ich verwende eine neue Datenbank oder habe eine Sicherung meiner vorhandenen Datenbank erstellt. Vorhandene Geschichten werden nicht absichtlich gelöscht.</label>
<button type="submit">Verbindung prüfen und installieren</button>
<p class="hint">Die Zugangsdaten werden ausschließlich im privaten Serverordner gespeichert, nicht in Git und nicht im Browser.</p>
</form>
<?php endif; ?>
</div>
<?php page_end(); ?>
