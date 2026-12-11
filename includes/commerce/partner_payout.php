<?php

declare(strict_types=1);

/**
 * Partner Hub Step C — Partner Balances & Manual Payout Service.
 *
 * Compatible with PHP 7.3 and PHP 8.x.
 */
final class PartnerPayoutService
{
    /** @return array{pending_paise: int, on_hold_paise: int, available_paise: int, reserved_paise: int, paid_paise: int, adjustments_paise: int} */
    public static function creatorBalances(PDO $pdo, int $creatorId, bool $forUpdate = false): array
    {
        $out = [
            'pending_paise' => 0,
            'on_hold_paise' => 0,
            'available_paise' => 0,
            'reserved_paise' => 0,
            'paid_paise' => 0,
            'adjustments_paise' => 0,
        ];
        if ($creatorId <= 0 || !PartnerCommissionService::tablesReady($pdo)) {
            return $out;
        }

        $lock = $forUpdate ? ' FOR UPDATE' : '';
        $cStmt = $pdo->prepare(
            "SELECT status, GREATEST(0, commission_paise - reversed_paise) AS net_paise
             FROM partner_commissions
             WHERE creator_id = ?$lock"
        );
        $cStmt->execute([$creatorId]);
        $earnedAvailable = 0;
        while ($row = $cStmt->fetch(PDO::FETCH_ASSOC)) {
            $st = (string) ($row['status'] ?? '');
            $net = (int) ($row['net_paise'] ?? 0);
            if ($st === 'pending') {
                $out['pending_paise'] += $net;
            } elseif ($st === 'on_hold') {
                $out['on_hold_paise'] += $net;
            } elseif (in_array($st, ['available', 'reserved', 'paid'], true)) {
                $earnedAvailable += $net;
            }
        }

        $adjStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(ABS(amount_paise)), 0) FROM partner_commission_ledger
             WHERE creator_id = ? AND entry_type = 'negative_adjustment'"
        );
        $adjStmt->execute([$creatorId]);
        $out['adjustments_paise'] = (int) $adjStmt->fetchColumn();

        $pStmt = $pdo->prepare(
            "SELECT status, amount_paise FROM partner_payout_requests WHERE creator_id = ?$lock"
        );
        $pStmt->execute([$creatorId]);
        while ($pr = $pStmt->fetch(PDO::FETCH_ASSOC)) {
            $st = (string) ($pr['status'] ?? '');
            $amt = (int) ($pr['amount_paise'] ?? 0);
            if (in_array($st, ['pending', 'approved'], true)) {
                $out['reserved_paise'] += $amt;
            } elseif ($st === 'paid') {
                $out['paid_paise'] += $amt;
            }
        }

        $rawAvail = $earnedAvailable - $out['reserved_paise'] - $out['paid_paise'];
        $out['available_paise'] = max(0, $rawAvail);
        $out['adjustments_paise'] = $rawAvail < 0 ? abs($rawAvail) : 0;

        return $out;
    }

    public static function isPayoutEnabled(PDO $pdo): bool
    {
        $stmt = $pdo->prepare("SELECT setting_value FROM partner_settings WHERE setting_key = 'payout_enabled' LIMIT 1");
        $stmt->execute();

        return trim((string) ($stmt->fetchColumn() ?: '0')) === '1';
    }

    public static function minWithdrawalPaise(PDO $pdo): int
    {
        $stmt = $pdo->prepare("SELECT setting_value FROM partner_settings WHERE setting_key = 'min_withdrawal_inr' LIMIT 1");
        $stmt->execute();
        $val = trim((string) ($stmt->fetchColumn() ?: '200'));

        return max(100, PartnerCommissionService::inrToPaise($val));
    }

    /**
     * Submits a withdrawal request and atomically reserves balance.
     *
     * @return array{ok: bool, message: string, request_number?: string}
     */
    public static function requestWithdrawal(PDO $pdo, int $creatorId, int $amountPaise, string $method): array
    {
        if (!PartnerCommissionService::tablesReady($pdo)) {
            return ['ok' => false, 'message' => 'Payout system is not installed yet.'];
        }
        if (!in_array($method, ['upi', 'bank_transfer'], true)) {
            return ['ok' => false, 'message' => 'Select UPI or Bank Transfer.'];
        }

        try {
            $res = Database::transaction(static function (PDO $tx) use ($creatorId, $amountPaise, $method): array {
                $pStmt = $tx->prepare('SELECT status FROM partner_creators WHERE id = ? FOR UPDATE');
                $pStmt->execute([$creatorId]);
                if ((string) ($pStmt->fetchColumn() ?: '') !== 'active') {
                    return ['ok' => false, 'message' => 'Only active partners can request payouts.'];
                }
                if (!self::isPayoutEnabled($tx)) {
                    return ['ok' => false, 'message' => 'Payout requests are currently disabled.'];
                }

                $hasRevCol = (int) ($tx->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'partner_commissions' AND COLUMN_NAME = 'review_required'")->fetchColumn() ?: 0) > 0;
                if ($hasRevCol) {
                    $revStmt = $tx->prepare('SELECT 1 FROM partner_commissions WHERE creator_id = ? AND review_required = 1 LIMIT 1');
                    $revStmt->execute([$creatorId]);
                    if ($revStmt->fetchColumn()) {
                        return ['ok' => false, 'message' => 'Withdrawals are paused while a pending refund commission review is resolved.'];
                    }
                }

                $minPaise = self::minWithdrawalPaise($tx);
                if ($amountPaise < $minPaise) {
                    return ['ok' => false, 'message' => 'Minimum withdrawal amount is ₹' . PartnerCommissionService::paiseToInr($minPaise) . '.'];
                }

                $dStmt = $tx->prepare('SELECT * FROM partner_payout_details WHERE creator_id = ? LIMIT 1');
                $dStmt->execute([$creatorId]);
                $details = $dStmt->fetch(PDO::FETCH_ASSOC);
                if (!$details) {
                    return ['ok' => false, 'message' => 'Please save your payout details in My Profile first.'];
                }
                if ($method === 'upi' && trim((string) ($details['upi_id'] ?? '')) === '') {
                    return ['ok' => false, 'message' => 'Please configure your UPI ID in My Profile first.'];
                }
                if ($method === 'bank_transfer' && (trim((string) ($details['account_number_last4'] ?? '')) === '' || trim((string) ($details['ifsc_code'] ?? '')) === '')) {
                    return ['ok' => false, 'message' => 'Please configure your bank account details in My Profile first.'];
                }

                $balances = self::creatorBalances($tx, $creatorId, true);
                if ($amountPaise > $balances['available_paise']) {
                    return ['ok' => false, 'message' => 'Requested amount exceeds available balance (₹' . PartnerCommissionService::paiseToInr($balances['available_paise']) . ').'];
                }

                $reqNum = 'PAY-' . gmdate('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
                $snapshot = $method === 'upi'
                    ? ['method' => 'upi', 'upi_id' => (string) $details['upi_id']]
                    : [
                        'method' => 'bank_transfer',
                        'account_holder_name' => (string) ($details['account_holder_name'] ?? ''),
                        'bank_name' => (string) ($details['bank_name'] ?? ''),
                        'account_number_masked' => (string) ($details['account_number_masked'] ?? ''),
                        'ifsc_code' => (string) ($details['ifsc_code'] ?? ''),
                    ];

                $tx->prepare(
                    "INSERT INTO partner_payout_requests
                     (request_number, creator_id, amount_paise, payment_method, payout_snapshot_json, status, requested_at)
                     VALUES (?, ?, ?, ?, ?, 'pending', UTC_TIMESTAMP())"
                )->execute([
                    $reqNum,
                    $creatorId,
                    $amountPaise,
                    $method,
                    json_encode($snapshot, JSON_UNESCAPED_UNICODE),
                ]);
                $reqId = (int) $tx->lastInsertId();

                PartnerCommissionService::appendLedger(
                    $tx,
                    $creatorId,
                    null,
                    $reqId,
                    'payout_reserved',
                    -$amountPaise,
                    'payout_res:' . $reqId,
                    'Payout requested (' . $reqNum . ')'
                );

                return ['ok' => true, 'message' => 'Payout request ' . $reqNum . ' submitted.', 'request_number' => $reqNum];
            });
            if (!empty($res['ok']) && class_exists('PartnerEmailRenderer')) {
                PartnerEmailRenderer::enqueuePayoutRequested($creatorId, (string) ($res['request_number'] ?? ''), $amountPaise);
            }

            return $res;
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Could not submit payout request: ' . $e->getMessage()];
        }
    }

    /**
     * Admin transitions: approve, reject, or mark_paid.
     *
     * @return array{ok: bool, message: string}
     */
    public static function transitionPayout(
        int $requestId,
        string $action,
        string $remarks,
        ?int $adminUserId,
        string $txnRef = '',
        string $paidDate = ''
    ): array {
        if ($requestId <= 0 || !PartnerCommissionService::tablesReady()) {
            return ['ok' => false, 'message' => 'Invalid payout request.'];
        }
        $remarks = trim($remarks);
        if (strlen($remarks) < 3 || strlen($remarks) > 500) {
            return ['ok' => false, 'message' => 'Enter administrative remarks/reason (3 to 500 characters).'];
        }

        try {
            $res = Database::transaction(static function (PDO $pdo) use ($requestId, $action, $remarks, $adminUserId, $txnRef, $paidDate): array {
                $stmt = $pdo->prepare('SELECT * FROM partner_payout_requests WHERE id = ? FOR UPDATE');
                $stmt->execute([$requestId]);
                $req = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$req) {
                    return ['ok' => false, 'message' => 'Payout request not found.'];
                }
                $cur = (string) $req['status'];
                $creatorId = (int) $req['creator_id'];
                $amtPaise = (int) $req['amount_paise'];

                if ($action === 'approve') {
                    if ($cur !== 'pending') {
                        return ['ok' => false, 'message' => 'Only pending requests can be approved.'];
                    }
                    $pdo->prepare(
                        "UPDATE partner_payout_requests
                         SET status = 'approved', admin_remarks = ?, reviewed_by_admin_id = ?, reviewed_at = UTC_TIMESTAMP()
                         WHERE id = ?"
                    )->execute([$remarks, $adminUserId, $requestId]);
                    AuditLog::write('partner.payout_approve', 'partner_payout', (string) $requestId, ['remarks' => $remarks], $adminUserId);

                    return ['ok' => true, 'message' => 'Payout request approved.'];
                }

                if ($action === 'reject') {
                    if (!in_array($cur, ['pending', 'approved'], true)) {
                        return ['ok' => false, 'message' => 'Only pending or approved requests can be rejected.'];
                    }
                    $pdo->prepare(
                        "UPDATE partner_payout_requests
                         SET status = 'rejected', rejection_reason = ?, reviewed_by_admin_id = ?, reviewed_at = UTC_TIMESTAMP()
                         WHERE id = ?"
                    )->execute([$remarks, $adminUserId, $requestId]);
                    PartnerCommissionService::appendLedger(
                        $pdo,
                        $creatorId,
                        null,
                        $requestId,
                        'payout_released',
                        $amtPaise,
                        'payout_rel:' . $requestId,
                        'Payout rejected: ' . $remarks,
                        $adminUserId
                    );
                    AuditLog::write('partner.payout_reject', 'partner_payout', (string) $requestId, ['reason' => $remarks], $adminUserId);

                    return ['ok' => true, 'message' => 'Payout request rejected and reserved balance released.'];
                }

                if ($action === 'mark_paid') {
                    if ($cur !== 'approved') {
                        return ['ok' => false, 'message' => 'Only approved requests can be marked as paid.'];
                    }
                    // Verify net balance has not gone negative due to a refund while payout was pending/approved
                    $bal = self::creatorBalances($pdo, $creatorId, true);
                    if ($bal['adjustments_paise'] > 0 && $bal['available_paise'] === 0) {
                        $cSum = $pdo->prepare(
                            "SELECT COALESCE(SUM(GREATEST(0, commission_paise - reversed_paise)), 0)
                             FROM partner_commissions
                             WHERE creator_id = ? AND status IN ('available', 'reserved', 'paid')"
                        );
                        $cSum->execute([$creatorId]);
                        $earned = (int) $cSum->fetchColumn();
                        if (($earned - $bal['adjustments_paise'] - $bal['reserved_paise'] - $bal['paid_paise']) < 0) {
                            return ['ok' => false, 'message' => 'Cannot mark paid: a recent refund adjustment reduced this partner\'s net balance below the payout amount. Reject this request instead.'];
                        }
                    }
                    $txnRef = trim($txnRef);
                    if ($txnRef === '' || strlen($txnRef) > 120) {
                        return ['ok' => false, 'message' => 'Enter a valid transaction reference.'];
                    }
                    $paidDate = trim($paidDate);
                    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $paidDate) !== 1) {
                        return ['ok' => false, 'message' => 'Enter a valid payment date (YYYY-MM-DD).'];
                    }
                    $pdo->prepare(
                        "UPDATE partner_payout_requests
                         SET status = 'paid', transaction_reference = ?, paid_date = ?, admin_remarks = ?,
                             paid_by_admin_id = ?, paid_at = UTC_TIMESTAMP()
                         WHERE id = ?"
                    )->execute([$txnRef, $paidDate, $remarks, $adminUserId, $requestId]);
                    PartnerCommissionService::appendLedger(
                        $pdo,
                        $creatorId,
                        null,
                        $requestId,
                        'payout_paid',
                        0,
                        'payout_paid:' . $requestId,
                        'Settled manually (' . $txnRef . ')',
                        $adminUserId
                    );
                    AuditLog::write('partner.payout_paid', 'partner_payout', (string) $requestId, [
                        'transaction_reference' => $txnRef,
                        'paid_date' => $paidDate,
                        'remarks' => $remarks,
                    ], $adminUserId);

                    return ['ok' => true, 'message' => 'Payout marked as paid.'];
                }

                return ['ok' => false, 'message' => 'Invalid payout action.'];
            });
            if (!empty($res['ok']) && class_exists('PartnerEmailRenderer')) {
                $pRow = Database::pdo()->prepare('SELECT creator_id, request_number, status, amount_paise, rejection_reason, transaction_reference FROM partner_payout_requests WHERE id = ? LIMIT 1');
                $pRow->execute([$requestId]);
                $pr = $pRow->fetch(PDO::FETCH_ASSOC);
                if ($pr) {
                    $st = (string) $pr['status'];
                    $note = $st === 'rejected' ? (string) ($pr['rejection_reason'] ?? '') : ($st === 'paid' ? ('Ref: ' . (string) ($pr['transaction_reference'] ?? '')) : '');
                    PartnerEmailRenderer::enqueuePayoutStatus((int) $pr['creator_id'], $requestId, (string) $pr['request_number'], $st, (int) $pr['amount_paise'], $note);
                }
            }

            return $res;
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Payout action failed: ' . $e->getMessage()];
        }
    }
}
