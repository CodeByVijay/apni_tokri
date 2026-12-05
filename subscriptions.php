<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once APNI_TOKRI_ROOT . '/includes/catalogue/helpers.php';

Security::sendSecurityHeaders(Security::isHttps());

$base = url_base();
$plans = SubscriptionCheckoutService::activeStorefrontPlanDetails();

layout_public_start([
    'pageTitle' => 'Subscription plans — Veggie Tokri',
    'activeNav' => 'home',
]);
?>
<link rel="stylesheet" href="<?= Security::escape(asset_url('assets/css/subscription-storefront.css')) ?>">
<div class="at-container at-sub-home at-section--cream py-8 md:py-12">
    <?php if ($plans === []): ?>
        <div class="at-sub-empty">
            <h2 class="at-sub-empty__title">No plans are published right now</h2>
            <p class="at-sub-empty__text">Please check back soon. You can still shop fresh vegetables from the store.</p>
            <a href="<?= Security::escape($base) ?>/" class="at-btn at-btn--primary at-focusable">Continue shopping</a>
        </div>
    <?php else: ?>
        <?php
        $subIntroTitleTag = 'h1';
        $subIntroPlanCount = count($plans);
        require APNI_TOKRI_ROOT . '/includes/partials/subscription-storefront-intro.php';
        ?>
        <?php if (count($plans) === 1): ?>
            <div class="at-sub-solo">
                <?php $plan = $plans[0];
                require APNI_TOKRI_ROOT . '/includes/partials/subscription-storefront-plan-card.php'; ?>
            </div>
        <?php else: ?>
            <?php
            $listCount = count($plans);
            $listGridClass = 'at-sub-list-grid';
            if ($listCount === 2) {
                $listGridClass .= ' at-sub-list-grid--count-2';
            } elseif ($listCount === 3) {
                $listGridClass .= ' at-sub-list-grid--count-3';
            } else {
                $listGridClass .= ' at-sub-list-grid--count-many';
            }
            ?>
            <div class="<?= Security::escape($listGridClass) ?>">
                <?php foreach ($plans as $plan):
                    require APNI_TOKRI_ROOT . '/includes/partials/subscription-storefront-plan-card.php';
                endforeach; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>

    <section class="mt-10 max-w-2xl">
        <h2 class="at-h3">Questions</h2>
        <div class="grid gap-4 mt-4 text-sm">
            <p><strong>Do I choose vegetables every day?</strong><br>No. We prepare your basket. Open Customize only when you want a different selection.</p>
            <p><strong>What is the vegetable budget?</strong><br>It is the value of vegetables included in each delivery. Unused budget does not become cash and does not roll to the next day unless your plan says otherwise.</p>
            <p><strong>When do deliveries start?</strong><br>Your first date is set from the schedule rules after payment. We do not promise a same-day start.</p>
        </div>
    </section>

</div>
<?php foreach ($plans as $plan):
    require APNI_TOKRI_ROOT . '/includes/partials/subscription-storefront-plan-detail.php';
endforeach; ?>
<script>
(function(){
  document.querySelectorAll('[data-at-plan-modal]').forEach(function(btn){
    btn.addEventListener('click', function(){
      var id = btn.getAttribute('data-at-plan-modal');
      var $b = $(id);
      if ($b.length) {
        $b.addClass('is-open').attr('aria-hidden','false');
        $('body').addClass('at-modal-open');
        $b.find('[data-at-modal-close]').first().focus();
      }
    });
  });
  $(document).on('click','[data-at-modal-close]', function(){
    var $b = $(this).closest('.at-modal-backdrop');
    $b.removeClass('is-open').attr('aria-hidden','true');
    if (!$('.at-modal-backdrop.is-open').length) $('body').removeClass('at-modal-open');
  });
  $(document).on('click','.at-modal-backdrop', function(e){
    if (e.target === this) {
      var $b = $(this);
      $b.removeClass('is-open').attr('aria-hidden','true');
      if (!$('.at-modal-backdrop.is-open').length) $('body').removeClass('at-modal-open');
    }
  });
})();
</script>
<?php layout_public_end(); ?>
