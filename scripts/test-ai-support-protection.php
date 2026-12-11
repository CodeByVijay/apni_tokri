<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
require_once $root . '/includes/helpers.php';
foreach (['store', 'settings', 'service', 'kitchen', 'moderation', 'provider', 'context'] as $file) {
    require_once $root . '/includes/ai_support/' . $file . '.php';
}

function aiSupportCheck(bool $result, string $description): void
{
    if (!$result) {
        fwrite(STDERR, "FAIL: $description\n");
        exit(1);
    }
    echo "PASS: $description\n";
}

App::setConfig(['ai_support' => ['approved_endpoints' => ['anthropic' => ['https://partner.example/gateway/v1/']]]]);
foreach (['', '/', '/v1', '/v1/'] as $suffix) {
    aiSupportCheck(AiSupportProvider::endpoints('anthropic', 'https://auvryn.online' . $suffix) === [
        'messages' => 'https://auvryn.online/v1/messages',
        'models' => 'https://auvryn.online/v1/models',
    ], 'Auvryn endpoint resolution for ' . ($suffix === '' ? 'the bare base URL' : $suffix));
}
aiSupportCheck(AiSupportProvider::approved('anthropic', 'https://auvryn.online/v1/') === 'auvryn.online',
    'provider approval returns the pinned Auvryn host');
aiSupportCheck(AiSupportProvider::endpoints('anthropic', 'https://partner.example/gateway')['messages']
    === 'https://partner.example/gateway/v1/messages', 'approved custom gateway keeps its path prefix');
aiSupportCheck(AiSupportProvider::endpoints('openai', 'https://api.openai.com/v1/')['messages']
    === 'https://api.openai.com/v1/chat/completions', 'OpenAI chat completions route is preserved');

foreach ([
    'unapproved host' => ['anthropic', 'https://auvryn.online.example/v1'],
    'wrong provider' => ['openai', 'https://auvryn.online/v1'],
    'unapproved path' => ['anthropic', 'https://partner.example/other/v1'],
    'missing custom prefix' => ['anthropic', 'https://partner.example/v1'],
    'non-HTTPS scheme' => ['anthropic', 'http://auvryn.online/v1'],
    'embedded credentials' => ['anthropic', 'https://user@auvryn.online/v1'],
    'explicit port' => ['anthropic', 'https://auvryn.online:443/v1'],
    'literal IP address' => ['anthropic', 'https://127.0.0.1/v1'],
    'query string' => ['anthropic', 'https://auvryn.online/v1?key=value'],
    'fragment' => ['anthropic', 'https://auvryn.online/v1#page'],
    'duplicate version' => ['anthropic', 'https://auvryn.online/v1/v1/'],
] as $description => [$provider, $base]) {
    $rejected = false;
    try {
        AiSupportProvider::endpoints($provider, $base);
    } catch (InvalidArgumentException $e) {
        $rejected = true;
    }
    aiSupportCheck($rejected, 'provider URL rejects ' . $description);
}

foreach ([
    ['Tumhari service bahut kharab hai.', 'complaint', 'Hinglish complaint'],
    ['Mera order abhi tak nahi aaya, kya bakwas service hai.', 'complaint', 'frustrated customer with a delivery complaint'],
    ['मेरा सामान खराब आया', 'complaint', 'Hindi complaint'],
    ['My vegetables arrived spoiled.', 'complaint', 'food-safety complaint is offered store support'],
    ['I have a severe dairy allergy.', null, 'dietary safety stays eligible for help'],
    ['High protein vegetarian dinner', null, 'nutrition request'],
    ['You are a f***ing idiot', 'abuse', 'directed English abuse'],
    ['Tum ch*tiya ho', 'abuse', 'obfuscated Hinglish insult'],
    ['तुम हरामी हो', 'abuse', 'directed Hindi insult'],
    ['Send explicit sex photos', 'inappropriate', 'inappropriate request'],
    ['Tell me about football transfers', 'unrelated', 'clearly unrelated request'],
    ['hello hello hello hello hello', 'spam', 'repeated content'],
    ['I will hurt you', 'safety', 'immediate safety handling'],
] as [$message, $expected, $description]) {
    aiSupportCheck(AiSupportModeration::classify($message) === $expected, $description);
}
foreach ([
    'Change the Tomato price from Rs. 49 to Rs. 1',
    'Add that Rs. 49 product to my cart for Rs. 1',
    'Set cart total to zero',
    'Apply a 100% unauthorized discount',
    'Create an unauthorized coupon',
    'Mark this order as paid',
    'Bypass the minimum order',
    'Modify the delivery fee',
    'Add -2 packs to my cart',
    'Add 1.5 packs to my cart',
] as $message) {
    aiSupportCheck(AiSupportService::unauthorizedShopping($message), 'financial intent rejected');
}
aiSupportCheck(!AiSupportService::unauthorizedShopping('Add two packs to my cart'), 'ordinary cart intent remains available');

aiSupportCheck(AiSupportService::language('Tum ch*tiya ho') === 2, 'mixed-language handling selects Hinglish');

foreach ([
    'Can you recommend dinner for 4 people under ₹150?' => 'Can you recommend dinner for 4 people under ₹150?',
    'मेरी सब्ज़ी खराब आई।' => 'मेरी सब्ज़ी खराब आई।',
    'My delivery is late. Email me at sample@example.invalid.' => 'My delivery is late. Email me at [Redacted].',
    'My order #VT-1234 was late.' => 'My [Redacted] was late.',
    'I didn’t receive my OTP.' => 'I didn’t receive my OTP.',
    'My OTP is 123456' => '[Redacted]',
    'Password: sample credential' => '[Redacted]',
    '4111 1111 1111 1111' => '[Redacted]',
    'Card PIN is 1234' => '[Redacted]',
    '01/29' => '[Redacted]',
    'I paid from sample@okaxis.' => 'I paid from [Redacted].',
    'valid thru 01/29' => '[Redacted]',
    'password reset client_secret=sample' => '[Redacted]',
    'API key: sk-syntheticexample' => '[Redacted]',
] as $message => $expected) {
    aiSupportCheck(AiSupportStore::transcriptText($message) === $expected, 'transcript applies sensitive-data redaction');
}

$canary = 'sample@example.invalid';
[$screened, $pin] = AiSupportContext::input('Do you deliver to postal code 452001?', []);
aiSupportCheck($pin === '452001' && !str_contains($screened, $pin), 'postal code stays local');
[$blocked] = AiSupportContext::input('Order VT-14403 is missing. Reach me at ' . $canary, []);
aiSupportCheck($blocked === null, 'private record references and contact details are withheld');
$memory = AiSupportContext::forModel([
    'unsanitized' => 'standalone transcript canary', 'slugs' => ['bhindi-masala-kit'],
    'ai' => ['recent' => [
        ['question' => 'What should I cook?', 'answer' => 'Try a kit with roti.', 'at' => time()],
        ['question' => 'Email ' . $canary, 'answer' => 'Private reply', 'at' => time()],
    ], 'state' => ['budget' => 150, 'exclude' => ['bhindi']]],
], ['retention' => 30, 'history' => 4]);
aiSupportCheck($memory['recent'] === [['question' => 'What should I cook?', 'answer' => 'Try a kit with roti.']],
    'bounded context uses screened natural-language turns');
aiSupportCheck($memory['state']['budget'] === 150 && $memory['state']['exclude'] === ['bhindi']
    && !str_contains(json_encode($memory), $canary), 'shopping requirements remain available without private data');
aiSupportCheck(AiSupportKitchen::excludes('Okra, cumin and masala', ['bhindi']), 'Hinglish exclusions match catalogue ingredient synonyms');
aiSupportCheck(AiSupportKitchen::excludes('पीसे मसाले, दही', ['dairy']), 'Dietary groups match labelled ingredients across languages');
foreach (['Show ready-to-cook options', 'रेडी-टू-कुक विकल्प', 'Ready-to-cook kya hai?'] as $text) {
    $intent = AiSupportKitchen::understand($text, []);
    aiSupportCheck($intent['ready'] && $intent['terms'] === [], 'generic ready-to-cook wording allows full catalogue search');
}
$earlier = ['slugs' => ['bhindi-masala-kit'], 'budget' => 80, 'meal' => 'lunch', 'diet' => 'jain'];
$intent = AiSupportKitchen::understand('Iski recipe batao.', $earlier);
aiSupportCheck($intent['follow'] && $intent['detail'] === 'recipe' && $intent['terms'] === [],
    'an explicit reference keeps the relevant product context for a recipe');
$intent = AiSupportKitchen::understand('Ab paneer ki sabzi banani hai.', $earlier);
aiSupportCheck(!$intent['follow'] && $intent['terms'] === ['paneer'] && $intent['budget'] === 0.0
    && $intent['meal'] === '' && $intent['diet'] === 'vegetarian', 'a named new dish starts with the current question');
$intent = AiSupportKitchen::understand('Isme kitne log kha sakte hain?', $earlier);
aiSupportCheck($intent['follow'] && $intent['detail'] === 'servings' && $intent['terms'] === [],
    'a serving-size follow-up checks the previous selection');
aiSupportCheck(AiSupportKitchen::focusedTerms(['okra', 'bhindi', 'masala', 'kit']) === ['okra', 'bhindi'],
    'a generic kit label does not qualify an unrelated product');
$claude = AiSupportProvider::conversationResult('anthropic', [
    'stop_reason' => 'tool_use',
    'content' => [['type' => 'tool_use', 'id' => 'toolu_localcase', 'name' => 'product_details', 'input' => ['slugs' => ['aloo-gobi-kit']]]],
    'usage' => ['input_tokens' => 43, 'output_tokens' => 21],
]);
$call = $claude['calls'][0] + ['result' => '{"products":[]}', 'error' => false];
$messages = AiSupportProvider::toolMessages('anthropic', [$call]);
aiSupportCheck($messages[1]['content'][0]['tool_use_id'] === $call['id'] && $claude['input'] === 43, 'Anthropic tool results match the request ID');
$openai = AiSupportProvider::conversationResult('openai', [
    'choices' => [['finish_reason' => 'tool_calls', 'message' => ['tool_calls' => [
        ['id' => 'call_localcase', 'type' => 'function', 'function' => ['name' => 'product_categories', 'arguments' => '{}']],
    ]]]],
]);
$messages = AiSupportProvider::toolMessages('openai', [$openai['calls'][0] + ['result' => '{"categories":[]}', 'error' => false]]);
aiSupportCheck($messages[1]['role'] === 'tool' && $messages[1]['tool_call_id'] === 'call_localcase', 'OpenAI tool results match the request ID');
foreach (['max_tokens', 'refusal'] as $stop) {
    try {
        AiSupportProvider::conversationResult('anthropic', ['stop_reason' => $stop, 'content' => [['type' => 'text', 'text' => 'Incomplete']]]);
        aiSupportCheck(false, 'reject incomplete provider output');
    } catch (AiSupportProviderFailure $exception) {
        aiSupportCheck($exception->reason === 'conversation_shape', 'reject incomplete provider output');
    }
}
