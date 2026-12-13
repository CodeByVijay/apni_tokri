<?php

declare(strict_types=1);

final class MetaMarketingFailure extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly bool $retryable = false, public readonly int $retryAfter = 0)
    {
        parent::__construct(self::describe($reason));
    }

    public static function describe(?string $reason): ?string
    {
        return match ($reason) {
            null => null,
            'expired' => 'The Marketing API token has expired.',
            'invalid_token' => 'Meta rejected the Marketing API token.',
            'missing_token' => 'A readable encrypted Marketing API token is required.',
            'missing_ads_read' => 'Meta did not list ads_read as granted for this token.',
            'permission_denied' => 'The token does not have access to the requested account, permission or report.',
            'excessive_permissions' => 'Meta reports advertising or business write permissions on the token. Use a read-only token.',
            'account_mismatch' => 'The account or portfolio returned by Meta does not match the selected account.',
            'metadata_mismatch' => 'The reporting currency, timezone or date did not match the current data series.',
            'limited_fields' => 'Meta accepted a reduced field set.',
            'unsupported' => 'Meta rejected the requested field or report combination.',
            'version_mismatch' => 'Meta used a different API version or rejected the selected version.',
            'rate_limited' => 'Meta has limited requests. The worker will wait before resuming.',
            'network' => 'Meta could not be reached within the transport limits.',
            'unavailable' => 'Meta returned a temporary service error.',
            'pagination' => 'Meta pagination could not be continued safely.',
            'invalid_response' => 'Meta returned an incomplete or invalid response.',
            'disabled' => 'Live Marketing API reads are disabled in the deployment configuration.',
            'storage' => 'The worker could not persist Marketing API data.',
            default => 'The Marketing API request could not be completed.',
        };
    }
}

/** Server-only HTTPS GET transport. Cursor URLs are never used as request targets. */
final class MetaMarketingClient
{
    public int $ratePercent = 0;
    public int $pauseSeconds = 0;

    public function __construct(
        private readonly string $version,
        private readonly string $token,
        private readonly ?Closure $transport = null
    ) {
        if (!MetaMarketingSettings::validVersion($version)) {
            throw new MetaMarketingFailure('version_mismatch');
        }
    }

    public function account(string $id, bool $portfolio): array
    {
        return $this->get('/act_' . $id, [
            'fields' => 'id,account_id,name,currency,timezone_name,account_status' . ($portfolio ? ',business{id}' : ''),
        ]);
    }

    public function permissions(): array
    {
        return $this->get('/me/permissions', ['limit' => 100]);
    }

    public function insights(string $id, array $query): array
    {
        return $this->edge($id, 'insights', $query);
    }

    public function entities(string $id, string $edge, array $query): array
    {
        if (!in_array($edge, ['campaigns', 'adsets', 'ads'], true)) {
            throw new LogicException('Unsupported Meta entity edge.');
        }
        return $this->edge($id, $edge, $query);
    }

    private function edge(string $id, string $edge, array $query): array
    {
        if (MetaMarketingSettings::id($id) === null) {
            throw new MetaMarketingFailure('account_mismatch');
        }
        return $this->get('/act_' . $id . '/' . $edge, $query);
    }

    /** @return array{rows: array, cursor: ?string} */
    public function page(array $response, ?string $currentCursor): array
    {
        $rows = $response['data'] ?? null;
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > 200) {
            throw new MetaMarketingFailure('invalid_response');
        }
        if (!isset($response['paging']['next'])) {
            return ['rows' => $rows, 'cursor' => null];
        }
        $cursor = $response['paging']['cursors']['after'] ?? null;
        if (!is_string($cursor) || !preg_match('/^[A-Za-z0-9._~+\/=:-]{1,1500}$/D', $cursor)
            || $cursor === $currentCursor || str_contains($cursor, $this->token)) {
            throw new MetaMarketingFailure('pagination');
        }
        return ['rows' => $rows, 'cursor' => $cursor];
    }

    private function get(string $path, array $query): array
    {
        if (PHP_SAPI !== 'cli' || ($this->transport === null && !MetaMarketingSettings::liveReadsAllowed())) {
            throw new MetaMarketingFailure('disabled');
        }
        $this->ratePercent = 0;
        $this->pauseSeconds = 0;
        $url = 'https://graph.facebook.com/' . $this->version . $path . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $headers = ['Authorization: Bearer ' . $this->token, 'Accept: application/json'];
        try {
            $response = $this->transport === null ? self::curl($url, $headers) : ($this->transport)($url, $headers);
        } catch (Throwable $e) {
            throw new MetaMarketingFailure('network', true);
        }
        $status = (int) ($response['status'] ?? 0);
        $metadata = is_array($response['headers'] ?? null) ? array_change_key_case($response['headers']) : [];
        $this->readUsage($metadata);
        $body = $response['body'] ?? null;
        $error = is_array($body['error'] ?? null) ? $body['error'] : [];
        $code = (int) ($error['code'] ?? 0);
        $subcode = (int) ($error['error_subcode'] ?? 0);
        if ($code === 190 || $code === 102 || $status === 401) {
            throw new MetaMarketingFailure($subcode === 463 ? 'expired' : 'invalid_token');
        }
        if ($status === 429 || in_array($code, [4, 17, 32, 613, 80000, 80001, 80002, 80003, 80004], true)) {
            throw new MetaMarketingFailure('rate_limited', true, max(60, $this->pauseSeconds));
        }
        if ($status === 0) {
            throw new MetaMarketingFailure('network', true);
        }
        if ($status >= 500 || ($error['is_transient'] ?? false) === true || in_array($code, [1, 2], true)) {
            throw new MetaMarketingFailure('unavailable', true, $this->pauseSeconds);
        }
        if ($code === 10 || $code === 200 || $status === 403) {
            throw new MetaMarketingFailure('permission_denied');
        }
        $actualVersion = $metadata['facebook-api-version'] ?? null;
        if ($code === 2635 || ($actualVersion !== null && $actualVersion !== $this->version)) {
            throw new MetaMarketingFailure('version_mismatch');
        }
        if ($code === 100 || $status === 400) {
            throw new MetaMarketingFailure('unsupported');
        }
        if ($status < 200 || $status > 299 || !is_array($body) || isset($body['error'])) {
            throw new MetaMarketingFailure('invalid_response', $status >= 200 && $status < 300);
        }
        return $this->removeSecret($body);
    }

    private function removeSecret(array $data): array
    {
        $safe = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && str_contains($key, $this->token)) {
                continue;
            }
            // Keep only the presence of the next link. The URL can contain the access token.
            if ($key === 'next' && $value !== null) {
                $safe[$key] = true;
            } elseif (is_array($value)) {
                $safe[$key] = $this->removeSecret($value);
            } elseif (is_string($value) && str_contains($value, $this->token)) {
                $safe[$key] = null;
            } else {
                $safe[$key] = $value;
            }
        }
        return $safe;
    }

    private function readUsage(array $headers): void
    {
        $retry = $headers['retry-after'] ?? null;
        if (is_string($retry)) {
            if (ctype_digit($retry)) {
                $this->pauseSeconds = min(86400, (int) $retry);
            } else {
                $date = strtotime($retry);
                $this->pauseSeconds = $date === false ? 0 : max(0, min(86400, $date - time()));
            }
        }
        $groups = [];
        foreach (['x-app-usage', 'x-ad-account-usage', 'x-business-use-case-usage'] as $key) {
            $data = json_decode((string) ($headers[$key] ?? ''), true);
            if (!is_array($data)) {
                continue;
            }
            if ($key !== 'x-business-use-case-usage') {
                $groups[] = $data;
                continue;
            }
            foreach ($data as $entries) {
                foreach (is_array($entries) ? $entries : [] as $entry) {
                    if (is_array($entry)) {
                        $groups[] = $entry;
                    }
                }
            }
        }
        foreach ($groups as $group) {
            foreach (['call_count', 'total_cputime', 'total_time', 'acc_id_util_pct'] as $field) {
                if (is_numeric($group[$field] ?? null)) {
                    $this->ratePercent = max($this->ratePercent, min(1000, (int) $group[$field]));
                }
            }
            if (is_numeric($group['estimated_time_to_regain_access'] ?? null)) {
                $this->pauseSeconds = max($this->pauseSeconds, min(86400, (int) $group['estimated_time_to_regain_access'] * 60));
            }
        }
        if ($this->ratePercent >= 90) {
            $this->pauseSeconds = max(120, $this->pauseSeconds);
        }
    }

    private static function curl(string $url, array $headers): array
    {
        $handle = curl_init($url);
        if ($handle === false) {
            return ['status' => 0];
        }
        $body = '';
        $responseHeaders = [];
        curl_setopt_array($handle, [
            CURLOPT_HTTPGET => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_PROXY => '',
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 6,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHeaders): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $responseHeaders = [];
                }
                [$key, $value] = array_pad(explode(':', $line, 2), 2, '');
                $key = strtolower(trim($key));
                if (in_array($key, ['retry-after', 'facebook-api-version', 'x-business-use-case-usage',
                    'x-ad-account-usage', 'x-app-usage'], true) && strlen($value) <= 16384) {
                    $responseHeaders[$key] = trim($value);
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 2_097_152) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $completed = curl_exec($handle) !== false;
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);
        return ['status' => $completed ? $status : 0, 'headers' => $responseHeaders,
            'body' => $completed ? json_decode($body, true, 64, JSON_BIGINT_AS_STRING) : null];
    }
}
