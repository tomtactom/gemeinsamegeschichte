# Gemeinsame Geschichte

Kooperative Geschichtenplattform für PHP 8.6, HTML5 / HTML Living Standard und modulare CSS-Standards. Keine CDN-Abhängigkeiten für die Benutzeroberfläche.

## Installation (Plesk / Apache)
- PHP 8.6 mit mysqli (mysqlnd), mbstring und optional cURL; HTTPS aktivieren. Auch PHP 8.4/8.5 ist als Rückwärtskompatibilitätsziel vorgesehen, nicht nachgewiesen.
- Datenbank und Benutzer anlegen; Zugangsdaten über STORY_DB_HOST (Standard localhost), STORY_DB_PORT, STORY_DB_USER, STORY_DB_PASSWORD und STORY_DB_NAME in der PHP-Prozessumgebung setzen. Alternativ STORY_CONFIG_FILE auf eine PHP-Datei **außerhalb** des Webroots setzen, die ein Array mit diesen Schlüsseln zurückgibt. Dateiberechtigungen restriktiv konfigurieren. CLI und Web-PHP benötigen die gleiche Konfiguration.
- Vor der Migration Datenbank sichern, alte Schreibzugriffe stoppen. Mit dem CLI-PHP der Domain aus dem Projektverzeichnis ausführen: `php sql/migrate.php`. Die Migration ergänzt fehlende Spalten, erstellt die Rate-Limit-Tabelle und konvertiert bestehende Tabellen nach InnoDB/utf8mb4. Bei großen Tabellen Wartungsfenster einplanen; DDL ist nicht atomar. Keine Geschichten werden absichtlich gelöscht. Bei Fehlern vor Freigabe prüfen und ggf. Backup wiederherstellen.
- Für den Webbetrieb genügt ein DB-Konto mit SELECT, INSERT, UPDATE, DELETE; Migration separat mit DDL-Rechten durchführen.
- index.php liegt im Standardverzeichnis. Apache 2.4 mit mod_rewrite und erlaubten .htaccess-Direktiven vorausgesetzt. Das .git-Verzeichnis grundsätzlich nicht in den Webroot deployen. Bei Plesk mit nginx-Direktauslieferung zusätzlich den direkten Zugriff auf /inc/, /sql/, /tests/, /.git/ und Konfigurations-/Backup-Dateien in nginx sperren oder statische Direktlieferung deaktivieren. HTTPS muss der PHP-Laufzeit als HTTPS=on bekannt sein; keine ungeprüften Forwarded-Header verwenden.
- Alte db_connect.php.bak und weitere Backups vom Server entfernen. Eventuell jemals veröffentlichte Datenbank- und API-Zugangsdaten rotieren; Git-Historie separat prüfen. Alte Story-Auth-Cookies werden nicht mehr akzeptiert.
- Optional STORY_PIXABAY_KEY setzen. Nur öffentliche abgeschlossene Geschichten werden für eine Stichwortsuche verwendet. Ohne Schlüssel gibt es ein lokales Buchdesign. Private Inhalte werden nie für die Bildsuche verwendet.

## Verhalten
Öffentliche Geschichten sind lesbar, Schreiben erfordert das Teilnahme- oder Admin-Passwort. Private Geschichten erscheinen nicht im öffentlichen Verzeichnis und bleiben auch nach Abschluss geschützt. Den Link und das Teilnahme-Passwort getrennt teilen. Bestehende Passwörter bleiben gültig; neue Passwörter benötigen 12 Zeichen, sind unterschiedlich und auf 72 UTF-8-Bytes begrenzt. Eine Beitragsgrenze zählt gespeicherte Beiträge, nicht grammatische Sätze. Zeitgleiche Beiträge und Statusänderungen werden über eine Sperre auf der Geschichtenzeile serialisiert. Admin-Zugänge laufen nach zwei Stunden, Teilnahme-Zugänge nach sieben Tagen ab (Browsersitzung und serverseitige Session-Lebensdauer können kürzer sein). Es gibt getrennte Abmeldungen.

## Tests
`find . -name '*.php' -print0 | xargs -0 -n1 php -l`
`php tests/unit.php`
Für lokale HTTP-Tests ausschließlich den PHP-Entwicklungsserver an Loopback mit STORY_ALLOW_HTTP_DEV=1 verwenden. Keine Produktionsdaten verwenden.
GitHub Actions testet Syntax, Unit-Tests, doppelte Migration, HTTP-Zugriffsschutz und konkurrierende Beiträge unter PHP 8.4, 8.5 und 8.6.
Vor Freigabe auf einer Testdatenbank Migration, private und öffentliche Geschichten, falsche Passwörter/Rate-Limit, CSRF, parallele Beiträge am Limit, Admin-Statuswechsel, Sonderzeichen und Direktzugriff auf geschützte Verzeichnisse prüfen. Ein statischer Review ersetzt keinen Laufzeittest oder Penetrationstest.
