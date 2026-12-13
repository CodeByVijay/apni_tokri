<?php

declare(strict_types=1);

final class MarketingAiFailure extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly bool $retryable = false,
        public readonly int $status = 0,
        public readonly int $retryAfter = 0,
    ) {
        parent::__construct(match ($reason) {
            'live_disabled' => 'Live AI traffic is disabled on this host.',
            'destination_denied' => 'The provider destination did not pass network safety checks.',
            'redirect_denied' => 'The provider returned a redirect. Check the configured endpoint.',
            'dns_unavailable' => 'The provider hostname could not be resolved safely.',
            'network' => 'The AI provider could not be reached.',
            'timeout' => 'The AI provider did not respond within the request time limit.',
            'authentication_failed' => 'The AI provider rejected the credential or its permissions.',
            'credential_expired' => 'The AI provider reported that its credential has expired.',
            'missing_key' => 'A readable encrypted AI key is required.',
            'permission_denied' => 'This administrator is no longer authorized for the AI operation.',
            'tool_denied' => 'The requested AI tool or scope is not permitted.',
            'invalid_structured_output' => 'The AI response did not match the required result structure.',
            'invalid_evidence_references' => 'A finding did not cite available evidence.',
            'context_limit' => 'The AI request exceeded the configured context budget.',
            'usage_limit' => 'An administrator-configured daily AI usage limit was reached.',
            'route_unavailable' => 'An approved, verified AI route is unavailable.',
            'model_configuration_required' => 'Configure the model token limits before running verification.',
            'capability_unavailable' => 'The AI model has not verified the tool capability required by this investigation.',
            'execution_limit' => 'The AI job exceeded its configured execution time.',
            'rate_limited' => 'The AI provider reported a usage limit.',
            'provider_unavailable' => 'The AI provider is temporarily unavailable.',
            'request_rejected' => 'The AI provider rejected the configured request.',
            'response_too_large' => 'The AI response exceeded the configured transport limit.',
            'invalid_response' => 'The AI provider returned an invalid response.',
            default => 'The AI request could not be completed.',
        });
    }
}

/** Network policy shared by verification and analysis. No provider-selected URLs are followed. */
final class MarketingAiHttp
{
    private const MAX_RESPONSE_BYTES = 2_097_152;

    public static function baseUrl(string $value): string
    {
        if (strlen($value) > 512 || !preg_match('~^https://([A-Za-z0-9.-]+)(?::443)?(/[^?#]*)?$~D', $value, $parts)) {
            throw new InvalidArgumentException('Enter an HTTPS provider URL with a public DNS hostname and no query string.');
        }
        $host = self::hostname($parts[1]);
        $path = rtrim($parts[2] ?? '', '/');
        if ($path !== '') {
            self::endpoint($path);
        }
        return 'https://' . $host . $path;
    }

    public static function endpoint(string $path): string
    {
        if (strlen($path) > 240 || !preg_match('#^/(?:[a-zA-Z0-9._~-]+/)*[a-zA-Z0-9._~-]+$#D', $path)) {
            throw new InvalidArgumentException('Enter an API endpoint path beginning with a slash.');
        }
        foreach (explode('/', substr($path, 1)) as $segment) {
            if ($segment === '.' || $segment === '..') {
                throw new InvalidArgumentException('The API endpoint path contains an invalid segment.');
            }
        }
        return $path;
    }

    private static function hostname(string $host): string
    {
        $host = strtolower(rtrim($host, '.'));
        if (strlen($host) > 253 || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/D', $host)
            || preg_match('/\.(?:local|localhost|localdomain|internal|test|invalid|example|onion|home\.arpa)$/D', $host)) {
            throw new InvalidArgumentException('Enter a public DNS hostname for the provider.');
        }
        return $host;
    }

    public static function publicAddress(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }
        $binary = inet_pton($address);
        if (strlen($binary) === 4) {
            return ord($binary[0]) < 224 && !str_starts_with($address, '192.88.99.') && $address !== '168.63.129.16';
        }
        // Use native global unicast IPv6. Explicitly exclude transition and special-purpose space.
        $a = ord($binary[0]);
        $b = ord($binary[1]);
        $c = ord($binary[2]);
        $d = ord($binary[3]);
        return ($a & 0xe0) === 0x20
            && !($a === 0x20 && $b === 0x01 && ($c < 2 || ($c === 0x0d && $d === 0xb8)))
            && !($a === 0x20 && $b === 0x02)
            && !($a === 0x3f && $b === 0xff && $c < 0x10);
    }

    /** Every A/AAAA answer in the CNAME chain must be usable. The connection is pinned to a checked address. */
    public static function resolve(string $host, ?Closure $lookup = null): array
    {
        if ($lookup !== null && PHP_SAPI !== 'cli') {
            throw new LogicException('Mock resolvers are limited to CLI tests.');
        }
        $lookup ??= static fn (string $name): array|false => @dns_get_record($name, DNS_A | DNS_AAAA | DNS_CNAME);
        $addresses = [];
        $visited = [];
        $pending = [self::hostname($host)];
        while ($pending !== []) {
            $name = array_pop($pending);
            if (isset($visited[$name]) || count($visited) >= 8) {
                throw new MarketingAiFailure('destination_denied');
            }
            $visited[$name] = true;
            $records = $lookup($name);
            if (!is_array($records) || $records === [] || count($records) > 128) {
                throw new MarketingAiFailure('dns_unavailable', true);
            }
            foreach ($records as $record) {
                $type = $record['type'] ?? null;
                if ($type === 'CNAME') {
                    try {
                        $target = self::hostname((string) ($record['target'] ?? ''));
                    } catch (InvalidArgumentException) {
                        throw new MarketingAiFailure('destination_denied');
                    }
                    $pending[] = $target;
                    continue;
                }
                $address = match ($type) {
                    'A' => $record['ip'] ?? '',
                    'AAAA' => $record['ipv6'] ?? '',
                    default => null,
                };
                if ($address !== null) {
                    if (!self::publicAddress($address)) {
                        throw new MarketingAiFailure('destination_denied');
                    }
                    $addresses[$address] = $address;
                }
            }
        }
        if ($addresses === []) {
            throw new MarketingAiFailure('dns_unavailable', true);
        }
        return array_values($addresses);
    }

    public static function liveEnabled(): bool
    {
        return (App::config()['marketing_ai']['allow_live_requests'] ?? false) === true;
    }

    /**
     * A protocol adapter provides the authorization headers. Callers never supply arbitrary URLs or authorization data.
     * A test exchange returns the same status/body shape as the network driver.
     */
    public static function request(
        string $base,
        string $path,
        array $headers,
        ?array $body,
        int $timeout,
        ?Closure $exchange = null,
        int $connectTimeout = 5,
    ): array {
        if (PHP_SAPI !== 'cli' || ($exchange === null && !self::liveEnabled())) {
            throw new MarketingAiFailure('live_disabled');
        }

        $url = self::baseUrl($base) . self::endpoint($path);
        $encoded = $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $timeout = max(1, min(120, $timeout));
        if ($exchange !== null) {
            $response = $exchange($url, $headers, $encoded, $timeout);
        } else {
            $started = hrtime(true);
            $host = parse_url($url, PHP_URL_HOST);
            $addresses = self::resolve($host);
            $remaining = $timeout - (int) floor((hrtime(true)-$started)/1000000000);
            if ($remaining <= 0) {
                throw new MarketingAiFailure('timeout', true);
            }
            $response = self::exchange($url, $host, $addresses[0], $headers, $encoded, $remaining, $connectTimeout);
        }
        $status = (int) ($response['status'] ?? 0);
        if ($status >= 300 && $status < 400) {
            throw new MarketingAiFailure('redirect_denied', false, $status);
        }
        if ($status === 401 || $status === 403) {
            $raw = $response['body'] ?? null;
            $code = is_string($raw) && strlen($raw) <= self::MAX_RESPONSE_BYTES ? json_decode($raw,true,8) : [];
            $expired = in_array($code['error']['code'] ?? $code['error']['type'] ?? null,
                ['token_expired','api_key_expired','expired_api_key','expired_token'],true);
            throw new MarketingAiFailure($expired ? 'credential_expired' : 'authentication_failed', false, $status);
        }
        if ($status === 429 || $status === 503) {
            $retry = min(3600, max(0, (int) ($response['retry_after'] ?? 0)));
            throw new MarketingAiFailure($status === 429 ? 'rate_limited' : 'provider_unavailable', true, $status, $retry);
        }
        if ($status >= 500) {
            throw new MarketingAiFailure('provider_unavailable', true, $status);
        }
        if ($status === 0) {
            throw new MarketingAiFailure('network', true);
        }
        if ($status < 200 || $status >= 300) {
            throw new MarketingAiFailure('request_rejected', false, $status);
        }
        $payload = $response['body'] ?? null;
        if (!is_string($payload) || strlen($payload) > self::MAX_RESPONSE_BYTES) {
            throw new MarketingAiFailure('response_too_large', false, $status);
        }
        try {
            $parsed = json_decode($payload, true, 48, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (JsonException) {
            throw new MarketingAiFailure('invalid_response', false, $status);
        }
        if (!is_array($parsed) || array_is_list($parsed)) {
            throw new MarketingAiFailure('invalid_response', false, $status);
        }
        return $parsed;
    }

    private static function exchange(string $url, string $host, string $address, array $headers, ?string $body, int $timeout, int $connectTimeout): array
    {
        $curl = curl_init($url);
        if ($curl === false) {
            throw new MarketingAiFailure('network', true);
        }
        $resolved = str_contains($address, ':') ? '[' . $address . ']' : $address;
        $buffer = '';
        $tooLarge = false;
        $retryAfter = 0;
        $options = [
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => min(max(1,$connectTimeout), $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_RESOLVE => [$host . ':443:' . $resolved],
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_FRESH_CONNECT => true,
            CURLOPT_FORBID_REUSE => true,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$retryAfter): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $retryAfter = 0;
                }
                if (preg_match('/^retry-after:\s*([0-9]{1,8})\s*$/i', $line, $value)) {
                    $retryAfter = (int) $value[1];
                } elseif (str_starts_with(strtolower($line),'retry-after:') && strlen($line)<80) {
                    $parsed = strtotime(trim(substr($line,12)));
                    $retryAfter = $parsed === false ? 0 : max(0,$parsed-time());
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $part) use (&$buffer, &$tooLarge): int {
                if (strlen($buffer) + strlen($part) > self::MAX_RESPONSE_BYTES) {
                    $tooLarge = true;
                    return 0;
                }
                $buffer .= $part;
                return strlen($part);
            },
        ];
        if ($body !== null) {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($curl, $options);
        curl_exec($curl);
        $error = curl_errno($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $peer = (string) curl_getinfo($curl, CURLINFO_PRIMARY_IP);
        curl_close($curl);
        if ($tooLarge) {
            throw new MarketingAiFailure('response_too_large', false, $status);
        }
        if ($error !== CURLE_OK) {
            throw new MarketingAiFailure($error === CURLE_OPERATION_TIMEDOUT ? 'timeout' : 'network', true, $status);
        }
        if ($peer === '' || inet_pton($peer) !== inet_pton($address)) {
            throw new MarketingAiFailure('destination_denied');
        }
        return ['status' => $status, 'body' => $buffer, 'retry_after' => $retryAfter];
    }
}
