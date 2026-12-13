-- Optional reconciled variable cost evidence for financial reporting.
CREATE TABLE IF NOT EXISTS marketing_order_expense_evidence (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT UNSIGNED NOT NULL,
    expense_kind ENUM('delivery','gateway') NOT NULL,
    amount_inr DECIMAL(12,2) NOT NULL,
    source_reference VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    recorded_at_utc DATETIME NOT NULL,
    UNIQUE KEY uq_moee_source (order_id, expense_kind, source_reference),
    KEY idx_moee_latest (order_id, expense_kind, id DESC),
    CONSTRAINT fk_moee_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

UPDATE settings SET setting_value = '1.77.0-marketing-financial-evidence'
WHERE setting_key = 'schema_version' AND setting_value LIKE '1.76.0%';
