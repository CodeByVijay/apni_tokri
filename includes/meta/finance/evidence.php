<?php

declare(strict_types=1);

final class MarketingExpenseEvidence
{
    public static function ready(): bool
    {
        $result = MarketingKpis::select("SELECT COUNT(*) AS present FROM information_schema.tables
            WHERE table_schema=DATABASE() AND table_name='marketing_order_expense_evidence'");
        return (int) $result[0]['present'] === 1;
    }

    /** Checked finance export rows. A new source reference records a corrected total. */
    public static function import(array $records, bool $apply = false): array
    {
        if (!array_is_list($records) || $records === [] || count($records) > 500 || !self::ready()) {
            throw new InvalidArgumentException('Provide one to 500 evidence rows and apply the financial evidence schema first.');
        }
        $import = [];
        foreach ($records as $row) {
            $orderId = is_array($row) ? filter_var($row['order_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) : false;
            $kind = $row['expense_kind'] ?? null;
            $reference = $row['source_reference'] ?? null;
            $amount = $row['amount_inr'] ?? null;
            if (!$orderId || !in_array($kind, ['delivery','gateway'], true) || ($row['currency'] ?? null) !== 'INR'
                || !is_string($amount) || !preg_match('/^-?[0-9]{1,10}(?:\.[0-9]{1,2})?$/D', $amount)
                || !is_string($reference) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:\/-]{0,99}$/D', $reference)) {
                throw new InvalidArgumentException('Each evidence row needs an order ID, kind, format-safe reference and decimal INR amount.');
            }
            $key = $orderId . ':' . $kind;
            if (isset($import[$key])) {
                throw new InvalidArgumentException('Provide just one reconciled total per order and expense type in a file.');
            }
            $import[$key] = [$orderId, $kind, $reference, PartnerCommissionService::inrToPaise($amount)];
        }
        ksort($import, SORT_STRING);
        return Database::transaction(static function (PDO $pdo) use ($import, $apply): array {
            $status = ['mode'=>$apply ? 'import' : 'check', 'new'=>0, 'unchanged'=>0];
            $order = $pdo->prepare("SELECT id FROM orders WHERE id=? AND currency='INR' AND order_source='storefront'");
            $existing = $pdo->prepare('SELECT amount_inr FROM marketing_order_expense_evidence WHERE order_id=? AND expense_kind=? AND source_reference=?');
            $insert = $pdo->prepare('INSERT INTO marketing_order_expense_evidence
                (order_id,expense_kind,source_reference,amount_inr,recorded_at_utc) VALUES (?,?,?,?,UTC_TIMESTAMP())');
            foreach ($import as [$id,$kind,$reference,$paise]) {
                $order->execute([$id]);
                if ($order->fetchColumn() === false) {
                    throw new InvalidArgumentException('An evidence row does not reference an eligible storefront order.');
                }
                $existing->execute([$id,$kind,$reference]);
                $prior = $existing->fetchColumn();
                if ($prior !== false) {
                    if (PartnerCommissionService::inrToPaise($prior) !== $paise) {
                        throw new DomainException('An existing reference has a different amount. A correction needs a new reference.');
                    }
                    $status['unchanged']++;
                    continue;
                }
                if ($apply) {
                    $insert->execute([$id,$kind,$reference,PartnerCommissionService::paiseToInr($paise)]);
                }
                $status['new']++;
            }
            return $status;
        });
    }
}
