<?php

declare(strict_types=1);

final class CartRecoveryTemplateRepository
{
    /** @return list<array<string, mixed>> */
    public static function activeForChannel(string $channel, ?string $locale = null): array
    {
        if (!CartRecoverySchema::ready()) {
            return [];
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        $sql = 'SELECT * FROM cart_recovery_templates WHERE channel = ? AND is_active = 1 ORDER BY sort_order ASC, id ASC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$channel]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if ($locale === null) {
            return $rows;
        }

        return array_values(array_filter(
            $rows,
            static fn (array $r): bool => (string) ($r['locale'] ?? 'en') === $locale
        ));
    }

    /** @return array<string, mixed>|null */
    public static function findById(int $id): ?array
    {
        if ($id <= 0 || !CartRecoverySchema::ready()) {
            return null;
        }
        $stmt = Database::pdo()->prepare('SELECT * FROM cart_recovery_templates WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /** @return array<string, mixed>|null */
    public static function findActiveTheme(string $channel, string $themeSlug, string $locale): ?array
    {
        if (!CartRecoverySchema::ready() || $themeSlug === '') {
            return null;
        }
        $locales = in_array($locale, ['en', 'hi', 'hinglish'], true) ? [$locale, 'en'] : ['en'];
        foreach ($locales as $loc) {
            $stmt = Database::pdo()->prepare(
                'SELECT * FROM cart_recovery_templates
                 WHERE channel = ? AND theme_slug = ? AND locale = ? AND is_active = 1
                 ORDER BY id ASC LIMIT 1'
            );
            $stmt->execute([$channel, $themeSlug, $loc]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                return $row;
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    public static function findByKey(string $key): ?array
    {
        if ($key === '' || !CartRecoverySchema::ready()) {
            return null;
        }
        $stmt = Database::pdo()->prepare('SELECT * FROM cart_recovery_templates WHERE template_key = ? LIMIT 1');
        $stmt->execute([$key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    public static function countAll(): int
    {
        if (!CartRecoverySchema::ready()) {
            return 0;
        }

        return (int) Database::pdo()->query('SELECT COUNT(*) FROM cart_recovery_templates')->fetchColumn();
    }

    /**
     * @param array<string, mixed> $data
     * @return array{ok: bool, id?: int, message?: string}
     */
    public static function save(int $id, array $data): array
    {
        if (!CartRecoverySchema::ready()) {
            return ['ok' => false, 'message' => 'Schema missing'];
        }
        $pdo = Database::pdo();
        $bodyHtml = EmailHtmlSanitize::clean((string) ($data['body_html'] ?? ''));
        if ($id > 0) {
            $pdo->prepare(
                'UPDATE cart_recovery_templates SET subject = ?, preheader = ?, headline = ?, body_html = ?, body_text = ?,
                 whatsapp_body = ?, is_active = ?, version = version + 1, updated_at = NOW() WHERE id = ?'
            )->execute([
                mb_substr((string) ($data['subject'] ?? ''), 0, 255),
                mb_substr((string) ($data['preheader'] ?? ''), 0, 255),
                mb_substr((string) ($data['headline'] ?? ''), 0, 255),
                $bodyHtml,
                (string) ($data['body_text'] ?? ''),
                (string) ($data['whatsapp_body'] ?? ''),
                !empty($data['is_active']) ? 1 : 0,
                $id,
            ]);

            return ['ok' => true, 'id' => $id];
        }

        return ['ok' => false, 'message' => 'Cannot create templates here — use seeder defaults.'];
    }
}