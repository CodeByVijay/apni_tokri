<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';
AdminGuard::requireModule('settings');
require_once APNI_TOKRI_ROOT . '/includes/ai_support/moderation.php';

$base = url_base() . '/admin/ai-support/index.php';
$tabs = ['settings' => 'Configuration', 'knowledge' => 'Knowledge base', 'history' => 'Conversation history', 'usage' => 'Usage reports'];
$tab = AiSupportSettings::text($_GET, 'tab');
$tab = isset($tabs[$tab]) ? $tab : 'settings';
$url = $base . '?tab=' . $tab;
$settings = AiSupportSettings::get();
$ready = AiSupportSettings::ready();
$db = $ready ? Database::pdo() : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::requireValid();
    $action = AiSupportSettings::text($_POST, 'action');
    try {
        if ($action === 'disable') {
            AppSettings::set(AiSupportSettings::PREFIX . 'enabled', '0');
            admin_flash_set('Chat is disabled. Storefront shopping is still available.');
            header('Location: ' . $url, true, 303);
            exit;
        }
        if (!$ready) {
            throw new InvalidArgumentException('Apply the AI Customer Support database migration first.');
        }
        switch ($action) {
            case 'save':
                AiSupportSettings::save($_POST);
                unset($_SESSION['ai_support_models']);
                admin_flash_set('AI support settings saved.');
                break;
            case 'release_restriction':
                $subject = AiSupportSettings::text($_POST, 'subject');
                if (!preg_match('/^[a-f0-9]{64}$/D', $subject)) {
                    throw new InvalidArgumentException('Choose an active restriction.');
                }
                $db->prepare('DELETE FROM ai_support_restrictions WHERE subject = ? AND blocked_until > NOW()')->execute([$subject]);
                admin_flash_set('Chat restriction cleared.');
                break;
            case 'models':
            case 'test':
                if ($settings['enabled'] !== '1') {
                    throw new InvalidArgumentException('Enable the assistant to use provider diagnostics. Both storefront surfaces may stay off.');
                }
                $key = AiSupportSettings::credential($settings);
                if ($key === null) {
                    throw new InvalidArgumentException('Save an API key and approved endpoint first.');
                }
                $date = DeliveryConfig::now()->format('Y-m-d');
                $system = 'Reply with OK.';
                $messages = [['role' => 'user', 'content' => 'Connection check.']];
                $reserved = $action === 'test' ? AiSupportProvider::tokenReservation($system, $messages, 64) : 0;
                if (!AiSupportStore::takeRateLimit('admin', $settings) || !AiSupportStore::reserveApi($date, (int) $settings['daily_limit'], (int) $settings['daily_tokens'], $reserved)) {
                    throw new InvalidArgumentException('The request limit has been reached. Try again later.');
                }
                $result = ['attempted' => true, 'model' => $settings['model'], 'answer' => '', 'error' => true];
                $started = hrtime(true);
                try {
                    if ($action === 'models') {
                        $_SESSION['ai_support_models'] = AiSupportProvider::models($settings, $key);
                        $result['model'] = '';
                        admin_flash_set($_SESSION['ai_support_models'] === []
                            ? 'The provider returned no models. Enter a model ID manually.'
                            : 'Available models loaded. Choose a model or enter its ID.');
                    } else {
                        $reply = AiSupportProvider::reply($settings, $key, $system, $messages, 64);
                        $actual = AiSupportProvider::countedTokens($settings['provider'], $reply);
                        if ($actual > 0) {
                            AiSupportStore::settleTokens($date, $reserved, $actual);
                        }
                        if ($reply['text'] === '') {
                            throw new RuntimeException('Empty diagnostic response.');
                        }
                        $result = array_merge($result, array_intersect_key($reply, array_flip(['input', 'output', 'cache_read', 'cache_write'])));
                        admin_flash_set('The selected model responded successfully.');
                    }
                    $result['error'] = false;
                } finally {
                    if ($action === 'test') {
                        AppSettings::set('ai_support_last_test', date('Y-m-d H:i:s') . ' · ' . ($result['error'] ? 'Failed' : 'Passed') . ' · ' . (int) ((hrtime(true) - $started) / 1000000) . ' ms');
                    }
                    AiSupportStore::record(bin2hex(random_bytes(12)), $date, 'Admin connection check', $result, (int) ((hrtime(true) - $started) / 1000000), false);
                }
                break;
            case 'knowledge':
                AiSupportStore::saveKnowledge($_POST);
                admin_flash_set('Knowledge entry saved.');
                break;
            case 'delete':
                $conversation = AiSupportSettings::text($_POST, 'conversation');
                if (!preg_match('/^[a-f0-9]{24}$/D', $conversation)) {
                    throw new InvalidArgumentException('Choose a valid conversation.');
                }
                Database::transaction(static function (PDO $db) use ($conversation): void {
                    $db->prepare('DELETE FROM ai_support_memory WHERE conversation = ?')->execute([$conversation]);
                    $db->prepare('DELETE FROM ai_support_turns WHERE conversation = ?')->execute([$conversation]);
                });
                admin_flash_set('Conversation deleted.');
                break;
            case 'purge':
                AiSupportStore::purge();
                admin_flash_set('Expired conversations deleted.');
                break;
            default:
                throw new InvalidArgumentException('Choose a valid action.');
        }
    } catch (InvalidArgumentException $e) {
        admin_flash_set($e->getMessage(), 'error');
    } catch (Throwable $e) {
        $message = $action === 'models' ? 'Model discovery failed. Verify the saved endpoint and API key, or enter a model ID manually.'
            : ($action === 'test' ? 'Connection test failed. Verify the saved endpoint, API key, and model.'
                : 'The action could not be completed.');
        admin_flash_set($message, 'error');
    }
    header('Location: ' . $url, true, 303);
    exit;
}

$e = static fn ($value): string => Security::escape((string) $value);
$page = max(1, min(10000, (int) AiSupportSettings::text($_GET, 'page')));
$offset = ($page - 1) * 20;
$rows = [];
$incidents = [];
$restrictions = [];
$entry = ['id' => '', 'question' => '', 'answer' => '', 'category' => '', 'keywords' => '', 'is_active' => 1];
if ($ready && $tab === 'knowledge') {
    $rows = $db->query(
        'SELECT id, question, category, is_active FROM ai_support_knowledge ORDER BY id DESC LIMIT 21 OFFSET ' . $offset
    )->fetchAll(PDO::FETCH_ASSOC);
    $edit = max(0, (int) AiSupportSettings::text($_GET, 'edit'));
    if ($edit > 0) {
        $stmt = $db->prepare('SELECT id, question, answer, category, keywords, is_active FROM ai_support_knowledge WHERE id = ?');
        $stmt->execute([$edit]);
        $entry = $stmt->fetch(PDO::FETCH_ASSOC) ?: $entry;
    }
} elseif ($ready && $tab === 'history' && (int) $settings['retention'] > 0) {
    $stmt = $db->prepare(
        'SELECT conversation, created_at, question, answer, model, status, api_request, input_tokens, output_tokens,
         cache_read_tokens, cache_write_tokens, elapsed_ms FROM ai_support_turns WHERE created_at >= ?
         ORDER BY id DESC LIMIT 21 OFFSET ' . $offset
    );
    $stmt->execute([AiSupportStore::cutoff((int) $settings['retention'])]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
} elseif ($ready && $tab === 'usage') {
    $rows = $db->query(
        'SELECT usage_date, requests, failures, input_tokens, output_tokens, cache_read_tokens, cache_write_tokens
         FROM ai_support_usage ORDER BY usage_date DESC LIMIT 21 OFFSET ' . $offset
    )->fetchAll(PDO::FETCH_ASSOC);
    $incidents = $db->query(
        'SELECT category, outcome, COUNT(*) AS events, MAX(created_at) AS latest FROM ai_support_abuse_events
         WHERE created_at >= NOW() - INTERVAL 7 DAY GROUP BY category, outcome ORDER BY latest DESC'
    )->fetchAll();
    $restrictions = $db->query(
        'SELECT subject, blocked_until FROM ai_support_restrictions WHERE blocked_until > NOW() ORDER BY blocked_until DESC LIMIT 20'
    )->fetchAll();
}
$hasMore = count($rows) > 20;
$rows = array_slice($rows, 0, 20);
$storedKey = AppSettings::get(AiSupportSettings::KEY, '') !== '';
$models = $_SESSION['ai_support_models'] ?? [];
$endpoints = [];
if ($ready && $tab === 'settings') {
    try {
        $endpoints = AiSupportProvider::endpoints($settings['provider'], $settings['base_url']);
    } catch (InvalidArgumentException $e) {
        // An invalid saved URL remains editable in the form.
    }
}

admin_layout_start(['pageTitle' => 'AI Customer Support', 'activeAdminNav' => 'ai_support']);
$pageHeading = 'AI Customer Support';
require APNI_TOKRI_ROOT . '/includes/partials/admin/page-header.php';
?>
<div class="at-admin-ai">
    <nav class="at-admin-ai__nav" aria-label="AI Customer Support">
        <?php foreach ($tabs as $slug => $label): ?>
            <a class="at-btn at-btn--<?= $slug === $tab ? 'primary' : 'secondary' ?> at-focusable" href="<?= $e($base . '?tab=' . $slug) ?>"<?= $slug === $tab ? ' aria-current="page"' : '' ?>><?= $e($label) ?></a>
        <?php endforeach; ?>
    </nav>

    <?php if (!$ready): ?>
        <p class="at-card at-card__body">Apply the AI Customer Support SQL migration to configure the assistant.</p>
    <?php elseif ($tab === 'settings'): ?>
        <form method="post" action="<?= $e($url) ?>" class="at-admin-ai__grid">
            <?= Csrf::field() ?>
            <section class="at-card at-admin-ai__card">
                <h2>Provider</h2>
                <div class="at-admin-ai__fields">
                    <label class="at-label">API provider
                        <select class="at-input" name="provider">
                            <option value="anthropic"<?= $settings['provider'] === 'anthropic' ? ' selected' : '' ?>>Anthropic Compatible</option>
                            <option value="openai"<?= $settings['provider'] === 'openai' ? ' selected' : '' ?>>OpenAI Compatible</option>
                        </select>
                    </label>
                    <div>
                        <label class="at-label">API base URL
                            <input class="at-input" type="url" name="base_url" maxlength="250" value="<?= $e($settings['base_url']) ?>" required>
                        </label>
                        <?php if ($endpoints !== []): ?>
                            <p class="at-muted text-sm mt-2">Resolved endpoints for the saved configuration</p>
                            <dl class="at-muted text-sm">
                                <dt>Messages</dt><dd class="break-all"><code><?= $e($endpoints['messages']) ?></code></dd>
                                <dt>Models</dt><dd class="break-all"><code><?= $e($endpoints['models']) ?></code></dd>
                            </dl>
                        <?php else: ?>
                            <p class="at-muted text-sm mt-2">Save an approved API base URL to see the resolved endpoints.</p>
                        <?php endif; ?>
                    </div>
                    <label class="at-label">API key
                        <input class="at-input" type="password" name="api_key" maxlength="512" autocomplete="new-password" placeholder="<?= $storedKey ? '•••••••••••• (saved)' : 'Enter API key' ?>">
                    </label>
                    <label class="at-label">Model ID
                        <input class="at-input" name="model" maxlength="191" list="at-ai-models" value="<?= $e($settings['model']) ?>" required>
                        <datalist id="at-ai-models">
                            <?php foreach ($models as $model): ?><option value="<?= $e($model) ?>"></option><?php endforeach; ?>
                        </datalist>
                    </label>
                </div>
                <?php if ($storedKey): ?><label class="at-admin-ai__check"><input type="checkbox" name="remove_key" value="1"> Remove saved API key</label><?php endif; ?>
                <?php $lastCheck = AppSettings::get('ai_support_last_test', ''); ?>
                <?php if ($lastCheck !== ''): ?><p class="at-muted text-sm">Last connection check <?= $e($lastCheck) ?></p><?php endif; ?>
                <p class="at-muted text-sm">Connection tests and model discovery use your saved provider settings.</p>
                <div class="at-admin-ai__actions">
                    <button class="at-btn at-btn--secondary" name="action" value="models" formnovalidate>Fetch models</button>
                    <button class="at-btn at-btn--secondary" name="action" value="test" formnovalidate>Test API connection</button>
                </div>
            </section>
            <section class="at-card at-admin-ai__card">
                <h2>Limits and retention</h2>
                <div class="at-admin-ai__fields">
                    <?php foreach ([
                        'max_tokens' => 'Maximum response tokens', 'history' => 'Conversation turns kept in AI context',
                        'timeout' => 'Request timeout (seconds)', 'daily_limit' => 'Daily API request limit', 'daily_tokens' => 'Daily token budget',
                        'retention' => 'Conversation retention (days)',
                        'message_length' => 'Maximum message characters', 'session_rate' => 'Messages per session per minute',
                        'account_rate' => 'Messages per account per minute', 'network_rate' => 'Requests per network per minute',
                        'global_chat_rate' => 'Total messages per minute',
                        'abuse_threshold' => 'Incidents before a pause', 'cooldown_minutes' => 'Chat pause (minutes)',
                    ] as $field => $label): ?>
                        <?php [$min, $max] = AiSupportSettings::NUMBERS[$field]; ?>
                        <label class="at-label"><?= $e($label) ?>
                            <input class="at-input" type="number" name="<?= $e($field) ?>" min="<?= $min ?>" max="<?= $max ?>" value="<?= $e($settings[$field]) ?>" required>
                        </label>
                    <?php endforeach; ?>
                </div>
                <label class="at-admin-ai__check"><input type="checkbox" name="moderation" value="1"<?= $settings['moderation'] === '1' ? ' checked' : '' ?>> Enable conversation moderation</label>
                <p class="at-muted text-sm">Active pauses expire automatically. Turning moderation off stops new conduct reviews. Rate limits, data protection and cart checks always apply.</p>
                <p class="at-muted text-sm">Set retention to 0 to disable conversation storage. Usage totals remain available for 90 days.</p>
            </section>
            <section class="at-card at-admin-ai__card at-admin-ai__wide">
                <h2>Storefront assistant</h2>
                <div class="at-admin-ai__actions">
                    <?php foreach (['enabled' => 'Enable assistant', 'floating' => 'Floating chat', 'contact' => 'Contact and Support chat button', 'shopping' => 'Product recommendations',
                        'cart_actions' => 'Chat cart actions', 'kitchen' => 'Recipes and meal planning', 'nutrition' => 'General nutrition assistance'] as $field => $label): ?>
                        <label class="at-admin-ai__check"><input type="checkbox" name="<?= $e($field) ?>" value="1"<?= $settings[$field] === '1' ? ' checked' : '' ?>> <?= $e($label) ?></label>
                    <?php endforeach; ?>
                </div>
                <div class="at-admin-ai__fields">
                    <label class="at-label">Assistant name
                        <input class="at-input" name="name" maxlength="60" value="<?= $e($settings['name']) ?>" required>
                    </label>
                    <label class="at-label">System instructions
                        <select class="at-input" name="instructions">
                            <?php foreach (AiSupportSettings::INSTRUCTIONS as $value => $label): ?>
                                <option value="<?= $e($value) ?>"<?= $settings['instructions'] === $value ? ' selected' : '' ?>><?= $e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="at-label">Welcome message
                        <textarea class="at-input" name="welcome" maxlength="350" rows="3" required><?= $e($settings['welcome']) ?></textarea>
                    </label>
                    <label class="at-label">Human support fallback message
                        <textarea class="at-input" name="fallback" maxlength="350" rows="3" required><?= $e($settings['fallback']) ?></textarea>
                    </label>
                    <label class="at-label at-admin-ai__wide">Quick questions (one per line, up to six)
                        <textarea class="at-input" name="questions" maxlength="500" rows="4"><?= $e($settings['questions']) ?></textarea>
                    </label>
                </div>
            </section>
            <div class="at-admin-ai__actions"><button class="at-btn at-btn--primary" name="action" value="save">Save settings</button></div>
        </form>
        <?php if ($settings['enabled'] === '1'): ?>
            <form method="post" action="<?= $e($url) ?>" class="at-admin-ai__actions">
                <?= Csrf::field() ?>
                <button class="at-btn at-btn--secondary" name="action" value="disable">Disable chat now</button>
            </form>
        <?php endif; ?>
    <?php elseif ($tab === 'knowledge'): ?>
        <form method="post" action="<?= $e($url) ?>" class="at-card at-admin-ai__card">
            <?= Csrf::field() ?>
            <input type="hidden" name="id" value="<?= $e($entry['id']) ?>">
            <h2><?= $entry['id'] ? 'Edit entry' : 'Add an entry' ?></h2>
            <p class="at-muted text-sm">Active entries can be shown to customers. Use public information and add comma-separated keyword phrases.</p>
            <div class="at-admin-ai__fields">
                <label class="at-label at-admin-ai__wide">Question <input class="at-input" name="question" maxlength="300" value="<?= $e($entry['question']) ?>" required></label>
                <label class="at-label at-admin-ai__wide">Answer <textarea class="at-input" name="answer" maxlength="2500" rows="4" required><?= $e($entry['answer']) ?></textarea></label>
                <label class="at-label">Category <input class="at-input" name="category" maxlength="100" value="<?= $e($entry['category']) ?>"></label>
                <label class="at-label">Keywords <input class="at-input" name="keywords" maxlength="500" value="<?= $e($entry['keywords']) ?>"></label>
            </div>
            <label class="at-admin-ai__check"><input type="checkbox" name="active" value="1"<?= $entry['is_active'] ? ' checked' : '' ?>> Active</label>
            <div class="at-admin-ai__actions">
                <button class="at-btn at-btn--primary" name="action" value="knowledge">Save entry</button>
                <?php if ($entry['id']): ?><a class="at-btn at-btn--secondary" href="<?= $e($url) ?>">Add new entry</a><?php endif; ?>
            </div>
        </form>
        <section class="at-card at-admin-ai__card">
            <h2>Entries</h2>
            <?php if ($rows === []): ?><p class="at-muted">No entries on this page.</p><?php else: ?>
                <div class="at-admin-ai__table-wrap">
                    <table class="at-admin-ai__table">
                        <thead><tr><th>Question</th><th>Category</th><th>Status</th><th>Actions</th></tr></thead>
                        <tbody>
                        <?php foreach ($rows as $row): ?>
                            <tr>
                                <td data-label="Question"><?= $e($row['question']) ?></td>
                                <td data-label="Category"><?= $e($row['category']) ?></td>
                                <td data-label="Status"><?= $row['is_active'] ? 'Active' : 'Inactive' ?></td>
                                <td data-label="Actions"><a class="at-btn at-btn--secondary at-btn--sm" href="<?= $e($url . '&edit=' . $row['id']) ?>">Edit</a></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    <?php elseif ($tab === 'history'): ?>
        <section class="at-card at-admin-ai__card">
            <h2>Conversation history</h2>
            <p class="at-muted text-sm">Customer questions are recorded as recognized topics with public product names when relevant.</p>
            <form method="post" action="<?= $e($url) ?>" class="at-admin-ai__actions">
                <?= Csrf::field() ?>
                <button class="at-btn at-btn--secondary" name="action" value="purge">Delete expired conversations</button>
            </form>
            <?php if ($rows === []): ?><p class="at-muted">No retained messages on this page.</p><?php else: ?>
                <div class="at-admin-ai__table-wrap">
                    <table class="at-admin-ai__table" aria-label="Conversation history">
                        <thead><tr><th>Date &amp; thread</th><th>Question &amp; response</th><th>Model &amp; tokens</th><th>Status &amp; time</th><th>Actions</th></tr></thead>
                        <tbody>
                        <?php foreach ($rows as $row): ?>
                            <tr>
                                <td data-label="Date &amp; thread"><?= $e($row['created_at']) ?><small><?= $e(substr($row['conversation'], 0, 8)) ?></small></td>
                                <td data-label="Question &amp; response"><strong><?= $e($row['question']) ?></strong><p class="at-admin-ai__answer"><?= $e($row['answer']) ?></p></td>
                                <td data-label="Model &amp; tokens"><?= $e($row['model'] ?: 'Local response') ?><small><?= (int) $row['api_request'] ?> API request<?= (int) $row['api_request'] === 1 ? '' : 's' ?></small>
                                    <small><?= (int) $row['input_tokens'] ?> in · <?= (int) $row['output_tokens'] ?> out</small>
                                    <small><?= (int) $row['cache_read_tokens'] ?> cache read · <?= (int) $row['cache_write_tokens'] ?> cache write</small></td>
                                <td data-label="Status &amp; time"><?= $row['status'] === 'success' ? 'Success' : 'Failed' ?><small><?= (int) $row['elapsed_ms'] ?> ms</small></td>
                                <td data-label="Actions">
                                    <form method="post" action="<?= $e($url) ?>">
                                        <?= Csrf::field() ?>
                                        <input type="hidden" name="conversation" value="<?= $e($row['conversation']) ?>">
                                        <button class="at-btn at-btn--secondary at-btn--sm" name="action" value="delete">Delete conversation</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    <?php else: ?>
        <section class="at-card at-admin-ai__card">
            <h2>Daily API usage</h2>
            <p class="at-muted text-sm">Daily limit <?= (int) $settings['daily_limit'] ?> requests. Totals include admin diagnostics and are retained for 90 days.</p>
            <?php if ($rows === []): ?><p class="at-muted">No API usage on this page.</p><?php else: ?>
                <div class="at-admin-ai__table-wrap">
                    <table class="at-admin-ai__table" aria-label="Daily API usage">
                        <?php $headings = ['usage_date' => 'Date', 'requests' => 'Requests', 'failures' => 'Failures', 'input_tokens' => 'Input tokens',
                            'output_tokens' => 'Output tokens', 'cache_read_tokens' => 'Cache reads', 'cache_write_tokens' => 'Cache writes']; ?>
                        <thead><tr><?php foreach ($headings as $label): ?><th><?= $e($label) ?></th><?php endforeach; ?></tr></thead>
                        <tbody>
                        <?php foreach ($rows as $row): ?>
                            <tr><?php foreach ($headings as $field => $label): ?><td data-label="<?= $e($label) ?>"><?= $e($row[$field]) ?></td><?php endforeach; ?></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
        <?php $providerFailure = json_decode((string) AppSettings::get('ai_support_last_provider_failure', ''), true); ?>
        <?php if (is_array($providerFailure)): ?>
            <section class="at-card at-admin-ai__card" aria-label="Latest provider failure">
                <h2>Latest provider failure</h2>
                <dl class="at-admin-ai__fields">
                    <?php foreach ([
                        'time' => 'Time', 'message' => 'Error summary', 'reason' => 'Reason', 'operation' => 'Operation', 'host' => 'Host', 'model' => 'Model',
                        'http_status' => 'HTTP status', 'curl_errno' => 'cURL error number', 'gateway_code' => 'Provider error code',
                        'request_id' => 'Request ID', 'timeout_seconds' => 'Timeout (seconds)', 'elapsed_ms' => 'Elapsed (ms)',
                        'request_bytes' => 'Request bytes', 'response_bytes' => 'Response bytes', 'stop_reason' => 'Stop reason',
                    ] as $field => $label): ?>
                        <?php if (isset($providerFailure[$field]) && is_scalar($providerFailure[$field])): ?>
                            <div><dt class="font-semibold"><?= $e($label) ?></dt><dd class="break-all"><?= $e($providerFailure[$field]) ?></dd></div>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </dl>
            </section>
        <?php endif; ?>
        <section class="at-card at-admin-ai__card">
            <h2>Conversation protection</h2>
            <p class="at-muted text-sm">Incident counts cover the last seven days. They contain no message text or customer identity.</p>
            <?php if ($incidents === []): ?><p class="at-muted">No recorded incidents.</p><?php else: ?>
                <div class="at-admin-ai__table-wrap">
                    <table class="at-admin-ai__table" aria-label="Chat conduct incidents">
                        <thead><tr><th>Category</th><th>Response</th><th>Count</th><th>Latest</th></tr></thead>
                        <tbody><?php foreach ($incidents as $incident): ?>
                            <tr>
                                <td data-label="Category"><?= $e(AiSupportModeration::TOPICS[$incident['category']] ?? 'Other') ?></td>
                                <td data-label="Response"><?= $e(ucfirst($incident['outcome'])) ?></td>
                                <td data-label="Count"><?= (int) $incident['events'] ?></td>
                                <td data-label="Latest"><?= $e($incident['latest']) ?></td>
                            </tr>
                        <?php endforeach; ?></tbody>
                    </table>
                </div>
            <?php endif; ?>
            <h3>Active chat restrictions</h3>
            <?php if ($restrictions === []): ?><p class="at-muted">No active restrictions.</p><?php else: ?>
                <div class="at-admin-ai__table-wrap">
                    <table class="at-admin-ai__table" aria-label="Active chat restrictions">
                        <thead><tr><th>Reference</th><th>Expires</th><th>Action</th></tr></thead>
                        <tbody><?php foreach ($restrictions as $restriction): ?>
                            <tr>
                                <td data-label="Reference"><?= $e(substr($restriction['subject'], 0, 8)) ?></td>
                                <td data-label="Expires"><?= $e($restriction['blocked_until']) ?></td>
                                <td data-label="Action">
                                    <form method="post" action="<?= $e($url) ?>">
                                        <?= Csrf::field() ?>
                                        <input type="hidden" name="subject" value="<?= $e($restriction['subject']) ?>">
                                        <button class="at-btn at-btn--secondary at-btn--sm" name="action" value="release_restriction">Clear restriction</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?></tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if ($tab !== 'settings' && ($page > 1 || $hasMore)): ?>
        <nav class="at-admin-ai__actions" aria-label="Results pages">
            <?php if ($page > 1): ?><a class="at-btn at-btn--secondary" href="<?= $e($url . '&page=' . ($page - 1)) ?>">Previous</a><?php endif; ?>
            <span>Page <?= $page ?></span>
            <?php if ($hasMore): ?><a class="at-btn at-btn--secondary" href="<?= $e($url . '&page=' . ($page + 1)) ?>">Next</a><?php endif; ?>
        </nav>
    <?php endif; ?>
</div>
<?php admin_layout_end(); ?>
