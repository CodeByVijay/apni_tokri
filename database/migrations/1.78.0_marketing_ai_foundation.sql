CREATE TABLE IF NOT EXISTS marketing_ai_providers (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    protocol VARCHAR(24) NOT NULL,
    config JSON NOT NULL,
    active TINYINT NOT NULL DEFAULT 0,
    revision CHAR(32) CHARACTER SET ascii NOT NULL,
    removed_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS marketing_ai_models (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    provider_id BIGINT UNSIGNED NOT NULL,
    identifier VARCHAR(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    name VARCHAR(100) NOT NULL,
    active TINYINT NOT NULL DEFAULT 0,
    config JSON NOT NULL,
    revision CHAR(32) CHARACTER SET ascii NOT NULL,
    removed_at DATETIME NULL,
    verification JSON NULL,
    UNIQUE KEY uq_marketing_ai_model (provider_id,identifier),
    CONSTRAINT fk_marketing_ai_model_provider FOREIGN KEY (provider_id) REFERENCES marketing_ai_providers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS marketing_ai_conversations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    owner_id INT UNSIGNED NOT NULL,
    title VARCHAR(160) NOT NULL,
    created_at DATETIME NOT NULL,
    KEY ix_marketing_ai_conversation_owner (owner_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS marketing_ai_jobs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    owner_id INT UNSIGNED NOT NULL,
    conversation_id BIGINT UNSIGNED NULL,
    feature VARCHAR(32) NOT NULL,
    kind VARCHAR(20) NOT NULL,
    payload JSON NOT NULL,
    checkpoint JSON NULL,
    result JSON NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'queued',
    stage VARCHAR(32) NOT NULL DEFAULT 'queued',
    fingerprint CHAR(64) CHARACTER SET ascii NULL,
    attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    lease_until DATETIME NULL,
    available_at DATETIME NOT NULL,
    started_at DATETIME NULL,
    finished_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    error_code VARCHAR(48) NULL,
    UNIQUE KEY uq_marketing_ai_fingerprint (fingerprint),
    KEY ix_marketing_ai_job_ready (status,available_at,id),
    KEY ix_marketing_ai_job_owner (owner_id,id),
    KEY ix_marketing_ai_job_conversation (conversation_id,id),
    CONSTRAINT fk_marketing_ai_job_conversation FOREIGN KEY (conversation_id) REFERENCES marketing_ai_conversations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS marketing_ai_stages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    job_id BIGINT UNSIGNED NOT NULL,
    stage VARCHAR(32) NOT NULL,
    event VARCHAR(24) NOT NULL,
    detail VARCHAR(48) NULL,
    created_at DATETIME NOT NULL,
    KEY ix_marketing_ai_stage_job (job_id,id),
    CONSTRAINT fk_marketing_ai_stage_job FOREIGN KEY (job_id) REFERENCES marketing_ai_jobs(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS marketing_ai_usage (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    job_id BIGINT UNSIGNED NOT NULL,
    provider_id BIGINT UNSIGNED NOT NULL,
    model_id BIGINT UNSIGNED NOT NULL,
    feature VARCHAR(32) NOT NULL,
    expert VARCHAR(32) NOT NULL,
    retry_no SMALLINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    reserved_tokens INT UNSIGNED NOT NULL,
    input_tokens INT UNSIGNED NULL,
    output_tokens INT UNSIGNED NULL,
    tool_calls SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    duration_ms INT UNSIGNED NULL,
    status VARCHAR(32) NOT NULL,
    estimated_cost DECIMAL(20,8) NULL,
    cost_currency CHAR(3) CHARACTER SET ascii NULL,
    KEY ix_marketing_ai_usage_provider (provider_id,created_at),
    KEY ix_marketing_ai_usage_feature (feature,created_at),
    KEY ix_marketing_ai_usage_time (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

UPDATE settings SET setting_value='1.78.0-marketing-ai-foundation'
WHERE setting_key='schema_version' AND setting_value LIKE '1.77.0%';
