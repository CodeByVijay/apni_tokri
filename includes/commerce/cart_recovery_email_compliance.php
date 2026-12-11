<?php

declare(strict_types=1);

/** Marketing compliance for cart recovery email (unsubscribe link in body + headers). */
final class CartRecoveryEmailCompliance
{
    /**
     * @param array{subject: string, html: string, text: string, whatsapp?: string} $rendered
     * @return array{subject: string, html: string, text: string, whatsapp: string, list_unsubscribe: string}
     */
    public static function apply(array $rendered, string $unsubscribeUrl): array
    {
        $url = trim($unsubscribeUrl);
        $out = [
            'subject' => (string) ($rendered['subject'] ?? ''),
            'html' => (string) ($rendered['html'] ?? ''),
            'text' => (string) ($rendered['text'] ?? ''),
            'whatsapp' => (string) ($rendered['whatsapp'] ?? ''),
            'list_unsubscribe' => $url,
        ];
        if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
            return $out;
        }
        $out['html'] = self::ensureUnsubscribeInHtml($out['html'], $url);
        $out['text'] = self::ensureUnsubscribeInText($out['text'], $url);

        return $out;
    }

    public static function ensureUnsubscribeInHtml(string $html, string $unsubscribeUrl): string
    {
        if ($unsubscribeUrl === '' || str_contains($html, $unsubscribeUrl)) {
            return $html;
        }
        $link = '<p style="margin:16px 0 0;font-size:12px;color:#64748b;line-height:1.5;">'
            . 'You received this cart reminder because you are subscribed to marketing messages. '
            . '<a href="' . Security::escape($unsubscribeUrl) . '" style="color:#2d6a4f;">Unsubscribe</a>'
            . ' from cart recovery emails.</p>';
        $marker = 'border-top:1px solid #e2e8e4';
        $pos = strpos($html, $marker);
        if ($pos !== false) {
            $tdOpen = strrpos(substr($html, 0, $pos), '<td');
            if ($tdOpen !== false) {
                return substr($html, 0, $tdOpen) . '<tr><td style="padding:0 24px 8px;">' . $link . '</td></tr>'
                    . substr($html, $tdOpen);
            }
        }

        return $html . $link;
    }

    public static function ensureUnsubscribeInText(string $text, string $unsubscribeUrl): string
    {
        if ($unsubscribeUrl === '' || str_contains($text, $unsubscribeUrl)) {
            return $text;
        }
        $line = "\n\nUnsubscribe from cart recovery emails: " . $unsubscribeUrl;

        return rtrim($text) . $line;
    }
}