<?php
// Fourni par checkout/index.php ou explicitement par CheckoutController::renderPartial().
/** @var array{items: array, subtotal: string, total: string} $cart */
$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<h2 id="checkout-summary-title">Votre sélection</h2>
<ul class="checkout-products">
    <?php foreach ($cart['items'] as $item): ?>
        <li<?= !empty($item['product']['promotionEndsAtIso']) ? ' data-promotion-end="' . $escape($item['product']['promotionEndsAtIso']) . '" data-promotion-server-now="' . $escape($item['product']['promotionServerNowIso'] ?? '') . '"' : '' ?>>
            <div class="checkout-product__media">
                <?php $thumbnail = (string) ($item['product']['image'] ?? ''); ?>
                <?php if ($thumbnail !== '' && $thumbnail !== '/assets/images/branding/logo-square.png'): ?>
                    <img src="<?= $escape($thumbnail) ?>" alt="<?= $escape($item['product']['name']) ?>" width="96" height="96" loading="lazy" decoding="async">
                <?php else: ?><span class="checkout-product__placeholder" role="img" aria-label="Image du produit non disponible"><i data-lucide="image-off" aria-hidden="true"></i><small aria-hidden="true">Sans image</small></span><?php endif; ?>
            </div>
            <div class="checkout-product__information"><strong><?= $escape($item['product']['name']) ?></strong>
                <small>SKU : <?= $escape($item['product']['sku'] ?? $item['product']['variantId']) ?></small>
                <?php foreach (($item['product']['variantOptions'] ?? []) as $option): ?>
                    <small><?= $escape($option['name']) ?> : <?= $escape($option['value']) ?></small>
                <?php endforeach; ?>
                <small>Quantité : <?= (int) $item['quantity'] ?></small>
                <?php if (!empty($item['product']['oldPrice'])): ?><del class="promotion-price-original"><?= $escape($item['product']['oldPrice']) ?> / unité</del><?php endif; ?>
                <span class="promotion-price-applied"><?= $escape($item['product']['price']) ?> / unité</span>
                <?php if (!empty($item['product']['discount']) && !empty($item['lineSavings'])): ?><small class="promotion-price-note">Réduction (<?= $escape(str_replace('.', ',', (string) $item['product']['discount'])) ?> %) : −<?= $escape($item['lineSavings']) ?> au total</small><?php endif; ?>
            </div>
        </li>
    <?php endforeach; ?>
</ul>
<dl class="checkout-totals">
    <?php if (($summary['subtotalBeforePromotion'] ?? $cart['subtotalBeforePromotion'] ?? null) !== null && (int) ($cart['promotionSavingsMinor'] ?? 0) > 0): ?><div><dt>Sous-total avant réduction</dt><dd><del><?= $escape($summary['subtotalBeforePromotion'] ?? $cart['subtotalBeforePromotion']) ?></del></dd></div><div><dt>Réduction<?= $escape($summary['promotionRateLabel'] ?? $cart['promotionRateLabel'] ?? '') ?></dt><dd>−<?= $escape($summary['promotionSavings'] ?? $cart['promotionSavings']) ?></dd></div><?php endif; ?>
    <div><dt><?= (int) ($cart['promotionSavingsMinor'] ?? 0) > 0 ? 'Sous-total après réduction' : 'Sous-total' ?></dt><dd><?= $escape($summary['subtotal'] ?? $cart['subtotal']) ?></dd></div>
    <div><dt>Livraison</dt><dd><?= $escape($summary['shipping'] ?? 'À déterminer') ?></dd></div>
    <div><dt><?= isset($summary['total']) ? 'Total estimé' : 'Total hors livraison' ?></dt><dd><?= $escape($summary['total'] ?? $cart['total']) ?></dd></div>
</dl>
<?php if (isset($summary['totalCdf'])): ?><p class="checkout-help">Équivalent : <?= $escape($summary['totalCdf']) ?> — taux serveur <?= $escape($summary['monetarySnapshot']['usd_cdf_rate']) ?> CDF / USD.</p><?php endif; ?>
<p class="checkout-help">Les prix et le stock seront revérifiés avant la commande définitive.</p>
