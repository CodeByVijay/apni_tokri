<?php

declare(strict_types=1);

/** A single URL allowlist for capture and redirects. Input is self-reported. */
final class WebsiteAttribution
{
    private const IDS = ['campaign_id', 'adset_id', 'ad_id'];
    private const SLUGS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'utm_id',
        'site_source_name', 'placement'];

    public static function parameters(string $query): array
    {
        if ($query === '' || strlen($query) > 4096) {
            return [];
        }
        $parts = explode('&', $query);
        if (count($parts) > 50) {
            return [];
        }
        $params = [];
        $seen = [];
        foreach ($parts as $part) {
            [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
            $key = strtolower(urldecode($key));
            $root = explode('[', $key, 2)[0];
            if (isset($seen[$root]) || $key !== $root) {
                $seen[$root] = true;
                unset($params[$root]);
                continue;
            }
            $seen[$key] = true;
            $value = urldecode($value);
            if (in_array($key, self::IDS, true) && preg_match('/^[1-9][0-9]{0,24}$/D', $value)) {
                $params[$key] = $value;
            } elseif ($key === 'fbclid' && preg_match('/^[A-Za-z0-9_-]{8,250}$/D', $value)) {
                $params[$key] = $value;
            } elseif (in_array($key, self::SLUGS, true)
                && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9 _.-]{0,79}$/D', $value)
                && !preg_match('/(?:^|\D)[0-9]{10}(?:\D|$)/', $value)) {
                $params[$key] = trim($value);
            }
        }
        ksort($params);
        return $params;
    }

    public static function redirectParameters(string $query): array
    {
        $output = self::parameters($query);
        $parts = strlen($query) <= 4096 ? explode('&', $query) : [];
        $refs = [];
        foreach ($parts as $part) {
            [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
            if (urldecode($key) === 'ref') {
                $refs[] = strtoupper(urldecode($value));
            }
        }
        if (count($refs) === 1 && preg_match('/^[A-Z0-9]{6,32}$/D', $refs[0])) {
            $output['ref'] = $refs[0];
        }
        return $output;
    }

    public static function referrerDomain(string $url, string $ownHost): ?string
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = strtolower(rtrim((string) parse_url($url, PHP_URL_HOST), '.'));
        $host = preg_replace('/^www\./', '', $host);
        $ownHost = preg_replace('/^www\./', '', strtolower($ownHost));
        if (!in_array($scheme, ['http', 'https'], true) || $host === $ownHost || $host === ''
            || strlen($host) > 100 || filter_var($host, FILTER_VALIDATE_IP)
            || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/D', $host)) {
            return null;
        }
        return $host;
    }

    /** Keep the first known eligible touch and recent touch history within a bounded window. */
    public static function updateTouches(array $touches, ?array $touch, int $now, int $days): array
    {
        $cutoff = $now - $days * 86400;
        $touches = array_values(array_filter($touches, static fn ($item): bool =>
            is_array($item) && ($item['at'] ?? 0) >= $cutoff && $item['at'] <= $now));
        $latest = $touches[count($touches) - 1] ?? null;
        if ($touch !== null && ($latest === null || $latest['key'] !== $touch['key'] || $latest['at'] <= $now - 1800)) {
            $touches[] = $touch + ['at' => $now];
        }
        return count($touches) <= 64 ? $touches : array_merge([$touches[0]], array_slice($touches, -63));
    }

    public static function capture(string $query, string $landing, ?string $referrer): ?array
    {
        $params = self::parameters($query);
        if ($params === [] && $referrer === null) {
            return null;
        }
        if (isset($params['fbclid'])) {
            $params['click_id_hash'] = hash('sha256', $params['fbclid']);
            unset($params['fbclid']);
        }
        $touch = [
            'tags' => $params, 'landing_path' => $landing, 'referrer_domain' => $referrer,
            'source' => $params['utm_source'] ?? $params['site_source_name'] ?? $referrer,
            'medium' => $params['utm_medium'] ?? ($params === [] ? 'referral' : null),
            'evidence' => $params === [] ? 'referrer' : 'url_tags',
        ];
        return $touch + ['key' => hash('sha256', json_encode($touch, JSON_THROW_ON_ERROR))];
    }

    public static function forOrder(?array $touch): ?array
    {
        if ($touch !== null) {
            unset($touch['key'], $touch['tags']['click_id_hash']);
        }
        return $touch;
    }
}
