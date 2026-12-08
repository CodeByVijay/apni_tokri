-- Apply after 1.60.0. Only the application connection needs access to this table.
CREATE TABLE IF NOT EXISTS ai_support_transcript (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    conversation CHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    turn_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    asked_at BIGINT UNSIGNED NOT NULL,
    payload MEDIUMTEXT CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    UNIQUE KEY uq_ai_transcript_turn (conversation, turn_id),
    KEY idx_ai_transcript_order (conversation, id),
    KEY idx_ai_transcript_expiry (asked_at),
    CONSTRAINT fk_ai_transcript_conversation FOREIGN KEY (conversation)
        REFERENCES ai_support_memory (conversation) ON DELETE CASCADE
) ENGINE=InnoDB;
