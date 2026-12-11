<?php

declare(strict_types=1);

// Fixed read-only projections for hosts that cannot create the public views.
// Keep these definitions in parity with the 1.58.0 and 1.59.0 public view migrations.
return [
    'categories' => <<<'SQL'
published_categories AS (
    SELECT id, name, slug, 1 AS depth
    FROM categories WHERE parent_id IS NULL AND status = 'published'
    UNION ALL
    SELECT c.id, c.name, c.slug, parent.depth + 1
    FROM categories c JOIN published_categories parent ON parent.id = c.parent_id
    WHERE c.status = 'published' AND parent.depth < 32
),
ai_support_public_categories AS (
SELECT id, name, slug FROM published_categories)
SQL,
    'products' => <<<'SQL'
ai_support_public_products AS (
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
WHERE p.status = 'published'
)
SQL,
    'variants' => <<<'SQL'
ai_support_public_variants AS (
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
WHERE v.is_active = 1
)
SQL,
    'knowledge' => <<<'SQL'
ai_support_public_knowledge AS (
SELECT id, question, answer, keywords, 1 AS source_priority
FROM ai_support_knowledge WHERE is_active = 1
UNION ALL
SELECT f.id, f.question, f.answer, '', 2
FROM faqs f LEFT JOIN faq_categories c ON c.id = f.category_id
WHERE f.is_active = 1 AND (c.id IS NULL OR c.is_active = 1)
)
SQL,
    'delivery' => <<<'SQL'
ai_support_public_delivery AS (
SELECT name FROM delivery_zones WHERE is_active = 1
)
SQL,
    'policies' => <<<'SQL'
ai_support_public_policies AS (
SELECT slug, title FROM cms_pages
WHERE status = 'published' AND visibility = 'public'
  AND slug IN ('refund-policy', 'refund-and-cancellation-policy', 'refund-cancellation-policy',
               'return-refund-policy', 'cancellation-policy', 'shipping-policy', 'delivery-policy',
               'terms-and-conditions', 'terms-of-service')
)
SQL,
    'offers' => <<<'SQL'
ai_support_public_offers AS (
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
  AND (o.scope IN ('store', 'first_order') OR c.id IS NOT NULL OR p.id IS NOT NULL OR v.id IS NOT NULL)
)
SQL,
];
