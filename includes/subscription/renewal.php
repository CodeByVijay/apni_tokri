<?php

declare(strict_types=1);

/**
 * Manual renewal — new purchase from current published plan (never extends existing row).
 */
final class SubscriptionRenewalService
{
    /**
     * @return array{ok: bool, url?: string, message?: string}
     */
    public static function renewalCheckoutUrl(int $customerId, string $subscriptionNumber): array
    {
        $sub = CustomerSubscriptionRepository::findByNumberForCustomer($subscriptionNumber, $customerId);
        if ($sub === null) {
            return ['ok' => false, 'message' => 'Subscription not found.'];
        }
        $snapshot = CustomerSubscriptionRepository::decodeSnapshot($sub);
        $planId = (int) ($snapshot['subscription_plan_id'] ?? $snapshot['id'] ?? 0);
        if ($planId <= 0) {
            return ['ok' => false, 'message' => 'Original plan is no longer linked. Choose a plan from the subscriptions page.'];
        }
        $plan = SubscriptionPlanRepository::find($planId);
        if ($plan === null || empty($plan['is_active'])) {
            return ['ok' => false, 'message' => 'This plan is not published for new purchases. Pick another plan on the subscriptions page.'];
        }
        $token = bin2hex(random_bytes(8));
        $_SESSION['subscription_renewal_nonce'] = [
            'token' => $token,
            'from_subscription' => $subscriptionNumber,
            'plan_id' => $planId,
            'expires' => time() + 900,
        ];

        return [
            'ok' => true,
            'url' => url_base() . '/subscribe?plan=' . $planId . '&renew=1&nonce=' . rawurlencode($token),
        ];
    }
}