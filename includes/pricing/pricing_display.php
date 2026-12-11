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

  /** Plain-language label for where a charge/margin value came from. */
  public static function sourceLabel(string $source): string
  {
    return match ($source) {
      'global' => 'Shop default',
      'category' => 'Category default',
      'product' => 'Product override',
      'variant' => 'Pack override',
      'pack_default' => 'Pack-size default',
      '' => '',
      default => ucfirst(str_replace('_', ' ', $source)),
    };
  }

  private static function sourceTag(string $source): string
  {
    $label = self::sourceLabel($source);
    if ($label === '') {
      return '';
    }
    $cls = in_array($source, ['product', 'variant'], true) ? ' at-pricing-tag--override' : '';

    return ' <span class="at-pricing-tag' . $cls . '">' . Security::escape($label) . '</span>';
  }

  /**
   * Compact, grouped cost breakdown: raw materials, charges, final price.
   * Display only — every figure comes from the saved calculation snapshot.
   *
   * @param callable(float|string|null): string $money
   */
  public static function renderBreakdownPanel(array $snap, callable $money, ?string $roundingMode = null, ?float $totalCost = null, ?float $targetMarginPct = null, ?float $suggestedPrice = null, ?float $previewApprovedSale = null): void
  {
    $ingredients = (array) ($snap['ingredients'] ?? []);
    $charges = (array) ($snap['charges'] ?? []);
    $pack = (array) ($snap['packaging_charge'] ?? []);
    $packVal = isset($pack['value']) ? (float) $pack['value'] : 0.0;
    $prep = (float) ($snap['prep_charge'] ?? 0);
    $otherVcost = (float) ($snap['other_charge'] ?? 0);
    $wastageCost = (float) ($snap['wastage_cost'] ?? 0);
    $rawCost = isset($snap['raw_material_cost']) ? (float) $snap['raw_material_cost'] : null;
    $procCost = isset($snap['processing_cost']) ? (float) $snap['processing_cost'] : null;
    $packSource = (string) ($pack['source'] ?? '');
    $targetMargin = $targetMarginPct ?? (isset($snap['target_margin_pct']) ? (float) $snap['target_margin_pct'] : null);
    $suggested = $suggestedPrice ?? (isset($snap['suggested_price']) ? (float) $snap['suggested_price'] : null);
    $roundingLabel = $roundingMode !== null && $roundingMode !== ''
      ? (string) (PricingCalculator::ROUNDING_MODES[$roundingMode] ?? $roundingMode)
      : '';
    $chargeRows = [];
    foreach (['labour', 'cutting', 'washing', 'utilities', 'other'] as $cKey) {
      $ch = $charges[$cKey] ?? null;
      if (!is_array($ch) || ($ch['amount'] ?? null) === null || (float) $ch['amount'] === 0.0) {
        continue;
      }
      $chargeRows[] = [(string) ($ch['label'] ?? PricingCostSettings::CHARGES[$cKey] ?? $cKey), (float) $ch['amount'], (string) ($ch['source'] ?? '')];
    }
    ?>
    <div class="at-pricing-bd">
      <?php if ($ingredients !== []): ?>
      <section class="at-pricing-bd__group">
        <h4 class="at-pricing-bd__title">Raw materials</h4>
        <dl class="at-pricing-kv">
          <?php foreach ($ingredients as $ing):
              if (!is_array($ing)) {
                  continue;
              }
              $usable = self::formatQuantity(isset($ing['usable_qty']) ? (float) $ing['usable_qty'] : null, (string) ($ing['qty_unit'] ?? ''));
              $purch = self::purchasedForDisplay($ing);
              $purchased = self::formatQuantity($purch['qty'], $purch['unit']);
              $rate = isset($ing['purchase_rate']) ? '₹' . self::trimNumber((float) $ing['purchase_rate'], 2) . '/' . self::unitLabel((string) ($ing['purchase_unit'] ?? '')) : '';
              $wastage = (float) ($ing['wastage_pct'] ?? 0);
              $sub = $usable . ' usable → ' . $purchased . ' purchased' . ($rate !== '' ? ' @ ' . $rate : '') . ($wastage > 0 ? ' · ' . self::trimNumber($wastage, 1) . '% wastage' : '');
              ?>
            <dt><span class="at-pricing-kv__name"><?= Security::escape((string) ($ing['name'] ?? '')) ?></span><span class="at-pricing-kv__sub"><?= Security::escape($sub) ?></span></dt>
            <dd><?= $money($ing['cost'] ?? null) ?></dd>
          <?php endforeach; ?>
          <?php if ($wastageCost > 0): ?>
            <dt class="is-note">Wastage included in the amounts above</dt>
            <dd class="is-note"><?= $money($wastageCost) ?></dd>
          <?php endif; ?>
          <?php if ($rawCost !== null): ?>
            <dt class="is-subtotal">Raw material cost</dt>
            <dd class="is-subtotal"><?= $money($rawCost) ?></dd>
          <?php endif; ?>
        </dl>
      </section>
      <?php endif; ?>

      <section class="at-pricing-bd__group">
        <h4 class="at-pricing-bd__title">Operating charges</h4>
        <dl class="at-pricing-kv">
          <?php foreach ($chargeRows as [$lbl, $amt, $src]): ?>
            <dt><?= Security::escape($lbl) ?><?= self::sourceTag($src) ?></dt>
            <dd><?= $money($amt) ?></dd>
          <?php endforeach; ?>
          <?php if ($packVal > 0 || $packSource !== ''): ?>
            <dt>Packaging<?= self::sourceTag($packSource) ?></dt>
            <dd><?= $money($packVal) ?></dd>
          <?php endif; ?>
          <?php if ($prep > 0): ?>
            <dt>Prep charge <span class="at-pricing-tag at-pricing-tag--override">Pack override</span></dt>
            <dd><?= $money($prep) ?></dd>
          <?php endif; ?>
          <?php if ($otherVcost > 0): ?>
            <dt>Other charge <span class="at-pricing-tag at-pricing-tag--override">Pack override</span></dt>
            <dd><?= $money($otherVcost) ?></dd>
          <?php endif; ?>
          <?php if ($chargeRows === [] && $packVal <= 0 && $prep <= 0 && $otherVcost <= 0): ?>
            <dt class="is-note">No extra charges apply</dt>
            <dd class="is-note"><?= $money(0) ?></dd>
          <?php endif; ?>
          <?php if ($procCost !== null && $procCost > 0): ?>
            <dt class="is-subtotal">Processing charges</dt>
            <dd class="is-subtotal"><?= $money($procCost) ?></dd>
          <?php endif; ?>
        </dl>
      </section>

      <section class="at-pricing-bd__group at-pricing-bd__group--final">
        <h4 class="at-pricing-bd__title">Price calculation</h4>
        <dl class="at-pricing-kv">
          <?php if ($totalCost !== null):
              $partsSum = ($rawCost ?? 0.0) + ($procCost ?? 0.0) + $packVal + $prep + $otherVcost;
              if (abs($partsSum - $totalCost) > 0.02): ?>
            <dt class="is-note">Components subtotal</dt>
            <dd class="is-note"><?= $money($partsSum) ?></dd>
          <?php endif; ?>
            <dt class="is-subtotal">Total cost</dt>
            <dd class="is-subtotal"><?= $money($totalCost) ?></dd>
          <?php endif; ?>
          <?php if ($targetMargin !== null): ?>
            <dt>Target margin<?= self::sourceTag((string) ($snap['margin_source'] ?? '')) ?></dt>
            <dd><?= Security::escape(self::trimNumber($targetMargin, 2)) ?>%</dd>
          <?php endif; ?>
          <?php if (isset($snap['unrounded_price'])): ?>
            <dt class="is-note">Price before rounding</dt>
            <dd class="is-note"><?= $money($snap['unrounded_price']) ?></dd>
          <?php endif; ?>
          <?php if ($roundingLabel !== ''): ?>
            <dt class="is-note is-wide">Rounding: <?= Security::escape($roundingLabel) ?></dt>
          <?php endif; ?>
          <?php if ($suggested !== null): ?>
            <dt class="is-total">Calculated selling price</dt>
            <dd class="is-total"><?= $money($suggested) ?></dd>
          <?php endif; ?>
          <?php if ($previewApprovedSale !== null && $previewApprovedSale > 0):
              $pub = PricingReview::publicationPair($previewApprovedSale, $totalCost); ?>
            <dt class="is-subtotal">On publish — sale price</dt>
            <dd class="is-subtotal"><?= $money($pub['sale_price']) ?></dd>
            <dt class="is-subtotal">On publish — regular price</dt>
            <dd class="is-subtotal"><?= $money($pub['regular_price']) ?></dd>
            <dt>Regular price markup</dt>
            <dd><?= Security::escape(self::trimNumber($pub['markup_pct'], 2)) ?>%</dd>
            <?php if ($pub['margin_pct'] !== null): ?>
            <dt>Actual profit margin</dt>
            <dd><?= Security::escape(self::trimNumber($pub['margin_pct'], 2)) ?>%</dd>
            <?php endif; ?>
          <?php endif; ?>
        </dl>
      </section>
    </div>
    <?php foreach ((array) ($snap['warnings'] ?? []) as $warn): ?>
      <p class="at-pricing-breakdown-warn"><?= Security::escape((string) $warn) ?></p>
    <?php endforeach;
  }

  private static function trimNumber(float $n, int $maxDec): string
  {
    return rtrim(rtrim(number_format($n, $maxDec, '.', ''), '0'), '.');
  }
}