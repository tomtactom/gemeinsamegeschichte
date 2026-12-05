<?php
declare(strict_types=1);
define('STORY_SETUP_MODE', true);
require_once __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/setup_helpers.php';

$error = '';
$repair = isset($_GET['repair']) && $_GET['repair'] === '1';
$external = setup_external_environment();
$dir = setup_directory();
$runtime = PHP_VERSION_ID >= 80200 && extension_loaded('mysqli') && extension_loaded('mbstring') && method_exists('mysqli', 'execute_query');
$configured = false;
$configError = false;
try {
    $existing = database_config();
    $configured = !empty($existing['STORY_DB_USER']) && !empty($existing['STORY_DB_NAME']);
    unset($existing);
} catch (Throwable $e) {
    $configError = true;
}
$installed = $configured || $configError || $external;
$verified = setup_authorized();
$fields = ['host'=>'localhost','port'=>'3306','name'=>'','user'=>''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = input('action');
    if ($action === 'cancel') {
        unset($_SESSION['setup_verified_until'], $_SESSION['setup_challenge']);
        redirect('setup.php');
    }
    if ($external || !$runtime || $dir === null || !is_writable($dir) || ($installed && !$repair)) {
        fail(403, 'Die Einrichtung ist gesperrt oder die Voraussetzungen sind nicht erfüllt.');
    }
    if ($action === 'verify') {
        try {
            if (setup_verify($dir, setup_challenge())) {
                redirect('setup.php' . ($repair ? '?repair=1' : ''));
            }
            $error = 'Bestätigungsdatei nicht gefunden oder Inhalt stimmt nicht überein. Prüfe Namen und Ordner.';
        } catch (StartupException $e) {
            $error = $e->getMessage();
        }
    } elseif ($action === 'install') {
        if (!$verified) {
            fail(403, 'Bestätige zunächst den Zugriff auf den privaten Serverordner.');
        }
        foreach ($fields as $key => $default) {
            $fields[$key] = trim(input($key));
        }
        $password = input('password');
        $pixabay = trim(input('pixabay'));
        $port = filter_var($fields['port'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>65535]]);
        if (!preg_match('/\A[a-zA-Z0-9._:-]{1,253}\z/D', $fields['host']) || $port === false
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
                $connection = connect_database($config);
                ensure_schema($connection);
                $connection->close();
                setup_save_config($dir, $config, $repair);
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
<?php elseif ($installed && !$repair): ?>
<section class="panel"><h2><?= $configError ? 'Konfiguration überprüfen' : 'Bereits eingerichtet' ?></h2>
<p>Die Einrichtung ist gesperrt. Zur Änderung der Datenbankverbindung ist eine erneute Bestätigung des Serverzugriffs erforderlich.</p>
<p><a class="button" href="index.php">Website öffnen</a></p>
<a href="setup.php?repair=1">Datenbankverbindung reparieren</a>
</section>
<?php elseif ($runtime && $dir !== null && is_writable($dir)): ?>
<?php if (!$verified): $challenge = setup_challenge(); ?>
<section class="panel">
<h2>2. Serverzugriff bestätigen</h2>
<p>Damit niemand Fremdes die Installation übernehmen kann, erstelle mit dem Plesk-Dateimanager im privaten Ordner eine Textdatei. Dafür sind keine Programmierkenntnisse erforderlich.</p>
<ol>
<li>Öffne Plesk → Dateien → <code>private</code>.</li>
<li>Erstelle eine neue Datei mit diesem Namen:<p><code class="setup-code"><?= escape(setup_proof_name($challenge)) ?></code></p></li>
<li>Füge diesen einmaligen Bestätigungscode als einzigen Inhalt ein und speichere die Datei:<p><code class="setup-code"><?= escape($challenge['code']) ?></code></p></li>
<li>Kehre hierher zurück und klicke auf „Serverzugriff bestätigen“.</li>
</ol>
<p class="hint">Der Code ist 20 Minuten gültig. Die Datei wird nach erfolgreicher Bestätigung automatisch entfernt.</p>
<form action="setup.php<?= $repair ? '?repair=1' : '' ?>" method="post">
<?php csrf_field(); ?><button type="submit" name="action" value="verify">Serverzugriff bestätigen</button>
</form>
</section>
<?php else: ?>
<section class="panel">
<h2>2. Serverzugriff bestätigt</h2>
<p>Dein Zugriff wurde erfolgreich überprüft.</p>
</section>
<form class="panel" action="setup.php<?= $repair ? '?repair=1' : '' ?>" method="post">
<h2>3. Datenbank verbinden</h2>
<p>Öffne in Plesk den Bereich <strong>Datenbanken</strong>. Wähle die bisherige Datenbank aus, um vorhandene Geschichten zu erhalten. Für eine neue Installation lege dort über „Datenbank hinzufügen“ eine Datenbank und einen Datenbankbenutzer an.</p>
<?php csrf_field(); ?>
<input type="hidden" name="action" value="install">
<label for="host">Datenbankserver</label><input id="host" name="host" value="<?= escape($fields['host']) ?>" required maxlength="253">
<p class="hint">Auf vielen Plesk-Servern ist das localhost. Verwende den in Plesk angezeigten Datenbankserver.</p>
<label for="port">Port</label><input id="port" name="port" type="number" min="1" max="65535" value="<?= escape($fields['port']) ?>" required>
<label for="name">Datenbankname</label><input id="name" name="name" value="<?= escape($fields['name']) ?>" required maxlength="64">
<label for="user">Datenbankbenutzer</label><input id="user" name="user" value="<?= escape($fields['user']) ?>" required maxlength="128" autocomplete="off">
<label for="password">Datenbankpasswort</label><input id="password" name="password" type="password" maxlength="1024" autocomplete="off">
<details><summary>Optionale Hintergrundbilder (Pixabay)</summary><p class="hint">Nur öffentliche abgeschlossene Geschichten können für eine Stichwortsuche verwendet werden. Ohne Schlüssel bleibt das lokale Design aktiv.</p><label for="pixabay">Pixabay-API-Schlüssel</label><input id="pixabay" name="pixabay" type="password" maxlength="256" autocomplete="off"></details>
<label class="check"><input type="checkbox" name="backup" value="1" required> Ich verwende eine neue Datenbank oder habe eine Sicherung meiner vorhandenen Datenbank erstellt. Vorhandene Geschichten werden nicht absichtlich gelöscht.</label>
<button type="submit">Verbindung prüfen und installieren</button>
<p class="hint">Die Zugangsdaten werden ausschließlich im privaten Serverordner gespeichert, nicht in Git und nicht im Browser.</p>
</form>
<form method="post" action="setup.php"><?php csrf_field(); ?><button type="submit" name="action" value="cancel">Einrichtung abbrechen</button></form>
<?php endif; endif; ?>
</div>
<?php page_end(); ?>
