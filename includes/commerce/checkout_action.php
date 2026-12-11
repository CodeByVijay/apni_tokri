<?php

declare(strict_types=1);

/**
 * Next-step checkout CTA. Display only — placeOrder() remains the eligibility gate.
 *
 * Priority (first match):
 * processing, login, contact, address, updating, unserviceable, address_incomplete,
 * minimum, cart, slot, slot_unavailable, coupon, blocked, gateway, pay.
 */
final class CheckoutAction
{
    /**
     * @param array<string, mixed> $ctx
     * @return array{id: string, label: string, note: string, icon: string, target: string, submit: bool, disabled: bool, show_amount: bool}
     */
    public static function resolve(array $ctx): array
    {
        if (!empty($ctx['paying'])) {
            return self::make('processing', 'Starting payment…', '', 'lock', 'pay', true, true, false);
        }
        if (empty($ctx['logged_in'])) {
            return self::make(
                'login',
                'Log in to continue',
                'Verify your mobile number to complete your order.',
                'user',
                'login'
            );
        }
        if (empty($ctx['skip_contact'])) {
            $contactNote = self::contactNote(
                (string) ($ctx['contact_name'] ?? ''),
                (string) ($ctx['contact_email'] ?? '')
            );
            if ($contactNote !== null) {
                return self::make('contact', 'Complete contact details', $contactNote, 'user', 'contact');
            }
        }
        if (empty($ctx['has_address'])) {
            return self::make(
                'address',
                'Select delivery address',
                'Choose where we should deliver this order.',
                'pin',
                'address'
            );
        }
        if (!empty($ctx['quote_busy'])) {
            return self::make(
                'updating',
                'Updating order...',
                'Checking delivery and offers.',
                'refresh',
                'none',
                false,
                true,
                false
            );
        }

        $totals = is_array($ctx['totals'] ?? null) ? $ctx['totals'] : [];
        $quoteMsg = trim((string) ($totals['delivery_quote_message'] ?? ''));
        $accurate = !empty($totals['delivery_quote_accurate']);
        $serviceable = !empty($totals['delivery_serviceable']);
        $slotsEnabled = !empty($ctx['slots_enabled']);

        if ($accurate && !$serviceable) {
            return self::make(
                'unserviceable',
                'Change delivery address',
                'This address is outside our delivery area.',
                'pin',
                'address'
            );
        }

        $addressIssue = trim((string) ($ctx['address_issue'] ?? ''));
        if ($addressIssue !== '') {
            return self::make('address_incomplete', 'Change delivery address', $addressIssue, 'pin', 'address');
        }
        if ($quoteMsg !== '' && self::isAddressFixMessage($quoteMsg)) {
            return self::make(
                'address_incomplete',
                'Change delivery address',
                'Update this address so we can calculate delivery.',
                'pin',
                'address'
            );
        }
        if (self::minimumBlocks($totals)) {
            $short = (float) ($totals['min_order_shortfall'] ?? 0);
            $note = $short > 0
                ? 'Add ' . self::inr($short) . ' more in products to place your order.'
                : 'Add more items to reach the minimum order.';

            return self::make('minimum', 'Add more items', $note, 'cart', 'browse');
        }

        $cartIssue = trim((string) ($ctx['cart_issue'] ?? ''));
        if ($cartIssue !== '') {
            return self::make('cart', 'Update your cart', $cartIssue, 'cart', 'cart');
        }

        if ($slotsEnabled && empty($ctx['has_slot_selection'])) {
            return self::make(
                'slot',
                'Choose delivery slot',
                'Pick a delivery window to continue.',
                'calendar',
                'slot'
            );
        }
        if ($slotsEnabled && !empty($ctx['slot_rejected'])) {
            return self::make(
                'slot_unavailable',
                'Choose another slot',
                'That delivery slot is no longer available.',
                'calendar',
                'slot'
            );
        }
        if ($slotsEnabled && empty($ctx['slots_available'])) {
            return self::make(
                'slot_unavailable',
                'Choose another slot',
                'No delivery slots are available right now.',
                'calendar',
                'slot'
            );
        }
        if ($slotsEnabled && $quoteMsg !== '' && self::isSlotMessage($quoteMsg)) {
            return self::make(
                'slot_unavailable',
                'Choose another slot',
                'That delivery slot is no longer available.',
                'calendar',
                'slot'
            );
        }

        $coupon = trim((string) ($totals['coupon_error'] ?? ''));
        if ($coupon !== '') {
            return self::make('coupon', 'Review coupon', $coupon, 'tag', 'coupon');
        }
        if ($quoteMsg !== '' || !$accurate) {
            $note = $quoteMsg !== '' ? $quoteMsg : 'Delivery charge is still being confirmed.';

            return self::make('blocked', 'Review checkout', $note, 'info', 'none', false, true, false);
        }
        if (empty($ctx['gateway_ready'])) {
            $note = trim((string) ($ctx['gateway_message'] ?? ''));
            if ($note === '') {
                $note = 'Online payment is temporarily unavailable.';
            }

            return self::make('gateway', 'Payment unavailable', $note, 'lock', 'none', false, true, false);
        }

        return self::make('pay', 'Pay securely', '', 'lock', 'pay', true, false, true);
    }

    public static function contactNote(string $name, string $email): ?string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        $email = trim($email);
        $len = function_exists('mb_strlen') ? mb_strlen($name) : strlen($name);
        if ($name === '' || $len < 2) {
            return 'Add your name to continue.';
        }
        if ($len > 100 || preg_match('/[\x00-\x1F<>]/', $name)) {
            return 'Check your name and try again.';
        }
        if ($email !== '' && (strlen($email) > 191 || !Validation::email($email))) {
            return 'Enter a valid email address or leave it blank.';
        }

        return null;
    }

    /**
     * @param array<string, mixed>|null $addressRow
     * @param array<string, mixed>|null $profile
     */
    public static function addressIssue(?array $addressRow, ?array $profile): ?string
    {
        if ($addressRow === null) {
            return null;
        }
        $snap = DeliveryAddressSnapshot::fromAddressRow($addressRow, $profile);
        if (($snap['receiver_name'] ?? '') === '' || ($snap['receiver_phone'] ?? '') === '') {
            return 'Add a receiver name and phone number on this address.';
        }
        if (Validation::normalizeMobileIndia((string) $snap['receiver_phone']) === null) {
            return 'The phone number on this address is not valid. Please edit it.';
        }

        return null;
    }

    public static function cartIssueMessage(): ?string
    {
        foreach (CartService::items() as $line) {
            $vid = (int) ($line['variant_id'] ?? 0);
            if ($vid < 1) {
                continue;
            }
            $check = CartQuantityRules::validateForVariantId($vid, (int) ($line['qty'] ?? 0));
            if (!empty($check['ok'])) {
                continue;
            }
            $label = (string) ($line['name'] ?? 'An item');
            $msg = (string) ($check['message'] ?? 'Update your cart.');
            if (strpos($msg, 'out of stock') !== false) {
                return $label . ' is currently out of stock. Please update your cart.';
            }

            return $msg . ' (' . $label . '). Update your cart.';
        }

        return null;
    }

    /** @param array<string, mixed> $totals */
    public static function deliveryPriced(array $totals): bool
    {
        return !empty($totals['delivery_quote_accurate'])
            && !empty($totals['delivery_serviceable'])
            && trim((string) ($totals['delivery_quote_message'] ?? '')) === '';
    }

    /** @param array<string, mixed> $totals */
    public static function itemsPayable(array $totals): float
    {
        $after = (float) ($totals['subtotal'] ?? 0)
            - (float) ($totals['offer_discount'] ?? 0)
            - (float) ($totals['coupon_discount'] ?? 0);

        return round(max(0, $after), 2);
    }

    /**
     * @return array{id: string, label: string, note: string, icon: string, target: string, submit: bool, disabled: bool, show_amount: bool}
     */
    private static function make(
        string $id,
        string $label,
        string $note,
        string $icon,
        string $target,
        bool $submit = false,
        bool $disabled = false,
        bool $showAmount = false
    ): array {
        return [
            'id' => $id,
            'label' => $label,
            'note' => $note,
            'icon' => $icon,
            'target' => $target,
            'submit' => $submit,
            'disabled' => $disabled,
            'show_amount' => $showAmount,
        ];
    }

    /** @param array<string, mixed> $totals */
    private static function minimumBlocks(array $totals): bool
    {
        if (empty($totals['min_order_enabled']) || !empty($totals['min_order_met'])) {
            return false;
        }
        if (empty($totals['delivery_quote_accurate']) || empty($totals['delivery_serviceable'])) {
            return false;
        }

        return trim((string) ($totals['delivery_quote_message'] ?? '')) === '';
    }

    private static function isAddressFixMessage(string $msg): bool
    {
        $t = strtolower($msg);

        return str_contains($t, 'delivery address')
            || str_contains($t, 'select an address')
            || str_contains($t, 'saved delivery address');
    }

    private static function isSlotMessage(string $msg): bool
    {
        return str_contains(strtolower($msg), 'delivery slot');
    }

    private static function inr(float $amount): string
    {
        $amount = round(max(0.0, $amount), 2);
        $whole = abs($amount - round($amount)) < 0.00001;

        return '₹' . number_format($whole ? round($amount) : $amount, $whole ? 0 : 2, '.', ',');
    }
}
