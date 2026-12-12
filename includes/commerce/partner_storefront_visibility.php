<?php

declare(strict_types=1);

/**
 * Main Storefront Partner Program Visibility Configuration.
 *
 * Reuses partner_settings (including partner_hub_base_url) so storefront links
 * and promotional sections can be controlled from Admin → Partner Management → Settings.
 */
final class PartnerStorefrontVisibility
{
    /** @var array<string, string> */
    private const DEFAULTS = [
        'storefront_partner_visible' => '0',
        'storefront_partner_nav_title' => 'Become a Partner',
        'storefront_partner_show_desktop_header' => '1',
        'storefront_partner_show_mobile_nav' => '1',
        'storefront_partner_show_homepage' => '1',
        'storefront_partner_show_footer' => '1',
        'storefront_partner_footer_title' => 'Partner Program',
        'storefront_partner_footer_primary_label' => 'Become a Partner',
        'storefront_partner_footer_login_label' => 'Partner Login',
        'storefront_partner_home_heading' => 'Grow With Us as a Community Partner',
        'storefront_partner_home_description' => 'Share fresh, everyday produce with your audience using your own partner link and personal coupon code.',
        'storefront_partner_home_primary_cta' => 'Become a Partner',
        'storefront_partner_home_secondary_cta' => 'Partner Login',
        'storefront_partner_home_show_secondary' => '1',
        'partner_hub_base_url' => '',
    ];

    /** @return array<string, mixed> */
    public static function getConfig(?PDO $pdo = null): array
    {
        static $cached = null;
        if ($cached !== null && $pdo === null) {
            return $cached;
        }

        $cfg = self::DEFAULTS;
        try {
            $db = $pdo ?? Database::pdo();
            $keys = "'" . implode("','", array_keys(self::DEFAULTS)) . "'";
            $rows = $db->query(
                "SELECT setting_key, setting_value FROM partner_settings WHERE setting_key IN ({$keys})"
            )->fetchAll(PDO::FETCH_KEY_PAIR);
            if (is_array($rows)) {
                foreach (self::DEFAULTS as $k => $def) {
                    if (array_key_exists($k, $rows)) {
                        $val = trim((string) $rows[$k]);
                        if ($k === 'partner_hub_base_url' || $val !== '') {
                            $cfg[$k] = $val;
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            // Safe defaults (disabled) when partner_settings is unavailable
        }

        $portalUrl = self::resolvePortalUrl($cfg, $pdo);
        $masterVisible = $cfg['storefront_partner_visible'] === '1' && $portalUrl !== '';

        $out = [
            'enabled' => $cfg['storefront_partner_visible'] === '1',
            'active' => $masterVisible,
            'portal_url' => $portalUrl,
            'login_url' => $portalUrl !== '' ? ($portalUrl . '/login.php') : '',
            'partner_hub_base_url' => $cfg['partner_hub_base_url'],
            'nav_title' => $cfg['storefront_partner_nav_title'],
            'show_desktop_header' => $masterVisible && $cfg['storefront_partner_show_desktop_header'] === '1',
            'show_mobile_nav' => $masterVisible && $cfg['storefront_partner_show_mobile_nav'] === '1',
            'show_homepage' => $masterVisible && $cfg['storefront_partner_show_homepage'] === '1',
            'show_footer' => $masterVisible && $cfg['storefront_partner_show_footer'] === '1',
            'raw_show_desktop_header' => $cfg['storefront_partner_show_desktop_header'] === '1',
            'raw_show_mobile_nav' => $cfg['storefront_partner_show_mobile_nav'] === '1',
            'raw_show_homepage' => $cfg['storefront_partner_show_homepage'] === '1',
            'raw_show_footer' => $cfg['storefront_partner_show_footer'] === '1',
            'footer_title' => $cfg['storefront_partner_footer_title'],
            'footer_primary_label' => $cfg['storefront_partner_footer_primary_label'],
            'footer_login_label' => $cfg['storefront_partner_footer_login_label'],
            'home_heading' => $cfg['storefront_partner_home_heading'],
            'home_description' => $cfg['storefront_partner_home_description'],
            'home_primary_cta' => $cfg['storefront_partner_home_primary_cta'],
            'home_secondary_cta' => $cfg['storefront_partner_home_secondary_cta'],
            'home_show_secondary' => $cfg['storefront_partner_home_show_secondary'] === '1',
        ];

        if ($pdo === null) {
            $cached = $out;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $post
     * @return array{ok: bool, message: string}
     */
    public static function saveFromRequest(array $post, ?int $actingAdminUserId = null): array
    {
        if (!Install::isSchemaReady()) {
            return ['ok' => false, 'message' => 'Database schema is not ready.'];
        }

        $portalUrlRaw = trim((string) ($post['partner_hub_base_url'] ?? ''));
        if ($portalUrlRaw !== '') {
            if (!filter_var($portalUrlRaw, FILTER_VALIDATE_URL)) {
                return ['ok' => false, 'message' => 'Enter a valid Partner Portal URL (http:// or https://).'];
            }
            $scheme = strtolower((string) (parse_url($portalUrlRaw, PHP_URL_SCHEME) ?? ''));
            if (!in_array($scheme, ['http', 'https'], true)) {
                return ['ok' => false, 'message' => 'Partner Portal URL must use http:// or https://.'];
            }
            $portalUrlRaw = rtrim($portalUrlRaw, '/');
        }

        $navTitle = self::clampText($post['storefront_partner_nav_title'] ?? '', 40, self::DEFAULTS['storefront_partner_nav_title']);
        $footerTitle = self::clampText($post['storefront_partner_footer_title'] ?? '', 40, self::DEFAULTS['storefront_partner_footer_title']);
        $footerPrimary = self::clampText($post['storefront_partner_footer_primary_label'] ?? '', 40, self::DEFAULTS['storefront_partner_footer_primary_label']);
        $footerLogin = self::clampText($post['storefront_partner_footer_login_label'] ?? '', 40, self::DEFAULTS['storefront_partner_footer_login_label']);
        $homeHeading = self::clampText($post['storefront_partner_home_heading'] ?? '', 100, self::DEFAULTS['storefront_partner_home_heading']);
        $homeDesc = self::clampText($post['storefront_partner_home_description'] ?? '', 250, self::DEFAULTS['storefront_partner_home_description']);
        $homePrimary = self::clampText($post['storefront_partner_home_primary_cta'] ?? '', 40, self::DEFAULTS['storefront_partner_home_primary_cta']);
        $homeSecondary = self::clampText($post['storefront_partner_home_secondary_cta'] ?? '', 40, self::DEFAULTS['storefront_partner_home_secondary_cta']);

        $newValues = [
            'storefront_partner_visible' => !empty($post['storefront_partner_visible']) ? '1' : '0',
            'partner_hub_base_url' => $portalUrlRaw,
            'storefront_partner_nav_title' => $navTitle,
            'storefront_partner_show_desktop_header' => !empty($post['storefront_partner_show_desktop_header']) ? '1' : '0',
            'storefront_partner_show_mobile_nav' => !empty($post['storefront_partner_show_mobile_nav']) ? '1' : '0',
            'storefront_partner_show_homepage' => !empty($post['storefront_partner_show_homepage']) ? '1' : '0',
            'storefront_partner_show_footer' => !empty($post['storefront_partner_show_footer']) ? '1' : '0',
            'storefront_partner_footer_title' => $footerTitle,
            'storefront_partner_footer_primary_label' => $footerPrimary,
            'storefront_partner_footer_login_label' => $footerLogin,
            'storefront_partner_home_heading' => $homeHeading,
            'storefront_partner_home_description' => $homeDesc,
            'storefront_partner_home_primary_cta' => $homePrimary,
            'storefront_partner_home_secondary_cta' => $homeSecondary,
            'storefront_partner_home_show_secondary' => !empty($post['storefront_partner_home_show_secondary']) ? '1' : '0',
        ];

        try {
            $before = self::getConfig();
            Database::transaction(static function (PDO $pdo) use ($newValues, $before, $actingAdminUserId): void {
                $stmt = $pdo->prepare(
                    'INSERT INTO partner_settings (setting_key, setting_value)
                     VALUES (?, ?)
                     ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
                );
                foreach ($newValues as $k => $v) {
                    $stmt->execute([$k, $v]);
                }
                AuditLog::write(
                    'partner.storefront_visibility_updated',
                    'partner_settings',
                    'storefront_visibility',
                    ['before' => $before, 'after' => $newValues],
                    $actingAdminUserId
                );
            });

            return ['ok' => true, 'message' => 'Storefront Partner visibility settings saved.'];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Failed to save storefront visibility: ' . $e->getMessage()];
        }
    }

    private static function clampText($raw, int $maxLen, string $fallback): string
    {
        $clean = trim((string) $raw);
        if ($clean === '') {
            return $fallback;
        }
        return mb_strlen($clean) > $maxLen ? mb_substr($clean, 0, $maxLen) : $clean;
    }

    /** @param array<string, string> $cfg */
    private static function resolvePortalUrl(array $cfg, ?PDO $pdo = null): string
    {
        $configured = rtrim(trim($cfg['partner_hub_base_url'] ?? ''), '/');
        if ($configured !== '' && filter_var($configured, FILTER_VALIDATE_URL)) {
            $scheme = strtolower((string) (parse_url($configured, PHP_URL_SCHEME) ?? ''));
            if (in_array($scheme, ['http', 'https'], true)) {
                return $configured;
            }
        }

        if (class_exists('PartnerEmailRenderer')) {
            try {
                $resolved = rtrim(PartnerEmailRenderer::resolvePortalBaseUrl($pdo ?? Database::pdo()), '/');
                if ($resolved !== '') {
                    return $resolved;
                }
            } catch (Throwable $e) {
                // Fall through
            }
        }

        $base = function_exists('url_base') ? rtrim((string) url_base(), '/') : '';
        if ($base !== '') {
            $mainDir = defined('APNI_TOKRI_ROOT') ? basename(APNI_TOKRI_ROOT) : 'veggie_tokri';
            $parentBase = preg_replace('#/(?:' . preg_quote($mainDir, '#') . '|Apni_Tokri)$#', '', $base);
            $hubDir = 'veggie_tokri_partner_hub';
            if (defined('APNI_TOKRI_ROOT') && is_dir(dirname(APNI_TOKRI_ROOT) . '/Partner_Hub')) {
                $hubDir = 'Partner_Hub';
            }
            return rtrim((string) $parentBase, '/') . '/' . $hubDir;
        }

        return '';
    }
}
