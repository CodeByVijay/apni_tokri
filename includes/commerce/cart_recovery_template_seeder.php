<?php

declare(strict_types=1);

/** Seeds six distinct email + WhatsApp recovery themes (idempotent). */
final class CartRecoveryTemplateSeeder
{
    public static function ensureDefaults(?PDO $pdo = null): void
    {
        if (!CartRecoverySchema::ready()) {
            return;
        }
        $pdo = $pdo ?? Database::pdo();
        require_once APNI_TOKRI_ROOT . '/includes/commerce/cart_recovery_template_catalog.php';
        $stmt = $pdo->prepare(
            'INSERT INTO cart_recovery_templates
             (template_key, channel, theme_slug, locale, version, subject, preheader, headline,
              body_html, body_text, whatsapp_body, requires_verified_savings, requires_coupon, requires_meal_match,
              sort_order, is_active)
             VALUES (?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)'
        );
        foreach (CartRecoveryTemplateCatalog::allTemplateRows() as $def) {
            if (CartRecoveryTemplateRepository::findByKey((string) $def['template_key']) !== null) {
                continue;
            }
            $stmt->execute([
                $def['template_key'],
                $def['channel'],
                $def['theme_slug'],
                $def['locale'],
                $def['subject'],
                $def['preheader'],
                $def['headline'],
                $def['body_html'],
                $def['body_text'],
                $def['whatsapp_body'],
                !empty($def['requires_verified_savings']) ? 1 : 0,
                !empty($def['requires_coupon']) ? 1 : 0,
                !empty($def['requires_meal_match']) ? 1 : 0,
                $def['sort_order'],
            ]);
        }
    }

    /**
     * @param array<string, mixed> $t
     */
    public static function buildEmailHtmlPublic(array $t): string
    {
        return self::emailHtml($t);
    }

    /**
     * @param array<string, mixed> $t
     */
    private static function emailHtml(array $t): string
    {
        $accent = (string) ($t['accent'] ?? '#2d6a4f');
        $headline = Security::escape((string) ($t['email_headline'] ?? $t['headline'] ?? ''));
        $copy = Security::escape((string) ($t['copy'] ?? ''));
        $preheader = Security::escape((string) ($t['email_preheader'] ?? $t['preheader'] ?? ''));
        $products = '{{product_table_html}}';
        $cta = '{{cart_button_html}}';
        $coupon = '{{coupon_block_html}}';
        $layout = (string) ($t['layout'] ?? 'hero');

        $headerStyle = 'background:' . $accent . ';color:#fff;padding:20px 24px;font-family:Helvetica,Arial,sans-serif;';
        $bodyStyle = 'font-family:Helvetica,Arial,sans-serif;font-size:15px;line-height:1.55;color:#1b1b1b;';

        if ($layout === 'split') {
            return '<div style="display:none;max-height:0;overflow:hidden;">' . $preheader . '</div>'
                . '<table width="100%" cellpadding="0" cellspacing="0" role="presentation"><tr><td style="' . $headerStyle . '"><h1 style="margin:0;font-size:22px;">'
                . $headline . '</h1></td></tr><tr><td style="padding:20px;' . $bodyStyle . '"><table width="100%"><tr>'
                . '<td width="55%" valign="top"><p style="margin:0 0 12px;">' . $copy . '</p>' . $coupon . '</td>'
                . '<td width="45%" valign="top">' . $products . '</td></tr></table>' . $cta . '</td></tr></table>';
        }
        if ($layout === 'card') {
            return '<div style="display:none;max-height:0;overflow:hidden;">' . $preheader . '</div>'
                . '<table width="100%" role="presentation" style="' . $bodyStyle . '"><tr><td style="padding:16px;">'
                . '<div style="border:2px solid ' . $accent . ';border-radius:12px;padding:20px;"><h1 style="color:'
                . $accent . ';margin:0 0 8px;font-size:20px;">' . $headline . '</h1><p>' . $copy . '</p>'
                . $products . $coupon . $cta . '</div></td></tr></table>';
        }
        if ($layout === 'banner') {
            return '<div style="display:none;max-height:0;overflow:hidden;">' . $preheader . '</div>'
                . '<table width="100%" role="presentation"><tr><td style="padding:24px;text-align:center;background:#f4fbf7;'
                . $bodyStyle . '"><p style="margin:0;font-size:13px;color:' . $accent . ';">Verified savings {{savings_total}}</p>'
                . '<h1 style="margin:8px 0;color:' . $accent . ';">' . $headline . '</h1><p>' . $copy . '</p>'
                . $products . $coupon . $cta . '</td></tr></table>';
        }
        if ($layout === 'recipe') {
            return '<div style="display:none;max-height:0;overflow:hidden;">' . $preheader . '</div>'
                . '<table width="100%" role="presentation" style="' . $bodyStyle . '"><tr><td style="padding:20px;"><h1 style="color:'
                . $accent . ';">' . $headline . '</h1><p>' . $copy . '</p><p><strong>{{meal_idea_text}}</strong></p>'
                . $products . $coupon . $cta . '</td></tr></table>';
        }
        if ($layout === 'coupon') {
            return '<div style="display:none;max-height:0;overflow:hidden;">' . $preheader . '</div>'
                . '<table width="100%" role="presentation" style="' . $bodyStyle . '"><tr><td style="' . $headerStyle . '"><h1 style="margin:0;">'
                . $headline . '</h1></td></tr><tr><td style="padding:20px;"><p>' . $copy . '</p>'
                . $coupon . $products . $cta . '</td></tr></table>';
        }

        return '<div style="display:none;max-height:0;overflow:hidden;">' . $preheader . '</div>'
            . '<table width="100%" role="presentation"><tr><td style="' . $headerStyle . '"><h1 style="margin:0;font-size:24px;">'
            . $headline . '</h1></td></tr><tr><td style="padding:24px;' . $bodyStyle . '"><p style="margin:0 0 16px;">' . $copy . '</p>'
            . $products . $coupon . $cta . '</td></tr></table>';
    }
}