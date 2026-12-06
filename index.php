<?php
declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    fail(405, 'Diese Anfragemethode ist nicht verfügbar.');
}
$result = $conn->query("SELECT id, title, play_mode, game_mode, sentences_per_turn, CASE WHEN round_slots>0 AND round_started=0 AND status='ongoing' THEN 'lobby' WHEN title_pending=1 AND status='completed' THEN 'titles' WHEN decision_pending=1 AND status='ongoing' THEN 'decision' ELSE status END AS status FROM stories WHERE is_private = 0 ORDER BY created_at DESC, id DESC");
page_start('Gemeinsam Geschichten schreiben',['index'=>true,'path'=>'index.php','description'=>'Das kreative Multiplayer-Schreibspiel: Schreibt gemeinsam Satz für Satz, gebt eigene Titel ab und entdeckt die fertige Geschichte. Am selben Gerät oder online.']);
?>
<section class="hero landing-hero">
<div><p class="eyebrow">Kreatives Schreiben · Gemeinsam</p><h1>Eine Geschichte.<br>Viele Köpfe.</h1><p class="lede">Du kennst den Titel und einen einzigen Satz. Was passiert als Nächstes? Das entscheidet ihr gemeinsam.</p><div class="hero-actions"><a class="button" href="create_story.php">Geschichte beginnen <span aria-hidden="true">→</span></a><a class="button secondary" href="#stories">Geschichten entdecken</a></div><p class="hero-meta">Ein Gerät oder viele · Kreativ und gemeinsam</p><a class="hero-help" href="how-to.php"><span aria-hidden="true">▷</span> So funktioniert das Spiel</a></div>
<div class="hero-stage" aria-hidden="true"><div class="hero-back-paper"><span>01 / Der Anfang</span><p>Es war einmal …</p></div><div class="hero-paper"><span>02 / Dein einziger Hinweis</span><p>Unter der Tür lag plötzlich ein kleiner Umschlag.</p><i></i><i></i><small>Deine Fantasie schreibt weiter.</small></div><div class="hero-seal" id="wax-seal">✳</div></div>
</section>
<div class="story-ribbon" aria-label="Spielmöglichkeiten"><span><span class="ribbon-icon" aria-hidden="true">✎</span> Kreativ schreiben</span><span><span class="ribbon-icon" aria-hidden="true">⌁</span> Gemeinsam rätseln</span><span><span class="ribbon-icon" aria-hidden="true">✦</span> Überraschendes Finale</span></div>
<section class="how-section" aria-label="Spielablauf"><p class="eyebrow">So entsteht eure Geschichte</p><ol class="how-it-works"><li><span>01</span><strong>Entdecken</strong><p>Du siehst nur den letzten Satz.</p></li><li><span>02</span><strong>Weiterschreiben</strong><p>Deine Fantasie ergänzt den nächsten Abschnitt.</p></li><li><span>03</span><strong>Titel finden</strong><p>Jede Person gibt ihre eigene Perspektive ab.</p></li><li><span>04</span><strong>Auflösen</strong><p>Gemeinsam lesen und anhören.</p></li></ol><a class="how-link" href="how-to.php">Spielablauf als animierte Geschichte entdecken →</a></section>
<div class="section-heading library-heading" id="stories"><div><p class="eyebrow">Die Bibliothek</p><h2>Öffentliche Geschichten</h2></div><span class="library-count"><?= $result->num_rows ?> Geschichten</span></div>
<?php if (!$result->num_rows): ?>
<div class="panel empty-state"><h3>Hier beginnt etwas Neues.</h3><p>Aktuell gibt es keine öffentlichen Geschichten.</p><a href="create_story.php">Die erste Geschichte erstellen →</a></div>
<?php else: ?>
<div class="filter-bar" id="story-filter" hidden><div><label for="story-search">Geschichte finden</label><input id="story-search" type="search" placeholder="Titel suchen …"></div><div><label for="status-filter">Status</label><select id="status-filter"><option value="">Alle</option><option value="lobby">Wartet auf Mitspielende</option><option value="ongoing">Laufend</option><option value="titles">Titelrunde</option><option value="decision">Entscheidungsrunde</option><option value="completed">Abgeschlossen</option><option value="locked">Pausiert</option></select></div><p id="filter-count" class="hint" role="status"></p><button type="button" class="secondary" id="clear-filter" hidden>Filter zurücksetzen</button></div>
<div class="story-list">
<?php while ($row = $result->fetch_assoc()): ?>
<article class="panel story-card" data-story-status="<?= escape($row['status']) ?>">
<?php if($row['status']==='completed'): ?><a class="library-cover" aria-label="<?= escape($row['title'].' lesen') ?>" href="<?= escape(story_url((int)$row['id'])) ?>"><img src="<?= escape(story_url((int)$row['id']).'&view=image') ?>" alt="" loading="lazy" decoding="async" width="600" height="280"></a><?php else: ?><div class="library-cover cover-pending" aria-hidden="true"><span><?= $row['status']==='titles'?'✦':'✎' ?></span><i></i><i></i></div><?php endif; ?>
<div class="library-card-content"><p class="story-badge" data-status="<?= escape($row['status']) ?>"><?= escape(status_label($row['status'])) ?></p>
<h3><a href="<?= escape(story_url((int)$row['id'])) ?>"><?= escape($row['title']) ?></a></h3>
<p class="hint game-library-label"><?= escape(game_modes()[game_mode($row)][0]) ?></p><p class="hint story-meta"><?= $row['play_mode']==='local'?'Ein Gerät':'Mehrere Geräte' ?> · <?= (int)$row['sentences_per_turn'] ?> pro Zug</p><div class="card-actions"><a class="button secondary" href="<?= escape(story_url((int)$row['id'])) ?>"><?= $row['status'] === 'completed' ? 'Lesen' : 'Entdecken' ?> →</a><a class="quiet-link" href="<?= escape(story_url((int)$row['id'], true)) ?>">Verwalten</a></div></div>
</article>
<?php endwhile; ?>
</div><p id="no-results" class="panel empty-state" hidden>Keine passende Geschichte gefunden.</p>
<?php endif; page_end(); ?>
