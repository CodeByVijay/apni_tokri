<?php

declare(strict_types=1);

/**
 * Human-readable formatting for pricing review UI (display only — does not affect calculations).
 */
final class PricingDisplay
{
  public static function unitLabel(string $unit): string
  {
    $u = PricingUnits::normalize($unit);
    return match ($u) {
      'kg' => 'kg',
      'g' => 'g',
      'litre' => 'L',
      'ml' => 'ml',
      'piece' => 'pc',
      'serving' => 'serving',
      default => $unit,
    };
  }

  /** Format a quantity for UI with sensible precision (internal calc unchanged). */
  public static function formatQuantity(?float $qty, string $unit): string
  {
    if ($qty === null) {
      return '—';
    }
    $u = PricingUnits::normalize($unit);
    if ($u === 'g' && abs($qty) >= 1000) {
      $kg = $qty / 1000.0;

      return self::trimNumber($kg, 3) . ' kg';
    }
    if ($u === 'kg' && abs($qty) > 0 && abs($qty) < 1) {
      $g = $qty * 1000.0;

      return self::trimNumber($g, abs($g) < 10 ? 2 : 1) . ' g';
    }
    $dec = match ($u) {
      'g', 'ml' => abs($qty) < 10 ? 2 : 1,
      'piece', 'serving' => abs($qty - round($qty)) < 0.001 ? 0 : 2,
      default => 2,
    };
    $suffix = $u !== '' ? ' ' . self::unitLabel($u) : '';

    return self::trimNumber($qty, $dec) . $suffix;
  }

  /**
   * purchased_qty in snapshots is stored in recipe qty_unit; purchase_rate is per purchase_unit.
   *
   * @return array{qty: ?float, unit: string}
   */
  public static function purchasedForDisplay(array $ing): array
  {
    $pq = isset($ing['purchased_qty']) ? (float) $ing['purchased_qty'] : null;
    $qu = PricingUnits::normalize((string) ($ing['qty_unit'] ?? ''));
    $pu = PricingUnits::normalize((string) ($ing['purchase_unit'] ?? ''));
    if ($pq === null) {
      return ['qty' => null, 'unit' => $pu !== '' ? $pu : $qu];
    }
    if ($qu !== '' && $pu !== '' && $qu !== $pu) {
      $converted = PricingUnits::convert($pq, $qu, $pu);
      if ($converted !== null) {
        return ['qty' => (float) $converted, 'unit' => $pu];
      }
    }

    return ['qty' => $pq, 'unit' => $qu !== '' ? $qu : $pu];
  }

  public static function ingredientLine(array $ing): string
  {
    $name = (string) ($ing['name'] ?? '');
    $usable = self::formatQuantity(
      isset($ing['usable_qty']) ? (float) $ing['usable_qty'] : null,
      (string) ($ing['qty_unit'] ?? '')
    );
    $purch = self::purchasedForDisplay($ing);
    $purchased = self::formatQuantity($purch['qty'], $purch['unit']);
    $rate = isset($ing['purchase_rate']) ? (float) $ing['purchase_rate'] : null;
    $rateUnit = (string) ($ing['purchase_unit'] ?? '');
    $rateStr = $rate !== null
      ? '₹' . self::trimNumber($rate, 2) . '/' . self::unitLabel($rateUnit)
      : '—';
    $wastage = (float) ($ing['wastage_pct'] ?? 0);
    $wastageNote = $wastage > 0 ? ' (wastage ' . self::trimNumber($wastage, 1) . '%)' : '';

    return $name . ': ' . $usable . ' usable → ' . $purchased . ' purchased @ ' . $rateStr . $wastageNote;
  }

  /**
   * @param callable(float|string|null): string $money
   */
  public static function renderBreakdownPanel(array $snap, callable $money, ?string $roundingMode = null, ?float $totalCost = null): void
  {
    $ingredients = (array) ($snap['ingredients'] ?? []);
    $charges = (array) ($snap['charges'] ?? []);
    $pack = (array) ($snap['packaging_charge'] ?? []);
    $packVal = isset($pack['value']) ? (float) $pack['value'] : 0.0;
    $prep = (float) ($snap['prep_charge'] ?? 0);
    $otherVcost = (float) ($snap['other_charge'] ?? 0);
    $wastageCost = (float) ($snap['wastage_cost'] ?? 0);
    $rawCost = isset($snap['raw_material_cost']) ? (float) $snap['raw_material_cost'] : null;
    ?>
    <dl class="at-pricing-breakdown-kv">
      <?php if ($ingredients !== []): ?>
        <div class="at-pricing-breakdown-kv__heading" role="presentation">Raw materials</div>
        <?php foreach ($ingredients as $ing):
            if (!is_array($ing)) {
                continue;
            }
            $line = self::ingredientLine($ing);
            $lineCost = $money($ing['cost'] ?? null);
            ?>
          <dt><?= Security::escape($line) ?></dt>
          <dd><?= $lineCost ?></dd>
        <?php endforeach; ?>
        <?php if ($rawCost !== null): ?>
          <dt class="at-muted">Raw material subtotal</dt>
          <dd><?= $money($rawCost) ?></dd>
        <?php endif; ?>
        <?php if ($wastageCost > 0): ?>
          <dt class="at-muted">Wastage cost <span class="at-pricing-breakdown-kv__hint">(included in raw material totals above)</span></dt>
          <dd><?= $money($wastageCost) ?></dd>
        <?php endif; ?>
      <?php endif; ?>

      <?php
      $chargeOrder = ['labour', 'cutting', 'washing', 'utilities', 'other'];
      $chargeLabels = PricingCostSettings::CHARGES;
      foreach ($chargeOrder as $cKey):
          $ch = $charges[$cKey] ?? null;
          if (!is_array($ch)) {
              continue;
          }
          $amt = $ch['amount'] ?? null;
          if ($amt === null || (float) $amt === 0.0) {
              continue;
          }
          $lbl = (string) ($ch['label'] ?? $chargeLabels[$cKey] ?? $cKey);
          $src = (string) ($ch['source'] ?? '');
          ?>
        <dt><?= Security::escape($lbl) ?><?= $src !== '' ? ' <span class="at-muted">(' . Security::escape($src) . ')</span>' : '' ?></dt>
        <dd><?= $money($amt) ?></dd>
      <?php endforeach; ?>

      <?php if ($packVal > 0): ?>
        <dt>Packaging<?= isset($pack['source']) && (string) $pack['source'] !== '' ? ' <span class="at-muted">(' . Security::escape((string) $pack['source']) . ')</span>' : '' ?></dt>
        <dd><?= $money($packVal) ?></dd>
      <?php endif; ?>
      <?php if ($prep > 0): ?>
        <dt>Prep charge (variant)</dt>
        <dd><?= $money($prep) ?></dd>
      <?php endif; ?>
      <?php if ($otherVcost > 0): ?>
        <dt>Other charge (variant)</dt>
        <dd><?= $money($otherVcost) ?></dd>
      <?php endif; ?>

      <?php if ($totalCost !== null): ?>
        <dt class="at-pricing-breakdown-kv__total">Total cost</dt>
        <dd class="at-pricing-breakdown-kv__total"><?= $money($totalCost) ?></dd>
      <?php endif; ?>
    </dl>
    <dl class="at-pricing-breakdown-kv at-pricing-breakdown-kv--margin">
      <dt>Unrounded suggested price</dt>
      <dd><?= $money($snap['unrounded_price'] ?? null) ?></dd>
      <dt>Target margin source</dt>
      <dd><?= Security::escape((string) ($snap['margin_source'] ?? '—')) ?></dd>
      <dt>Rounding</dt>
      <dd><?= Security::escape($roundingMode ?? '—') ?></dd>
    </dl>
    <?php foreach ((array) ($snap['warnings'] ?? []) as $warn): ?>
      <p class="at-pricing-breakdown-warn"><?= Security::escape((string) $warn) ?></p>
    <?php endforeach;
  }

  private static function trimNumber(float $n, int $maxDec): string
  {
    return rtrim(rtrim(number_format($n, $maxDec, '.', ''), '0'), '.');
  }
}