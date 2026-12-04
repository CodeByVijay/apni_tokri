<?php

declare(strict_types=1);

/** wa.me compose links only (Phase 3 — no WhatsApp API). */
final class CartRecoveryWhatsappCompose
{
    public static function urlForMobile(string $mobile, string $message): ?string
    {
        $digits = preg_replace('/\D+/', '', $mobile) ?? '';
        if (strlen($digits) === 10) {
            $digits = '91' . $digits;
        }
        if (strlen($digits) < 11 || strlen($digits) > 15) {
            return null;
        }
        $text = trim($message);
        if ($text === '') {
            return null;
        }

        return 'https://wa.me/' . $digits . '?text=' . rawurlencode($text);
    }
}