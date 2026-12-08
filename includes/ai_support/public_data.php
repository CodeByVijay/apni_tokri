<?php

declare(strict_types=1);

final class AiSupportPublicData
{
    public static function source(): string
    {
        $config = App::config()['ai_support'] ?? [];
        $source = $config['public_data_source'] ?? 'views';
        $user = (string) ($config['reader']['user'] ?? '');
        $password = (string) ($config['reader']['password'] ?? '');
        if (!in_array($source, ['views', 'queries'], true)
            || ($user === '' && $password !== '')
            || ($user !== '' && ($source !== 'views' || $user === (App::config()['database']['user'] ?? '')))) {
            throw new RuntimeException('Invalid AI public-data source or reader configuration.');
        }

        return $source;
    }

    private static function db(): PDO
    {
        static $reader;
        if ($reader instanceof PDO) {
            return $reader;
        }
        self::source();
        $config = App::config()['ai_support']['reader'] ?? [];
        if (($config['user'] ?? '') === '') {
            return Database::pdo();
        }
        $database = App::config()['database'];
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $database['host'] ?? '127.0.0.1', $database['port'] ?? 3306, $database['name']);
        $reader = new PDO($dsn, $config['user'], $config['password'] ?? '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $timezone = Database::sessionTimeZone();
        $reader->exec('SET time_zone = ' . $reader->quote($timezone));

        return $reader;
    }

    private static function prepare(string $sql, array $sources): PDOStatement
    {
        if (self::source() === 'queries') {
            static $projections;
            $projections ??= require __DIR__ . '/public_queries.php';
            $definitions = array_map(static fn ($source) => $projections[$source], $sources);
            $sql = 'WITH RECURSIVE ' . implode(",\n", $definitions) . "\n" . $sql;
        }

        return self::db()->prepare($sql);
    }

    public static function verifySource(): void
    {
        $catalogue = ['categories', 'products', 'variants', 'offers'];
        self::prepare('SELECT v.selling_price, v.available, o.target_name FROM ai_support_public_variants v
                       LEFT JOIN ai_support_public_offers o ON 1 = 0 LIMIT 0', $catalogue)->execute();
        self::prepare('SELECT k.answer, d.name, p.slug FROM ai_support_public_knowledge k
                       JOIN ai_support_public_delivery d ON 1 = 0 JOIN ai_support_public_policies p ON 1 = 0 LIMIT 0',
            ['knowledge', 'delivery', 'policies'])->execute();
    }

    public static function knowledge(string $question): ?string
    {
        // Match an exact public FAQ or a deliberately configured full keyword phrase.
        $question = trim((string) preg_replace('/[^\p{L}\p{M}\p{N} ]/u', ' ', mb_strtolower($question)));
        $question = (string) preg_replace('/\s+/u', ' ', $question);
        $stmt = self::prepare(
            "SELECT question, answer, keywords FROM ai_support_public_knowledge
             WHERE TRIM(LOWER(REGEXP_REPLACE(question, '[[:punct:]]+', ' '))) = ?
                OR EXISTS (
                    SELECT 1 FROM JSON_TABLE(CONCAT('[', REPLACE(JSON_QUOTE(keywords), ',', '\",\"'), ']'),
                       '$[*]' COLUMNS (phrase VARCHAR(500) PATH '$')) AS keyword
                    WHERE LOCATE(' ', TRIM(keyword.phrase)) > 0
                      AND LOCATE(CONCAT(' ', TRIM(LOWER(keyword.phrase)), ' '), CONCAT(' ', ?, ' ')) > 0
                )
             ORDER BY source_priority, (TRIM(LOWER(REGEXP_REPLACE(question, '[[:punct:]]+', ' '))) = ?) DESC, id DESC LIMIT 12", ['knowledge']
        );
        $stmt->execute([$question, $question, $question]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $phrases = array_merge([$row['question']], explode(',', $row['keywords']));
            foreach ($phrases as $phrase) {
                $phrase = trim((string) preg_replace('/[^\p{L}\p{M}\p{N} ]+/u', ' ', mb_strtolower($phrase)));
                $phrase = (string) preg_replace('/\s+/u', ' ', $phrase);
                if ($phrase !== '' && ($question === $phrase || (str_contains($phrase, ' ') && str_contains(' ' . $question . ' ', ' ' . $phrase . ' ')))) {
                    return self::plain($row['answer'], 1200);
                }
            }
        }

        return null;
    }

    public static function products(array $terms, bool $browse, ?float $budget, bool $readyOnly = false, string $category = ''): array
    {
        if ($terms === [] && !$browse) {
            return [];
        }
        $matches = [];
        $params = [];
        foreach (array_slice($terms, 0, 10) as $term) {
            $match = "CONCAT_WS(' ', p.name, p.slug, p.category_name, p.category_slug, p.product_type,
                        p.short_description, p.public_description, p.ingredients, p.search_tags) LIKE ? ESCAPE '!'";
            $escaped = strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']);
            $matches[] = $match;
            $params[] = '%' . $escaped . '%';
            if (preg_match('/^[a-z]{5,}$/D', $term)) {
                $matches[] = $match;
                $params[] = '%' . substr($escaped, 0, 3) . '%';
            }
        }
        $where = $matches === [] ? '1 = 1' : '(' . implode(' OR ', $matches) . ')';
        if ($category !== '') {
            $where .= ' AND p.category_slug = ?';
            $params[] = $category;
        }
        if ($readyOnly) {
            $where .= " AND (LOWER(CONCAT_WS(' ', p.name, p.slug, p.category_name, p.category_slug, p.product_type, p.short_description,
                                          p.public_description, p.search_tags)) REGEXP ?
                         OR (p.product_type <> 'fresh' AND LOWER(p.name) REGEXP ?))";
            $params[] = AiSupportKitchen::READY_MARKER;
            $params[] = AiSupportKitchen::KIT_MARKER;
        }
        if ($readyOnly || $budget !== null) {
            $where .= ' AND EXISTS (SELECT 1 FROM ai_support_public_variants v WHERE v.product_id = p.id
                                     AND v.available = 1 AND v.selling_price > 0';
            if ($budget !== null) {
                $where .= ' AND v.selling_price * v.minimum_order <= ?';
                $params[] = $budget;
            }
            $where .= ')';
        }
        $rows = self::productRows($where, $params, 48);

        return self::hydrate($rows, $budget);
    }

    public static function categories(): array
    {
        $stmt = self::prepare(
            'SELECT DISTINCT category_slug AS slug, category_name AS name FROM ai_support_public_products ORDER BY name LIMIT 16',
            ['categories', 'products']
        );
        $stmt->execute();

        return array_values(array_filter(array_map(static fn ($row) => [
            'slug' => AiSupportContext::slug($row['slug']) ? $row['slug'] : '',
            'name' => self::plain($row['name'], 80),
        ], $stmt->fetchAll()), static fn ($row) => $row['slug'] !== '' && $row['name'] !== ''));
    }

    public static function searchKnowledge(array $terms): array
    {
        if ($terms === []) {
            return [];
        }
        $matches = implode(' + ', array_fill(0, count($terms), "(LOWER(CONCAT_WS(' ', question, keywords)) LIKE ? ESCAPE '!')"));
        $stmt = self::prepare(
            'SELECT question, answer, (' . $matches . ') AS relevance FROM ai_support_public_knowledge
             HAVING relevance > 0 ORDER BY relevance DESC, source_priority, id DESC LIMIT 4', ['knowledge']
        );
        $stmt->execute(array_map(static fn ($term) => '%' . strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%', $terms));

        return array_values(array_filter(array_map(static fn ($row) => [
            'question' => self::plain($row['question'], 150), 'answer' => self::plain($row['answer'], 600),
        ], $stmt->fetchAll()), static fn ($row) => $row['answer'] !== ''));
    }

    public static function bySlugs(array $slugs): array
    {
        $slugs = array_slice(array_values(array_unique(array_filter($slugs, static function ($slug): bool {
            return is_string($slug) && (bool) preg_match('/^[a-z0-9_-]{1,180}$/iD', $slug);
        }))), 0, 36);
        if ($slugs === []) {
            return [];
        }
        $rows = self::productRows('p.slug IN (' . implode(',', array_fill(0, count($slugs), '?')) . ')', $slugs, 36);
        $cards = self::hydrate($rows, null);

        return array_replace(array_intersect_key(array_flip($slugs), $cards), $cards);
    }

    private static function productRows(string $where, array $params, int $limit): array
    {
        $stmt = self::prepare(
            'SELECT p.id, p.slug, p.name, p.short_description, p.public_description, p.image_path, p.product_type,
                    p.category_name, p.category_slug, p.ingredients, p.preparation, p.storage_note, p.search_tags
             FROM ai_support_public_products p WHERE ' . $where . ' ORDER BY p.name, p.id LIMIT ' . $limit, ['categories', 'products', 'variants']
        );
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    private static function hydrate(array $rows, ?float $budget): array
    {
        if ($rows === []) {
            return [];
        }
        $ids = array_column($rows, 'id');
        $variants = self::prepare(
            'SELECT id, product_id, label, selling_price, available, minimum_order, max_qty_per_order, weight_kg, ingredients
             FROM ai_support_public_variants WHERE product_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')
             ORDER BY available DESC, selling_price, id', ['categories', 'products', 'variants']
        );
        $variants->execute($ids);
        $packs = [];
        foreach ($variants->fetchAll() as $pack) {
            $price = (float) $pack['selling_price'];
            $min = (int) $pack['minimum_order'];
            $productId = $pack['product_id'];
            if ($price <= 0 || count($packs[$productId] ?? []) >= 8
                || ($budget !== null && (!$pack['available'] || $price * $min > $budget))) {
                continue;
            }
            $packs[$productId][] = [
                'label' => self::plain($pack['label'], 100), 'price' => $price, 'available' => (bool) $pack['available'],
                'variant' => (string) $pack['id'], 'minimum' => $min,
                'maximum' => min(99, (int) ($pack['max_qty_per_order'] ?? 99)),
                'weight_kg' => (float) $pack['weight_kg'], 'ingredients' => self::plain($pack['ingredients'], 350),
            ];
        }
        $cards = [];
        foreach ($rows as $row) {
            $name = self::plain($row['name'], 150);
            if (empty($packs[$row['id']]) || $name === '' || !preg_match('/^[a-z0-9_-]+$/iD', $row['slug'])) {
                continue;
            }
            $image = ltrim((string) $row['image_path'], '/');
            $image = preg_match('~^(?:uploads/(?:products|media)/|assets/images/)[a-z0-9_/.-]+$~iD', $image)
                && !str_contains($image, '..') ? asset_url($image) : asset_url('assets/images/logo-placeholder.svg');
            $cards[$row['slug']] = [
                'slug' => $row['slug'], 'name' => $name, 'description' => self::plain($row['short_description'], 180),
                'image' => $image, 'url' => catalogue_product_url($row), 'packs' => $packs[$row['id']],
                'type' => $row['product_type'], 'category' => self::plain($row['category_name'], 80),
                'category_slug' => $row['category_slug'],
                'ingredients' => self::plain($row['ingredients'], 350), 'details' => self::plain($row['public_description'], 900),
                'tags' => self::plain($row['search_tags'], 300), 'preparation' => self::plain($row['preparation'], 500), 'storage' => self::plain($row['storage_note'], 350),
            ];
        }

        return $cards;
    }

    public static function cards(array $cards): array
    {
        return array_values(array_map(static function (array $card): array {
            $public = array_intersect_key($card, array_flip(['slug', 'name', 'description', 'image', 'url', 'packs', 'suggested']));
            $public['packs'] = array_map(static fn ($pack) => array_diff_key($pack, ['ingredients' => true]), $card['packs']);

            return $public;
        }, $cards));
    }

    public static function delivery(): array
    {
        $stmt = self::prepare('SELECT DISTINCT name FROM ai_support_public_delivery ORDER BY name LIMIT 8', ['delivery']);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return array_values(array_filter(array_map(static fn ($name) => self::plain($name, 100), $rows)));
    }

    public static function policies(): array
    {
        $stmt = self::prepare('SELECT slug, title FROM ai_support_public_policies ORDER BY slug LIMIT 9', ['policies']);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $links = [];
        foreach ($rows as $row) {
            $title = self::plain($row['title'], 100);
            if ($title !== '') {
                $links[] = ['label' => $title, 'url' => url_base() . '/page/' . rawurlencode($row['slug'])];
            }
        }

        return $links;
    }

    public static function offers(): array
    {
        $stmt = self::prepare(
            'SELECT name, scope, discount_type, discount_value, min_cart_value, max_discount, target_name
             FROM ai_support_public_offers ORDER BY ends_at IS NULL, ends_at, id DESC LIMIT 4', ['categories', 'products', 'variants', 'offers']
        );
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $lines = [];
        foreach ($rows as $offer) {
            $name = self::plain($offer['name'], 100);
            if ($name === '') {
                continue;
            }
            $value = (float) $offer['discount_value'];
            $discount = $offer['discount_type'] === 'percent' ? $value . '%' : catalogue_format_price($value);
            $target = $offer['scope'] === 'first_order' ? 'first paid order' : self::plain($offer['target_name'], 140);
            $line = $name . ' · ' . $discount . ' off';
            if ($target !== '') {
                $line .= ' · ' . $target;
            }
            if ((float) $offer['min_cart_value'] > 0) {
                $line .= ' · minimum ' . catalogue_format_price((float) $offer['min_cart_value']);
            }
            if ((float) $offer['max_discount'] > 0) {
                $line .= ' · up to ' . catalogue_format_price((float) $offer['max_discount']);
            }
            $lines[] = $line;
        }

        return $lines;
    }

    private static function plain(?string $value, int $limit): string
    {
        $text = trim(strip_tags(html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        return AiSupportService::denied($text) ? '' : mb_substr($text, 0, $limit);
    }
}
