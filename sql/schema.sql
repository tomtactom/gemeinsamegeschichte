-- New installations. Existing installations: use migrate.php.
CREATE TABLE IF NOT EXISTS stories (
    id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(255) NOT NULL,
    participation_password_hash VARCHAR(255) NOT NULL,
    admin_password_hash VARCHAR(255) NOT NULL,
    is_private BOOLEAN NOT NULL DEFAULT FALSE,
    status ENUM('ongoing','completed','locked') NOT NULL DEFAULT 'ongoing',
    max_sentences INT NULL,
    title_pending BOOLEAN NOT NULL DEFAULT FALSE,
    sentences_per_turn TINYINT UNSIGNED NOT NULL DEFAULT 2,
    play_mode ENUM('remote','local') NOT NULL DEFAULT 'remote',
    game_mode VARCHAR(24) NOT NULL DEFAULT 'classic',
    game_seed CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    decision_quorum TINYINT UNSIGNED NOT NULL DEFAULT 2,
    decision_pending BOOLEAN NOT NULL DEFAULT FALSE,
    decision_a VARCHAR(300) NULL,
    decision_b VARCHAR(300) NULL,
    decision_choice VARCHAR(300) NULL,
    local_count TINYINT UNSIGNED NOT NULL DEFAULT 2,
    local_next TINYINT UNSIGNED NOT NULL DEFAULT 1,
    local_device CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    access_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    participant_finish BOOLEAN NOT NULL DEFAULT FALSE,
    use_pixabay BOOLEAN NOT NULL DEFAULT TRUE,
    image_attempt_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
    private_narration BOOLEAN NOT NULL DEFAULT FALSE,
    last_writer CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    background_image_url VARCHAR(2048) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS sentences (
    id INT AUTO_INCREMENT PRIMARY KEY,
    story_id INT NOT NULL,
    sentence TEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX story_order (story_id, created_at, id),
    FOREIGN KEY (story_id) REFERENCES stories(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS rate_limits (
    bucket CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    window_start BIGINT UNSIGNED NOT NULL,
    attempts INT UNSIGNED NOT NULL,
    PRIMARY KEY (bucket, window_start),
    INDEX rate_expiry (window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS story_writers (
    story_id INT NOT NULL,
    writer CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (story_id, writer),
    FOREIGN KEY (story_id) REFERENCES stories(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS title_suggestions (
    story_id INT NOT NULL,
    writer CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    title VARCHAR(255) NOT NULL,
    PRIMARY KEY (story_id, writer),
    FOREIGN KEY (story_id, writer) REFERENCES story_writers(story_id, writer) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS story_images (
    story_id INT PRIMARY KEY,
    mime VARCHAR(32) NOT NULL,
    image MEDIUMBLOB NOT NULL,
    source_url VARCHAR(2048) NULL,
    FOREIGN KEY (story_id) REFERENCES stories(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS pixabay_cache (
    cache_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    response MEDIUMTEXT NOT NULL,
    expires_at BIGINT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS service_settings (
    name VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    value TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS story_audio (
    story_id INT NOT NULL,
    cache_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    audio MEDIUMBLOB NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (story_id,cache_key),
    FOREIGN KEY (story_id) REFERENCES stories(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS decision_votes (
    story_id INT NOT NULL, version INT NOT NULL,
    voter CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    choice TINYINT UNSIGNED NOT NULL,
    PRIMARY KEY(story_id,version,voter),
    FOREIGN KEY(story_id) REFERENCES stories(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS title_votes (
    story_id INT NOT NULL,
    voter CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    candidate CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY(story_id,voter),
    FOREIGN KEY(story_id) REFERENCES stories(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
