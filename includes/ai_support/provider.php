<?php

declare(strict_types=1);

final class AiSupportProviderFailure extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly array $diagnostics = [])
    {
        parent::__construct($reason);
    }
}

final class AiSupportProvider
{
    private const FAILURE_MESSAGES = [
        'local_gate' => 'The local provider circuit or concurrency limit prevented the request.',
        'endpoint_configuration' => 'The approved HTTPS endpoint could not be resolved from the saved settings.',
        'no_public_dns' => 'DNS returned no permitted public address.',
        'transport_setup' => 'The HTTPS request could not be configured.',
        'timeout' => 'The provider did not respond within the configured timeout.',
        'transport_error' => 'The HTTPS connection or transfer failed. Check the cURL error number.',
        'response_too_large' => 'The provider response exceeded the allowed size.',
        'authentication' => 'The provider rejected the credential or account permissions.',
        'endpoint_or_model' => 'The provider could not find the endpoint or the configured model.',
        'invalid_request' => 'The provider rejected the API request.',
        'rate_limit' => 'The provider rate limit was reached.',
        'quota' => 'The provider reports insufficient quota or a billing restriction.',
        'upstream_error' => 'The provider returned a server error.',
        'http_error' => 'The provider returned an unexpected HTTP status.',
        'invalid_json' => 'The response was not a valid JSON API response.',
        'error_envelope' => 'The provider returned an error inside its response.',
        'models_shape' => 'The response did not include a model list.',
        'empty_text' => 'The provider response did not contain a text answer.',
        'unexpected_tool' => 'The provider returned an unexpected tool response.',
        'conversation_shape' => 'The assistant returned an invalid conversation or tool response.',
    ];

    private const GATEWAY_CODES = [
        'authentication_error', 'permission_error', 'not_found_error', 'invalid_request_error',
        'rate_limit_error', 'insufficient_quota', 'quota_exceeded', 'billing_error',
        'overloaded_error', 'api_error',
    ];

    public static function approved(string $provider, string $base): string
    {
        return self::host(self::approvedBase($provider, $base));
    }

    public static function approvedBase(string $provider, string $base): string
    {
        $base = rtrim($base, '/');
        self::host($base);
        $base = self::withoutApiVersion($base);
        if (str_ends_with($base, '/v1')) {
            throw new InvalidArgumentException('Enter the API base URL with at most one trailing /v1.');
        }

        $defaults = [
            'anthropic' => ['https://auvryn.online', 'https://api.anthropic.com'],
            'openai' => ['https://api.openai.com'],
        ];
        $additional = App::config()['ai_support']['approved_endpoints'][$provider] ?? [];
        if (isset($defaults[$provider])) {
            foreach (array_merge($defaults[$provider], $additional) as $allowed) {
                if (is_string($allowed) && $base === self::withoutApiVersion(rtrim($allowed, '/'))) {
                    return $base;
                }
            }
        }

        throw new InvalidArgumentException('This HTTPS endpoint is not approved for the selected provider.');
    }

    private static function withoutApiVersion(string $base): string
    {
        return str_ends_with($base, '/v1') ? substr($base, 0, -3) : $base;
    }

    public static function endpoints(string $provider, string $base): array
    {
        $versioned = self::approvedBase($provider, $base) . '/v1';

        return [
            'messages' => $versioned . ($provider === 'anthropic' ? '/messages' : '/chat/completions'),
            'models' => $versioned . '/models',
        ];
    }

    public static function host(string $base): string
    {
        if (!preg_match('~^https://([a-z0-9](?:[a-z0-9.-]*[a-z0-9])?)(?:/[a-z0-9_-]+)*$~iD', $base)
            || strlen($base) > 250) {
            throw new InvalidArgumentException('Enter a public HTTPS API base URL without credentials, a port, or a query string.');
        }
        $host = strtolower((string) parse_url($base, PHP_URL_HOST));
        if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || !str_contains($host, '.')
            || filter_var($host, FILTER_VALIDATE_IP) || ctype_digit(substr(strrchr($host, '.'), 1))) {
            throw new InvalidArgumentException('Enter a public HTTPS hostname for the API.');
        }

        return $host;
    }

    public static function models(array $settings, string $key): array
    {
        $response = self::request($settings, $key, 'models');
        $data = $response['data'];
        if (!is_array($data['data'] ?? null)) {
            self::rejectResponse($settings, 'models', 'models_shape', $response['diagnostics']);
        }
        $models = [];
        foreach (array_slice($data['data'], 0, 150) as $row) {
            $id = $row['id'] ?? null;
            if (is_string($id) && preg_match('~^[\w][\w.:/-]{0,190}$~D', $id)) {
                $models[] = $id;
            }
        }

        return array_values(array_unique($models));
    }

    public static function tokenReservation(string $system, array $messages, int $output): int
    {
        // A byte per input token plus framing headroom bounds the small approved request.
        return strlen($system) + strlen(json_encode($messages, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) + 512 + $output;
    }

    public static function countedTokens(string $provider, array $reply): int
    {
        return $reply['input'] + $reply['output']
            + ($provider === 'anthropic' ? $reply['cache_read'] + $reply['cache_write'] : 0);
    }

    public static function reply(array $settings, string $key, string $system, array $messages, ?int $maxTokens = null): array
    {
        $anthropic = $settings['provider'] === 'anthropic';
        $body = [
            'model' => $settings['model'],
            $anthropic ? 'max_tokens' : 'max_completion_tokens' => $maxTokens ?? (int) $settings['max_tokens'],
            'messages' => $messages,
        ];
        if ($anthropic) {
            $body['system'] = $system;
        } else {
            $body['messages'] = array_merge([['role' => 'system', 'content' => $system]], $messages);
        }
        $response = self::request($settings, $key, 'messages', $body);
        $data = $response['data'];
        $diagnostics = $response['diagnostics'];
        $stop = $data['stop_reason'] ?? ($data['choices'][0]['finish_reason'] ?? null);
        if (in_array($stop, ['end_turn', 'max_tokens', 'stop_sequence', 'refusal', 'tool_use', 'stop', 'length', 'tool_calls', 'content_filter'], true)) {
            $diagnostics['stop_reason'] = $stop;
        }
        $usage = is_array($data['usage'] ?? null) ? $data['usage'] : [];
        $text = '';
        if ($anthropic && is_array($data['content'] ?? null)) {
            foreach ($data['content'] as $block) {
                if (is_array($block) && in_array($block['type'] ?? null, ['tool_use', 'server_tool_use'], true)) {
                    self::rejectResponse($settings, 'messages', 'unexpected_tool', $diagnostics);
                }
                if (is_array($block) && ($block['type'] ?? '') === 'text' && is_string($block['text'] ?? null)) {
                    $text .= $block['text'];
                }
            }
        } elseif (!$anthropic) {
            $message = $data['choices'][0]['message'] ?? null;
            if (is_array($message)) {
                if (!empty($message['tool_calls']) || !empty($message['function_call'])) {
                    self::rejectResponse($settings, 'messages', 'unexpected_tool', $diagnostics);
                }
                $text = is_string($message['content'] ?? null) ? $message['content'] : '';
            }
        }
        $text = trim($text);
        if ($text === '') {
            self::rejectResponse($settings, 'messages', 'empty_text', $diagnostics);
        }
        $details = is_array($usage['prompt_tokens_details'] ?? null) ? $usage['prompt_tokens_details'] : [];

        return [
            'text' => $text,
            'diagnostics' => $diagnostics,
            'input' => self::tokens($usage[$anthropic ? 'input_tokens' : 'prompt_tokens'] ?? null),
            'output' => self::tokens($usage[$anthropic ? 'output_tokens' : 'completion_tokens'] ?? null),
            'cache_read' => self::tokens($anthropic ? ($usage['cache_read_input_tokens'] ?? null) : ($details['cached_tokens'] ?? null)),
            'cache_write' => self::tokens($anthropic ? ($usage['cache_creation_input_tokens'] ?? null) : ($details['cache_write_tokens'] ?? null)),
        ];
    }

    public static function conversationBody(array $settings, string $system, array $messages, array $tools, bool $allowTools = true): array
    {
        $anthropic = $settings['provider'] === 'anthropic';
        $body = [
            'model' => $settings['model'],
            $anthropic ? 'max_tokens' : 'max_completion_tokens' => (int) $settings['max_tokens'],
            'messages' => $anthropic ? $messages : [['role' => 'system', 'content' => $system], ...$messages],
        ];
        if ($anthropic) {
            $body['system'] = $system;
        }
        if ($tools !== []) {
            $body['tools'] = $anthropic ? $tools : array_map(static fn ($tool) => [
                'type' => 'function', 'function' => [
                    'name' => $tool['name'], 'description' => $tool['description'], 'parameters' => $tool['input_schema'],
                ],
            ], $tools);
            if (!$allowTools) {
                $body['tool_choice'] = $anthropic ? ['type' => 'none'] : 'none';
            }
        }

        return $body;
    }

    public static function conversationTurn(array $settings, string $key, array $body): array
    {
        $response = self::request($settings, $key, 'messages', $body);
        try {
            return self::conversationResult($settings['provider'], $response['data']);
        } catch (AiSupportProviderFailure $e) {
            self::rejectResponse($settings, 'messages', $e->reason, $response['diagnostics']);
        }
    }

    public static function conversationResult(string $provider, array $data): array
    {
        $anthropic = $provider === 'anthropic';
        $choice = $data['choices'][0] ?? [];
        $stop = $anthropic ? ($data['stop_reason'] ?? '') : ($choice['finish_reason'] ?? '');
        $blocks = $anthropic ? ($data['content'] ?? null) : ($choice['message']['tool_calls'] ?? []);
        $text = $anthropic ? '' : ($choice['message']['content'] ?? '');
        if (!is_array($blocks) || !is_string($text) || !in_array($stop, ['end_turn', 'tool_use', 'stop', 'tool_calls'], true)) {
            throw new AiSupportProviderFailure('conversation_shape');
        }
        $calls = [];
        foreach ($blocks as $block) {
            if ($anthropic && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $text .= $block['text'];
                continue;
            }
            $name = $anthropic ? ($block['name'] ?? null) : ($block['function']['name'] ?? null);
            $id = $block['id'] ?? null;
            if (($block['type'] ?? null) !== ($anthropic ? 'tool_use' : 'function')
                || !is_string($name) || !preg_match('/^[a-z_]{1,40}$/D', $name)
                || !is_string($id) || !preg_match('/^[a-z0-9_-]{1,100}$/iD', $id) || isset($calls[$id])) {
                throw new AiSupportProviderFailure('conversation_shape');
            }
            $args = $anthropic ? ($block['input'] ?? null) : ($block['function']['arguments'] ?? null);
            if (!$anthropic) {
                $args = is_string($args) ? json_decode($args, true, 12) : null;
            }
            $calls[$id] = ['id' => $id, 'name' => $name, 'input' => $args];
        }
        if (($calls !== []) !== in_array($stop, ['tool_use', 'tool_calls'], true) || ($calls === [] && trim($text) === '')) {
            throw new AiSupportProviderFailure('conversation_shape');
        }
        $usage = $data['usage'] ?? [];
        $details = $usage['prompt_tokens_details'] ?? [];

        return [
            'calls' => array_values($calls), 'text' => trim($text),
            'input' => self::tokens($usage[$anthropic ? 'input_tokens' : 'prompt_tokens'] ?? null),
            'output' => self::tokens($usage[$anthropic ? 'output_tokens' : 'completion_tokens'] ?? null),
            'cache_read' => self::tokens($anthropic ? ($usage['cache_read_input_tokens'] ?? null) : ($details['cached_tokens'] ?? null)),
            'cache_write' => self::tokens($usage['cache_creation_input_tokens'] ?? null),
        ];
    }

    public static function toolMessages(string $provider, array $calls): array
    {
        if ($provider === 'anthropic') {
            return [
                ['role' => 'assistant', 'content' => array_map(static fn ($call) => [
                    'type' => 'tool_use', 'id' => $call['id'], 'name' => $call['name'], 'input' => (object) $call['input'],
                ], $calls)],
                ['role' => 'user', 'content' => array_map(static fn ($call) => [
                    'type' => 'tool_result', 'tool_use_id' => $call['id'], 'content' => $call['result'], 'is_error' => $call['error'],
                ], $calls)],
            ];
        }

        return [
            ['role' => 'assistant', 'tool_calls' => array_map(static fn ($call) => [
                'id' => $call['id'], 'type' => 'function', 'function' => [
                    'name' => $call['name'], 'arguments' => json_encode((object) $call['input'], JSON_THROW_ON_ERROR),
                ],
            ], $calls)],
            ...array_map(static fn ($call) => ['role' => 'tool', 'tool_call_id' => $call['id'], 'content' => $call['result']], $calls),
        ];
    }

    private static function tokens(mixed $value): int
    {
        return is_int($value) ? min(1000000, max(0, $value)) : 0;
    }

    public static function rejectResponse(array $settings, string $operation, string $reason, array $diagnostics): never
    {
        self::logFailure($settings, $operation, $reason, $diagnostics);
        AiSupportStore::recordProviderFailure();

        throw new AiSupportProviderFailure($reason, $diagnostics);
    }

    private static function logFailure(array $settings, string $operation, string $reason, array $diagnostics = []): void
    {
        $event = [
            'time' => date(DATE_ATOM),
            'operation' => $operation,
            'reason' => $reason,
            'message' => self::FAILURE_MESSAGES[$reason],
            'timeout_seconds' => (int) $settings['timeout'],
        ] + $diagnostics;
        if ($operation === 'messages' && preg_match('/^(?:claude-|gpt-)[a-z0-9][a-z0-9.-]{0,90}$/iD', (string) ($settings['model'] ?? ''))) {
            $event['model'] = $settings['model'];
        }
        try {
            $endpoint = self::endpoints($settings['provider'], $settings['base_url'])[$operation];
            $event['host'] = parse_url($endpoint, PHP_URL_HOST);
        } catch (InvalidArgumentException $e) {
            // Do not include unapproved URLs in the log.
        }

        $line = json_encode($event, JSON_UNESCAPED_SLASHES);
        if ($line === false) {
            return;
        }
        error_log('AI support provider: ' . $line);
        if ($reason !== 'local_gate') {
            try {
                AppSettings::set('ai_support_last_provider_failure', $line);
            } catch (Throwable $e) {
                // The PHP error log still has the sanitized event.
            }
        }
    }

    private static function request(array $settings, string $key, string $operation, ?array $body = null): array
    {
        $slot = AiSupportStore::providerSlot((int) $settings['timeout']);
        if ($slot === null) {
            self::logFailure($settings, $operation, 'local_gate');
            throw new AiSupportProviderFailure('local_gate');
        }
        $failed = true;
        try {
            $data = self::transfer($settings, $key, $operation, $body);
            $failed = false;

            return $data;
        } catch (AiSupportProviderFailure $e) {
            self::logFailure($settings, $operation, $e->reason, $e->diagnostics);
            throw $e;
        } catch (InvalidArgumentException $e) {
            self::logFailure($settings, $operation, 'endpoint_configuration');
            throw $e;
        } catch (Throwable $e) {
            self::logFailure($settings, $operation, 'transport_setup');
            throw $e;
        } finally {
            AiSupportStore::closeProviderSlot($slot, $failed);
        }
    }

    private static function transfer(array $settings, string $key, string $operation, ?array $body): array
    {
        $url = self::endpoints($settings['provider'], $settings['base_url'])[$operation];
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $addresses = [];
        foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? '';
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
                continue;
            }
            $addresses[] = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
        }
        if ($addresses === []) {
            throw new AiSupportProviderFailure('no_public_dns');
        }

        $headers = ['Accept: application/json', 'Content-Type: application/json'];
        if ($settings['provider'] === 'anthropic') {
            $headers[] = 'x-api-key: ' . $key;
            $headers[] = 'anthropic-version: 2023-06-01';
        } else {
            $headers[] = 'Authorization: Bearer ' . $key;
        }

        $curl = curl_init($url);
        $response = '';
        $requestId = null;
        $oversized = false;
        $bodyJson = $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $httpsOnly = defined('CURLOPT_PROTOCOLS_STR') ? [CURLOPT_PROTOCOLS_STR => 'HTTPS'] : [CURLOPT_PROTOCOLS => CURLPROTO_HTTPS];
        if ($curl === false || !curl_setopt_array($curl, $httpsOnly + [
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RESOLVE => [$host . ':443:' . implode(',', array_unique($addresses))],
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => min(5, (int) $settings['timeout']),
            CURLOPT_TIMEOUT => (int) $settings['timeout'],
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$requestId): int {
                if (preg_match('/^(?:x-)?request-id:\s*(req_[A-Za-z0-9_-]{8,70}|[a-f0-9]{16,64}|[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12})\s*$/iD', $line, $match)) {
                    $requestId = $match[1];
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$response, &$oversized): int {
                if (strlen($response) + strlen($chunk) > 262144) {
                    $oversized = true;
                    return 0;
                }
                $response .= $chunk;
                return strlen($chunk);
            },
        ])) {
            throw new AiSupportProviderFailure('transport_setup');
        }
        if ($bodyJson !== null && !curl_setopt($curl, CURLOPT_POSTFIELDS, $bodyJson)) {
            throw new AiSupportProviderFailure('transport_setup');
        }
        $ok = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($curl);
        $diagnostics = [
            'http_status' => $status,
            'curl_errno' => $errno,
            'elapsed_ms' => (int) round(1000 * curl_getinfo($curl, CURLINFO_TOTAL_TIME)),
            'request_bytes' => $bodyJson === null ? 0 : strlen($bodyJson),
            'response_bytes' => strlen($response),
        ];
        if ($requestId !== null) {
            $diagnostics['request_id'] = $requestId;
        }
        if ($ok === false) {
            $reason = match (true) {
                $oversized => 'response_too_large',
                $errno === CURLE_OPERATION_TIMEDOUT => 'timeout',
                default => 'transport_error',
            };
            throw new AiSupportProviderFailure($reason, $diagnostics);
        }
        $decoded = json_decode($response, true, 32);
        $gatewayCode = self::gatewayCode($decoded);
        if ($gatewayCode !== null) {
            $diagnostics['gateway_code'] = $gatewayCode;
        }
        if ($status < 200 || $status >= 300) {
            $reason = match (true) {
                in_array($status, [401, 403], true) => 'authentication',
                $status === 404 => 'endpoint_or_model',
                in_array($gatewayCode, ['insufficient_quota', 'quota_exceeded', 'billing_error'], true) || $status === 402 => 'quota',
                in_array($status, [400, 422], true) => 'invalid_request',
                $status === 429 => 'rate_limit',
                $status >= 500 => 'upstream_error',
                default => 'http_error',
            };
            throw new AiSupportProviderFailure($reason, $diagnostics);
        }
        if (!is_array($decoded)) {
            throw new AiSupportProviderFailure('invalid_json', $diagnostics);
        }
        if (isset($decoded['error'])) {
            throw new AiSupportProviderFailure('error_envelope', $diagnostics);
        }

        return ['data' => $decoded, 'diagnostics' => $diagnostics];
    }
    private static function gatewayCode(mixed $decoded): ?string
    {
        $error = is_array($decoded) && is_array($decoded['error'] ?? null) ? $decoded['error'] : [];
        foreach ([$error['code'] ?? null, $error['type'] ?? null] as $code) {
            if (in_array($code, self::GATEWAY_CODES, true)) {
                return $code;
            }
        }

        return null;
    }

}
