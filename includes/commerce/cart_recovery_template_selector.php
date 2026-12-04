<?php

declare(strict_types=1);

final class CartRecoveryTemplateSelector
{
    /**
     * @param array<string, mixed> $context snapshot summary + flags
     * @return array<string, mixed>|null
     */
    public static function choose(
        string $channel,
        int $customerId,
        array $context,
        ?int $forcedTemplateId = null,
        ?string $locale = null
    ): ?array {
        if (!CartRecoverySchema::ready()) {
            return null;
        }
        CartRecoveryTemplateSeeder::ensureDefaults();
        $locale = $locale !== null && in_array($locale, ['en', 'hi', 'hinglish'], true)
            ? $locale
            : CartRecoverySettings::defaultLocale();
        if ($forcedTemplateId !== null && $forcedTemplateId > 0) {
            $t = CartRecoveryTemplateRepository::findById($forcedTemplateId);
            if ($t !== null && (string) ($t['channel'] ?? '') === $channel && self::templateEligible($t, $context)) {
                return $t;
            }

            return null;
        }
        $templates = CartRecoveryTemplateRepository::activeForChannel($channel, $locale);
        if ($templates === [] && $locale !== 'en') {
            $templates = CartRecoveryTemplateRepository::activeForChannel($channel, 'en');
        }
        $eligible = [];
        foreach ($templates as $t) {
            if (self::templateEligible($t, $context)) {
                $eligible[] = $t;
            }
        }
        if ($eligible === []) {
            return null;
        }
        if (!CartRecoverySettings::smartRotationEnabled()) {
            return $eligible[0];
        }
        $used = self::usedThemeSlugs($customerId, $channel);
        foreach ($eligible as $t) {
            $slug = (string) ($t['theme_slug'] ?? '');
            if ($slug !== '' && !in_array($slug, $used, true)) {
                return $t;
            }
        }

        return $eligible[0];
    }

    /** @param array<string, mixed> $template */
    public static function templateEligible(array $template, array $context): bool
    {
        if (!empty($template['requires_verified_savings']) && (float) ($context['savings_inr'] ?? 0) <= 0) {
            return false;
        }
        if (!empty($template['requires_coupon']) && empty($context['coupon_id']) && empty($context['coupon_code'])) {
            return false;
        }
        if (!empty($template['requires_meal_match']) && empty($context['has_fresh_produce'])) {
            return false;
        }

        return true;
    }

    /** @return list<string> */
    private static function usedThemeSlugs(int $customerId, string $channel): array
    {
        $ch = $channel === 'email' ? 'email' : 'whatsapp_compose';
        $stmt = Database::pdo()->prepare(
            'SELECT t.theme_slug FROM cart_recovery_reminders r
             INNER JOIN cart_recovery_templates t ON t.id = r.template_id
             WHERE r.customer_id = ? AND r.channel = ?
               AND r.status IN (\'sent\',\'smtp_accepted\',\'queued\',\'compose_opened\',\'manually_confirmed\')
               AND r.created_at >= DATE_SUB(NOW(), INTERVAL 90 DAY)
             ORDER BY r.id DESC LIMIT 20'
        );
        $stmt->execute([$customerId, $ch]);
        $slugs = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $s = (string) ($row['theme_slug'] ?? '');
            if ($s !== '') {
                $slugs[] = $s;
            }
        }

        return $slugs;
    }
}