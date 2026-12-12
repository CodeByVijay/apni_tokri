<?php

declare(strict_types=1);

/**
 * Partner Hub — Independent Partner Portal Branding Service.
 *
 * Stores configuration in partner_settings and uploaded assets in
 * /Partner_Hub/uploads/branding/ so Partner Hub remains independent
 * from the main application branding.
 */
final class PartnerBrandingService
{
    public const KEY_NAME = 'portal_brand_name';
    public const KEY_LOGO = 'portal_logo_path';
    public const KEY_FAVICON = 'portal_favicon_path';
    public const KEY_EMAIL_USE_PORTAL = 'portal_email_use_portal_branding';

    private const MAX_LOGO_BYTES = 2 * 1024 * 1024;
    private const MAX_FAVICON_BYTES = 512 * 1024;
    private const MAX_LOGO_PX = 1200;
    private const MAX_FAVICON_PX = 512;

    /** @var array<string, list<string>> */
    private static $logoMimes = [
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/png' => ['png'],
        'image/webp' => ['webp'],
        'image/gif' => ['gif'],
    ];

    /** @var array<string, list<string>> */
    private static $faviconMimes = [
        'image/png' => ['png'],
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/webp' => ['webp'],
        'image/x-icon' => ['ico'],
        'image/vnd.microsoft.icon' => ['ico'],
    ];

    public static function partnerHubRoot(): string
    {
        $envRoot = trim((string) getenv('PARTNER_HUB_ROOT'));
        if ($envRoot !== '' && self::isPartnerHubDir($envRoot)) {
            return rtrim($envRoot, '/\\');
        }

        $parent = dirname(APNI_TOKRI_ROOT);
        $candidates = [];

        try {
            $configuredUrl = trim((string) Database::pdo()
                ->query("SELECT setting_value FROM partner_settings WHERE setting_key = 'partner_hub_base_url' LIMIT 1")
                ->fetchColumn());
            if ($configuredUrl !== '') {
                $urlPath = trim((string) (parse_url($configuredUrl, PHP_URL_PATH) ?? ''), '/');
                $urlHost = strtolower(trim((string) (parse_url($configuredUrl, PHP_URL_HOST) ?? '')));
                $docRoot = rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/\\');
                if ($urlPath !== '') {
                    $candidates[] = $parent . '/' . basename($urlPath);
                    $candidates[] = APNI_TOKRI_ROOT . '/' . $urlPath;
                    if ($docRoot !== '') {
                        $candidates[] = $docRoot . '/' . $urlPath;
                    }
                }
                if ($urlHost !== '') {
                    $candidates[] = $parent . '/' . $urlHost;
                    $candidates[] = dirname($parent) . '/' . $urlHost;
                    $subLabel = explode('.', $urlHost)[0] ?? '';
                    if ($subLabel !== '' && $subLabel !== 'www') {
                        $candidates[] = APNI_TOKRI_ROOT . '/' . $subLabel;
                        $candidates[] = $parent . '/' . $subLabel;
                    }
                }
            }
        } catch (Throwable $e) {
            // Fall through to sibling discovery
        }

        $mainDir = basename(APNI_TOKRI_ROOT);
        foreach ([
            $mainDir . '_partner_hub',
            'veggie_tokri_partner_hub',
            'Partner_Hub',
            'partner_hub',
            'partner-hub',
            'partners',
            'Apni_Tokri_Partner_Hub',
        ] as $folder) {
            $candidates[] = $parent . '/' . $folder;
            $candidates[] = APNI_TOKRI_ROOT . '/' . $folder;
        }

        foreach (array_unique($candidates) as $dir) {
            if (self::isPartnerHubDir($dir)) {
                return rtrim($dir, '/\\');
            }
        }

        return $parent . '/veggie_tokri_partner_hub';
    }

    private static function isPartnerHubDir(string $dir): bool
    {
        return is_dir($dir) && (is_file($dir . '/config/portal.php') || is_file($dir . '/includes/functions.php'));
    }

    public static function resolvePortalPublicBaseUrl(?PDO $pdo = null): string
    {
        if (class_exists('PartnerEmailRenderer')) {
            $resolved = rtrim(PartnerEmailRenderer::resolvePortalBaseUrl($pdo ?? Database::pdo()), '/');
            if ($resolved !== '') {
                return $resolved;
            }
        }

        $hubFolder = basename(self::partnerHubRoot());
        $base = function_exists('url_base') ? rtrim((string) url_base(), '/') : '';
        if ($base !== '') {
            $mainFolder = basename(APNI_TOKRI_ROOT);
            $parentBase = preg_replace('#/(?:' . preg_quote($mainFolder, '#') . '|Apni_Tokri)$#', '', $base);
            return rtrim((string) $parentBase, '/') . '/' . $hubFolder;
        }

        return '/' . $hubFolder;
    }

    public static function assetVersion(string $relativePath): string
    {
        $clean = ltrim($relativePath, '/');
        if ($clean === '') {
            return '';
        }
        $abs = self::partnerHubRoot() . '/' . $clean;
        if (is_file($abs)) {
            $mtime = @filemtime($abs);
            if ($mtime !== false) {
                return (string) $mtime;
            }
        }

        return '';
    }

    /** @return array{brand_name: string, logo_path: string, favicon_path: string, email_use_portal: bool} */
    public static function getBranding(?PDO $pdo = null): array
    {
        $out = [
            'brand_name' => 'Partner Hub',
            'logo_path' => '',
            'favicon_path' => '',
            'email_use_portal' => true,
        ];
        try {
            $db = $pdo ?? Database::pdo();
            $rows = $db->query(
                "SELECT setting_key, setting_value FROM partner_settings
                 WHERE setting_key IN ('portal_brand_name', 'portal_logo_path', 'portal_favicon_path', 'portal_email_use_portal_branding')"
            )->fetchAll(PDO::FETCH_KEY_PAIR);
            if (is_array($rows)) {
                $name = trim((string) ($rows[self::KEY_NAME] ?? ''));
                if ($name !== '') {
                    $out['brand_name'] = $name;
                }
                $out['logo_path'] = trim((string) ($rows[self::KEY_LOGO] ?? ''));
                $out['favicon_path'] = trim((string) ($rows[self::KEY_FAVICON] ?? ''));
                if (array_key_exists(self::KEY_EMAIL_USE_PORTAL, $rows)) {
                    $out['email_use_portal'] = ((string) $rows[self::KEY_EMAIL_USE_PORTAL]) === '1';
                }
            }
        } catch (Throwable $e) {
            // Safe defaults
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $files
     * @return array{ok: bool, message: string}
     */
    public static function saveFromRequest(array $post, array $files, ?int $actingAdminUserId = null): array
    {
        if (!Install::isSchemaReady()) {
            return ['ok' => false, 'message' => 'Database schema is not ready.'];
        }
        $brandName = trim((string) ($post['portal_brand_name'] ?? ''));
        if (mb_strlen($brandName) > 80) {
            return ['ok' => false, 'message' => 'Portal name must be 80 characters or fewer.'];
        }
        $emailUsePortal = !empty($post['portal_email_use_portal_branding']) ? '1' : '0';

        $before = self::getBranding();
        $logoPath = $before['logo_path'];
        $faviconPath = $before['favicon_path'];
        $toDelete = [];

        if (!empty($post['remove_portal_logo']) && $logoPath !== '') {
            $toDelete[] = $logoPath;
            $logoPath = '';
        }
        if (!empty($post['remove_portal_favicon']) && $faviconPath !== '') {
            $toDelete[] = $faviconPath;
            $faviconPath = '';
        }

        if (isset($files['portal_logo']) && (int) ($files['portal_logo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $up = self::storeUpload($files['portal_logo'], 'logo');
            if (!$up['ok']) {
                return ['ok' => false, 'message' => (string) ($up['message'] ?? 'Logo upload failed.')];
            }
            if ($logoPath !== '') {
                $toDelete[] = $logoPath;
            }
            $logoPath = (string) $up['path'];
        }

        if (isset($files['portal_favicon']) && (int) ($files['portal_favicon']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $up = self::storeUpload($files['portal_favicon'], 'favicon');
            if (!$up['ok']) {
                return ['ok' => false, 'message' => (string) ($up['message'] ?? 'Favicon upload failed.')];
            }
            if ($faviconPath !== '') {
                $toDelete[] = $faviconPath;
            }
            $faviconPath = (string) $up['path'];
        }

        $newValues = [
            self::KEY_NAME => $brandName !== '' ? $brandName : 'Partner Hub',
            self::KEY_LOGO => $logoPath,
            self::KEY_FAVICON => $faviconPath,
            self::KEY_EMAIL_USE_PORTAL => $emailUsePortal,
        ];

        try {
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
                    'partner.branding_updated',
                    'partner_settings',
                    'portal_branding',
                    ['before' => $before, 'after' => $newValues],
                    $actingAdminUserId
                );
            });

            foreach ($toDelete as $oldRel) {
                $abs = self::partnerHubRoot() . '/' . ltrim($oldRel, '/');
                if (strpos($oldRel, 'uploads/branding/') === 0 && is_file($abs)) {
                    @unlink($abs);
                }
            }

            return ['ok' => true, 'message' => 'Partner Portal branding saved.'];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Failed to save portal branding: ' . $e->getMessage()];
        }
    }

    /**
     * @param array<string, mixed> $file
     * @return array{ok: bool, path?: string, message?: string}
     */
    private static function storeUpload(array $file, string $slot): array
    {
        $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err !== UPLOAD_ERR_OK) {
            $errMap = [
                UPLOAD_ERR_INI_SIZE => 'Uploaded ' . $slot . ' exceeds server upload_max_filesize limit.',
                UPLOAD_ERR_FORM_SIZE => 'Uploaded ' . $slot . ' exceeds form size limit.',
                UPLOAD_ERR_PARTIAL => 'Uploaded ' . $slot . ' was only partially received. Please try again.',
                UPLOAD_ERR_NO_TMP_DIR => 'Server temporary upload directory is missing.',
                UPLOAD_ERR_CANT_WRITE => 'Server failed to write uploaded ' . $slot . ' to disk.',
                UPLOAD_ERR_EXTENSION => 'A PHP extension blocked the ' . $slot . ' upload.',
            ];
            return ['ok' => false, 'message' => $errMap[$err] ?? ('File upload failed for ' . $slot . '.')];
        }
        if (!isset($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            return ['ok' => false, 'message' => 'Invalid file upload.'];
        }
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($file['tmp_name']);
        if (!is_string($mime)) {
            return ['ok' => false, 'message' => 'Could not detect file type.'];
        }
        if ($mime === 'image/svg+xml') {
            return ['ok' => false, 'message' => 'SVG uploads are not allowed. Use PNG, JPEG, or WebP.'];
        }
        $allowed = $slot === 'favicon' ? self::$faviconMimes : self::$logoMimes;
        if (!isset($allowed[$mime])) {
            return ['ok' => false, 'message' => 'Unsupported image format for ' . $slot . '.'];
        }
        $size = (int) ($file['size'] ?? 0);
        $maxBytes = $slot === 'favicon' ? self::MAX_FAVICON_BYTES : self::MAX_LOGO_BYTES;
        if ($size <= 0 || $size > $maxBytes) {
            return ['ok' => false, 'message' => 'Image exceeds the maximum allowed file size.'];
        }
        if (!in_array($mime, ['image/x-icon', 'image/vnd.microsoft.icon'], true)) {
            $info = @getimagesize($file['tmp_name']);
            if ($info === false || (int) ($info[0] ?? 0) < 1 || (int) ($info[1] ?? 0) < 1) {
                return ['ok' => false, 'message' => 'File is not a valid image.'];
            }
            $maxPx = $slot === 'favicon' ? self::MAX_FAVICON_PX : self::MAX_LOGO_PX;
            if ((int) $info[0] > $maxPx || (int) $info[1] > $maxPx) {
                return ['ok' => false, 'message' => "Image dimensions must not exceed {$maxPx}x{$maxPx}px."];
            }
        }

        $destDir = self::partnerHubRoot() . '/uploads/branding';
        if (!is_dir($destDir) && !mkdir($destDir, 0775, true) && !is_dir($destDir)) {
            return ['ok' => false, 'message' => 'Partner Hub branding upload directory (' . basename(self::partnerHubRoot()) . '/uploads/branding) could not be created or is not writable.'];
        }
        if (!is_writable($destDir)) {
            return ['ok' => false, 'message' => 'Partner Hub branding upload directory (' . basename(self::partnerHubRoot()) . '/uploads/branding) is not writable.'];
        }
        $ext = $allowed[$mime][0];
        $name = bin2hex(random_bytes(16)) . '.' . $ext;
        $dest = $destDir . '/' . $name;
        if (!move_uploaded_file($file['tmp_name'], $dest)) {
            return ['ok' => false, 'message' => 'Could not save uploaded file.'];
        }
        @chmod($dest, 0644);

        return ['ok' => true, 'path' => 'uploads/branding/' . $name];
    }
}
