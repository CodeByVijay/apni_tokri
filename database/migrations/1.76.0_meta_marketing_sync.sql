CREATE TABLE meta_marketing_accounts (
    account_id VARCHAR(25) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    name VARCHAR(191) NULL,
    currency CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NULL,
    timezone_name VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    portfolio_id VARCHAR(25) CHARACTER SET ascii COLLATE ascii_bin NULL,
    account_status INT NULL,
    checked_revision CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    connection_status VARCHAR(32) NOT NULL DEFAULT 'configured',
    permission_status VARCHAR(24) NOT NULL DEFAULT 'unknown',
    last_connected_at DATETIME NULL,
    last_verified_at DATETIME NULL,
    last_failed_at DATETIME NULL,
    last_error_code VARCHAR(40) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE meta_marketing_entities (
    account_id VARCHAR(25) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    entity_level VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    entity_id VARCHAR(25) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    campaign_id VARCHAR(25) CHARACTER SET ascii COLLATE ascii_bin NULL,
    adset_id VARCHAR(25) CHARACTER SET ascii COLLATE ascii_bin NULL,
    name VARCHAR(191) NULL,
    configured_status VARCHAR(32) NULL,
    effective_status VARCHAR(32) NULL,
    attributes JSON NOT NULL,
    synced_at DATETIME NOT NULL,
    PRIMARY KEY (account_id, entity_level, entity_id),
    KEY meta_mkt_entity_campaign (account_id, entity_level, campaign_id, entity_id),
    KEY meta_mkt_entity_adset (account_id, entity_level, adset_id, entity_id),
    CONSTRAINT meta_mkt_entity_account FOREIGN KEY (account_id) REFERENCES meta_marketing_accounts(account_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE meta_marketing_slices (
    account_id VARCHAR(25) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    series_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    report_date DATE NOT NULL,
    reporting_level VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    dataset VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    version VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    currency CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    timezone_name VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    attribution JSON NOT NULL,
    active_generation CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    published_quality VARCHAR(12) NULL,
    status VARCHAR(18) NOT NULL,
    last_error_code VARCHAR(40) NULL,
    row_count INT UNSIGNED NULL,
    attempted_at DATETIME NOT NULL,
    synced_at DATETIME NULL,
    PRIMARY KEY (account_id,series_key,report_date,reporting_level,dataset),
    KEY meta_mkt_slice_report (account_id,series_key,reporting_level,dataset,report_date),
    CONSTRAINT meta_mkt_slice_account FOREIGN KEY (account_id) REFERENCES meta_marketing_accounts(account_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE meta_marketing_insights (
    account_id VARCHAR(25) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    series_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    report_date DATE NOT NULL,
    reporting_level VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    dataset VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    generation CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    entity_id VARCHAR(25) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    dimensions_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    campaign_id VARCHAR(25) CHARACTER SET ascii COLLATE ascii_bin NULL,
    adset_id VARCHAR(25) CHARACTER SET ascii COLLATE ascii_bin NULL,
    dimensions JSON NOT NULL,
    metrics JSON NOT NULL,
    received_at DATETIME NOT NULL,
    PRIMARY KEY (account_id,series_key,report_date,reporting_level,dataset,generation,entity_id,dimensions_key),
    KEY meta_mkt_insight_retention (received_at),
    KEY meta_mkt_insight_entity (account_id,series_key,reporting_level,dataset,entity_id,report_date),
    CONSTRAINT meta_mkt_insight_slice FOREIGN KEY (account_id,series_key,report_date,reporting_level,dataset)
       REFERENCES meta_marketing_slices (account_id,series_key,report_date,reporting_level,dataset)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE meta_marketing_sync_state (
    account_id VARCHAR(25) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    revision CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    requested VARCHAR(12) NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'idle',
    checkpoint JSON NULL,
    due_at DATETIME NULL,
    last_completed_at DATETIME NULL,
    last_success_at DATETIME NULL,
    last_partial_at DATETIME NULL,
    last_failed_at DATETIME NULL,
    last_synced_date DATE NULL,
    last_synced_series_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    last_error_code VARCHAR(40) NULL,
    result JSON NULL,
    verification_result JSON NULL,
    rate_percent SMALLINT UNSIGNED NULL,
    retry_at DATETIME NULL,
    retry_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    CONSTRAINT meta_mkt_state_account FOREIGN KEY (account_id) REFERENCES meta_marketing_accounts(account_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

UPDATE settings SET setting_value = '1.76.0-meta-marketing-sync'
WHERE setting_key = 'schema_version' AND setting_value LIKE '1.75.0%';
