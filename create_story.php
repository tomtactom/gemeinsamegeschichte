<?php
declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';
$title = '';
$private = false;
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    rate_limit($conn, 'create', 10);
    $title = trim(input('title'));
    $participant = trim(input('participation_password'));
    $admin = trim(input('admin_password'));
    $private = input('is_private') === '1';
    if (!valid_title($title)) {
        $error = 'Der Titel enthält 1 bis 255 Zeichen.';
    } elseif (!valid_new_password($participant) || !valid_new_password($admin)) {
        $error = 'Verwende je 12 oder mehr Zeichen und höchstens 72 UTF-8-Bytes.';
    } elseif ($participant === $admin) {
        $error = 'Wähle zwei unterschiedliche Passwörter.';
    } else {
        $ph = password_hash($participant, PASSWORD_DEFAULT);
        $ah = password_hash($admin, PASSWORD_DEFAULT);
        $conn->execute_query('INSERT INTO stories (title, participation_password_hash, admin_password_hash, is_private) VALUES (?, ?, ?, ?)', [$title, $ph, $ah, (int)$private]);
        $id = (int)$conn->insert_id;
        $story = find_story($conn, $id);
        grant($story, 'admin');
        redirect(story_url($id, true), 'Geschichte erstellt. Hier findest du den Link zum Teilen.');
    }
}
page_start('Neue Geschichte');
?>
<h1>Neue Geschichte erstellen</h1>
<?php error_notice($error); ?>
<form method="post" action="create_story.php" class="panel">
<?php csrf_field(); ?>
<label for="title">Titel</label>
<input id="title" name="title" required maxlength="255" value="<?= escape($title) ?>">
<label for="participation">Teilnahme-Passwort</label>
<input id="participation" name="participation_password" type="password" required minlength="12" maxlength="72" autocomplete="new-password">
<label for="admin">Admin-Passwort</label>
<input id="admin" name="admin_password" type="password" required minlength="12" maxlength="72" autocomplete="new-password">
<p class="hint">Zwei unterschiedliche Passwörter mit je mindestens 12 Zeichen und maximal 72 UTF-8-Bytes.</p>
<label class="check"><input type="checkbox" name="is_private" value="1" <?= $private ? 'checked' : '' ?>> Private Geschichte (nur über den Link und mit Passwort lesbar)</label>
<button type="submit">Geschichte erstellen</button>
</form>
<?php page_end(); ?>
