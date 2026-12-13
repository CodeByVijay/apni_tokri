-- Website attribution and conversion. All tracking settings default to disabled.
CREATE TABLE website_visitors (
    id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    account_id BIGINT UNSIGNED NULL,
    last_seen_at DATETIME(6) NOT NULL,
    marketing_touches JSON NULL,
    marketing_revision INT UNSIGNED NOT NULL DEFAULT 0,
    oldest_touch_at DATETIME NULL,
    KEY website_touch_retention (oldest_touch_at),
    KEY website_visitor_retention (last_seen_at),
    CONSTRAINT website_visitor_customer FOREIGN KEY (account_id) REFERENCES customers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE website_visits (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    visitor_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    started_at DATETIME(6) NOT NULL,
    last_seen_at DATETIME(6) NOT NULL,
    landing_path VARCHAR(180) NOT NULL,
    device_category VARCHAR(12) NULL,
    KEY website_visit_cohort (started_at, id),
    KEY website_visitor_visits (visitor_id, id),
    CONSTRAINT website_visit_visitor FOREIGN KEY (visitor_id) REFERENCES website_visitors(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE website_funnel_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    visit_id BIGINT UNSIGNED NOT NULL,
    event_name VARCHAR(40) NOT NULL,
    occurred_at DATETIME(6) NOT NULL,
    dedupe_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    product_id BIGINT UNSIGNED NULL,
    variant_id BIGINT UNSIGNED NULL,
    order_id BIGINT UNSIGNED NULL,
    quantity INT UNSIGNED NULL,
    amount_paise BIGINT UNSIGNED NULL,
    cart_value_paise BIGINT UNSIGNED NULL,
    zone_id INT UNSIGNED NULL,
    band_min_m DECIMAL(11,2) NULL,
    band_max_m DECIMAL(11,2) NULL,
    free_delivery TINYINT UNSIGNED NULL,
    minimum_met TINYINT UNSIGNED NULL,
    serviceable TINYINT UNSIGNED NULL,
    reason VARCHAR(40) NULL,
    UNIQUE KEY website_event_dedupe (visit_id, event_name, dedupe_key),
    KEY website_event_stage (visit_id, event_name, id),
    KEY website_event_reporting (event_name, occurred_at, product_id, variant_id),
    KEY website_event_retention (occurred_at, id),
    CONSTRAINT website_event_visit FOREIGN KEY (visit_id) REFERENCES website_visits(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE website_order_attribution (
    order_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    visitor_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    visit_id BIGINT UNSIGNED NULL,
    created_at DATETIME(6) NOT NULL,
    marketing_observed TINYINT UNSIGNED NOT NULL DEFAULT 0,
    first_touch JSON NULL,
    last_touch JSON NULL,
    current_touch JSON NULL,
    KEY website_order_retention (created_at, order_id),
    KEY website_visit_orders (visit_id, order_id),
    KEY website_visitor_orders (visitor_id, order_id),
    CONSTRAINT website_attribution_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    CONSTRAINT website_attribution_visitor FOREIGN KEY (visitor_id) REFERENCES website_visitors(id) ON DELETE SET NULL,
    CONSTRAINT website_attribution_visit FOREIGN KEY (visit_id) REFERENCES website_visits(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO settings (setting_key, setting_value, is_encrypted) VALUES
    ('website.analytics_enabled', '0', 0),
    ('website.attribution_enabled', '0', 0),
    ('website.diagnostics_enabled', '0', 0),
    ('website.referrer_enabled', '0', 0),
    ('website.attribution_days', '30', 0),
    ('website.event_days', '90', 0),
    ('website.analytics_days', '180', 0);

UPDATE settings SET setting_value = '1.75.0-website-conversion'
WHERE setting_key = 'schema_version' AND setting_value LIKE '1.74.0%';
