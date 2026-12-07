<?php
declare(strict_types=1);
require_once __DIR__ . '/../inc/db_connect.php';
require_once __DIR__ . '/../inc/schema.php';
$db = connect_database();
// Disposable CI database only; guard against accidental use on another database.
if ($db->query('SELECT DATABASE() AS db')->fetch_assoc()['db'] !== 'stories_test') {
    throw new RuntimeException('Expected disposable stories_test database');
}
$db->query("CREATE TABLE stories (
    id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(255) NOT NULL,
    participation_password_hash VARCHAR(255) NOT NULL, admin_password_hash VARCHAR(255) NOT NULL,
    is_private BOOLEAN DEFAULT FALSE, status ENUM('ongoing','completed','locked') DEFAULT 'ongoing',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$db->query("CREATE TABLE sentences (
    id INT AUTO_INCREMENT PRIMARY KEY, story_id INT NOT NULL, sentence TEXT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (story_id) REFERENCES stories(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$db->execute_query('INSERT INTO stories (title,participation_password_hash,admin_password_hash,status) VALUES (?,?,?,?)',
    ['Migrationstest', password_hash('legacy-participant', PASSWORD_DEFAULT), password_hash('legacy-admin', PASSWORD_DEFAULT),'completed']);
$id = $db->insert_id;
$db->execute_query('INSERT INTO sentences (story_id,sentence) VALUES (?,?)', [$id,'Alter Beitrag.']);
if (schema_ready($db)) {
    throw new RuntimeException('Legacy schema unexpectedly ready');
}
ensure_schema($db);
ensure_schema($db);
if (!schema_ready($db) || $db->execute_query('SELECT sentence FROM sentences WHERE story_id = ?', [$id])->fetch_assoc()['sentence'] !== 'Alter Beitrag.') {
    throw new RuntimeException('Migration did not preserve data');
}
echo "Legacy automatic migration passed\n";
