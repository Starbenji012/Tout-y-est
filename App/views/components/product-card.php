<?php

// Normalise les données nécessaires à l'unique carte produit réutilisée sur le site.

if (!isset($product) || !is_array($product)) {
    $product = [];
}

$productCardAnimationDelay = (int) ($productCardAnimationDelay ?? 0);
$productCardContext = (string) ($productCardContext ?? '');
$productCardGroupedPromotion = $productCardContext === 'promotions';
// Le groupe porte déjà le nom et l'échéance : les cartes ne répètent pas ces informations.
$productCardContext = $productCardGroupedPromotion ? 'promotion-grouped' : $productCardContext;

$productId = (string) ($product['id'] ?? '');
$productIsVariable = !empty($product['hasOptions']);
$productVariantId = $productIsVariable ? '' : (int) ($product['variantId'] ?? $productId);
$productName = (string) ($product['name'] ?? 'Produit');
$productUrl = (string) ($product['url'] ?? '/boutique');
$productCardAuthenticated = is_array(\App\Core\Session::get('user'));
$productCardAvailable = \App\Models\CatalogVisibility::isActive((string) ($product['productStatus'] ?? ''))
    && \App\Models\CatalogVisibility::isActive((string) ($product['categoryStatus'] ?? ''))
    && \App\Models\CatalogVisibility::isActive((string) ($product['variantStatus'] ?? ''))
    && !empty($product['variantCombinationValid'])
    && (int) ($product['stock'] ?? 0) > 0
    && ($product['currencyReference'] ?? null) === 'USD';
$productCardBuyNowEnabled = $productCardAuthenticated && $productCardAvailable;
$productCardVariantPanelId = uniqid('product-variant-panel-', false);
?>

<article class="product-card<?= $productCardGroupedPromotion ? ' product-card--promotion-grouped' : '' ?>" data-product-card data-product-id="<?= htmlspecialchars($productId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" data-product-variant-id="<?= $productVariantId ?>"<?= $productIsVariable ? ' data-variant-picker' : '' ?> data-motion="card" data-motion-delay="<?= (int) ($productCardAnimationDelay ?? 0) ?>">
    <div class="product-card__media">
        <a class="product-card__image-link" href="<?= htmlspecialchars($productUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" aria-label="Voir <?= htmlspecialchars($productName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
            <img
                class="product-card__image"
                src="<?= htmlspecialchars((string) $product['image'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"
                alt="<?= htmlspecialchars((string) $product['alt'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"
                width="<?= (int) $product['width'] ?>"
                height="<?= (int) $product['height'] ?>"
                loading="lazy"
            >
        </a>

        <?php if (!empty($product['badge'])): ?>
            <?php $badge = ['label' => (string) $product['badge'], 'variant' => (string) ($product['badgeVariant'] ?? 'new'), 'class' => 'product-card__badge']; ?>
            <?php require __DIR__ . '/badge.php'; ?>
        <?php endif; ?>

        <div class="product-card__actions" role="group" aria-label="Actions rapides">
            <button class="product-card__action" type="button" data-product-action="favorite" aria-label="Ajouter <?= htmlspecialchars($productName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> aux favoris" aria-pressed="false">
                <i data-lucide="heart" aria-hidden="true"></i>
            </button>
            <button class="product-card__action" type="button" data-product-action="quick-view" aria-label="Aperçu rapide de <?= htmlspecialchars($productName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
                <i data-lucide="eye" aria-hidden="true"></i>
            </button>
        </div>
    </div>

    <div class="product-card__information">
        <span class="product-card__category"><?= htmlspecialchars((string) $product['category'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
        <h3 class="product-card__title">
            <a href="<?= htmlspecialchars($productUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"><?= htmlspecialchars($productName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></a>
        </h3>

        <div class="product-card__price-container">
            <span class="product-card__price<?= !empty($product['oldPrice']) ? ' product-card__price--sale' : '' ?>"<?= $productIsVariable ? ' data-variant-price' : '' ?>><?= htmlspecialchars((string) $product['price'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
            <?php if (!empty($product['oldPrice']) || $productIsVariable): ?>
                <del class="product-card__old-price"<?= $productIsVariable ? ' data-variant-old-price' : '' ?><?= empty($product['oldPrice']) ? ' hidden' : '' ?>><?= htmlspecialchars((string) ($product['oldPrice'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></del>
            <?php endif; ?>
            <?php if (!empty($product['discount'])): ?>
                <?php $badge = ['label' => '-' . str_replace('.', ',', (string) $product['discount']) . ' %', 'variant' => 'promotion', 'class' => 'product-card__discount']; ?>
                <?php require __DIR__ . '/badge.php'; ?>
            <?php endif; ?>
        </div>
        <?php if (!$productCardGroupedPromotion): ?>
            <?php $promotionProduct = $product; require __DIR__ . '/promotion-expiry.php'; ?>
        <?php endif; ?>
        <?php if ($productCardContext === 'promotions' && !empty($product['discount']) && !empty($product['promotionEndsAtIso'])): ?>
            <?php $promotionCardName = trim((string) ($product['promotionName'] ?? '')); ?>
            <p class="product-card__campaign-label"><?= htmlspecialchars($promotionCardName !== '' ? $promotionCardName : 'Promotion en cours', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> · <?= htmlspecialchars(str_replace('.', ',', (string) $product['discount']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> %</p>
            <p class="promotion-countdown product-card__promotion-countdown" data-promotion-countdown data-promotion-end="<?= htmlspecialchars((string) $product['promotionEndsAtIso'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" data-promotion-server-now="<?= htmlspecialchars((string) ($product['promotionServerNowIso'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" aria-label="Fin de la promotion<?= $promotionCardName !== '' ? ' ' . htmlspecialchars($promotionCardName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : '' ?>" hidden>Se termine dans <span data-promotion-countdown-value></span></p>
            <?php unset($promotionCardName); ?>
        <?php endif; ?>

        <div class="product-card__purchase-actions">
            <?php
            $button = [
                'label' => $productIsVariable ? 'Choisir les options' : 'Ajouter au panier',
                'variant' => 'primary',
                'icon' => $productIsVariable ? 'list-filter' : 'shopping-cart',
                'iconPosition' => 'start',
                'class' => 'product-card__add',
                'href' => $productIsVariable ? $productUrl : null,
                'attributes' => [
                    'data-product-action' => $productIsVariable ? 'variant-picker-toggle' : 'cart',
                    'data-product-name' => $productName,
                    'aria-expanded' => $productIsVariable ? 'false' : null,
                    'aria-controls' => $productIsVariable ? $productCardVariantPanelId : null,
                    'disabled' => !$productIsVariable && (int) ($product['stock'] ?? 0) === 0,
                ],
            ];
            require __DIR__ . '/button.php';
            ?>
            <?php if (!$productIsVariable): ?>
            <?php
            $button = [
                'label' => 'Acheter maintenant',
                'variant' => 'outline',
                'icon' => 'zap',
                'iconPosition' => 'start',
                'class' => 'product-card__buy-now',
                'attributes' => [
                    'data-product-action' => 'buy-now',
                    'disabled' => !$productCardBuyNowEnabled,
                    'aria-label' => !$productCardAuthenticated
                        ? 'Acheter maintenant. Connectez-vous pour acheter directement.'
                        : 'Acheter maintenant' . (!$productCardAvailable ? '. Indisponible pour le moment.' : ''),
                ],
            ];
            require __DIR__ . '/button.php';
            ?>
            <?php endif; ?>
            <?php if (!$productCardAuthenticated && !$productIsVariable): ?><p class="product-card__buy-now-hint">Connectez-vous pour acheter directement.</p><?php endif; ?>
        </div>

        <?php if ($productIsVariable): ?>
            <section class="product-card__variant-panel" id="<?= htmlspecialchars($productCardVariantPanelId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" aria-label="Choix des options pour <?= htmlspecialchars($productName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" data-variant-picker-panel hidden>
                <div class="product-card__variant-heading">
                    <h4>Choisissez votre version</h4>
                    <button class="product-card__variant-close" type="button" data-variant-picker-close aria-label="Fermer le choix des options"><i data-lucide="x" aria-hidden="true"></i></button>
                </div>
                <div data-variant-picker-slot></div>
                <p class="product-card__variant-status" data-variant-availability role="status" aria-live="polite">Sélectionnez les options pour voir la disponibilité.</p>
                <div class="product-card__variant-actions">
                    <div class="quantity-control" role="group" aria-label="Quantité">
                        <button type="button" aria-label="Diminuer la quantité" data-quantity-change="-1"><i data-lucide="minus" aria-hidden="true"></i></button>
                        <input type="number" value="1" min="1" max="99" aria-label="Quantité du produit" data-quantity-input>
                        <button type="button" aria-label="Augmenter la quantité" data-quantity-change="1"><i data-lucide="plus" aria-hidden="true"></i></button>
                    </div>
                    <?php $button = ['label' => 'Ajouter au panier', 'variant' => 'primary', 'icon' => 'shopping-cart', 'iconPosition' => 'start', 'attributes' => ['data-product-action' => 'cart', 'data-product-name' => $productName, 'disabled' => true]]; require __DIR__ . '/button.php'; ?>
                    <?php $button = ['label' => 'Acheter maintenant', 'variant' => 'outline', 'icon' => 'zap', 'iconPosition' => 'start', 'class' => 'product-card__buy-now', 'attributes' => ['data-product-action' => 'buy-now', 'data-buy-now-authorized' => $productCardAuthenticated ? 'true' : 'false', 'disabled' => true]]; require __DIR__ . '/button.php'; ?>
                </div>
                <?php if (!$productCardAuthenticated): ?><p class="product-card__buy-now-hint">Connectez-vous pour acheter directement.</p><?php endif; ?>
            </section>
        <?php endif; ?>

        <?php if ($productCardContext === 'favorites'): ?>
            <?php
            $button = [
                'label' => 'Supprimer des favoris',
                'variant' => 'ghost',
                'icon' => 'trash-2',
                'iconPosition' => 'start',
                'class' => 'product-card__favorite-remove',
                'attributes' => [
                    'data-favorite-remove' => true,
                    'aria-label' => 'Supprimer ' . $productName . ' des favoris',
                ],
            ];
            require __DIR__ . '/button.php';
            ?>
        <?php endif; ?>
    </div>
</article>
