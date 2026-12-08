CREATE TABLE IF NOT EXISTS ai_support_knowledge (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    question VARCHAR(300) NOT NULL,
    answer TEXT NOT NULL,
    category VARCHAR(100) NOT NULL DEFAULT '',
    keywords VARCHAR(500) NOT NULL DEFAULT '',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ai_support_turns (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    conversation CHAR(24) NOT NULL,
    usage_date DATE NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    question TEXT NOT NULL,
    answer TEXT NOT NULL,
    model VARCHAR(191) NOT NULL DEFAULT '',
    status ENUM('success', 'failed') NOT NULL,
    api_request TINYINT UNSIGNED NOT NULL DEFAULT 0,
    input_tokens INT UNSIGNED NOT NULL DEFAULT 0,
    output_tokens INT UNSIGNED NOT NULL DEFAULT 0,
    cache_read_tokens INT UNSIGNED NOT NULL DEFAULT 0,
    cache_write_tokens INT UNSIGNED NOT NULL DEFAULT 0,
    elapsed_ms INT UNSIGNED NOT NULL,
    KEY idx_ai_support_created (created_at),
    KEY idx_ai_support_usage (usage_date, api_request),
    KEY idx_ai_support_conversation (conversation, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ai_support_limits (
    scope VARCHAR(12) NOT NULL,
    bucket VARCHAR(96) NOT NULL,
    used INT UNSIGNED NOT NULL DEFAULT 0,
    expires_at DATETIME NOT NULL,
    PRIMARY KEY (scope, bucket),
    KEY idx_ai_support_limit_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ai_support_usage (
    usage_date DATE NOT NULL PRIMARY KEY,
    requests INT UNSIGNED NOT NULL DEFAULT 0,
    failures INT UNSIGNED NOT NULL DEFAULT 0,
    input_tokens BIGINT UNSIGNED NOT NULL DEFAULT 0,
    output_tokens BIGINT UNSIGNED NOT NULL DEFAULT 0,
    cache_read_tokens BIGINT UNSIGNED NOT NULL DEFAULT 0,
    cache_write_tokens BIGINT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE OR REPLACE SQL SECURITY DEFINER VIEW ai_support_public_categories AS
WITH RECURSIVE published_categories AS (
    SELECT id, name, slug, 1 AS depth
    FROM categories WHERE parent_id IS NULL AND status = 'published'
    UNION ALL
    SELECT c.id, c.name, c.slug, parent.depth + 1
    FROM categories c JOIN published_categories parent ON parent.id = c.parent_id
    WHERE c.status = 'published' AND parent.depth < 32
)
SELECT id, name, slug FROM published_categories;

CREATE OR REPLACE SQL SECURITY DEFINER VIEW ai_support_public_products AS
SELECT p.id, p.slug, p.name, p.short_description, p.product_type, c.name AS category_name, c.slug AS category_slug,
       (SELECT i.file_path FROM product_images i WHERE i.product_id = p.id
        ORDER BY i.is_primary DESC, i.sort_order, i.id LIMIT 1) AS image_path
FROM products p JOIN ai_support_public_categories c ON c.id = p.category_id
WHERE p.status = 'published';

-- The projection exposes only the result of the storefront minimum/availability check.
CREATE OR REPLACE SQL SECURITY DEFINER VIEW ai_support_public_variants AS
SELECT v.id, v.product_id, v.name AS label,
       CASE WHEN v.sale_price > 0 AND v.sale_price < v.price THEN v.sale_price ELSE v.price END AS selling_price,
       GREATEST(v.min_qty_per_order, 1) AS minimum_order,
       CASE WHEN v.price > 0 AND (v.max_qty_per_order IS NULL OR v.max_qty_per_order >= GREATEST(v.min_qty_per_order, 1))
             AND v.stock_qty - (SELECT COALESCE(SUM(r.qty), 0) FROM subscription_stock_reservations r
                                WHERE r.variant_id = v.id AND r.status = 'held') >= GREATEST(v.min_qty_per_order, 1)
            THEN 1 ELSE 0 END AS available
FROM product_variants v JOIN ai_support_public_products p ON p.id = v.product_id
WHERE v.is_active = 1;

CREATE OR REPLACE SQL SECURITY DEFINER VIEW ai_support_public_knowledge AS
SELECT id, question, answer, keywords, 1 AS source_priority
FROM ai_support_knowledge WHERE is_active = 1
UNION ALL
SELECT f.id, f.question, f.answer, '', 2
FROM faqs f LEFT JOIN faq_categories c ON c.id = f.category_id
WHERE f.is_active = 1 AND (c.id IS NULL OR c.is_active = 1);

CREATE OR REPLACE SQL SECURITY DEFINER VIEW ai_support_public_delivery AS
SELECT name FROM delivery_zones WHERE is_active = 1;

CREATE OR REPLACE SQL SECURITY DEFINER VIEW ai_support_public_policies AS
SELECT slug, title FROM cms_pages
WHERE status = 'published' AND visibility = 'public'
  AND slug IN ('refund-policy', 'refund-and-cancellation-policy', 'refund-cancellation-policy',
               'return-refund-policy', 'cancellation-policy', 'shipping-policy', 'delivery-policy',
               'terms-and-conditions', 'terms-of-service');

CREATE OR REPLACE SQL SECURITY DEFINER VIEW ai_support_public_offers AS
SELECT o.id, o.name, o.scope, o.discount_type, o.discount_value, o.min_cart_value, o.max_discount, o.ends_at,
       CASE o.scope WHEN 'category' THEN c.name WHEN 'product' THEN p.name
            WHEN 'variant' THEN CONCAT(vp.name, ' — ', v.label) ELSE NULL END AS target_name
FROM offers o
LEFT JOIN ai_support_public_categories c ON o.scope = 'category' AND c.id = o.target_id
LEFT JOIN ai_support_public_products p ON o.scope = 'product' AND p.id = o.target_id
LEFT JOIN ai_support_public_variants v ON o.scope = 'variant' AND v.id = o.target_id
LEFT JOIN ai_support_public_products vp ON vp.id = v.product_id
WHERE o.is_active = 1 AND (o.starts_at IS NULL OR o.starts_at <= NOW()) AND (o.ends_at IS NULL OR o.ends_at >= NOW())
  AND NOT EXISTS (SELECT 1 FROM offer_customer_assignments a WHERE a.offer_id = o.id)
  AND (o.scope IN ('store', 'first_order') OR c.id IS NOT NULL OR p.id IS NOT NULL OR v.id IS NOT NULL);
