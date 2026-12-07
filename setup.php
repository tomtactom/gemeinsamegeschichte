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
$serviceReady=false;
if ($installed && !$configError && $runtime) {
    try { $conn=connect_database(); ensure_schema($conn); $serviceReady=true; } catch(Throwable $e) { $serviceReady=false; }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = input('action');
    if ($installed && $serviceReady && in_array($action,['service_login','service_logout','service_save','test_eleven','test_pixabay','legal_save'],true)) {
        if ($action==='service_login') {
            rate_limit($conn,'site-setup-login',8);
            $secret=setup_secret();
            if ($secret==='' || !hash_equals($secret,input('setup_password'))) { http_response_code(403); $error='Setup-Zugang nicht korrekt.'; }
            else {
                session_regenerate_id(true);
                $_SESSION['setup_service_grant']=['expires'=>time()+1800,'proof'=>hash('sha256',$secret)];
                redirect('setup.php','Integrationen können jetzt verwaltet werden.');
            }
        } elseif ($action==='service_logout') {
            unset($_SESSION['setup_service_grant']);
            redirect('setup.php');
        } elseif ($action==='legal_save') {
            if(!setup_service_authorized())fail(403,'Setup-Anmeldung erforderlich.');
            $updates=[];
            foreach(legal_fields() as $name=>[$label,$limit,$required]){
                if(getenv($name)!==false&&getenv($name)!=='')continue;
                $value=trim(input($name));
                if(mb_strlen($value,'UTF-8')>$limit||($name==='STORY_LEGAL_EMAIL'&&$value!==''&&!filter_var($value,FILTER_VALIDATE_EMAIL)))fail(422,'Prüfe die Anbieterangaben und die E-Mail-Adresse.');
                $updates[$name]=$value;
            }
            $conn->begin_transaction();
            try{foreach($updates as $name=>$value)$conn->execute_query('INSERT INTO service_settings(name,value) VALUES (?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',[$name,$value]);$conn->commit();}
            catch(Throwable $e){$conn->rollback();throw $e;}
            redirect('setup.php','Rechtliche Angaben gespeichert. Prüfe Impressum und Datenschutz vor Veröffentlichung.');
        } elseif (in_array($action,['test_eleven','test_pixabay'],true)) {
            if (!setup_service_authorized()) fail(403,'Setup-Anmeldung erforderlich.');
            rate_limit($conn,'integration-test',10,3600);
            if ($action==='test_eleven') {
                rate_limit($conn,'speech-installation',100,86400,true);
                [$sample,$message,$profile]=eleven_audio('Hallo. Dies ist ein kurzer Test deiner ElevenLabs-Erzählstimme.');
                if ($sample===null) fail(502,$message??'Audio-Test fehlgeschlagen.');
                header('X-Narration-Model: '.$profile[1]);header('X-Narration-Voice: '.$profile[0]);header('Content-Type: audio/mpeg');echo $sample;exit;
            }
            $key=service_setting('STORY_PIXABAY_KEY');
            if ($key==='' || !function_exists('curl_init')) fail(503,'Pixabay-Schlüssel oder PHP-cURL fehlt.');
            $url='https://pixabay.com/api/?'.http_build_query(['key'=>$key,'q'=>'forest','image_type'=>'photo','per_page'=>3,'safesearch'=>'true']);
            $response=bounded_https_get($url,1000000,8);
            $data=$response===null?null:json_decode($response,true);
            if (empty($data['hits'])) fail(502,'Pixabay liefert keine Bilder. Schlüssel, Serververbindung und API-Kontingent prüfen.');
            header('Content-Type: text/plain; charset=UTF-8');echo 'Pixabay antwortet erfolgreich und liefert Bildtreffer.';exit;
        } else {
            if (!setup_service_authorized()) fail(403,'Setup-Anmeldung erforderlich.');
            $updates=[];
            foreach (['STORY_PIXABAY_KEY'=>'pixabay','STORY_ELEVENLABS_KEY'=>'elevenlabs','STORY_ELEVENLABS_VOICE'=>'elevenvoice','STORY_ELEVENLABS_MODEL'=>'elevenmodel'] as $name=>$field) {
                if (!eleven_setup_setting($name) && getenv($name)!==false && getenv($name)!=='') continue;
                $value=trim(input($field));
                if($field==='elevenlabs')$value=eleven_normalize_key($value);
                if (input('remove_'.$field)==='1' && in_array($field,['pixabay','elevenlabs'],true)) { $updates[$name]=''; continue; }
                if ($value==='') continue;
                if($field==='elevenlabs' && ($problem=eleven_key_problem($value,trim(input('elevenvoice'))))!==null)fail(422,$problem);
                if (($field==='elevenmodel' && !in_array($value,['eleven_multilingual_v2','eleven_flash_v2_5','eleven_turbo_v2_5'],true)) || strlen($value)>512 || preg_match('/[\r\n]/',$value) || ($field==='elevenvoice' && !preg_match('/^[a-zA-Z0-9_-]{1,80}$/D',$value))) { fail(422,'Ungültige API-Angabe.'); }
                $updates[$name]=$value;
            }
            $conn->begin_transaction();
            try {
                foreach($updates as $name=>$value) $conn->execute_query('INSERT INTO service_settings(name,value) VALUES (?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',[$name,$value]);
                $conn->commit();
            } catch(Throwable $e) { $conn->rollback(); throw $e; }
            if (isset($updates['STORY_PIXABAY_KEY'])) $conn->execute_query('UPDATE stories SET image_attempt_at=0 WHERE status=\'completed\'');
            if(input('verify_eleven')==='1'){
                rate_limit($conn,'integration-test',10,3600);
                rate_limit($conn,'speech-installation',100,86400,true);
                [$sample,$message,$profile]=eleven_audio('Hallo. Dies ist ein Test.');
                redirect('setup.php',$sample!==null?'API-Einstellungen gespeichert. ElevenLabs erfolgreich getestet: '.$profile[1].' / '.$profile[0]:('API-Einstellungen gespeichert. Test: '.($message??'Nicht erfolgreich.')));
            }
            redirect('setup.php','API-Einstellungen gespeichert. Die Datenbankkonfiguration bleibt unverändert.');
        }
    } elseif ($installed || !$runtime || $dir === null || !is_writable($dir)) {
        fail(403, 'Die Einrichtung ist gesperrt oder die Voraussetzungen sind nicht erfüllt.');
    }
    elseif ($action === 'install') {
        foreach ($fields as $key => $default) {
            $fields[$key] = trim(input($key));
        }
        $password = input('password');
        $pixabay = trim(input('pixabay'));
        $eleven = eleven_normalize_key(input('elevenlabs'));
        $voice = trim(input('elevenvoice')) ?: 'JBFqnCBsd6RMkjVDRZzb';
        $port = filter_var($fields['port'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>65535]]);
        if (!setup_valid_host($fields['host']) || $port !== 3306
            || $fields['name'] === '' || strlen($fields['name']) > 64 || $fields['user'] === '' || strlen($fields['user']) > 128
            || strlen($password) > 1024 || strlen($pixabay) > 256 || ($eleven!=='' && eleven_key_problem($eleven,$voice)!==null) || !preg_match('/^[a-zA-Z0-9_-]{1,80}$/D',$voice) || input('backup') !== '1') {
            $error = 'Prüfe die Datenbankangaben und bestätige den Hinweis zur Datensicherung.';
        } else {
            $config = [
                'STORY_DB_HOST'=>$fields['host'], 'STORY_DB_PORT'=>(string)$port,
                'STORY_DB_NAME'=>$fields['name'], 'STORY_DB_USER'=>$fields['user'],
                'STORY_DB_PASSWORD'=>$password, 'STORY_PIXABAY_KEY'=>$pixabay, 'STORY_ELEVENLABS_KEY'=>$eleven, 'STORY_ELEVENLABS_VOICE'=>$voice,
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
                unset($password, $pixabay, $eleven, $config);
            }
        }
    } else {
        fail(400, 'Unbekannte Aktion.');
    }
}

page_start('Einrichtungsassistent');
?>
<div class="setup-shell">
<div class="art-heading"><h1>Gemeinsame Geschichte einrichten</h1><?php story_art('admin','small'); ?></div>
<p>Der Assistent verbindet die Website mit deiner Datenbank und richtet die Tabellen automatisch ein.</p>
<?php error_notice($error); ?>
<section class="panel">
<h2>1. Server überprüfen</h2>
<ul class="setup-checks">
<li>PHP <?= escape(PHP_VERSION) ?> · <?= PHP_VERSION_ID >= 80200 ? 'Bereit' : 'PHP 8.2 oder neuer auswählen' ?></li>
<li>MySQLi (mysqlnd) · <?= extension_loaded('mysqli') && method_exists('mysqli','execute_query') ? 'Bereit' : 'In Plesk aktivieren' ?></li>
<li>mbstring · <?= extension_loaded('mbstring') ? 'Bereit' : 'In Plesk aktivieren' ?></li>
<li>cURL (Pixabay &amp; ElevenLabs) · <?= function_exists('curl_init') ? 'Bereit' : 'Optional: in Plesk aktivieren' ?></li>
<li>Konfigurationsspeicher · <?= $dir !== null && is_writable($dir) ? 'Bereit' : 'Kein beschreibbarer Speicher verfügbar' ?></li>
</ul>
<?php if ($dir === null || !is_writable($dir)): ?>
<p>Der Assistent hat sowohl den privaten Speicher als auch den geschützten Anwendungsordner geprüft. Beide sind für PHP nicht beschreibbar. Ohne einen beschreibbaren Speicher ist keine dauerhafte Installation möglich.</p>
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
<label for="host">Datenbankserver</label><input id="host" name="host" type="text" value="<?= escape($fields['host']) ?>" required maxlength="45" placeholder="localhost oder IP-Adresse" autocomplete="off" spellcheck="false" autocapitalize="off">
<p class="hint">Gib localhost oder eine IPv4-/IPv6-Adresse ohne Protokoll und ohne Port ein. Der Datenbankserver benötigt eine erreichbare MySQL-Verbindung auf Port 3306.</p>
<label for="port">Port</label><input id="port" name="port" type="number" min="3306" max="3306" value="3306" readonly required>
<label for="name">Datenbankname</label><input id="name" name="name" value="<?= escape($fields['name']) ?>" required maxlength="64">
<label for="user">Datenbankbenutzer</label><input id="user" name="user" value="<?= escape($fields['user']) ?>" required maxlength="128" autocomplete="off">
<label for="password">Datenbankpasswort</label><input id="password" name="password" type="password" maxlength="1024" autocomplete="off">
<details><summary>Optionale Hintergrundbilder (Pixabay)</summary><p class="hint">Nach freiwilliger Freigabe wird für private und öffentliche fertige Geschichten ein Cover anhand eines allgemeinen Themenbegriffs gesucht. Ohne Schlüssel bleibt das lokale Design aktiv.</p><label for="pixabay">Pixabay-API-Schlüssel</label><input id="pixabay" name="pixabay" type="password" maxlength="256" autocomplete="off"></details>
<details><summary>Optionales Vorlesen (ElevenLabs)</summary><p class="hint">Mit einem API-Schlüssel wird die Sprachsynthese für abgeschlossene öffentliche Geschichten freigeschaltet. Ohne Schlüssel bleibt die Textansicht verfügbar. Private Geschichten werden nicht übertragen. API-Nutzung kann kostenpflichtig sein.</p><p><a href="https://elevenlabs.io/app/settings/api-keys" rel="noopener noreferrer">API-Schlüssel erstellen</a></p><label for="elevenlabs">ElevenLabs API-Schlüssel</label><input id="elevenlabs" name="elevenlabs" type="password" maxlength="512" autocomplete="off"><label for="elevenvoice">Voice-ID (optional)</label><input id="elevenvoice" name="elevenvoice" placeholder="George – Standardstimme" maxlength="80" autocomplete="off"></details>
<label class="check"><input type="checkbox" name="backup" value="1" required> Ich verwende eine neue Datenbank oder habe eine Sicherung meiner vorhandenen Datenbank erstellt. Vorhandene Geschichten werden nicht absichtlich gelöscht.</label>
<button type="submit">Verbindung prüfen und installieren</button>
<p class="hint">Die Zugangsdaten werden in einer geschützten PHP-Konfiguration auf dem Server gespeichert, nicht in Git und nicht im Browser.</p>
</form>
<?php endif; ?>
<?php if ($installed && $serviceReady): ?>
<section class="panel"><h2>Integrationen &amp; Updates</h2>
<?php if (setup_service_authorized()): ?>
<p>API-Schlüssel ergänzen, austauschen oder deaktivieren. Die bestehenden Schlüssel werden nicht angezeigt. Leere Eingaben behalten die bisherigen Werte.</p><p class="hint">ElevenLabs benötigt einen <a href="https://elevenlabs.io/app/settings/api-keys" rel="noopener noreferrer">ElevenAPI-Schlüssel mit Text-to-Speech-Berechtigung</a>. Die Voice-ID findest du in der <a href="https://elevenlabs.io/app/voice-library" rel="noopener noreferrer">Voice Library</a>. Ein ElevenReader-Abo allein stellt keinen ElevenAPI-Schlüssel bereit.</p>
<form method="post" class="suggest-form" action="setup.php"><?php csrf_field(); ?><input type="hidden" name="action" value="service_save">
<?php foreach (['STORY_PIXABAY_KEY'=>['pixabay','Pixabay'],'STORY_ELEVENLABS_KEY'=>['elevenlabs','ElevenLabs']] as $name=>[$field,$label]): $envLocked=!eleven_setup_setting($name)&&getenv($name)!==false&&getenv($name)!==''; ?>
<label for="integration-<?= $field ?>"><?= $label ?> API-Schlüssel · <?= service_setting($name)!==''?'Hinterlegt':'Nicht hinterlegt' ?></label>
<input id="integration-<?= $field ?>" name="<?= $field ?>" type="password" maxlength="512" autocomplete="off" spellcheck="false" autocapitalize="off" <?= $envLocked?'disabled':'' ?>>
<p class="hint">Aktive Quelle: <?= escape(service_source_label($name)) ?>. Der Schlüssel bleibt verborgen.</p>
<?php if($name==='STORY_ELEVENLABS_KEY' && getenv($name)!==false&&getenv($name)!==''): ?><p class="hint">Ein im Setup neu gespeicherter ElevenLabs-Schlüssel ersetzt den Wert aus Plesk. Die Deaktivierung bleibt ebenfalls wirksam.</p><?php endif; ?>
<?php if ($envLocked): ?><p class="hint">Durch Serverumgebung vorgegeben.</p><?php else: ?><label class="check"><input type="checkbox" name="remove_<?= $field ?>" value="1"> Integration deaktivieren</label><?php endif; ?>
<?php endforeach; ?>
<label for="integration-voice">ElevenLabs Voice-ID</label><input id="integration-voice" name="elevenvoice" maxlength="80" autocomplete="off" spellcheck="false" value="<?= escape(service_setting('STORY_ELEVENLABS_VOICE','JBFqnCBsd6RMkjVDRZzb')) ?>">
<p class="hint">Aktive Quelle: <?= escape(service_source_label('STORY_ELEVENLABS_VOICE')) ?>.</p>
<label for="integration-model">Bevorzugtes Sprachmodell</label><select id="integration-model" name="elevenmodel"><?php foreach(['eleven_multilingual_v2'=>'Multilingual v2 · Erzählen','eleven_flash_v2_5'=>'Flash v2.5 · Schnell','eleven_turbo_v2_5'=>'Turbo v2.5'] as $modelId=>$modelLabel): ?><option value="<?= escape($modelId) ?>" <?= service_setting('STORY_ELEVENLABS_MODEL','eleven_multilingual_v2')===$modelId?'selected':'' ?>><?= escape($modelLabel) ?></option><?php endforeach; ?></select>
<p class="hint">Kompatibilitätsautomatik: Bei einer eindeutig abgelehnten Stimme oder einem Modell werden alternative ElevenLabs-Konfigurationen getestet. Eine erfolgreiche Kombination wird für folgende Abschnitte gemerkt. Keine automatische Gerätestimme.</p>
<p class="hint">Die Schlüssel werden serverseitig in der Datenbank gespeichert. Private Geschichten bleiben standardmäßig von ElevenLabs ausgeschlossen. Eine ausdrückliche Freigabe je Geschichte ist möglich. API-Kontingente können verbraucht werden.</p><button type="submit">Integrationen speichern</button>
<button type="submit" class="secondary" name="verify_eleven" value="1">Speichern und ElevenLabs testen (kurzer Testclip)</button></form>
<?php [$activeKey,$activeVoice,$activeModel]=eleven_config(); $check=eleven_check_status(); $keyProblem=eleven_key_problem($activeKey,$activeVoice); unset($activeKey); ?>
<div class="panel"><h3>Aktive ElevenLabs-Konfiguration</h3>
<p>Schlüsselquelle: <strong><?= escape(service_source_label('STORY_ELEVENLABS_KEY')) ?></strong><br>Stimme: <?= escape($activeVoice) ?><br>Modell: <?= escape($activeModel) ?></p>
<?php if($keyProblem!==null): ?><p class="notice"><?= escape($keyProblem) ?></p><?php elseif($check===null): ?><p class="hint">Diese Konfiguration wurde noch nicht erfolgreich oder erfolglos durch eine API-Anfrage geprüft. Starte den Stimmtest.</p><?php else: ?><p class="<?= $check['ok']?'notice':'error' ?>"><?= escape((string)$check['message']) ?><?php if($check['ok']): ?> · <?= escape((string)$check['model']) ?> / <?= escape((string)$check['voice']) ?><?php endif; ?></p><?php endif; ?>
<p class="hint">Der Stimmtest nutzt denselben Schlüssel und dieselbe Sprachschnittstelle wie die Geschichten. Kein Schlüssel wird angezeigt oder protokolliert. Ein Text-to-Speech-restringierter Schlüssel benötigt keine Freigabe sämtlicher API-Funktionen.</p></div>
<div class="integration-tests" id="integration-tests" data-csrf="<?= escape($_SESSION['csrf']) ?>"><h3>Verbindung testen</h3><button type="button" class="secondary" data-integration-test="test_pixabay">Pixabay testen</button> <button type="button" class="secondary" data-integration-test="test_eleven">ElevenLabs-Stimme testen</button><audio id="test-audio" controls hidden></audio><p id="integration-status" role="status"></p><p class="hint">Der Stimmtest verwendet einen kurzen Beispielsatz und kann API-Kontingent verbrauchen.</p></div>
<section class="legal-setup"><h2>Impressum &amp; Datenschutz</h2><p class="hint">Nur Angaben eintragen, die tatsächlich zutreffen. Diese Werte erscheinen öffentlich. Keine Schlüssel oder Passwörter eintragen.</p>
<?php if(!legal_ready()): ?><p class="notice">Die rechtlichen Angaben sind noch unvollständig. Ergänze die markierten Felder und prüfe die Texte vor öffentlicher Nutzung.</p><?php endif; ?>
<form method="post" action="setup.php" class="suggest-form"><?php csrf_field(); ?><input type="hidden" name="action" value="legal_save">
<?php foreach(legal_fields() as $name=>[$label,$limit,$required]): $locked=getenv($name)!==false&&getenv($name)!==''; ?>
<label for="<?= escape($name) ?>"><?= escape($label) ?><?= $required?' · erforderlich':'' ?></label>
<?php if($limit>255): ?><textarea id="<?= escape($name) ?>" name="<?= escape($name) ?>" maxlength="<?= $limit ?>" rows="3" <?= $locked?'disabled':'' ?>><?= escape(legal_value($name)) ?></textarea>
<?php else: ?><input id="<?= escape($name) ?>" name="<?= escape($name) ?>" maxlength="<?= $limit ?>" value="<?= escape(legal_value($name)) ?>" <?= $locked?'disabled':'' ?>>
<?php endif; ?><?php endforeach; ?>
<button type="submit">Rechtliche Angaben speichern</button><p><a href="impressum.php">Impressum ansehen</a> · <a href="datenschutz.php">Datenschutz ansehen</a></p></form></section>
<form method="post" action="setup.php"><?php csrf_field(); ?><button name="action" value="service_logout" type="submit" class="secondary">Setup abmelden</button></form>
<?php else: ?><p>Die Erstinstallation bleibt gesperrt. Melde dich mit dem Setup-Passwort (STORY_SETUP_PASSWORD, falls konfiguriert; sonst dem Datenbankpasswort) an.</p>
<form method="post" class="suggest-form" action="setup.php"><?php csrf_field(); ?><input type="hidden" name="action" value="service_login"><label for="setup-password">Setup-Passwort</label><input id="setup-password" type="password" name="setup_password" required autocomplete="current-password"><button type="submit">Integrationen verwalten</button></form>
<?php endif; ?>
</section>
<?php endif; ?>
</div>
<?php page_end(); ?>
