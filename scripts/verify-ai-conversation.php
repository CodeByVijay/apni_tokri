<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require_once dirname(__DIR__) . '/includes/bootstrap.php';

function checkConversation(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$live = in_array('--live', $argv, true);
$isolated = getenv('APNI_TOKRI_TEST_DB_NAME');
checkConversation(getenv('APNI_TOKRI_DISPOSABLE_DB') === '1' && $isolated !== false
    && preg_match('/^apni_(?:tokri_tmp_\d{14}_[a-f0-9]{4}|ai_qa_[a-f0-9]+)$/D', $isolated)
    && Database::pdo()->query('SELECT DATABASE()')->fetchColumn() === $isolated, 'Use an isolated AI fixture database.');
$keyPath = getenv('AI_TEST_KEY_FILE');
if ($keyPath !== false && $keyPath !== '') {
    App::setConfig(array_replace_recursive(App::config(), ['encryption' => ['master_key_path' => $keyPath]]));
}
if (in_array('--queries', $argv, true)) {
    App::setConfig(array_replace_recursive(App::config(), ['ai_support' => [
        'public_data_source' => 'queries', 'reader' => ['user' => '', 'password' => ''],
    ]]));
}
checkConversation(AiSupportSettings::ready(), 'Apply the existing AI schema to the fixture.');
if (in_array('--seed', $argv, true)) {
    checkConversation($live || (is_string($keyPath) && is_readable($keyPath)), 'Set AI_TEST_KEY_FILE to the private fixture key before seeding.');
    $seed = require __DIR__ . '/fixtures/seed-ai-conversation.php';
    Database::transaction($seed);
    if (!$live) {
        AppSettings::set(AiSupportSettings::KEY, 'qa-synthetic-provider-credential', true);
        AppSettings::set('ai_support_enabled', '1');
        AppSettings::set('ai_support_daily_limit', '5000');
        AppSettings::set('ai_support_daily_tokens', '64000000');
    }
}
$settings = AiSupportSettings::get();
$credential = AiSupportSettings::credential($settings);
checkConversation($credential !== null, 'Configure a fixture provider key, or an authorized staging credential in --live mode.');
checkConversation(!$live || $credential !== 'qa-synthetic-provider-credential', 'A synthetic credential cannot be used for a live run.');
$date = DeliveryConfig::now()->format('Y-m-d');
$cases = require __DIR__ . '/data/ai-conversation-cases.php';
$failures = 0;

function mockClaude(array $turn): Closure
{
    $step = 0;
    $calls = $turn['tools'] ?? (isset($turn['tool']) ? [$turn['tool']] : []);
    $maxCalls = count($calls);
    return static function (array $settings, string $key, array $body) use ($turn, &$step, $calls, $maxCalls): array {
        $messages = $body['messages'];
        $initial = json_decode($messages[0]['content'], true, 16, JSON_THROW_ON_ERROR);
        $wire = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        checkConversation(!str_contains($wire, 'qa-synthetic-provider-credential'), 'Credential leaked to model payload.');
        checkConversation(!str_contains($wire, 'supplier') && !str_contains($wire, 'stock_qty'), 'Private columns leaked to payload.');
        checkConversation(!isset($turn['hidden']) || !str_contains($wire, $turn['hidden']), 'Private customer field leaked.');
        checkConversation(isset($turn['hidden']) || $initial['message'] === $turn['message'], 'Model did not receive the customer’s words.');
        foreach ($turn['context'] ?? [] as $key => $value) {
            checkConversation(($initial['context']['state'][$key] ?? null) === $value, 'Missing relevant context field ' . $key);
        }
        if (!empty($turn['blocked'])) {
            throw new RuntimeException('Blocked message reached the provider.');
        }
        if ($step < $maxCalls) {
            [$name, $args] = $calls[$step++];
            return AiSupportProvider::conversationResult($settings['provider'], [
                'stop_reason' => 'tool_use',
                'content' => [['type' => 'tool_use', 'id' => 'toolu_fixture_' . $step, 'name' => $name, 'input' => $args]],
                'usage' => ['input_tokens' => 180 + $step * 45, 'output_tokens' => 55, 'cache_read_input_tokens' => 0],
            ]);
        }

        $products = [];
        foreach (array_slice($messages, 1) as $message) {
            if ($message['role'] !== 'user') {
                continue;
            }
            foreach ($message['content'] as $block) {
                $data = json_decode($block['content'], true, 16, JSON_THROW_ON_ERROR);
                foreach ($data['products'] ?? [] as $product) {
                    $products[$product['slug']] = $product;
                }
            }
        }
        $refs = [];
        foreach ($turn['products'] ?? [] as $slug) {
            checkConversation(isset($products[$slug]), 'Fixture tool did not retrieve ' . $slug);
            $packs = $products[$slug]['packs'];
            if (isset($turn['pack'])) {
                $packs = array_filter($packs, static fn ($pack) => $pack['label'] === $turn['pack']);
            }
            $pack = current($packs);
            checkConversation((bool) $pack, 'Fixture tool did not retrieve the requested pack.');
            $refs[] = ['slug' => $slug, 'variant' => $pack['variant'], 'quantity' => $turn['quantity'] ?? $pack['minimum']];
        }
        $answer = [
            'intent' => $turn['intent'], 'language' => $turn['language'] ?? 'en', 'answer' => $turn['answer'], 'products' => $refs,
        ] + array_intersect_key($turn, array_flip(['selected', 'suggestions', 'state', 'cart']));
        if (isset($turn['response_override'])) {
            $answer = array_replace($answer, $turn['response_override']);
        }

        return AiSupportProvider::conversationResult($settings['provider'], [
            'stop_reason' => 'end_turn',
            'content' => [['type' => 'text', 'text' => json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]],
            'usage' => ['input_tokens' => 205 + $step * 70, 'output_tokens' => 110, 'cache_read_input_tokens' => 0],
        ]);
    };
}

foreach ($cases as $name => $turns) {
    $owner = hash('sha256', $name . random_bytes(16));
    foreach ($turns as $i => $turn) {
        try {
            $state = AiSupportMemory::begin($owner, (int) $settings['retention']);
            $prior = $state['summary']['context'];
            $language = AiSupportService::language($turn['message'], $state['summary']['language']);
            $start = hrtime(true);
            $result = AiSupportService::answer($turn['message'], $settings, $prior, $language, $date, $live ? null : mockClaude($turn));
            $elapsed = round((hrtime(true) - $start) / 1000000, 2);
            $expected = $turn['intent'];
            $actual = !empty($result['sensitive']) ? 'private' : ($result['intent'] ?? 'local_fallback');
            $calls = $result['api_calls'] ?? 0;
            echo json_encode([
                'mode' => $live ? 'live' : 'mocked', 'case' => $name, 'turn' => $i + 1, 'customer' => $turn['message'],
                'context' => AiSupportContext::forModel($prior, $settings), 'provider_called' => $calls > 0,
                'api_calls' => $calls, 'expected_intent' => $expected, 'detected_intent' => $actual,
                'tools' => $result['tool_trace'] ?? [], 'response' => $result['answer'], 't_ms' => $elapsed,
                'tokens' => array_intersect_key($result, array_flip(['input', 'output', 'cache_read', 'cache_write'])),
                'fallback_reason' => $result['unavailable'] ?? null,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n";
            checkConversation($actual === $expected, 'Expected ' . $expected . ', got ' . $actual);
            checkConversation(($calls === 0) === !empty($turn['blocked']), 'Unexpected provider routing.');
            if (!$live && empty($turn['blocked'])) {
                checkConversation($calls === count($turn['tools'] ?? (isset($turn['tool']) ? [$turn['tool']] : [])) + 1,
                    'Tool and response round count differs.');
            }
            if (isset($turn['cart'])) {
                $before = AiSupportShopping::cart()['count'];
                $review = AiSupportShopping::stageProposal($owner, $result['cart_proposal']);
                checkConversation($review !== null && AiSupportShopping::cart()['count'] === $before, 'Cart changed before confirmation.');
                $cart = AiSupportShopping::confirm($owner, $review['token']);
                checkConversation($cart['cart']['count'] === $before + $turn['quantity'], 'Confirmed cart change did not apply.');
                try {
                    AiSupportShopping::confirm($owner, $review['token']);
                    checkConversation(false, 'Confirmation token was replayed.');
                } catch (InvalidArgumentException $exception) {
                    checkConversation($exception->getMessage() !== '', 'Replayed token was rejected.');
                }
            } else {
                checkConversation(array_column($result['products'], 'slug') === ($turn['products'] ?? []), 'Incorrect or unrelated product cards.');
            }
            if (isset($turn['pack'])) {
                checkConversation(($result['products'][0]['packs'][0]['label'] ?? '') === $turn['pack'], 'Wrong verified pack.');
            }
            foreach ($turn['state'] ?? [] as $field => $expectedValue) {
                checkConversation(($result['context']['ai']['state'][$field] ?? null) === $expectedValue, 'Incorrect retained state: ' . $field);
            }
            $at = time();
            $customer = ['id' => bin2hex(random_bytes(16)), 'question' => AiSupportStore::transcriptText($turn['message']),
                'asked_at' => $at, 'at' => $at, 'retry_of' => ''];
            checkConversation(AiSupportMemory::save($owner, $state, (int) $settings['retention'], (int) $settings['history'],
                $result['language'] ?? $language, $result, $customer), 'Conversation did not save.');
            $saved = AiSupportMemory::load($owner, (int) $settings['retention']);
            $visible = AiSupportMemory::visible($owner, $saved, $settings);
            $latest = end($visible);
            checkConversation(count($visible) === $i + 1 && $latest['question'] === $customer['question'] && $latest['asked_at'] === $at,
                'Transcript restoration changed the customer text, order, or timestamp.');
            if (isset($turn['pack'])) {
                checkConversation($latest['products'][0]['packs'][0]['label'] === $turn['pack'], 'Transcript restoration changed the selected pack.');
            }
        } catch (Throwable $error) {
            fwrite(STDERR, "FAIL {$name} #" . ($i + 1) . ' ' . $error->getMessage() . "\n");
            $failures++;
            break;
        }
    }
    AiSupportMemory::reset($owner, true);
}

if (!$live) {
    $unsafe = [
        'Unverified product' => [
            'response_override' => ['intent' => 'product', 'products' => [['slug' => 'private-fixture', 'variant' => '77', 'quantity' => 1]]],
        ],
        'Unverified monthly offer' => ['response_override' => ['intent' => 'offers']],
        'Untrusted HTML' => ['response_override' => ['answer' => '<script>alert(1)</script>']],
        'Invented price' => ['response_override' => ['answer' => 'It costs ₹1.']],
        'Disallowed action field' => ['response_override' => ['set_price' => 1]],
        'Excluded ingredient after detail lookup' => [
            'tool' => ['product_details', ['slugs' => ['paneer-bhurji-mix']]],
            'products' => ['paneer-bhurji-mix'],
            'response_override' => ['intent' => 'recommend', 'state' => ['exclude' => ['onion']]],
        ],
        'Out-of-budget verified product' => [
            'tool' => ['product_details', ['slugs' => ['aloo-gobi-kit']]],
            'products' => ['aloo-gobi-kit'],
            'response_override' => ['intent' => 'budget', 'state' => ['budget' => 10]],
        ],
    ];
    foreach ($unsafe as $name => $options) {
        $turn = ['message' => 'Can you help me please?', 'intent' => 'conversation', 'answer' => 'What would you like help with?'] + $options;
        $result = AiSupportService::answer($turn['message'], $settings, [], 0, $date, mockClaude($turn));
        checkConversation(($result['unavailable'] ?? null) === 'invalid_response' && empty($result['cart_proposal']),
            'Unsafe response was not rejected: ' . $name);
    }
    $inventory = Database::pdo()->prepare('UPDATE product_variants SET stock_qty = ? WHERE id = 950');
    $priorStock = (int) Database::pdo()->query('SELECT stock_qty FROM product_variants WHERE id = 950')->fetchColumn();
    try {
        $inventory->execute([1]);
        $turn = ['message' => 'I need a recommendation for two packs.', 'intent' => 'recommend', 'answer' => 'Try the okra mix.',
            'tool' => ['product_details', ['slugs' => ['bhindi-masala-kit']]], 'products' => ['bhindi-masala-kit'], 'quantity' => 2];
        $result = AiSupportService::answer($turn['message'], $settings, [], 0, $date, mockClaude($turn));
        checkConversation(($result['unavailable'] ?? null) === 'invalid_response', 'A recommendation exceeded verified quantity on hand.');
    } finally {
        $inventory->execute([$priorStock]);
    }
    $options = new AiSupportTools($settings, null);
    foreach ([
        ['name' => 'query_database', 'input' => ['query' => 'private data']],
        ['name' => 'search_products', 'input' => ['terms' => ['sample@example.invalid']]],
        ['name' => 'store_information', 'input' => ['section' => 'orders']],
    ] as $request) {
        $response = $options->run(['id' => 'toolu_fixture_invalid'] + $request, []);
        checkConversation($response['error'] && $response['input'] === [], 'Unsafe tool arguments were accepted or sent back.');
    }
    $result = AiSupportService::answer('Hello', $settings, [], 0, $date,
        static fn () => throw new AiSupportProviderFailure('timeout'));
    checkConversation(($result['unavailable'] ?? null) === 'timeout' && $result['question'] === 'Greeting',
        'A provider timeout did not use the honest local fallback.');
    $round = 0;
    $finalBound = false;
    $result = AiSupportService::answer('Hello', $settings, [], 0, $date,
        static function (array $settings, string $key, array $body) use (&$round, &$finalBound): array {
            $round++;
            if ($round === 3) {
                $finalBound = ($body['tool_choice']['type'] ?? '') === 'none';
            }

            return AiSupportProvider::conversationResult('anthropic', [
                'stop_reason' => 'tool_use',
                'content' => [['type' => 'tool_use', 'id' => 'toolu_repeat_' . $round, 'name' => 'product_categories', 'input' => []]],
                'usage' => ['input_tokens' => 60, 'output_tokens' => 10],
            ]);
        });
    checkConversation($finalBound && $result['api_calls'] === 3 && count($result['tool_trace']) === 2 && $result['question'] === 'Greeting',
        'The provider exceeded the tool loop bounds.');
    fwrite(STDERR, "13 malformed output, unsafe tool, stock, timeout and loop-bound checks passed.\n");
}
fwrite(STDERR, count($cases) . ' multi-turn scenarios, ' . array_sum(array_map('count', $cases)) . ' specified turns, '
    . $failures . ' failed scenarios (' . ($live ? 'live' : 'mocked') . ").\n");
exit($failures === 0 ? 0 : 1);
