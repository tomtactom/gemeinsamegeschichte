<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../inc/db_connect.php';
$db = connect_database();
$db->multi_query(file_get_contents(__DIR__ . '/schema.sql'));
do {
    if ($result = $db->store_result()) {
        $result->free();
    }
} while ($db->more_results() && $db->next_result());
$columns = [];
$result = $db->query('SHOW COLUMNS FROM stories');
while ($row = $result->fetch_assoc()) {
    $columns[$row['Field']] = true;
}
if (!isset($columns['max_sentences'])) {
    $db->query('ALTER TABLE stories ADD COLUMN max_sentences INT NULL');
}
if (!isset($columns['background_image_url'])) {
    $db->query('ALTER TABLE stories ADD COLUMN background_image_url VARCHAR(2048) NULL');
}
// InnoDB row locks and full Unicode are required. No records are deleted.
foreach (['stories','sentences'] as $table) {
    $db->query("ALTER TABLE " . $table . " ENGINE=InnoDB, CONVERT TO CHARACTER SET utf8mb4");
}
$result = $db->query("SHOW INDEX FROM sentences WHERE Key_name = 'story_order'");
if (!$result->num_rows) {
    $db->query('ALTER TABLE sentences ADD INDEX story_order (story_id, created_at, id)');
}
require_once __DIR__ . '/../inc/schema.php';
ensure_schema($db);
echo "Migration abgeschlossen.\n";
