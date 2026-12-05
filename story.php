<?php
declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';
$id = story_id();
$story = find_story($conn, $id);
$error = '';
$sentence = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = input('action');
    if ($action === 'login') {
        if (login($conn, $story, 'participation', input('password'))) {
            redirect(story_url($id));
        }
        $error = 'Teilnahme-Passwort nicht korrekt.';
    } elseif ($action === 'logout') {
        unset($_SESSION['grants']['participation'][$id]);
        session_regenerate_id(true);
        redirect(story_url($id));
    } elseif ($action === 'add') {
        if (!can_write($story)) {
            fail(403, 'Teilnahme-Passwort erforderlich.');
        }
        rate_limit($conn, 'contribution:' . $id, 30);
        $sentence = input('sentence');
        $normalized = normalize_sentence($sentence);
        if ($normalized === null) {
            $error = 'Der Beitrag enthält 1 bis 300 Zeichen einschließlich Satzzeichen.';
        } else {
            $conn->begin_transaction();
            try {
                $story = find_story($conn, $id, true);
                if (!can_write($story) || $story['status'] !== 'ongoing') {
                    $conn->rollback();
                    fail(409, 'Die Geschichte ist aktuell nicht beschreibbar.');
                }
                $count = contribution_count($conn, $id);
                $max = $story['max_sentences'];
                if ($max !== null && $count >= (int)$max) {
                    $conn->execute_query("UPDATE stories SET status = 'completed' WHERE id = ?", [$id]);
                    $conn->commit();
                    analyze_and_set_background($conn, $id);
                    redirect(story_url($id), 'Die Geschichte ist abgeschlossen.');
                }
                $conn->execute_query('INSERT INTO sentences (story_id, sentence) VALUES (?, ?)', [$id, $normalized]);
                $complete = $max !== null && $count + 1 >= (int)$max;
                if ($complete) {
                    $conn->execute_query("UPDATE stories SET status = 'completed' WHERE id = ?", [$id]);
                }
                $conn->commit();
            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }
            if ($complete) {
                analyze_and_set_background($conn, $id);
            }
            redirect(story_url($id), $complete ? 'Beitrag gespeichert. Die Geschichte ist abgeschlossen.' : 'Beitrag gespeichert.');
        }
    } else {
        fail(400, 'Unbekannte Aktion.');
    }
}
$read = can_read($story);
$write = can_write($story);
page_start($read ? $story['title'] : 'Private Geschichte');
?>
<h1><?= escape($read ? $story['title'] : 'Private Geschichte') ?></h1>
<?php error_notice($error); ?>
<?php if ($read): ?>
<p class="hint"><?= escape(status_label($story['status'])) ?></p>
<?php if ($story['status'] === 'completed'): ?>
<article class="completed-story">
<?php if (!$story['is_private'] && ($image = safe_image_url($story['background_image_url'] ?? null)) !== null): ?>
<img class="story-image" src="<?= escape($image) ?>" alt="" referrerpolicy="no-referrer">
<?php endif; ?>
<h2>Die gemeinsame Geschichte</h2>
<?php $rows = $conn->execute_query('SELECT sentence FROM sentences WHERE story_id = ? ORDER BY created_at ASC, id ASC', [$id]); ?>
<p><?php while ($row = $rows->fetch_assoc()): ?><?= escape($row['sentence']) ?> <?php endwhile; ?></p>
</article>
<?php else: ?>
<section class="panel">
<h2>Letzter Beitrag</h2>
<?php $last = $conn->execute_query('SELECT sentence FROM sentences WHERE story_id = ? ORDER BY created_at DESC, id DESC LIMIT 1', [$id])->fetch_assoc(); ?>
<p><?= escape($last['sentence'] ?? 'Beginne die gemeinsame Geschichte.') ?></p>
</section>
<?php if ($story['status'] === 'ongoing' && $write): ?>
<form method="post" action="<?= escape(story_url($id)) ?>" class="panel">
<?php csrf_field(); ?><input type="hidden" name="action" value="add">
<label for="sentence">Dein nächster Beitrag</label>
<textarea id="sentence" name="sentence" rows="4" required maxlength="300"><?= escape($sentence) ?></textarea>
<p class="hint">Maximal 300 Zeichen einschließlich Satzzeichen.</p>
<button type="submit">Beitrag hinzufügen</button>
</form>
<?php endif; endif; endif; ?>
<?php if (!$read || ($story['status'] === 'ongoing' && !$write)): ?>
<form method="post" action="<?= escape(story_url($id)) ?>" class="panel">
<?php csrf_field(); ?><input type="hidden" name="action" value="login">
<label for="password">Teilnahme-Passwort</label>
<input id="password" name="password" type="password" required autocomplete="current-password">
<button type="submit">Anmelden</button>
</form>
<?php endif; ?>
<?php if (authorized($story, 'participation')): ?>
<form method="post" action="<?= escape(story_url($id)) ?>"><?php csrf_field(); ?><button name="action" value="logout" type="submit">Teilnahme abmelden</button></form>
<?php endif; ?>
<p><a href="<?= escape(story_url($id, true)) ?>">Geschichte verwalten</a></p>
<?php page_end(); ?>
