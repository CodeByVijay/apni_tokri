<?php

declare(strict_types=1);

final class AiSupportTools
{
    private const SECTIONS = ['business', 'knowledge', 'policies', 'offers', 'delivery'];

    private array $catalogue = [];
    private array $details = [];
    private array $packs = [];
    private array $facts = [];
    private array $links = [];
    private array $cache = [];

    public function __construct(private readonly array $settings, private readonly ?string $pin)
    {
    }

    public function definitions(): array
    {
        $terms = ['type' => 'array', 'maxItems' => 8, 'items' => ['type' => 'string', 'maxLength' => 48]];
        $tools = [
            self::definition('search_products',
                'Find public products, substitutes or ready-to-cook kits after understanding the request. Use a few specific catalogue search terms in English or local spellings, including synonyms. Use empty terms to browse. Results show actual pack IDs, prices and availability.',
                ['terms' => $terms, 'exclude' => $terms, 'category' => ['type' => 'string'],
                    'budget' => ['type' => 'number', 'minimum' => 0.01, 'maximum' => 20000], 'ready_only' => ['type' => 'boolean']]),
            self::definition('product_details',
                'Fetch exact public slugs from earlier messages, the current page, or search results. Use for ingredients, preparation, serving information, pack comparison, price and availability. Check facts here before citing a named kit recipe.',
                ['slugs' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 4, 'items' => ['type' => 'string']]], ['slugs']),
            self::definition('product_categories', 'List published product categories with their exact slugs.', []),
            self::definition('store_information',
                'Look up public business facts or FAQ entries, public policies, public offers, or general delivery coverage. Only a postal code already supplied by the customer can be checked. No private orders, tickets, carts, or customer records are available.',
                ['section' => ['type' => 'string', 'enum' => self::SECTIONS], 'terms' => $terms], ['section']),
        ];

        if ($this->settings['shopping'] !== '1') {
            return array_slice($tools, -1);
        }

        return $tools;
    }

    private static function definition(string $name, string $description, array $properties, array $required = []): array
    {
        return ['name' => $name, 'description' => $description, 'input_schema' => [
            'type' => 'object', 'properties' => (object) $properties, 'required' => $required, 'additionalProperties' => false,
        ]];
    }

    public function run(array $call, array $state): array
    {
        $input = $this->arguments($call['name'], $call['input']);
        if ($input === null) {
            return $this->response($call, [], ['error' => 'Unsupported function or invalid arguments.'], true);
        }
        $key = $call['name'] . ':' . json_encode($input, JSON_THROW_ON_ERROR);
        if (!isset($this->cache[$key])) {
            $this->cache[$key] = match ($call['name']) {
                'search_products' => $this->search($input, $state),
                'product_details' => $this->project(AiSupportPublicData::bySlugs($input['slugs']), true),
                'product_categories' => ['categories' => AiSupportPublicData::categories()],
                'store_information' => $this->store($input['section'], $input['terms'] ?? []),
            };
        }

        return $this->response($call, $input, $this->cache[$key], false);
    }

    private function response(array $call, array $input, array $result, bool $error): array
    {
        return ['id' => $call['id'], 'name' => $call['name'], 'input' => $input,
            'result' => json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'error' => $error];
    }

    private function arguments(string $name, mixed $input): ?array
    {
        $schema = array_column($this->definitions(), 'input_schema', 'name')[$name] ?? null;
        if ($schema === null || !is_array($input) || array_diff(array_keys($input), array_keys((array) $schema['properties'])) !== []
            || array_diff($schema['required'], array_keys($input)) !== []) {
            return null;
        }
        foreach ($input as $key => $value) {
            $valid = match ($key) {
                'terms', 'exclude' => AiSupportContext::terms($value, 8) !== null,
                'slugs' => is_array($value) && array_is_list($value) && count($value) >= 1 && count($value) <= 4
                    && count(array_filter($value, AiSupportContext::slug(...))) === count($value),
                'category' => AiSupportContext::slug($value),
                'budget' => (is_float($value) || is_int($value)) && $value > 0 && $value <= 20000,
                'ready_only' => is_bool($value),
                'section' => in_array($value, self::SECTIONS, true),
            };
            if (!$valid) {
                return null;
            }
        }
        if (isset($input['terms'])) {
            $input['terms'] = AiSupportContext::terms($input['terms'], 8);
        }
        if (isset($input['exclude'])) {
            $input['exclude'] = AiSupportContext::terms($input['exclude'], 8);
        }
        ksort($input);

        return $input;
    }

    private function search(array $input, array $state): array
    {
        $terms = $input['terms'] ?? [];
        $budget = $input['budget'] ?? $state['budget'] ?? null;
        $exclude = $input['exclude'] ?? $state['exclude'] ?? [];
        $cards = AiSupportPublicData::products($terms, $terms === [], $budget, $input['ready_only'] ?? false, $input['category'] ?? '');
        $scores = [];
        foreach ($cards as $slug => &$card) {
            $name = str_replace('-', ' ', $card['name'] . ' ' . $slug);
            $card['packs'] = array_values(array_filter($card['packs'],
                static fn ($pack) => $pack['available'] && self::eligible($card, $pack, $exclude)));
            $scores[$slug] = 0;
            foreach ($terms as $term) {
                if (mb_stripos($name, $term) !== false) {
                    $scores[$slug] += 5;
                } elseif (mb_stripos($card['description'] . ' ' . $card['ingredients'] . ' ' . $card['category'], $term) !== false) {
                    $scores[$slug]++;
                }
            }
        }
        unset($card);
        arsort($scores);
        $cards = array_filter(array_replace($scores, $cards), static fn ($card) => $card['packs'] !== []);

        return $this->project(array_slice($cards, 0, 5, true), false);
    }

    public static function eligible(array $card, array $pack, array $exclude): bool
    {
        if ($exclude === []) {
            return true;
        }
        $ingredients = trim($card['ingredients'] . ' ' . $pack['ingredients']);
        if ($ingredients === '' && $card['type'] !== 'fresh') {
            return false;
        }

        return !AiSupportKitchen::excludes($card['name'] . ' ' . $card['slug'] . ' ' . $pack['label'] . ' ' . $ingredients
            . ' ' . $card['description'] . ' ' . $card['details'] . ' ' . $card['tags'] . ' ' . $card['preparation'], $exclude);
    }

    private function project(array $cards, bool $details): array
    {
        $results = [];
        foreach ($cards as $slug => $card) {
            $packs = [];
            $name = AiSupportContext::text($card['name'], 150);
            if (!AiSupportContext::slug($slug) || $name === null) {
                continue;
            }
            foreach (array_slice($card['packs'], 0, 4) as $pack) {
                $label = AiSupportContext::text($pack['label'], 100);
                if ($label === null) {
                    continue;
                }
                $this->packs[$slug][$pack['variant']] = true;
                $value = array_intersect_key($pack, array_flip(['variant', 'price', 'available', 'minimum', 'maximum', 'weight_kg']));
                $packs[] = $value + ['label' => $label, 'ingredients' => AiSupportContext::text($pack['ingredients'], 200)];
            }
            if ($packs === []) {
                continue;
            }
            $this->catalogue[$slug] = $card;
            $entry = ['slug' => $slug, 'name' => $name, 'category' => AiSupportContext::text($card['category'], 80),
                'description' => AiSupportContext::text($card['description'], 150),
                'ingredients' => AiSupportContext::text($card['ingredients'], 240), 'packs' => $packs];
            if ($details) {
                $this->details[$slug] = true;
                $entry += ['public_details' => AiSupportContext::text($card['details'], 500),
                    'preparation' => AiSupportContext::text($card['preparation'], 460), 'storage' => AiSupportContext::text($card['storage'], 200)];
            }
            $results[] = $entry;
        }

        return ['products' => $results];
    }

    private function store(string $section, array $terms): array
    {
        $facts = match ($section) {
            'knowledge' => ['entries' => AiSupportPublicData::searchKnowledge($terms)],
            'business' => ['store' => BusinessSettings::storeName() ?? BrandingSettings::siteName(),
                'city' => BusinessSettings::city(), 'state' => BusinessSettings::state(),
                'ordering' => 'Online storefront', 'entries' => AiSupportPublicData::searchKnowledge($terms)],
            'policies' => ['pages' => $this->policies(), 'entries' => AiSupportPublicData::searchKnowledge($terms)],
            'offers' => ['public_offers' => AiSupportPublicData::offers(), 'cart_discounts' => 'Checkout verifies eligibility.'],
            'delivery' => ['published_zones' => AiSupportPublicData::delivery(), 'coverage' => $this->coverage(),
                'policy' => 'Checkout calculates the actual fee and available slots.', 'pages' => $this->policies(true)],
        };
        $this->facts[$section] = self::screenFacts($facts);

        return $this->facts[$section];
    }

    private function policies(bool $deliveryOnly = false): array
    {
        $pages = [];
        foreach (AiSupportPublicData::policies() as $link) {
            $slug = basename($link['url']);
            if ($deliveryOnly && !in_array($slug, ['delivery-policy', 'shipping-policy'], true)) {
                continue;
            }
            $row = CmsPageService::publishedPublicBySlug($slug);
            if ($row !== null) {
                $this->links[$slug] = $link;
                $body = trim(strip_tags(str_replace(['</p>', '</li>', '<br>'], ' ', $row['body_html'])));
                $pages[] = ['title' => $link['label'], 'policy' => self::safeExcerpt(html_entity_decode($body, ENT_QUOTES | ENT_HTML5, 'UTF-8'))];
            }
            if (count($pages) >= 5) {
                break;
            }
        }

        return $pages;
    }

    private static function safeExcerpt(string $text): string
    {
        $lines = preg_split('/(?<=[.!?।])\s+|\n+/u', $text, 30) ?: [];

        return mb_substr(implode(' ', array_filter($lines, static fn ($line) => AiSupportContext::text($line, 700) !== null)), 900);
    }

    private static function screenFacts(array $data): array
    {
        foreach ($data as &$value) {
            if (is_array($value)) {
                $value = self::screenFacts($value);
            } elseif (is_string($value)) {
                $value = AiSupportContext::text($value, 900);
            }
        }
        unset($value);

        return $data;
    }

    private function coverage(): ?string
    {
        if ($this->pin === null) {
            return null;
        }
        $coverage = DeliveryContext::forPin($this->pin);

        return !empty($coverage['requires_map_pin']) ? 'address_confirmation_required'
            : (!empty($coverage['serviceable']) ? 'covered' : 'unavailable');
    }

    public function verifiedPack(string $slug, string $variant): bool
    {
        return isset($this->catalogue[$slug], $this->packs[$slug][$variant]);
    }

    public function verifiedSlug(string $slug): bool
    {
        return isset($this->catalogue[$slug]);
    }

    public function verifiedDetails(string $slug): bool
    {
        return isset($this->details[$slug]);
    }

    public function facts(): array
    {
        return $this->facts;
    }

    public function links(): array
    {
        return array_values($this->links);
    }
}
