<?php
declare(strict_types=1);
// Guide is readable independently of the database, including during setup.
define('STORY_SETUP_MODE',true);
require_once __DIR__.'/inc/bootstrap.php';
if($_SERVER['REQUEST_METHOD']==='POST')fail(405,'Nicht verfügbar.');
page_start('Spielhilfe & FAQ',['index'=>true,'path'=>'how-to.php','description'=>'Lerne das gemeinsame Schreibspiel mit einer animierten Beispielgeschichte kennen: Spielregeln, Multiplayer, Titelrunde, Vorlesen und häufige Fragen.']);
$chapters=[
['01','Der Anfang','Mika erstellt eine Geschichte','Der Schlüssel im Regen','Mika','Eine Idee, drei Personen und zwei Sätze pro Zug. Mika erstellt eine private Runde für drei Personen. Alex und Sam treten mit ihren Spielnamen bei. Gemeinsam beginnen sie.','create'],
['02','Mikas Zug','Zwei Sätze entstehen','Unter der Tür lag ein kleiner Umschlag.','Mika','Mika schreibt: „Der Regen trommelte gegen das Fenster. Unter der Tür lag ein kleiner Umschlag.“ Nur der zweite Satz wird weitergegeben.','write'],
['03','Alex ist dran','Eine neue Perspektive','Unter der Tür lag ein kleiner Umschlag.','Alex','Alex kennt nur den Titel und diesen letzten Satz. Alex schreibt: „Darin steckte ein goldener Schlüssel. Er passte zu keiner Tür im Haus.“','handoff'],
['04','Sams Zug','Die Überraschung','Er passte zu keiner Tür im Haus.','Sam','Sam ergänzt: „Im Garten öffnete er einen winzigen Briefkasten. Darin leuchtete eine Karte zum Mond.“ Die Runde beendet das Schreiben.','write'],
['05','Titelrunde','Drei Vorstellungen','Optional vor dem Lesen.','Alle','Mika nennt sie „Post im Regen“, Alex „Der goldene Schlüssel“ und Sam „Die Karte zum Mond“. Bei aktivierter verdeckter Titelrunde bleiben Geschichte und Titel bis zur letzten Abgabe geheim.','titles'],
['06','Das Finale','Alles ergibt eine Geschichte','Der Schlüssel im Regen','Alle','Der Regen trommelte gegen das Fenster. Unter der Tür lag ein kleiner Umschlag. Darin steckte ein goldener Schlüssel. Er passte zu keiner Tür im Haus. Im Garten öffnete er einen winzigen Briefkasten. Darin leuchtete eine Karte zum Mond.','reveal'],
];
$faqs=[
'Spiel & Regeln'=>[
['Wie funktioniert Gemeinsame Geschichte?','Eine Person erstellt einen Titel und legt die Anzahl der Sätze je Zug fest. Jede Person schreibt ihren Abschnitt, sieht nur den Titel und den letzten Satz und gibt den letzten eigenen Satz weiter. Im Finale lest ihr die Geschichte. Die verdeckte Titelrunde davor ist optional.'],
['Wie funktioniert die Entscheidungsgeschichte?','Bei neuen Runden gibt es nach einem Durchlauf zwei mögliche Richtungen. Ältere Runden behalten ihren bisherigen Rhythmus. In neuen Runden stimmen alle Plätze ab. Bei Gleichstand gewinnt Weg 1. Falls Stimmen fehlen, kann die Verwaltung nach Absprache eine Richtung auswählen und die Runde fortsetzen.'],
['Was ist mit Emotionsroulette passiert?','Für neue Runden findest du die Emotionen im Story-Dice-Würfelstapel. Du kannst bis zu dreimal neu würfeln. Frühere Emotionsgeschichten bleiben unverändert.'],
['Wie viele Sätze kann ich schreiben?','Pro Zug sind 1 bis 20 Sätze einstellbar. Standardmäßig sind es zwei. Jeder Satz enthält höchstens 300 Zeichen und endet mit Punkt, Frage- oder Ausrufezeichen. Satzzeichen innerhalb wörtlicher Rede zählen nicht als Satzende.'],
['Warum sehe ich nur einen Satz?','Das ist die zentrale Spielidee: Jede Person entwickelt ihre eigene Vorstellung. Erst im Finale wird die vollständige Geschichte sichtbar.'],
['Wann endet eine Geschichte?','Die Verwaltung kann sie abschließen oder ein Satzlimit festlegen. Bei aktivierter Abschlussoption können auch Teilnehmende mit ihrem Zug das Schreiben beenden. Neue Spielrunden enden nach der eingestellten Zahl an Durchläufen. Falls die Titelrunde aktiviert ist, folgt sie vor dem Finale.'],
['Wie lesen wir die Geschichte gemeinsam auf mehreren Geräten?','Im Finale kann die Spielleitung das gemeinsame Lesen starten. Alle anderen wählen Live mitlesen. Die Spielleitung blättert Satz für Satz; jede Person kann jederzeit selbst weiterlesen. Sobald eine Folgerunde bereitsteht, findet die bisherige Gruppe im Finale einen direkten Einstieg.'],
['Was passiert in der Titelrunde?','Bei neuen Runden ist die verdeckte Titelrunde optional. Wenn sie aktiv ist, geben alle Mitwirkenden ihren eigenen Titel vor der Auflösung ab. Nach dem Lesen sind Titelvorschläge und eine Abstimmung ebenfalls möglich. Der ursprüngliche Titel bleibt erhalten.'],
],
'Mitspielen & Zugang'=>[
['Kann ich an einem einzigen Gerät spielen?','Ja. Wähle beim Erstellen „Ein Gerät“ und 2 bis 20 Personen. Nach jedem Zug wird das Gerät übergeben. Die nächste Person bestätigt die Übergabe, bevor der letzte Satz erscheint.'],
['Wie spielen wir online?','Wähle „Online“ und die Personenzahl. Teile den Link. Alle wählen einen Spielnamen in der Lobby. Nach dem gemeinsamen Start wechselt die Reihenfolge fest von Platz zu Platz. Die Verwaltung kann bei Abwesenheit einen Zug überspringen.'],
['Wie funktionieren die Zugänge ohne Passwort?','Neue Spielrunden verwenden einen Einladungslink und eine notwendige Browserkennung. Wer die Spielrunde erstellt, kann sie im selben Browser verwalten und löschen. Ein separat gespeicherter privater Verwaltungslink hilft bei einem Browserwechsel. Ältere Spielrunden behalten ihre bisherigen Passwörter.'],
['Wie lösche ich meine Geschichte?','Unter Meine Spielrunden findest du deine eigene Geschichte. Öffne Verwalten und dann Geschichte löschen. Nach ausdrücklicher Bestätigung werden die Geschichte und zugehörige Inhalte aus der Anwendungsdatenbank entfernt.'],
['Wie teile ich eine private Geschichte?','Wähle „Mitspielende einladen“ in der Lobby. Dein Gerät öffnet die Teilen-Funktion oder kopiert den Link. Teile den Einladungslink nur mit eingeladenen Personen. Der private Verwaltungslink bleibt bei dir.'],
['Was passiert, wenn ich das Gerät oder den Browser wechsle?','Bei neuen Spielrunden merkt sich ein notwendiges Cookie deinen Platz auch nach einer neuen Browsersitzung. Bei einem anderen Browser oder gelöschten Cookies kann die Spielleitung ihren privaten Verwaltungslink verwenden. Die Spielleitung kann außerdem verlorene Züge überspringen oder bei einem gemeinsamen Gerät die Gerätebindung aufheben.'],
['Warum kann ich gerade nicht schreiben?','Möglicherweise ist eine andere Person an der Reihe, die Geschichte pausiert oder bereits abgeschlossen. Bei einem neuen Beitrag bleibt der aktuelle Entwurf beim Kontextwechsel in der geöffneten Seite erhalten.'],
],
'Lesen, Vorlesen & App'=>[
['Wie höre ich eine Geschichte an?','Öffne eine vollständig aufgelöste Geschichte und starte die Wiedergabe. Bei eingerichtetem ElevenLabs-Zugang wird der Text nach deiner Bestätigung abschnittsweise vertont. Du kannst pausieren, stoppen, innerhalb eines Abschnitts springen und das Tempo ändern.'],
['Warum funktioniert ElevenLabs nicht?','Die Sprachfunktion hängt von einem aktiven API-Schlüssel, Text-to-Speech-Berechtigung, verfügbarer Stimme, Tarif und Kontingent ab. Die Verwaltung der Installation kann in setup.php die aktive Konfiguration prüfen und einen Stimmtest starten.'],
['Woher stammen die Coverbilder?','Jede Geschichte erhält ein lokales Cover. Im Finale könnt ihr unabhängig von der Veröffentlichung gemeinsam eine Pixabay-Suche freigeben. Nur allgemeine Themenbegriffe werden übertragen. Bei Zustimmung aller wird nach einem passenden Bild gesucht. Bei älteren Geschichten ohne feste Spielerliste gibt es eine freiwillige Cover-Einstellung in der Verwaltung.'],
['Wann wird eine Geschichte öffentlich?','Neue Geschichten bleiben privat. Erst im Finale entscheidet jede Person selbst. Eine Veröffentlichung erfolgt nur, wenn alle zustimmen. Bei fehlender Zustimmung bleibt sie privat; die Auswahl kann später geändert werden.'],
['Kann ich eine Geschichte mitnehmen?','Nach der Auflösung kannst du TXT, PDF, EPUB und bei verfügbarer Sprachfunktion MP3 herunterladen. Öffentliche Geschichten lassen sich auch teilen.'],
['Wie installiere ich die Web-App?','Im Footer findest du „App installieren“. Auf iPhone und iPad öffne die Website in Safari und verwende Teilen → Zum Home-Bildschirm. Auf unterstützten Desktop- und Android-Browsern gibt es eine Installationsoption im Browsermenü.'],
['Kann ich offline weiterschreiben?','Die App speichert nur statische Dateien für ihre Offline-Hinweisseite. Schreiben, Multiplayer, Lesen und Vorlesen benötigen eine Verbindung. Entwürfe werden nicht im Offline-Cache gespeichert.'],
['Welche Daten werden verarbeitet?','Die Plattform nutzt eine Browsersitzung, pseudonyme Schreibkennungen und die Inhalte der Geschichten. Details zu Zugriff, externen Diensten und deinen Datenschutzrechten stehen in der Datenschutzerklärung.'],
]];
?>
<div class="guide-shell">
<header class="guide-hero"><div><p class="eyebrow">Spielhilfe &amp; FAQ</p><h1>Von einem Satz<br>zur ganzen Geschichte.</h1><p class="lede">Begleite Mika, Alex und Sam durch eine Runde. Entdecke dabei, wie aus wenigen Worten drei völlig verschiedene Vorstellungen entstehen.</p><div class="hero-actions"><a class="button" href="#beispiel">Beispiel erleben →</a><a class="button secondary" href="#faq">Fragen &amp; Antworten</a></div></div><div class="guide-hero-art illustrated-guide"><?php story_art('guide','large'); ?></div></header>
<section id="beispiel" class="guide-section" aria-labelledby="example-heading"><div class="section-heading"><div><p class="eyebrow">Eine kleine Reise</p><h2 id="example-heading">So spielt ihr eine Runde</h2></div><span class="guide-tag">Interaktives Beispiel · keine echte Spielrunde</span></div>
<div class="demo-frame" id="story-demo">
<div class="demo-toolbar" id="demo-toolbar" hidden><div><span id="demo-count" class="hint">Kapitel 1 von 6</span><progress id="demo-progress" max="6" value="1" aria-label="Beispielfortschritt"></progress></div><button type="button" class="secondary" id="demo-auto" aria-pressed="false">Automatisch abspielen</button></div>
<div class="demo-stage">
<?php foreach($chapters as $i=>[$num,$phase,$heading,$clue,$person,$description,$style]): ?>
<article class="demo-scene" data-scene="<?= $i ?>" data-style="<?= escape($style) ?>" aria-labelledby="scene-<?= $i ?>-heading">
<div class="demo-illustration illustrated-demo"><?php story_art(match($style){'create'=>'new-round','write'=>'clue','handoff'=>'envelope','titles'=>'titles',default=>'finale'},'large'); ?><p class="demo-art-caption"><?= escape($clue) ?></p></div>
<div class="demo-copy"><p class="eyebrow">Kapitel <?= $num ?> · <?= escape($phase) ?></p><h3 id="scene-<?= $i ?>-heading" tabindex="-1"><?= escape($heading) ?></h3><p><?= escape($description) ?></p><?php if($style==='reveal'): ?><div class="demo-titles"><span>Post im Regen</span><span>Der goldene Schlüssel</span><span>Die Karte zum Mond</span></div><?php endif; ?></div>
</article>
<?php endforeach; ?>
</div>
<div id="demo-controls" class="demo-controls" hidden><button type="button" class="secondary" id="demo-prev">← Zurück</button><div class="demo-dots" id="demo-dots" aria-label="Kapitel auswählen"></div><button type="button" id="demo-next">Weiter →</button></div>
<p class="sr-only" id="demo-status" aria-live="polite"></p>
</div></section>
<section class="guide-section"><h2>Spielvarianten</h2><div class="game-mode-grid"><?php foreach(game_modes() as $key=>[$label,$description,$symbol]): if($key==='emotion')continue; ?><article class="panel game-guide"><?php story_art(game_art($key),'small'); ?><h3><?= escape($label) ?></h3><p><?= escape($description) ?></p></article><?php endforeach; ?></div></section><section class="guide-section" id="spielmodi"><p class="eyebrow">Zwei Wege, ein Spiel</p><h2>Wie spielt ihr?</h2><div class="guide-modes"><article class="panel"><?php story_art('envelope','small'); ?><h3>Ein Gerät</h3><p>Ideal für einen Spieleabend. Reicht das Smartphone oder Tablet herum; der nächste Satz erscheint erst nach bestätigter Übergabe.</p></article><article class="panel"><?php story_art('lobby','small'); ?><h3>Online</h3><p>Spielt online, unabhängig vom Ort. Jede Person öffnet den Einladungslink im eigenen Browser.</p></article></div></section>
<section class="guide-section" id="faq"><p class="eyebrow">Gut zu wissen</p><h2>Häufige Fragen</h2><div id="faq-search-box" class="faq-search panel" hidden><label for="faq-search">Fragen durchsuchen</label><div><input id="faq-search" type="search" placeholder="z. B. Passwort, Vorlesen, Titel …" autocomplete="off"><button type="button" class="secondary" id="faq-clear">Zurücksetzen</button></div><p class="hint" id="faq-count" role="status"></p></div>
<?php foreach($faqs as $group=>$questions): ?><section class="faq-group"><h3><?= escape($group) ?></h3><?php foreach($questions as [$question,$answer]): ?><details class="faq-item"><summary><?= escape($question) ?></summary><div class="faq-answer"><p><?= escape($answer) ?></p></div></details><?php endforeach; ?></section><?php endforeach; ?>
<p id="faq-empty" class="panel" hidden>Keine passende Frage gefunden. Probiere einen anderen Suchbegriff.</p>
<p class="hint">Weitere Informationen findest du unter <a href="datenschutz.php">Datenschutz</a> und <a href="impressum.php">Impressum &amp; Kontakt</a>.</p></section>
<section class="guide-end"><p class="eyebrow">Jetzt bist du dran</p><h2>Was passiert als Nächstes?</h2><p>Eine Geschichte beginnt mit deiner Idee.</p><a class="button" href="create_story.php">Eigene Geschichte beginnen →</a></section>
</div><?php page_end(); ?>
