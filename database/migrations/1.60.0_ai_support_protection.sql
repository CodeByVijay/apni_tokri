CREATE TABLE IF NOT EXISTS ai_support_restrictions (
    subject CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    strikes SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    last_incident_at DATETIME NOT NULL,
    blocked_until DATETIME DEFAULT NULL,
    KEY idx_ai_restriction_expiry (last_incident_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS ai_support_abuse_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    category VARCHAR(24) CHARACTER SET ascii NOT NULL,
    outcome VARCHAR(16) CHARACTER SET ascii NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_ai_abuse_created (created_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS ai_support_provider_slots (
    slot TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    token CHAR(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    expires_at DATETIME DEFAULT NULL
) ENGINE=InnoDB;

INSERT IGNORE INTO ai_support_provider_slots (slot) VALUES (1), (2), (3);
