<?php
$priceBreakdown = is_array($priceBreakdown ?? null) ? $priceBreakdown : [];
$priceBreakdownEscape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<dl class="promotion-order-totals">
    <?php if (!empty($priceBreakdown['hasPromotionSavings'])): ?>
        <div><dt>Sous-total avant réduction</dt><dd><del><?= $priceBreakdownEscape($priceBreakdown['subtotalBeforePromotion']) ?></del></dd></div>
        <div><dt>Réduction promotionnelle</dt><dd>−<?= $priceBreakdownEscape($priceBreakdown['promotionSavings']) ?></dd></div>
    <?php endif; ?>
    <div><dt>Sous-total après réduction</dt><dd><?= $priceBreakdownEscape($priceBreakdown['subtotalAfterPromotion'] ?? '') ?></dd></div>
    <div><dt>Livraison</dt><dd><?= $priceBreakdownEscape($priceBreakdown['shipping'] ?? '') ?></dd></div>
    <div class="promotion-order-totals__grand"><dt>Total</dt><dd><?= $priceBreakdownEscape($priceBreakdown['total'] ?? '') ?></dd></div>
</dl>
<?php if (!empty($priceBreakdown['breakdownUnavailable'])): ?><p class="promotion-order-totals__note">Le détail historique des réductions n’est pas disponible pour cette commande. Les montants affichés proviennent de la commande enregistrée.</p><?php endif; ?>
<?php unset($priceBreakdown, $priceBreakdownEscape); ?>
