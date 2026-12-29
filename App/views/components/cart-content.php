<?php

$cartConfig = $cart ?? [];
$cartItems = $cartConfig['items'] ?? [];
?>

<?php if ($cartItems === []): ?>
    <?php
    $emptyState = [
        'icon' => 'shopping-bag',
        'title' => 'Votre panier est vide',
        'text' => 'Explorez la boutique et ajoutez les produits qui vous plaisent.',
        'action' => ['label' => 'Découvrir la boutique', 'variant' => 'primary', 'href' => '/boutique'],
    ];
    require __DIR__ . '/empty-state.php';
    ?>
<?php else: ?>
    <div class="cart-layout">
        <div class="cart-list-container">
            <div class="cart-list__header">
                <p><strong><?= (int) $cartConfig['count'] ?></strong> article<?= (int) $cartConfig['count'] > 1 ? 's' : '' ?> dans votre panier</p>
                <button type="button" class="btn btn-ghost" data-cart-clear><i data-lucide="trash-2" aria-hidden="true"></i>Vider le panier</button>
            </div>
            <div class="cart-list">
                <?php foreach ($cartItems as $cartItem): ?>
                    <?php require __DIR__ . '/cart-item.php'; ?>
                <?php endforeach; ?>
            </div>
        </div>

        <aside class="cart-summary" aria-labelledby="cart-summary-title">
            <h2 id="cart-summary-title">Récapitulatif</h2>
            <dl>
                <?php if (($cartConfig['subtotalBeforePromotion'] ?? null) !== null && (int) ($cartConfig['promotionSavingsMinor'] ?? 0) > 0): ?><div><dt>Sous-total avant réduction</dt><dd><del><?= htmlspecialchars((string) $cartConfig['subtotalBeforePromotion'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></del></dd></div><div><dt>Réduction<?= htmlspecialchars((string) ($cartConfig['promotionRateLabel'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></dt><dd>−<?= htmlspecialchars((string) $cartConfig['promotionSavings'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></dd></div><?php endif; ?>
                <div><dt><?= (int) ($cartConfig['promotionSavingsMinor'] ?? 0) > 0 ? 'Sous-total après réduction' : 'Sous-total' ?></dt><dd><?= htmlspecialchars((string) $cartConfig['subtotal'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></dd></div>
                <div><dt>Livraison</dt><dd>Calculée à l’étape suivante</dd></div>
                <div class="cart-summary__total"><dt>Total estimé</dt><dd><?= htmlspecialchars((string) $cartConfig['total'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></dd></div>
            </dl>
            <?php if (!$cartConfig['canCheckout']): ?>
                <p class="cart-summary__notice"><i data-lucide="triangle-alert" aria-hidden="true"></i>Retirez les articles indisponibles pour continuer.</p>
            <?php endif; ?>
            <div class="cart-summary__actions">
                <?php $button = ['label' => 'Commander', 'variant' => 'primary', 'icon' => 'arrow-right', 'class' => 'cart-summary__checkout', 'attributes' => ['disabled' => !$cartConfig['canCheckout'], 'aria-describedby' => 'cart-checkout-notice']] + ($cartConfig['canCheckout'] ? ['href' => '/checkout'] : []); ?>
                <?php require __DIR__ . '/button.php'; ?>
                <?php $button = ['label' => 'Continuer les achats', 'variant' => 'secondary', 'href' => '/boutique', 'icon' => 'arrow-left', 'iconPosition' => 'start']; ?>
                <?php require __DIR__ . '/button.php'; ?>
            </div>
            <p class="cart-summary__notice" id="cart-checkout-notice">Renseignez votre livraison à l’étape suivante. Aucun paiement n’est demandé maintenant.</p>
        </aside>
    </div>
<?php endif; ?>

<?php unset($cart, $cartConfig, $cartItems, $cartItem, $emptyState, $button); ?>
