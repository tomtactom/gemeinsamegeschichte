<?php
declare(strict_types=1);
define('STORY_SETUP_MODE',true);
require_once __DIR__.'/inc/bootstrap.php';
try{$conn=connect_database();if(!schema_ready($conn))$conn=null;}catch(Throwable $e){$conn=null;}
if($_SERVER['REQUEST_METHOD']==='POST')fail(405,'Nicht verfügbar.');
page_start('Impressum',['index'=>legal_ready(),'path'=>'impressum.php','description'=>'Anbieterkennzeichnung und Kontakt für Gemeinsame Geschichte.']);
?>
<div class="legal-shell"><header class="legal-intro"><p class="eyebrow">Transparenz</p><div class="art-heading"><h1>Impressum</h1><?php story_art('contact','small'); ?></div><p class="lede">Wer hinter Gemeinsame Geschichte steht.</p></header>
<?php if(!legal_ready()): ?><p class="notice">Die Anbieterangaben dieser Installation sind noch unvollständig. Die Betreiberinformationen werden über das Setup ergänzt.</p><?php endif; ?>
<section class="panel legal-section"><h2>Anbieter und Kontakt</h2><p>Angaben nach § 18 Medienstaatsvertrag und, soweit anwendbar, § 5 Digitale-Dienste-Gesetz.</p><address><?php legal_contact(); ?></address><?php if(legal_value('STORY_LEGAL_EXTRA')!==''): ?><div class="legal-lines"><?= nl2br(escape(legal_value('STORY_LEGAL_EXTRA'))) ?></div><?php endif; ?></section>
<section class="panel legal-section"><h2>Inhalte und Meldungen</h2><p>Geschichten entstehen durch die Beiträge der Mitwirkenden. Wenn du rechtswidrige Inhalte, Urheberrechtsverletzungen oder andere Probleme melden möchtest, nutze den angegebenen Kontakt. Gib nach Möglichkeit den Link, den betreffenden Abschnitt und den Grund deiner Meldung an. Bitte übermittle keine unnötigen persönlichen Daten.</p><p>Illustrationen können aus Pixabay stammen oder lokal erzeugt werden. Bei Pixabay-Bildern findest du die Bildquelle in der Leseansicht. Die Nutzung richtet sich nach den <a href="https://pixabay.com/de/service/license-summary/" rel="noopener noreferrer">Lizenzbedingungen von Pixabay</a>.</p></section>
<section class="panel legal-section"><h2>Datenschutz</h2><p>Wie deine Daten beim Schreiben, Lesen und Vorlesen verarbeitet werden, erfährst du in der <a href="datenschutz.php">Datenschutzerklärung</a>.</p></section>
</div><?php page_end(); ?>
