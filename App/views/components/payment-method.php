<?php
// Seul le cash actif est sélectionnable ; les providers restent indisponibles.
$methodLabel = (string) ($paymentMethod['label'] ?? 'Mode de paiement');
$methodIcon = (string) ($paymentMethod['icon'] ?? 'wallet');
$selectable = $methodLabel === 'Espèces à la livraison' && !empty($cashAvailable);
?>
<?php if ($selectable): ?><label class="payment-method payment-method--available">
<?php else: ?><div class="payment-method" aria-disabled="true"><?php endif; ?>
    <span class="payment-method__icon">
        <i data-lucide="<?= $escape($methodIcon) ?>" aria-hidden="true"></i>
    </span>
    <span class="payment-method__information"><strong><?= $escape($methodLabel) ?></strong><small><?= $selectable ? 'À régler lors de la livraison' : 'Indisponible pour le moment' ?></small></span>
    <?php if ($selectable): ?><input type="radio" name="mode" value="cash" required checked aria-label="Espèces à la livraison">
    <?php else: ?><span class="payment-method__indicator" aria-hidden="true"></span><?php endif; ?>
<?php if ($selectable): ?></label><?php else: ?></div><?php endif; ?>
