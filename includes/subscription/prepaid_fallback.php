<?php

declare(strict_types=1);

/**
 * Preserves the last subscription-eligible basket before optional over-allowance customization.
 * Used to confirm/fulfil prepaid selection when additional payment is unpaid.
 */
final class SubscriptionPrepaidBasketFallback
{
  public const AUDIT_ACTION = 'prepaid_basket_fallback';

  /**
   * @param list<array<string, mixed>> $items basket item rows
   */
  public static function captureIfEligible(
      int $subscriptionId,
      string $deliveryDate,
      int $dayId,
      array $items,
      float $totalInr,
      float $allowanceInr
  ): void {
      if ($items === [] || $totalInr > $allowanceInr + 0.01) {
          return;
      }
      $normalized = [];
      foreach ($items as $it) {
          $normalized[] = [
              'variant_id' => (int) ($it['variant_id'] ?? 0),
              'product_name' => (string) ($it['product_name'] ?? ''),
              'variant_name' => (string) ($it['variant_name'] ?? ''),
              'unit_label' => (string) ($it['unit_label'] ?? 'kg'),
              'qty' => (float) ($it['qty'] ?? 0),
              'unit_price_inr' => (float) ($it['unit_price_inr'] ?? 0),
              'line_total_inr' => (float) ($it['line_total_inr'] ?? 0),
          ];
      }
      SubscriptionAudit::log($subscriptionId, $deliveryDate, 'system', null, self::AUDIT_ACTION, [
          'day_id' => $dayId,
          'total_inr' => round($totalInr, 2),
          'allowance_inr' => round($allowanceInr, 2),
          'items' => $normalized,
      ]);
  }

  /** @return array{items: list<array<string, mixed>>, total_inr: float}|null */
  public static function loadForDay(int $subscriptionId, int $dayId): ?array
  {
      Install::ensureConnection();
      $st = Database::pdo()->prepare(
          'SELECT detail_json FROM subscription_selection_audit
           WHERE customer_subscription_id = ? AND action = ?
           ORDER BY id DESC LIMIT 50'
      );
      $st->execute([$subscriptionId, self::AUDIT_ACTION]);
      foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
          $detail = json_decode((string) ($row['detail_json'] ?? '{}'), true);
          if (!is_array($detail) || (int) ($detail['day_id'] ?? 0) !== $dayId) {
              continue;
          }
          $items = $detail['items'] ?? [];
          if (!is_array($items) || $items === []) {
              continue;
          }

          return [
              'items' => $items,
              'total_inr' => round((float) ($detail['total_inr'] ?? 0), 2),
          ];
      }

      return null;
  }

  /**
   * @param list<array<string, mixed>> $lines normalized customer lines
   * @return list<array<string, mixed>>
   */
  public static function auditItemsToCustomerLines(array $items): array
  {
      $lines = [];
      foreach ($items as $it) {
          $lines[] = [
              'variant_id' => (int) ($it['variant_id'] ?? 0),
              'qty' => (float) ($it['qty'] ?? 0),
          ];
      }

      return $lines;
  }
}