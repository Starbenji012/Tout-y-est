<?php $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
<section class="checkout-page"><div class="container">
    <header class="checkout-payment__heading"><h1>Votre commande est confirmée</h1><p>Merci pour votre confiance.</p>
        <div class="checkout-order-number"><span>N° de commande</span><strong><?= $escape($order['numero_commande']) ?></strong><small>Conservez ce numéro pour le suivi de votre commande et vos échanges avec nous.</small></div>
    </header>
    <div class="checkout-layout">
        <section class="checkout-panel" data-motion="section">
            <h2>Espèces à la livraison</h2>
            <p><?= ($payment['statut']??'a_encaisser')==='collecte_livreur'?'Votre règlement a été reçu par le livreur.':(($payment['statut']??'')==='paye'?'Votre paiement est confirmé.':'Votre commande est enregistrée. Le paiement sera effectué en espèces à la livraison. Aucun montant n’a été encaissé.') ?></p>
            <p>Vos articles sont réservés pour cette commande.</p>
            <?php $button = ['label' => 'Continuer mes achats', 'href' => '/boutique', 'variant' => 'primary']; require dirname(__DIR__) . '/components/button.php'; ?>
        </section>
        <aside class="checkout-panel checkout-summary" data-motion="section" data-motion-delay="80">
            <h2>Récapitulatif de votre commande</h2><?php $priceBreakdown = $pricing; require dirname(__DIR__) . '/components/order-price-breakdown.php'; ?><p class="checkout-cdf"><?= $escape($cdfFormatted) ?></p>
            <?php if (!empty($lines)): ?><ul class="promotion-confirmation-lines"><?php foreach ($lines as $line): ?><li><strong><?= $escape($line['nom_produit_snapshot']) ?></strong><span><?= (int) $line['quantite'] ?> × <?php if (!empty($line['originalUnit'])): ?><del><?= $escape($line['originalUnit']) ?></del> <?php endif; ?><?= $escape($line['appliedUnit']) ?></span><?php if (!empty($line['discounted'])): ?><small>Réduction<?= !empty($line['promotionPercentage']) ? ' (' . $escape(str_replace('.', ',', $line['promotionPercentage'])) . ' %)' : '' ?> : −<?= $escape($line['savings'] ?? '') ?> au total</small><?php endif; ?></li><?php endforeach; ?></ul><?php endif; ?>
            <h2 class="order-delivery-title">Votre livraison</h2>
            <?php require dirname(__DIR__).'/components/order-delivery.php'; ?>
        </aside>
    </div>
</div></section>
