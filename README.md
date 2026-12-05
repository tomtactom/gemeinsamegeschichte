# Gemeinsame Geschichte

Kooperative Geschichtenplattform für PHP 8.6, HTML5 / HTML Living Standard und modulare CSS-Standards. Keine CDN-Abhängigkeiten für die Benutzeroberfläche.

## Installation im Browser (Plesk)
1. Webhook deployen, HTTPS aktivieren, PHP mit mysqli/mysqlnd und mbstring auswählen.
2. `/setup.php` öffnen. Im Plesk-Dateimanager den Ordner `private` neben dem Website-Verzeichnis anlegen (außerhalb aller Webroots) und PHP Schreibzugriff erlauben.
3. Die angezeigte einmalige Bestätigungsdatei im privaten Ordner anlegen, Code hineinkopieren und im Browser bestätigen. Keine Programmierung erforderlich.
4. Eine vorhandene Datenbank auswählen oder in Plesk eine neue Datenbank samt Benutzer anlegen. Host, Port, Datenbankname, Benutzer und Passwort im Assistenten eingeben. Optional Pixabay-Schlüssel eintragen. Der Assistent prüft die Verbindung, ergänzt fehlende Tabellen/Spalten und speichert die Zugangsdaten atomar im privaten Ordner. Die Datenbank benötigt bei der Erstinstallation CREATE/ALTER.
5. Die Website öffnen. Die Einrichtung ist gesperrt; Reparatur erfordert eine neue Bestätigung. Externe Umgebungsvariablen haben Vorrang und werden nicht überschrieben. Der Assistent kann ohne Plesk-Zugriff weder den Datenbankserver noch PHP-Erweiterungen verwalten.
6. Bei bestehender Datenbank vor der Einrichtung eine Sicherung in Plesk erstellen. Keine echten Zugangsdaten oder Bestätigungsdateien in das Repository oder den Webroot legen.

## Manuelle Installation (Plesk / Apache)
- PHP 8.6 mit mysqli (mysqlnd), mbstring und optional cURL; HTTPS aktivieren. Die CI prüft auch PHP 8.4 und 8.5; die verwendeten PHP-Funktionen setzen mindestens PHP 8.2 voraus.
- Datenbank und Benutzer anlegen; Zugangsdaten über STORY_DB_HOST (Standard localhost), STORY_DB_PORT, STORY_DB_USER, STORY_DB_PASSWORD und STORY_DB_NAME in der PHP-Prozessumgebung setzen. Alternativ STORY_CONFIG_FILE auf eine PHP-Datei **außerhalb** des Webroots setzen, die ein Array mit diesen Schlüsseln zurückgibt. Dateiberechtigungen restriktiv konfigurieren. CLI und Web-PHP benötigen die gleiche Konfiguration.
- Für Plesk ohne zusätzliche PHP-Umgebungsvariablen: `inc/config.example.php` in das private Verzeichnis neben `httpdocs` kopieren, als `gemeinsamegeschichte.php` speichern und die tatsächlichen Datenbankdaten eintragen. Diese Datei liegt außerhalb des Webroots und wird nicht vom Git-Webhook überschrieben. Alternativ wird `gemeinsamegeschichte.config.php` direkt neben dem Projektverzeichnis erkannt. Keine echten Zugangsdaten in Git speichern.
- Beim ersten Aufruf nach dem Webhook werden fehlende Tabellen und die beiden bekannten fehlenden Spalten automatisch und unter einer Datenbanksperre ergänzt, falls das DB-Konto CREATE/ALTER besitzt. Bereits vorhandene Daten und Spaltentypen bleiben unverändert. Ohne diese Rechte erscheint DB-SCHEMA mit einem Hinweis auf die CLI-Migration. Für bestehende Installationen weiterhin vorher ein Backup anlegen; Engine-/Zeichensatzkonvertierung und der optionale Index erfolgen über die CLI-Migration.
- Vor der manuellen Migration Datenbank sichern, alte Schreibzugriffe stoppen. Mit dem CLI-PHP der Domain aus dem Projektverzeichnis ausführen: `php sql/migrate.php`. Die Migration ergänzt fehlende Spalten, erstellt die Rate-Limit-Tabelle und konvertiert bestehende Tabellen nach InnoDB/utf8mb4. Bei großen Tabellen Wartungsfenster einplanen; DDL ist nicht atomar. Keine Geschichten werden absichtlich gelöscht. Bei Fehlern vor Freigabe prüfen und ggf. Backup wiederherstellen.
- Nach vollständiger Migration genügt ein DB-Konto mit SELECT, INSERT, UPDATE, DELETE; automatische oder manuelle Migration benötigt zusätzlich DDL-Rechte.
- index.php liegt im Standardverzeichnis. Apache 2.4 mit mod_rewrite und erlaubten .htaccess-Direktiven vorausgesetzt. Das .git-Verzeichnis grundsätzlich nicht in den Webroot deployen. Bei Plesk mit nginx-Direktauslieferung zusätzlich den direkten Zugriff auf /inc/, /sql/, /tests/, /.git/ und Konfigurations-/Backup-Dateien in nginx sperren oder statische Direktlieferung deaktivieren. HTTPS muss der PHP-Laufzeit als HTTPS=on bekannt sein; keine ungeprüften Forwarded-Header verwenden.
- Alte db_connect.php.bak und weitere Backups vom Server entfernen. Eventuell jemals veröffentlichte Datenbank- und API-Zugangsdaten rotieren; Git-Historie separat prüfen. Alte Story-Auth-Cookies werden nicht mehr akzeptiert.
- Optional STORY_PIXABAY_KEY setzen. Nur öffentliche abgeschlossene Geschichten werden für eine Stichwortsuche verwendet. Ohne Schlüssel gibt es ein lokales Buchdesign. Private Inhalte werden nie für die Bildsuche verwendet.

## Fehlercodes beim Start
- DB-CONFIG: Konfigurationsdatei oder Datenbankname/Benutzer fehlen bzw. sind ungültig.
- DB-CONNECT: Datenbankverbindung nicht möglich; Zugangsdaten, Host und Port prüfen.
- DB-SCHEMA: Struktur oder Datenbankrechte prüfen; ggf. CLI-Migration ausführen.
- DB-SCHEMA-BUSY: Parallele Migration; erneut aufrufen.
- PHP-RUNTIME: PHP-Version und Erweiterungen prüfen.
- APP-500: Details im Plesk-PHP-Fehlerprotokoll (ohne Passwörter).

## Verhalten
Öffentliche Geschichten sind lesbar, Schreiben erfordert das Teilnahme- oder Admin-Passwort. Private Geschichten erscheinen nicht im öffentlichen Verzeichnis und bleiben auch nach Abschluss geschützt. Den Link und das Teilnahme-Passwort getrennt teilen. Bestehende Passwörter bleiben gültig; neue Passwörter benötigen 12 Zeichen, sind unterschiedlich und auf 72 UTF-8-Bytes begrenzt. Eine Beitragsgrenze zählt gespeicherte Beiträge, nicht grammatische Sätze. Zeitgleiche Beiträge und Statusänderungen werden über eine Sperre auf der Geschichtenzeile serialisiert. Admin-Zugänge laufen nach zwei Stunden, Teilnahme-Zugänge nach sieben Tagen ab (Browsersitzung und serverseitige Session-Lebensdauer können kürzer sein). Es gibt getrennte Abmeldungen.

## Tests
`find . -name '*.php' -print0 | xargs -0 -n1 php -l`
`php tests/unit.php`
Für lokale HTTP-Tests ausschließlich den PHP-Entwicklungsserver an Loopback mit STORY_ALLOW_HTTP_DEV=1 verwenden. Keine Produktionsdaten verwenden.
GitHub Actions testet Syntax, Unit-Tests, doppelte Migration, HTTP-Zugriffsschutz und konkurrierende Beiträge unter PHP 8.4, 8.5 und 8.6.
Vor Freigabe auf einer Testdatenbank Migration, private und öffentliche Geschichten, falsche Passwörter/Rate-Limit, CSRF, parallele Beiträge am Limit, Admin-Statuswechsel, Sonderzeichen und Direktzugriff auf geschützte Verzeichnisse prüfen. Ein statischer Review ersetzt keinen Laufzeittest oder Penetrationstest.
