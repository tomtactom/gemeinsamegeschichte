<?php
declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    fail(405, 'Diese Anfragemethode ist nicht verfügbar.');
}
$result = $conn->query('SELECT id, title, status FROM stories WHERE is_private = 0 ORDER BY created_at DESC, id DESC');
page_start('Alle Geschichten');
?>
<h1>Gemeinsam Geschichten schreiben</h1>
<p>Öffentliche Geschichten entdecken oder über einen persönlichen Link an einer privaten Geschichte teilnehmen.</p>
<p><a class="button" href="create_story.php">Neue Geschichte erstellen</a></p>
<h2>Öffentliche Geschichten</h2>
<?php if (!$result->num_rows): ?>
<p>Aktuell gibt es keine öffentlichen Geschichten.</p>
<?php else: ?>
<div class="story-list">
<?php while ($row = $result->fetch_assoc()): ?>
<article class="panel">
<h3><a href="<?= escape(story_url((int)$row['id'])) ?>"><?= escape($row['title']) ?></a></h3>
<p><?= escape(status_label($row['status'])) ?></p>
<a href="<?= escape(story_url((int)$row['id'], true)) ?>">Verwalten</a>
</article>
<?php endwhile; ?>
</div>
<?php endif; page_end(); ?>
