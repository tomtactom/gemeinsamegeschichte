<?php
declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    fail(405, 'Diese Anfragemethode ist nicht verfügbar.');
}
$result = $conn->query("SELECT id, title, CASE WHEN title_pending=1 AND status='completed' THEN 'titles' ELSE status END AS status FROM stories WHERE is_private = 0 ORDER BY created_at DESC, id DESC");
page_start('Alle Geschichten');
?>
<section class="hero">
<div><p class="eyebrow">Kreatives Schreiben · Gemeinsam</p><h1>Eine Geschichte.<br>Viele Köpfe.</h1><p class="lede">Du kennst den Titel und einen einzigen Satz. Was passiert als Nächstes? Das entscheidet ihr gemeinsam.</p><a class="button" href="create_story.php">Geschichte beginnen <span aria-hidden="true">→</span></a></div>
<div class="hero-paper" aria-hidden="true"><span>Der letzte Satz</span><p>Unter der Tür lag plötzlich ein kleiner Umschlag.</p><i></i><i></i><small>Deine Fantasie schreibt weiter.</small></div>
</section>
<ol class="how-it-works"><li><span>01</span><strong>Lesen</strong><p>Ein Satz als Hinweis.</p></li><li><span>02</span><strong>Schreiben</strong><p>Eine vereinbarte Anzahl Sätze.</p></li><li><span>03</span><strong>Entdecken</strong><p>Am Ende die ganze Geschichte.</p></li></ol>
<div class="section-heading"><h2>Öffentliche Geschichten</h2></div>
<?php if (!$result->num_rows): ?>
<div class="panel empty-state"><h3>Hier beginnt etwas Neues.</h3><p>Aktuell gibt es keine öffentlichen Geschichten.</p><a href="create_story.php">Die erste Geschichte erstellen →</a></div>
<?php else: ?>
<div class="filter-bar" id="story-filter" hidden><div><label for="story-search">Geschichte finden</label><input id="story-search" type="search" placeholder="Titel suchen …"></div><div><label for="status-filter">Status</label><select id="status-filter"><option value="">Alle</option><option value="ongoing">Laufend</option><option value="titles">Titelrunde</option><option value="completed">Abgeschlossen</option><option value="locked">Pausiert</option></select></div><p id="filter-count" class="hint" role="status"></p></div>
<div class="story-list">
<?php while ($row = $result->fetch_assoc()): ?>
<article class="panel story-card" data-story-status="<?= escape($row['status']) ?>">
<p class="story-badge" data-status="<?= escape($row['status']) ?>"><?= escape(status_label($row['status'])) ?></p>
<h3><a href="<?= escape(story_url((int)$row['id'])) ?>"><?= escape($row['title']) ?></a></h3>
<div class="card-actions"><a class="button secondary" href="<?= escape(story_url((int)$row['id'])) ?>"><?= $row['status'] === 'completed' ? 'Lesen' : 'Entdecken' ?> →</a><a class="quiet-link" href="<?= escape(story_url((int)$row['id'], true)) ?>">Verwalten</a></div>
</article>
<?php endwhile; ?>
</div><p id="no-results" class="panel empty-state" hidden>Keine passende Geschichte gefunden.</p>
<?php endif; page_end(); ?>
