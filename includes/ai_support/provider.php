<?php

declare(strict_types=1);

final class AiSupportProvider
{
    public static function approved(string $provider, string $base): string
    {
        $defaults = [
            'anthropic' => ['https://auvryn.online', 'https://api.anthropic.com'],
            'openai' => ['https://api.openai.com'],
        ];
        $additional = App::config()['ai_support']['approved_endpoints'][$provider] ?? [];
        if (!isset($defaults[$provider]) || !in_array($base, array_merge($defaults[$provider], $additional), true)) {
            throw new InvalidArgumentException('This HTTPS endpoint is not approved for the selected provider.');
        }

        return self::host($base);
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
        $data = self::request($settings, $key, '/v1/models');
        if (!is_array($data['data'] ?? null)) {
            throw new RuntimeException('Model discovery is unavailable.');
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
        $data = self::request($settings, $key, $anthropic ? '/v1/messages' : '/v1/chat/completions', $body);
        $usage = is_array($data['usage'] ?? null) ? $data['usage'] : [];
        $text = '';
        if ($anthropic && is_array($data['content'] ?? null)) {
            foreach ($data['content'] as $block) {
                if (is_array($block) && in_array($block['type'] ?? null, ['tool_use', 'server_tool_use'], true)) {
                    AiSupportStore::recordProviderFailure();
                    throw new UnexpectedValueException('Unexpected provider tool response.');
                }
                if (is_array($block) && ($block['type'] ?? '') === 'text' && is_string($block['text'] ?? null)) {
                    $text .= $block['text'];
                }
            }
        } elseif (!$anthropic) {
            $message = $data['choices'][0]['message'] ?? null;
            if (is_array($message)) {
                if (!empty($message['tool_calls']) || !empty($message['function_call'])) {
                    AiSupportStore::recordProviderFailure();
                    throw new UnexpectedValueException('Unexpected provider tool response.');
                }
                $text = is_string($message['content'] ?? null) ? $message['content'] : '';
            }
        }
        $details = is_array($usage['prompt_tokens_details'] ?? null) ? $usage['prompt_tokens_details'] : [];

        return [
            'text' => trim($text),
            'input' => self::tokens($usage[$anthropic ? 'input_tokens' : 'prompt_tokens'] ?? null),
            'output' => self::tokens($usage[$anthropic ? 'output_tokens' : 'completion_tokens'] ?? null),
            'cache_read' => self::tokens($anthropic ? ($usage['cache_read_input_tokens'] ?? null) : ($details['cached_tokens'] ?? null)),
            'cache_write' => self::tokens($anthropic ? ($usage['cache_creation_input_tokens'] ?? null) : ($details['cache_write_tokens'] ?? null)),
        ];
    }

    private static function tokens(mixed $value): int
    {
        return is_int($value) ? min(1000000, max(0, $value)) : 0;
    }

    private static function request(array $settings, string $key, string $path, ?array $body = null): array
    {
        $slot = AiSupportStore::providerSlot((int) $settings['timeout']);
        if ($slot === null) {
            throw new RuntimeException('Provider is paused or at capacity.');
        }
        $failed = true;
        try {
            $data = self::transfer($settings, $key, $path, $body);
            $failed = false;

            return $data;
        } finally {
            AiSupportStore::closeProviderSlot($slot, $failed);
        }
    }

    private static function transfer(array $settings, string $key, string $path, ?array $body): array
    {
        $host = self::approved($settings['provider'], $settings['base_url']);
        $addresses = [];
        foreach (dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? '';
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
                continue;
            }
            $addresses[] = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
        }
        if ($addresses === []) {
            throw new RuntimeException('The API host has no public address.');
        }

        $headers = ['Accept: application/json', 'Content-Type: application/json'];
        if ($settings['provider'] === 'anthropic') {
            $headers[] = 'x-api-key: ' . $key;
            $headers[] = 'anthropic-version: 2023-06-01';
        } else {
            $headers[] = 'Authorization: Bearer ' . $key;
        }

        $curl = curl_init($settings['base_url'] . $path);
        $response = '';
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
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$response): int {
                if (strlen($response) + strlen($chunk) > 262144) {
                    return 0;
                }
                $response .= $chunk;
                return strlen($chunk);
            },
        ])) {
            throw new RuntimeException('The provider transport could not be configured safely.');
        }
        if ($body !== null && !curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))) {
            throw new RuntimeException('The provider request body could not be configured.');
        }
        $ok = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if (!$ok || $status < 200 || $status >= 300) {
            throw new RuntimeException('Provider request failed.');
        }
        $decoded = json_decode($response, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new RuntimeException('Invalid provider response.');
        }

        return $decoded;
    }
}
