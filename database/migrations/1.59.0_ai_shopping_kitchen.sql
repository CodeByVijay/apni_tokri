-- Apply after 1.58.0. Existing reader grants on the replaced views still apply.
CREATE TABLE IF NOT EXISTS ai_support_memory (
    owner_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    conversation CHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    revision CHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    summary JSON NOT NULL,
    UNIQUE KEY uq_ai_memory_conversation (conversation),
    KEY idx_ai_memory_updated (updated_at)
) ENGINE=InnoDB;

CREATE OR REPLACE SQL SECURITY DEFINER VIEW ai_support_public_products AS
SELECT p.id, p.slug, p.name, p.short_description, p.product_type, c.name AS category_name, c.slug AS category_slug,
       (SELECT i.file_path FROM product_images i WHERE i.product_id = p.id
        ORDER BY i.is_primary DESC, i.sort_order, i.id LIMIT 1) AS image_path,
       LEFT(p.description, 1200) AS public_description,
       (SELECT LEFT(a.attr_value, 400) FROM product_attributes a WHERE a.product_id = p.id
        AND LOWER(a.attr_key) IN ('ingredients','ingredient') ORDER BY a.sort_order,a.id LIMIT 1) AS ingredients,
       (SELECT LEFT(a.attr_value, 500) FROM product_attributes a WHERE a.product_id = p.id
        AND LOWER(a.attr_key) IN ('preparation','cooking instructions','recipe') ORDER BY a.sort_order,a.id LIMIT 1) AS preparation,
       (SELECT LEFT(a.attr_value, 400) FROM product_attributes a WHERE a.product_id = p.id
        AND LOWER(a.attr_key) IN ('storage','shelf life','use-by') ORDER BY a.sort_order,a.id LIMIT 1) AS storage_note,
       (SELECT LEFT(a.attr_value, 300) FROM product_attributes a WHERE a.product_id = p.id
        AND LOWER(a.attr_key) IN ('tags', 'keywords') ORDER BY a.sort_order,a.id LIMIT 1) AS search_tags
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
            THEN 1 ELSE 0 END AS available,
       v.weight_kg, v.max_qty_per_order,
       (SELECT LEFT(GROUP_CONCAT(DISTINCT m.name ORDER BY m.name SEPARATOR ', '), 400)
        FROM product_ingredients a JOIN raw_materials m ON m.id = a.raw_material_id
        WHERE a.product_id = v.product_id AND a.variant_scope IN (0, v.id)) AS ingredients
FROM product_variants v JOIN ai_support_public_products p ON p.id = v.product_id
WHERE v.is_active = 1;
