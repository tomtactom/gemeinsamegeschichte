<?php
declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    fail(405, 'Diese Anfragemethode ist nicht verfügbar.');
}
$myRounds=[];$identity=remembered_player()?writer_key():null;
if($identity!==null)$myRounds=$conn->execute_query("SELECT s.id,s.title,s.is_private,s.owner_writer,s.status,s.title_pending,s.decision_pending,s.round_slots,s.round_started FROM stories s WHERE s.owner_writer=? OR (s.owner_writer IS NOT NULL AND EXISTS (SELECT 1 FROM round_players p WHERE p.story_id=s.id AND p.writer=?)) ORDER BY s.id DESC LIMIT 50",[$identity,$identity])->fetch_all(MYSQLI_ASSOC);
$result = $conn->query("SELECT id, owner_writer, title, play_mode, game_mode, sentences_per_turn, CASE WHEN round_slots>0 AND round_started=0 AND status='ongoing' THEN 'lobby' WHEN title_pending=1 AND status='completed' THEN 'titles' WHEN decision_pending=1 AND status='ongoing' THEN 'decision' ELSE status END AS status FROM stories WHERE is_private = 0 ORDER BY created_at DESC, id DESC");
page_start('Gemeinsam Geschichten schreiben',['index'=>true,'path'=>'index.php','description'=>'Das kreative Multiplayer-Schreibspiel: Schreibt gemeinsam Satz für Satz, gebt eigene Titel ab und entdeckt die fertige Geschichte. Am selben Gerät oder online.']);
?>
<section class="hero landing-hero">
<div><h1>Gemeinsam Geschichten schreiben</h1><p class="lede">Bei Stille Post schreibt ihr abwechselnd zwei Sätze. Jede Person sieht nur den letzten. Im Finale lest ihr die ganze Geschichte.</p><div class="hero-actions"><a class="button" href="create_story.php">Losspielen <span aria-hidden="true">→</span></a><a class="quiet-link" href="#stories">Geschichten lesen</a></div><a class="hero-help" href="how-to.php">Spielregeln ansehen</a></div>
<div class="hero-stage illustrated-hero"><?php story_art('book','large'); ?><button type="button" class="art-discovery" id="wax-seal" aria-label="Kleine Geschichte entdecken" title="Kleine Geschichte entdecken"><?php story_art('envelope','icon'); ?></button></div>
</section>
<?php if($myRounds): ?><section class="panel my-rounds" id="my-rounds"><div class="field-heading art-heading"><h2>Meine Spielrunden</h2><?php info_tip('Meine Spielrunden','Dein Browser merkt sich deine Spielrunden. Nur du siehst diese Liste.'); ?><?php story_art('new-round','small'); ?></div><ul><?php foreach($myRounds as $mine): ?><li><div><a class="my-round-title" href="<?= escape(story_url((int)$mine['id'])) ?>"><?= escape($mine['title']) ?></a><span class="hint"><?= escape(status_label(story_phase($mine))) ?> · <?= $mine['owner_writer']===$identity?'Spielleitung':'Mitspielend' ?></span></div><div class="my-round-actions"><a class="button secondary" href="<?= escape(story_url((int)$mine['id'])) ?>">Öffnen</a><?php if($mine['owner_writer']===$identity): ?><a class="quiet-link" href="<?= escape(story_url((int)$mine['id'],true)) ?>">Verwalten</a><?php endif; ?></div></li><?php endforeach; ?></ul></section><?php endif; ?>
<div class="section-heading library-heading" id="stories"><div><h2>Öffentliche Geschichten</h2></div><span class="library-count"><?= $result->num_rows ?> Geschichten</span></div>
<?php if (!$result->num_rows): ?>
<div class="panel empty-state illustrated-empty"><?php story_art('new-round','small'); ?><h3>Hier beginnt etwas Neues.</h3><p>Aktuell gibt es keine öffentlichen Geschichten.</p><a href="create_story.php">Die erste Geschichte erstellen →</a></div>
<?php else: ?>
<div class="filter-bar" id="story-filter" hidden><div><label for="story-search">Geschichte finden</label><input id="story-search" type="search" placeholder="Titel suchen …"></div><div><label for="status-filter">Status</label><select id="status-filter"><option value="">Alle</option><option value="lobby">Wartet auf Mitspielende</option><option value="ongoing">Im Spiel</option><option value="titles">Titelrunde</option><option value="decision">Entscheidungsrunde</option><option value="completed">Abgeschlossen</option><option value="locked">Pausiert</option></select></div><p id="filter-count" class="hint" role="status"></p><button type="button" class="secondary" id="clear-filter" hidden>Filter zurücksetzen</button></div>
<div class="story-list">
<?php while ($row = $result->fetch_assoc()): ?>
<article class="panel story-card" data-story-status="<?= escape($row['status']) ?>">
<?php if($row['status']==='completed'): ?><a class="library-cover" aria-label="<?= escape($row['title'].' lesen') ?>" href="<?= escape(story_url((int)$row['id'])) ?>"><img src="<?= escape(story_url((int)$row['id']).'&view=image') ?>" alt="" loading="lazy" decoding="async" width="600" height="280"></a><?php else: ?><div class="library-cover cover-pending illustrated-pending"><?php story_art($row['status']==='titles'?'titles':game_art(game_mode($row)),'small'); ?></div><?php endif; ?>
<div class="library-card-content"><p class="story-badge" data-status="<?= escape($row['status']) ?>"><?= escape(status_label($row['status'])) ?></p>
<h3><a href="<?= escape(story_url((int)$row['id'])) ?>"><?= escape($row['title']) ?></a></h3>
<p class="hint game-library-label"><?= escape(game_modes()[game_mode($row)][0]) ?></p><p class="hint story-meta" hidden><?= $row['play_mode']==='local'?'Ein Gerät':'Mehrere Geräte' ?> · <?= (int)$row['sentences_per_turn'] ?> pro Zug</p><div class="card-actions"><a class="quiet-link library-open" href="<?= escape(story_url((int)$row['id'])) ?>"><?= $row['status'] === 'completed' ? 'Lesen' : 'Öffnen' ?> →</a><?php if(!$row['owner_writer']||($identity!==null&&hash_equals($row['owner_writer'],$identity))): ?><a class="quiet-link" href="<?= escape(story_url((int)$row['id'], true)) ?>">Verwalten</a><?php endif; ?></div></div>
</article>
<?php endwhile; ?>
</div><p id="no-results" class="panel empty-state" hidden>Keine passende Geschichte gefunden.</p>
<?php endif; page_end(); ?>
