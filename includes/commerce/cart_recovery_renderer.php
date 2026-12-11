<?php

declare(strict_types=1);

final class CartRecoveryRenderer
{
    /**
     * @param array<string, mixed> $template
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $extras coupon, payment url
     * @return array{subject: string, html: string, text: string, whatsapp: string}
     */
    public static function render(string $channel, array $template, array $snapshot, array $extras = []): array
    {
        $vars = self::buildVariables($snapshot, $extras);
        if ($channel === 'whatsapp') {
            $body = (string) ($template['whatsapp_body'] ?? '');
            $msg = NotificationTemplateRenderer::render($body, $vars, false);

            return ['subject' => '', 'html' => '', 'text' => '', 'whatsapp' => $msg];
        }
        $subject = NotificationTemplateRenderer::render((string) ($template['subject'] ?? ''), $vars, false);
        $inner = (string) ($template['body_html'] ?? '');
        $innerRendered = NotificationTemplateRenderer::render($inner, $vars, false);
        $html = CustomerEmailLayout::wrap($innerRendered);
        $textTpl = (string) ($template['body_text'] ?? '');
        $text = NotificationTemplateRenderer::render($textTpl !== '' ? $textTpl : strip_tags($innerRendered), $vars, false);
        if ($text === '') {
            $text = self::plainTextFallback($vars);
        }

        return ['subject' => $subject, 'html' => $html, 'text' => $text, 'whatsapp' => ''];
    }

    /**
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $extras
     * @return array<string, string>
     */
    public static function buildVariables(array $snapshot, array $extras = []): array
    {
        $customerName = (string) ($extras['customer_name'] ?? $snapshot['customer_name'] ?? 'there');
        $merch = MarketingSettings::formatInr((float) ($snapshot['summary']['merchandise_subtotal_inr'] ?? 0));
        $savings = MarketingSettings::formatInr((float) ($snapshot['summary']['total_customer_savings'] ?? 0));
        $cartUrl = SeoUrl::absolute('/cart.php');
        $lines = $snapshot['lines'] ?? [];
        $productSummary = self::productSummaryLine($lines);
        $hasProduce = self::hasFreshProduce($lines);

        return [
            'customer_name' => $customerName,
            'merchandise_total' => $merch,
            'savings_total' => $savings,
            'cart_url' => $cartUrl,
            'product_summary' => $productSummary,
            'product_table_html' => self::productTableHtml($lines),
            'cart_button_html' => self::ctaButtonHtml($cartUrl, 'View your cart'),
            'coupon_block_html' => self::couponBlockHtml($extras),
            'coupon_code' => (string) ($extras['coupon_code'] ?? ''),
            'meal_idea_text' => $hasProduce ? self::mealIdeaForLines($lines) : 'Use your cart ingredients in a simple home-cooked meal.',
            'payment_url' => (string) ($extras['payment_url'] ?? ''),
            'unsubscribe_url' => (string) ($extras['unsubscribe_url'] ?? ''),
        ];
    }

    /** @param list<array<string, mixed>> $lines */
    private static function productSummaryLine(array $lines): string
    {
        $parts = [];
        foreach (array_slice($lines, 0, 5) as $line) {
            if (empty($line['included_in_purchasable_totals'])) {
                continue;
            }
            $name = (string) ($line['product_name'] ?? '');
            $qty = (int) ($line['quantity'] ?? 0);
            if ($name !== '' && $qty > 0) {
                $parts[] = $name . ' ×' . $qty;
            }
        }

        return $parts === [] ? 'your selected items' : implode(', ', $parts);
    }

    /** @param list<array<string, mixed>> $lines */
    private static function productTableHtml(array $lines): string
    {
        $rows = '';
        foreach (array_slice($lines, 0, 8) as $line) {
            if (empty($line['included_in_purchasable_totals'])) {
                continue;
            }
            $img = (string) ($line['image_url'] ?? '');
            $imgCell = $img !== ''
                ? '<img src="' . Security::escape($img) . '" alt="" width="56" height="56" style="border-radius:8px;object-fit:cover;max-width:56px;height:auto;">'
                : '';
            $name = Security::escape((string) ($line['product_name'] ?? ''));
            $variant = Security::escape((string) ($line['variant_name'] ?? ''));
            $qty = (int) ($line['quantity'] ?? 0);
            $price = MarketingSettings::formatInr((float) ($line['line_subtotal'] ?? 0));
            $rows .= '<tr><td style="padding:8px 4px;">' . $imgCell . '</td><td style="padding:8px;font-size:14px;">'
                . $name . ($variant !== '' ? '<br><span style="color:#666;font-size:12px;">' . $variant . '</span>' : '')
                . '</td><td style="padding:8px;text-align:center;">' . $qty . '</td><td style="padding:8px;text-align:right;">'
                . Security::escape($price) . '</td></tr>';
        }
        if ($rows === '') {
            return '';
        }

        return '<table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="margin:16px 0;">'
            . $rows . '</table>';
    }

    private static function ctaButtonHtml(string $url, string $label): string
    {
        return '<p style="margin:24px 0 8px;"><a href="' . Security::escape($url) . '" style="background:#2d6a4f;color:#fff;'
            . 'padding:12px 24px;border-radius:8px;text-decoration:none;font-weight:bold;display:inline-block;">'
            . Security::escape($label) . '</a></p>';
    }

    /** @param array<string, mixed> $extras */
    private static function couponBlockHtml(array $extras): string
    {
        $code = trim((string) ($extras['coupon_code'] ?? ''));
        if ($code === '') {
            return '';
        }

        return '<p style="background:#f8f4ff;border:1px dashed #6a4c93;padding:12px;border-radius:8px;margin:12px 0;">'
            . 'Your code: <strong>' . Security::escape(strtoupper($code)) . '</strong></p>';
    }

    /** @param list<array<string, mixed>> $lines */
    private static function hasFreshProduce(array $lines): bool
    {
        foreach ($lines as $line) {
            if (!empty($line['included_in_purchasable_totals'])) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array<string, mixed>> $lines */
    private static function mealIdeaForLines(array $lines): string
    {
        $names = [];
        foreach ($lines as $line) {
            $n = strtolower((string) ($line['product_name'] ?? ''));
            if ($n !== '') {
                $names[] = $n;
            }
        }
        $joined = implode(' ', $names);
        if (str_contains($joined, 'tomato') || str_contains($joined, 'onion')) {
            return 'Try a quick tomato-onion sabzi or soup with what is in your cart.';
        }

        return 'Combine your cart vegetables in a simple stir-fry or dal this week.';
    }

    /** @param array<string, string> $vars */
    private static function plainTextFallback(array $vars): string
    {
        return 'Hi ' . ($vars['customer_name'] ?? '') . ', your Veggie Tokri cart (' . ($vars['merchandise_total'] ?? '')
            . ') is saved. ' . ($vars['product_summary'] ?? '') . ' View: ' . ($vars['cart_url'] ?? '');
    }
}