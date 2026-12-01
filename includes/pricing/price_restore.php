<?php

declare(strict_types=1);

/**
 * Smart Pricing Engine — Phase 5.
 *
 * Safe Restore Old Price. Restoration is a NEW price publication through the
 * same safety rules as PricingReview::publish — never a deletion or reversal
 * of history. The exact historical regular/sale pair is restored (not just
 * the effective price), validated against CURRENT costs recalculated server-
 * side at both preview and commit time.
 */
final class PricingPriceRestore
{
    /**
     * Load a history row and everything needed for the restore preview.
     *
     * @return array{ok: bool, error?: string, history?: array<string, mixed>, variant?: array<string, mixed>,
     *               current_regular?: float, current_sale?: ?float, current_effective?: float,
     *               restore_regular?: float, restore_sale?: ?float, restore_effective?: float,
     *               cost?: float, target_margin?: ?float, margin_after?: ?float,
     *               below_cost?: bool, below_target?: bool, calc_error?: string, deleted?: bool}
     */
    public static function preview(int $historyId): array
    {
        if (!Install::isSchemaReady()) {
            return ['ok' => false, 'error' => 'Database is not ready.'];
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT * FROM price_history WHERE id = ?');
        $stmt->execute([$historyId]);
        $history = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$history) {
            return ['ok' => false, 'error' => 'History record not found.'];
        }
        $out = ['ok' => true, 'history' => $history];
        $out['restore_regular'] = round((float) $history['prev_regular_price'], 2);
        $out['restore_sale'] = $history['prev_sale_price'] !== null ? round((float) $history['prev_sale_price'], 2) : null;
        $out['restore_effective'] = round((float) $history['prev_effective_price'], 2);

        $vStmt = $pdo->prepare('SELECT * FROM product_variants WHERE id = ?');
        $vStmt->execute([(int) $history['variant_id']]);
        $variant = $vStmt->fetch(PDO::FETCH_ASSOC);
        if (!$variant) {
            // Deleted variants stay visible in history but can never be restored.
            $out['deleted'] = true;
            $out['ok'] = false;
            $out['error'] = 'This variant no longer exists — restoration is unavailable.';

            return $out;
        }
        $out['variant'] = $variant;
        $out['deleted'] = false;
        $out['current_regular'] = round((float) $variant['price'], 2);
        $out['current_sale'] = $variant['sale_price'] !== null ? round((float) $variant['sale_price'], 2) : null;
        $prices = catalogue_variant_prices($variant);
        $out['current_effective'] = round((float) $prices['display'], 2);

        // Current cost must be recalculated — never trust historical costs.
        $calc = PricingCalculator::forVariant((int) $history['variant_id']);
        if (($calc['status'] ?? 'error') !== 'ok') {
            $out['calc_error'] = implode(' ', (array) ($calc['errors'] ?? ['Costing configuration is incomplete.']));
            $out['cost'] = null;
            $out['margin_after'] = null;
            $out['below_cost'] = false;
            $out['below_target'] = false;
            $out['target_margin'] = null;

            return $out;
        }
        $cost = (float) $calc['total_cost'];
        $target = (float) $calc['target_margin_pct'];
        $out['cost'] = $cost;
        $out['target_margin'] = $target;
        $restoreEff = $out['restore_effective'];
        $out['below_cost'] = $restoreEff < $cost - 1e-9;
        $out['margin_after'] = $restoreEff > 0 ? (($restoreEff - $cost) / $restoreEff) * 100.0 : null;
        $out['below_target'] = !$out['below_cost'] && $out['margin_after'] !== null && $out['margin_after'] < $target - 1e-9;

        return $out;
    }

    /**
     * Restore the previous regular/sale pair of a history record.
     *
     * Safety mirrors the Phase 4 publishing policy:
     *   - below current cost: blocked entirely;
     *   - below target margin: requires explicit confirmation + reason;
     *   - invalid/missing costing configuration: blocked;
     *   - deleted variant: blocked.
     *
     * @param array<string, mixed> $payload expected_regular, expected_sale, confirm_below_target, reason
     * @return array{ok: bool, message: string, errors?: list<string>, history_id?: int}
     */
    public static function restore(int $historyId, array $payload, int $adminId): array
    {
        $fail = static function (string $message, array $errors = []): array {
            return ['ok' => false, 'message' => $message, 'errors' => $errors];
        };
        if (!Permission::can('pricing.publish')) {
            return $fail('You do not have permission to publish selling prices.');
        }
        if (!Install::isSchemaReady()) {
            return $fail('Database is not ready.');
        }
        Install::ensureConnection();
        $pdo = Database::pdo();

        $hStmt = $pdo->prepare('SELECT * FROM price_history WHERE id = ?');
        $hStmt->execute([$historyId]);
        $history = $hStmt->fetch(PDO::FETCH_ASSOC);
        if (!$history) {
            return $fail('History record not found.');
        }

        try {
            PricingWriteLock::acquire($pdo);
        } catch (RuntimeException $e) {
            return $fail($e->getMessage());
        }
        try {
            $pdo->beginTransaction();

            // Lock the variant — concurrent price changes serialize here.
            $vStmt = $pdo->prepare('SELECT * FROM product_variants WHERE id = ? FOR UPDATE');
            $vStmt->execute([(int) $history['variant_id']]);
            $variant = $vStmt->fetch(PDO::FETCH_ASSOC);
            if (!$variant) {
                $pdo->rollBack();

                return $fail('This variant no longer exists — restoration is unavailable.');
            }
            $label = trim((string) $history['product_name'] . ' – ' . (string) $history['variant_name'], ' –');

            // Stale preview detection: the live price must still match what the
            // admin saw in the preview. Hidden inputs are only the comparison
            // baseline — the authoritative values are re-read under lock.
            $expectedRegular = round((float) ($payload['expected_regular'] ?? -1), 2);
            $expectedSaleRaw = $payload['expected_sale'] ?? '';
            $expectedSale = $expectedSaleRaw === '' || $expectedSaleRaw === null ? null : round((float) $expectedSaleRaw, 2);
            $liveRegular = round((float) $variant['price'], 2);
            $liveSale = $variant['sale_price'] !== null ? round((float) $variant['sale_price'], 2) : null;
            if (abs($liveRegular - $expectedRegular) > 0.000001 || $liveSale !== $expectedSale) {
                $pdo->rollBack();

                return $fail("{$label}: the price has changed since the restore preview was opened — preview again before restoring.");
            }

            $restoreRegular = round((float) $history['prev_regular_price'], 2);
            $restoreSale = $history['prev_sale_price'] !== null ? round((float) $history['prev_sale_price'], 2) : null;
            if (abs($liveRegular - $restoreRegular) <= 0.000001
                && (($liveSale === null && $restoreSale === null) || ($liveSale !== null && $restoreSale !== null && abs($liveSale - $restoreSale) <= 0.000001))) {
                $pdo->rollBack();

                return $fail("{$label}: the current price already matches the historical price — nothing to restore.");
            }

            // Recalculate CURRENT costs server-side — historical costs are never trusted.
            $calc = PricingCalculator::forVariant((int) $history['variant_id']);
            if (($calc['status'] ?? 'error') !== 'ok') {
                $pdo->rollBack();

                return $fail("{$label}: current costing configuration is incomplete — fix it before restoring. " . implode(' ', (array) ($calc['errors'] ?? [])));
            }
            $cost = (float) $calc['total_cost'];
            $target = (float) $calc['target_margin_pct'];

            // Canonical effective-price check on the restored pair.
            $restoredPair = ['price' => $restoreRegular, 'sale_price' => $restoreSale];
            $restoredPrices = catalogue_variant_prices($restoredPair);
            $restoreEffective = round((float) $restoredPrices['display'], 2);
            if (abs($restoreEffective - round((float) $history['prev_effective_price'], 2)) > 0.005) {
                $pdo->rollBack();

                return $fail("{$label}: the historical regular/sale pair does not reproduce the historical effective price — restoration blocked.");
            }

            if ($restoreEffective < $cost - 1e-9) {
                $pdo->rollBack();

                return $fail(sprintf(
                    '%s: restoring ₹%s would be below the current total cost ₹%s — selling at a loss is not allowed.',
                    $label,
                    number_format($restoreEffective, 2),
                    number_format($cost, 2)
                ));
            }
            $marginAfter = $restoreEffective > 0 ? (($restoreEffective - $cost) / $restoreEffective) * 100.0 : 0.0;
            $belowTarget = $marginAfter < $target - 1e-9;
            $reason = trim((string) ($payload['reason'] ?? ''));
            if ($belowTarget) {
                if (empty($payload['confirm_below_target'])) {
                    $pdo->rollBack();

                    return $fail(sprintf(
                        '%s: your target margin is %s%%, but the restored price provides only %s%%. Confirm below target to continue.',
                        $label,
                        rtrim(rtrim(number_format($target, 2, '.', ''), '0'), '.'),
                        number_format($marginAfter, 2)
                    ));
                }
                if ($reason === '') {
                    $pdo->rollBack();

                    return $fail('Enter a reason for restoring a below-target-margin price.');
                }
            }

            // Price fields only — stock, sku and every other field stay untouched.
            $pdo->prepare('UPDATE product_variants SET price = ?, sale_price = ? WHERE id = ?')
                ->execute([$restoreRegular, $restoreSale, (int) $history['variant_id']]);

            $prevPrices = catalogue_variant_prices($variant);
            $pdo->prepare(
                'INSERT INTO price_history
                 (product_id, variant_id, suggestion_id, product_name, variant_name, sku,
                  prev_regular_price, prev_sale_price, prev_effective_price,
                  new_regular_price, new_sale_price, new_effective_price,
                  total_cost, target_margin_pct, approved_margin_pct, suggested_price, approved_price,
                  approval_type, custom_reason, restored_from_history_id, updated_by)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
            )->execute([
                (int) $history['product_id'],
                (int) $history['variant_id'],
                null,
                mb_substr((string) $history['product_name'], 0, 191),
                mb_substr((string) $history['variant_name'], 0, 191),
                $history['sku'] !== null && $history['sku'] !== '' ? mb_substr((string) $history['sku'], 0, 64) : null,
                round($liveRegular, 2),
                $liveSale,
                round((float) $prevPrices['display'], 2),
                $restoreRegular,
                $restoreSale,
                $restoreEffective,
                round($cost, 4),
                round($target, 2),
                round($marginAfter, 4),
                null,
                $restoreEffective,
                'restored',
                $reason !== '' ? mb_substr($reason, 0, 255) : null,
                $historyId,
                $adminId,
            ]);
            $newHistoryId = (int) $pdo->lastInsertId();

            // The selling price input changed — open suggestions for this
            // variant no longer match their reviewed fingerprint.
            $pdo->prepare(
                "UPDATE price_suggestions SET status = 'needs_recalculation'
                 WHERE variant_id = ? AND status IN ('pending','accepted','custom')"
            )->execute([(int) $history['variant_id']]);

            $pdo->commit();

            AuditLog::write('pricing.price_restored', 'product_variant', (string) $history['variant_id'], [
                'restored_from_history_id' => $historyId,
                'new_history_id' => $newHistoryId,
                'restored_effective' => $restoreEffective,
                'below_target' => $belowTarget,
            ], $adminId);
            CatalogueGateway::reset();

            return [
                'ok' => true,
                'message' => "{$label}: previous price restored — effective selling price is now ₹" . number_format($restoreEffective, 2) . '.',
                'history_id' => $newHistoryId,
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('PricingPriceRestore::restore: ' . $e->getMessage());

            return $fail('Restore failed — no price was changed.');
        } finally {
            PricingWriteLock::release($pdo);
        }
    }

    /**
     * Paginated selling price history with filters.
     *
     * @param array<string, mixed> $f keys: q, cat, from, to, admin, approval, direction, page, per_page
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public static function historyList(array $f): array
    {
        if (!Install::isSchemaReady()) {
            return ['rows' => [], 'total' => 0];
        }
        Install::ensureConnection();
        $pdo = Database::pdo();
        $where = ['1=1'];
        $params = [];
        $joins = ' LEFT JOIN products p ON p.id = ph.product_id';
        $q = trim((string) ($f['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(ph.product_name LIKE ? OR ph.variant_name LIKE ? OR ph.sku LIKE ?)';
            $like = '%' . AdminServerList::escapeLike($q) . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        if (!empty($f['cat'])) {
            $where[] = 'p.category_id = ?';
            $params[] = (int) $f['cat'];
        }
        if (!empty($f['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $f['from'])) {
            $where[] = 'ph.updated_at >= ?';
            $params[] = (string) $f['from'] . ' 00:00:00';
        }
        if (!empty($f['to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $f['to'])) {
            $where[] = 'ph.updated_at <= ?';
            $params[] = (string) $f['to'] . ' 23:59:59';
        }
        if (!empty($f['admin'])) {
            $where[] = 'ph.updated_by = ?';
            $params[] = (int) $f['admin'];
        }
        if (!empty($f['approval']) && in_array($f['approval'], ['accepted', 'custom', 'restored'], true)) {
            $where[] = 'ph.approval_type = ?';
            $params[] = (string) $f['approval'];
        }
        $direction = (string) ($f['direction'] ?? '');
        if ($direction === 'increase') {
            $where[] = 'ph.new_effective_price > ph.prev_effective_price + 0.004';
        } elseif ($direction === 'decrease') {
            $where[] = 'ph.new_effective_price < ph.prev_effective_price - 0.004';
        }
        $whereSql = implode(' AND ', $where);
        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM price_history ph{$joins} WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $page = max(1, (int) ($f['page'] ?? 1));
        $perPage = min(100, max(5, (int) ($f['per_page'] ?? 20)));
        $offset = ($page - 1) * $perPage;
        $stmt = $pdo->prepare(
            "SELECT ph.*, au.name AS admin_name, au.email AS admin_email,
                    pv.id AS live_variant_id
             FROM price_history ph{$joins}
             LEFT JOIN admin_users au ON au.id = ph.updated_by
             LEFT JOIN product_variants pv ON pv.id = ph.variant_id
             WHERE {$whereSql} ORDER BY ph.id DESC LIMIT {$perPage} OFFSET {$offset}"
        );
        $stmt->execute($params);

        return ['rows' => $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => $total];
    }
}
