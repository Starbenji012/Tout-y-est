<?php $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
<section class="account-dashboard" aria-labelledby="order-title"><div class="container account-dashboard__container">
    <div><?php $button = ['label'=>'Retour à mes commandes','href'=>'/compte/commandes','variant'=>'ghost','icon'=>'arrow-left','iconPosition'=>'start']; require dirname(__DIR__).'/components/button.php'; ?></div>
    <header class="customer-order customer-order-header"><div><h1 id="order-title">Votre commande</h1><h2>N° de commande <span><?= $escape($order['number']) ?></span></h2><p><?= $escape($order['date']) ?></p></div><p class="customer-order__status"><?= $escape($order['status']) ?></p></header>
    <div class="customer-order-detail">
      <div class="customer-order-detail__left">
        <section class="customer-order" aria-labelledby="order-products-title" data-motion="section">
            <h2 id="order-products-title">Produits commandés</h2>
            <ul class="customer-order-items"><?php foreach ($lines as $line): ?><li>
                <div class="customer-order-line__media"><?php if (!empty($line['image'])): ?><img src="<?= $escape($line['image']) ?>" alt="<?= $escape($line['name']) ?>" width="96" height="96" loading="lazy"><?php else: ?><span><i data-lucide="image-off" aria-hidden="true"></i>Sans image</span><?php endif; ?></div>
                <div><strong><?= $escape($line['name']) ?></strong><?php if ($line['variant']): ?><p><?= $escape($line['variant']) ?></p><?php endif; ?></div>
                <dl><div><dt>Quantité</dt><dd><?= $line['quantity'] ?></dd></div><div><dt>Prix initial</dt><dd><?php if (!empty($line['originalUnit'])): ?><del><?= $escape($line['originalUnit']) ?></del><?php else: ?>—<?php endif; ?></dd></div><div><dt>Prix appliqué / unité</dt><dd><?= $escape($line['appliedUnit']) ?></dd></div><?php if (!empty($line['discounted'])): ?><div><dt>Réduction<?= !empty($line['promotionPercentage']) ? ' (' . $escape(str_replace('.', ',', $line['promotionPercentage'])) . ' %)' : '' ?></dt><dd>−<?= $escape($line['savings'] ?? '') ?> au total<?= empty($line['promotionPercentage']) ? ' · pourcentage non enregistré' : '' ?></dd></div><?php endif; ?><div><dt>Total de ligne</dt><dd><?= $escape($line['total']) ?></dd></div></dl>
            </li><?php endforeach; ?></ul>
        </section>
        <section class="customer-order customer-order-detail__delivery" aria-labelledby="order-delivery-title" data-motion="section">
            <h2 id="order-delivery-title">Adresse de livraison de cette commande</h2>
            <?php require dirname(__DIR__).'/components/order-delivery.php'; ?>
        </section>
      </div>
        <aside class="customer-order" aria-labelledby="order-total-title" data-motion="section" data-motion-delay="80">
            <h2 id="order-total-title">Récapitulatif</h2>
            <?php $priceBreakdown = $order['pricing']; require dirname(__DIR__) . '/components/order-price-breakdown.php'; ?>
            <?php if ($order['cdf'] !== null): ?><p class="customer-order__muted"><?= $escape($order['cdf']) ?></p><p class="customer-order__muted">Taux de la commande : 1 USD = <?= $escape($order['rate']) ?> CDF</p><?php endif; ?>
            <?php if ($order['status'] === 'Expirée'): ?>
                <section class="customer-order-expired" aria-labelledby="order-expired-title">
                    <h2 id="order-expired-title">Commande expirée</h2>
                    <p>La commande n’a pas été finalisée dans le délai de réservation de 30 minutes. Les articles ne sont plus réservés.</p>
                    <?php if (empty($order['paymentCollected'])): ?><p>Aucun montant n’a été encaissé.</p><?php endif; ?>
                </section>
            <?php endif; ?>
            <div class="customer-order-payment"><h2>Paiement</h2><dl class="customer-order__facts"><div><dt>Mode</dt><dd><?= $escape($order['paymentMode']) ?></dd></div><div><dt>État</dt><dd><?= $escape($order['paymentStatus']) ?></dd></div></dl></div>
            <?php $claimData=$orderClaims??['claims'=>[],'canCreate'=>false,'claimFlash'=>null]; ?>
            <?php if(!empty($claimData['claimFlash']['success'])): ?><p class="customer-claim__notice customer-claim__notice--success" role="status"><?= $escape($claimData['claimFlash']['success']) ?></p><?php elseif(!empty($claimData['claimFlash']['error'])): ?><p class="customer-claim__notice customer-claim__notice--error" role="alert"><?= $escape($claimData['claimFlash']['error']) ?></p><?php endif; ?>
            <?php if(!empty($claimData['claims'])): ?><section class="customer-claim customer-claim__history" aria-labelledby="customer-claim-history-title"><h2 id="customer-claim-history-title">Mes réclamations</h2>
                <?php foreach($claimData['claims'] as $claim): ?><article class="customer-claim__item"><header><div class="customer-claim__item-meta"><p class="customer-order__muted">Envoyée le <?= $escape($claim['dateLabel']) ?></p><p><strong>Motif :</strong> <?= $escape($claim['reasonLabel']) ?></p></div><span class="customer-claim__status"><?= $escape($claim['statusLabel']) ?></span></header>
                    <div class="customer-claim__description"><strong>Description du problème</strong><p><?= nl2br($escape($claim['description'])) ?></p></div>
                    <?php if($claim['statut']==='cloturee'): ?><div class="customer-claim__response"><strong>Réponse du gérant</strong><p><?= nl2br($escape($claim['reponse_client']??'')) ?></p></div><?php endif; ?>
                </article><?php endforeach; ?>
            </section><?php endif; ?>
            <?php if(!empty($claimData['canCreate'])): $oldClaim=$claimData['claimFlash']['old']??[]; ?>
                <details class="customer-claim customer-claim__composer"<?= !empty($claimData['claimFlash']['error'])?' open':'' ?>>
                    <summary class="customer-claim__toggle btn btn-secondary"><?= !empty($claimData['claims'])?'Faire une nouvelle réclamation':'Faire une réclamation' ?></summary>
                    <div class="customer-claim__composer-content"><h2 id="customer-claim-form-title">Décrire le problème</h2><p>Expliquez-nous le problème rencontré avec cette commande.</p>
                    <form method="post" action="/compte/commande/reclamation" class="customer-claim__form">
                        <input type="hidden" name="_token" value="<?= $escape(\App\Middleware\CsrfMiddleware::token()) ?>"><input type="hidden" name="commande" value="<?= (int)$order['id'] ?>">
                        <label for="claim-reason">Motif</label><select id="claim-reason" name="motif" required><option value="">Choisir un motif</option><?php foreach(['produit_endommage'=>'Produit endommagé','produit_non_conforme'=>'Produit non conforme','article_manquant'=>'Article manquant','autre'=>'Autre problème'] as $value=>$label): ?><option value="<?= $value ?>"<?= ($oldClaim['motif']??'')===$value?' selected':'' ?>><?= $label ?></option><?php endforeach; ?></select>
                        <label for="claim-description">Description du problème</label><textarea id="claim-description" name="description" rows="5" maxlength="2000" required><?= $escape($oldClaim['description']??'') ?></textarea>
                        <button class="btn btn-primary" type="submit">Envoyer la réclamation</button>
                    </form>
                    </div>
                </details>
            <?php endif; ?>
            <?php if (!empty($contactWhatsapp)): ?>
                <div class="customer-order-contact">
                <?php if($order['status']==='En livraison'): ?><p class="customer-order__muted">Votre commande est déjà partie. Pour signaler un refus ou un problème de livraison, contactez le gérant.</p><?php endif; ?>
                <?php $whatsappText=$order['status']==='En livraison'?'Bonjour, je vous contacte au sujet d’un problème concernant ma commande '.$order['number'].'.':'Bonjour, je vous contacte au sujet de ma commande '.$order['number'].'.';$button = ['label'=>'Contacter le gérant sur WhatsApp','href'=>'https://wa.me/'.$escape($contactWhatsapp).'?text='.rawurlencode($whatsappText),'variant'=>'secondary','icon'=>'message-circle','attributes'=>['target'=>'_blank','rel'=>'noopener noreferrer']]; require dirname(__DIR__).'/components/button.php'; ?>
                </div>
            <?php endif; ?>
            <?php if($order['status']==='Annulée'): ?><section class="customer-order-cancellation" aria-labelledby="order-cancelled-title"><h2 id="order-cancelled-title">Commande annulée</h2><p><strong>Motif :</strong> <?= $escape($order['cancellationReason']?:'Motif non renseigné') ?></p></section><?php endif; ?>
            <?php if (!empty($order['canCancel'])): ?>
                <section class="customer-order-cancellation" aria-labelledby="cancellation-action-title">
                    <h2 id="cancellation-action-title">Annuler cette commande</h2>
                    <p>L’annulation sera immédiate si les conditions sont toujours réunies. Aucun paiement en espèces n’a été encaissé.</p>
                    <form method="post" action="/compte/commande/annuler">
                        <input type="hidden" name="_token" value="<?= $escape(\App\Middleware\CsrfMiddleware::token()) ?>">
                        <input type="hidden" name="commande" value="<?= (int)$order['id'] ?>">
                        <label for="customer-cancellation-reason">Motif obligatoire</label>
                        <textarea id="customer-cancellation-reason" name="motif" required minlength="1" maxlength="500" rows="3"></textarea>
                        <label class="customer-order-cancellation__confirm"><input type="checkbox" name="confirmation" value="yes" required> Je confirme l’annulation immédiate de cette commande.</label>
                        <button class="btn btn-secondary" type="submit">Confirmer l’annulation</button>
                    </form>
                </section>
            <?php endif; ?>
            <?php if (!empty($order['canResumePayment'])): ?>
                <?php $button = ['label'=>'Finaliser ma commande','href'=>'/checkout/paiement?commande='.(int)$order['id'],'variant'=>'primary','icon'=>'arrow-right','iconPosition'=>'end']; require dirname(__DIR__).'/components/button.php'; ?>
            <?php elseif (!empty($order['canRestartPurchase'])): ?>
                <p class="customer-order__muted">La réservation a expiré. Recommencez votre achat pour vérifier la disponibilité des articles.</p>
                <?php $button = ['label'=>'Recommencer mon achat','href'=>'/boutique','variant'=>'primary','icon'=>'arrow-right','iconPosition'=>'end']; require dirname(__DIR__).'/components/button.php'; ?>
            <?php endif; ?>
        </aside>
    </div>
</div></section>
