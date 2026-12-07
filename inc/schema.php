<?php
declare(strict_types=1);

// A cheap readiness probe avoids DDL on ordinary requests. All names are static.
function schema_ready(mysqli $db): bool {
    try {
        $db->query('SELECT s.id, s.title, s.participation_password_hash, s.admin_password_hash, s.is_private, s.status,
            s.game_mode, s.game_seed, s.round_slots, s.round_started, s.round_skip_rev, s.reveal_position, s.reveal_revision, s.next_round_id, s.turn_count, s.decision_every, s.prompt_deck, s.title_round_enabled, rp.name, sa.writer, mc.writer, s.decision_quorum, s.decision_pending, s.decision_a, s.decision_b, s.decision_choice, dv.choice, tv.candidate, s.max_sentences, s.title_pending, s.sentences_per_turn, s.play_mode, s.local_count, s.local_next, s.local_device, s.access_key, s.owner_writer, s.consent_managed, s.consent_revision, fp.choice, s.participant_finish, s.use_pixabay, s.image_attempt_at, s.private_narration, s.last_writer, s.background_image_url, s.created_at, t.id, t.story_id, t.sentence, t.created_at,
            r.bucket, r.window_start, r.attempts, w.writer, a.title, i.mime, p.cache_key, cfg.name, au.cache_key
            FROM stories s LEFT JOIN sentences t ON t.story_id = s.id LEFT JOIN rate_limits r ON 1 = 0 LEFT JOIN story_writers w ON w.story_id=s.id LEFT JOIN title_suggestions a ON a.story_id=s.id LEFT JOIN story_images i ON i.story_id=s.id LEFT JOIN pixabay_cache p ON 1=0 LEFT JOIN service_settings cfg ON 1=0 LEFT JOIN story_audio au ON 1=0 LEFT JOIN decision_votes dv ON 1=0 LEFT JOIN title_votes tv ON 1=0 LEFT JOIN round_players rp ON 1=0 LEFT JOIN sentence_authors sa ON 1=0 LEFT JOIN mission_challenges mc ON 1=0 LEFT JOIN finale_preferences fp ON 1=0 LIMIT 0');
        return true;
    } catch (mysqli_sql_exception $e) {
        if (!in_array($e->getCode(), [1054, 1146], true)) {
            throw $e;
        }
        return false;
    }
}

// Additive deployment repair only: never drop tables, remove data or change existing column types.
function ensure_schema(mysqli $db): void {
    try {
        if (schema_ready($db)) {
            return;
        }
        $database = $db->query('SELECT DATABASE() AS db')->fetch_assoc()['db'];
        $lock = hash('sha256', 'gemeinsamegeschichte.schema.' . $database);
        $acquired = $db->execute_query('SELECT GET_LOCK(?, 10) AS acquired', [$lock])->fetch_assoc()['acquired'];
        if ((int)$acquired !== 1) {
            throw new StartupException('DB-SCHEMA-BUSY', 'Die Datenbank wird gerade aktualisiert. Lade die Seite erneut.');
        }
        try {
            if (schema_ready($db)) {
                return;
            }
            $sql = file_get_contents(__DIR__ . '/../sql/schema.sql');
            if ($sql === false) {
                throw new StartupException('DB-SCHEMA', 'Die Datenbankmigration fehlt im Deployment.');
            }
            $db->multi_query($sql);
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
            if (!isset($columns['last_writer'])) {
                $db->query('ALTER TABLE stories ADD COLUMN last_writer CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL');
            }
            foreach (['game_mode'=>'VARCHAR(24) NOT NULL DEFAULT \'classic\'', 'game_seed'=>'CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL', 'round_slots'=>'TINYINT UNSIGNED NOT NULL DEFAULT 0', 'round_started'=>'BOOLEAN NOT NULL DEFAULT TRUE', 'round_skip_rev'=>'INT UNSIGNED NOT NULL DEFAULT 0', 'reveal_position'=>'INT NOT NULL DEFAULT -1', 'reveal_revision'=>'INT UNSIGNED NOT NULL DEFAULT 0', 'next_round_id'=>'INT NULL', 'turn_count'=>'INT UNSIGNED NOT NULL DEFAULT 0', 'decision_every'=>'TINYINT UNSIGNED NOT NULL DEFAULT 1', 'prompt_deck'=>"VARCHAR(16) NOT NULL DEFAULT 'mixed'", 'title_round_enabled'=>'BOOLEAN NOT NULL DEFAULT TRUE', 'decision_quorum'=>'TINYINT UNSIGNED NOT NULL DEFAULT 2', 'decision_pending'=>'BOOLEAN NOT NULL DEFAULT FALSE', 'decision_a'=>'VARCHAR(300) NULL', 'decision_b'=>'VARCHAR(300) NULL', 'decision_choice'=>'VARCHAR(300) NULL', 'image_attempt_at'=>'BIGINT UNSIGNED NOT NULL DEFAULT 0', 'private_narration'=>'BOOLEAN NOT NULL DEFAULT FALSE', 'title_pending'=>'BOOLEAN NOT NULL DEFAULT FALSE', 'sentences_per_turn'=>'TINYINT UNSIGNED NOT NULL DEFAULT 2', 'participant_finish'=>'BOOLEAN NOT NULL DEFAULT FALSE', 'use_pixabay'=>'BOOLEAN NOT NULL DEFAULT TRUE', 'play_mode'=>"ENUM('remote','local') NOT NULL DEFAULT 'remote'", 'local_count'=>'TINYINT UNSIGNED NOT NULL DEFAULT 2', 'local_next'=>'TINYINT UNSIGNED NOT NULL DEFAULT 1', 'local_device'=>'CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL', 'access_key'=>'CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL', 'owner_writer'=>'CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL', 'consent_managed'=>'BOOLEAN NOT NULL DEFAULT FALSE', 'consent_revision'=>'INT UNSIGNED NOT NULL DEFAULT 0'] as $name=>$definition) {
                if (!isset($columns[$name])) {
                    $db->query("ALTER TABLE stories ADD COLUMN $name $definition");
                }
            }
            if (!isset($columns['owner_writer'])) $db->query('ALTER TABLE stories ADD INDEX story_owner (owner_writer)');
            // Passwordless rounds created before this migration have not collected group consent.
            if (!isset($columns['consent_managed'])) {
                $db->query('UPDATE stories SET use_pixabay=0,image_attempt_at=0 WHERE is_private=1');
                $db->query('UPDATE stories SET consent_managed=1,is_private=1,use_pixabay=0,image_attempt_at=0 WHERE owner_writer IS NOT NULL AND round_slots>0');
                $db->query('DELETE i FROM story_images i JOIN stories s ON s.id=i.story_id WHERE s.use_pixabay=0');
            }
            $db->query('INSERT IGNORE INTO story_writers (story_id, writer) SELECT id, last_writer FROM stories WHERE last_writer IS NOT NULL');
            if (!schema_ready($db)) {
                throw new StartupException('DB-SCHEMA', 'Die vorhandene Datenbankstruktur benötigt eine manuelle Migration.');
            }
        } finally {
            $db->execute_query('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    } catch (mysqli_sql_exception $e) {
        throw new StartupException('DB-SCHEMA', 'Die Datenbankstruktur konnte nicht aktualisiert werden. Prüfe die Datenbankrechte oder führe die CLI-Migration aus.', $e);
    }
}
