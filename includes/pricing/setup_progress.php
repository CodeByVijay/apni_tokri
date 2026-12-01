<?php

declare(strict_types=1);

/**
 * PricingSetupProgress — first-time setup checklist based on actual saved
 * configuration. No manual checkboxes: every step reads real database state.
 *
 * Steps:
 *   1. vegetables  — at least one active raw material exists
 *   2. charges     — cost settings have been reviewed and saved at least once
 *                    (a deliberate zero still counts — the row exists)
 *   3. margin      — global margin has been reviewed and saved at least once
 *   4. products    — every eligible product is configured without errors
 *   5. calculate   — at least one price suggestion or published price exists
 */
final class PricingSetupProgress
{
    /** @return array{steps: list<array{key: string, done: bool, label: string, detail: string, href: string}>, complete: bool, done_count: int} */
    public static function status(): array
    {
        $empty = ['steps' => [], 'complete' => false, 'done_count' => 0];
        if (!Install::isSchemaReady()) {
            return $empty;
        }
        try {
            Install::ensureConnection();
            $pdo = Database::pdo();

            $materials = (int) $pdo->query('SELECT COUNT(*) FROM raw_materials WHERE is_active = 1')->fetchColumn();

            $chargesReviewed = (int) $pdo->query(
                "SELECT COUNT(*) FROM settings WHERE setting_key = 'pricing.cost.labour_rate'"
            )->fetchColumn() > 0;
            $marginReviewed = (int) $pdo->query(
                "SELECT COUNT(*) FROM settings WHERE setting_key = 'pricing.margin_pct'"
            )->fetchColumn() > 0;

            $coverage = PricingCalculator::configurationCoverage();
            $total = (int) ($coverage['total'] ?? 0);
            $configured = (int) ($coverage['configured'] ?? 0);
            $productsDone = $total > 0 && $configured >= $total;
            $productsDetail = $total === 0
                ? 'No products yet — add products first, then set up their costs.'
                : ($configured . ' of ' . $total . ' products configured');

            $suggestions = (int) $pdo->query('SELECT COUNT(*) FROM price_suggestions')->fetchColumn();
            $history = (int) $pdo->query('SELECT COUNT(*) FROM price_history')->fetchColumn();
            $calculated = $suggestions > 0 || $history > 0;

            $base = url_base();
            $steps = [
                [
                    'key' => 'vegetables',
                    'done' => $materials > 0,
                    'label' => 'Add your vegetables and ingredients',
                    'detail' => $materials > 0 ? $materials . ' added' : 'The vegetables you buy, with their purchase rates',
                    'href' => $base . '/admin/pricing/raw-materials.php',
                ],
                [
                    'key' => 'charges',
                    'done' => $chargesReviewed,
                    'label' => 'Review labour, packaging and other charges',
                    'detail' => $chargesReviewed ? 'Saved' : 'Check the defaults once — zero is fine if a charge does not apply',
                    'href' => $base . '/admin/pricing/cost-settings.php',
                ],
                [
                    'key' => 'margin',
                    'done' => $marginReviewed,
                    'label' => 'Review your default profit margin',
                    'detail' => $marginReviewed ? 'Saved' : 'The profit share you want in every selling price',
                    'href' => $base . '/admin/pricing/margins.php',
                ],
                [
                    'key' => 'products',
                    'done' => $productsDone,
                    'label' => 'Set up product costs',
                    'detail' => $productsDetail,
                    'href' => $base . '/admin/pricing/review.php',
                ],
                [
                    'key' => 'calculate',
                    'done' => $calculated,
                    'label' => 'Calculate and review selling prices',
                    'detail' => $calculated ? 'Done' : 'See suggested prices before publishing anything',
                    'href' => $base . '/admin/pricing/review.php',
                ],
            ];
            $done = 0;
            foreach ($steps as $step) {
                if ($step['done']) {
                    $done++;
                }
            }

            return ['steps' => $steps, 'complete' => $done === count($steps), 'done_count' => $done];
        } catch (Throwable $e) {
            return $empty;
        }
    }
}
