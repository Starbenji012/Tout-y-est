<?php
$escape = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$editing = is_array($campaign ?? null);
$values = $formValues ?? ['nom'=>'','pourcentage'=>'','date_debut'=>'','date_fin'=>''];
$chosenProducts = array_fill_keys(array_map('intval', $selectedProductIds ?? []), true);
$selectedCategory = (int)($categoryId ?? 0);
$formReadOnly = $editing && !($editable ?? false);
$statusClasses = ['programmee'=>'is-scheduled','en_cours'=>'is-running','terminee'=>'is-ended','desactivee'=>'is-disabled','dates_a_confirmer'=>'is-unconfirmed'];
?>
<section class="admin-promotions" aria-labelledby="promotions-title">
    <header class="admin-promotions__header">
        <div><p class="admin-promotions__eyebrow">Catalogue</p><h1 id="promotions-title">Promotions</h1><p>Créez des réductions datées, sans cumul : seule la réduction la plus avantageuse s’applique.</p></div>
        <?php if (!$showForm): ?><a class="btn btn-primary" href="/admin/promotions?nouveau=1">Créer une promotion</a><?php endif; ?>
    </header>
    <?php if (is_string($promotionFlash ?? null)): ?><p class="admin-promotions__notice admin-promotions__notice--success" role="status"><?= $escape($promotionFlash) ?></p><?php endif; ?>

    <?php if ($showForm): ?>
        <section class="admin-promotions__editor" aria-labelledby="promotion-form-title">
            <div class="admin-promotions__section-heading"><h2 id="promotion-form-title"><?= $editing ? 'Modifier la campagne' : 'Nouvelle campagne' ?></h2><a class="btn btn-secondary" href="/admin/promotions">Retour à la liste</a></div>
            <?php if (is_string($promotionError ?? null)): ?><p class="admin-promotions__notice admin-promotions__notice--error" role="alert"><?= $escape($promotionError) ?></p><?php endif; ?>
            <?php if ($formReadOnly): ?><p class="admin-promotions__notice admin-promotions__notice--info" role="note"><?= ($historicalDatesUnconfirmed ?? false) ? 'Les dates de cette ancienne campagne n’ont pas de fuseau historique confirmé. Elle reste consultable, mais ses dates ne seront pas interprétées ni modifiées automatiquement.' : 'Cette campagne est terminée et reste consultable uniquement.' ?></p><?php endif; ?>
            <form id="admin-promotion-form" class="admin-promotions__form" method="post" action="/admin/promotions/enregistrer">
                <input type="hidden" name="_token" value="<?= $escape($csrfToken) ?>">
                <input type="hidden" name="id_promotion" value="<?= $editing ? (int)$campaign['id_promotion'] : 0 ?>">
                <label for="promotion-name">Nom de la campagne</label>
                <div class="admin-promotions__field"><input id="promotion-name" name="nom" maxlength="150" required value="<?= $escape($values['nom']) ?>" placeholder="Ex. Offre de fin de semaine"<?= $formReadOnly?' readonly':'' ?><?= isset($fieldErrors['nom'])?' aria-invalid="true" aria-describedby="promotion-name-error"':'' ?>><?php if (isset($fieldErrors['nom'])): ?><span id="promotion-name-error" class="admin-promotions__field-error"><?= $escape($fieldErrors['nom']) ?></span><?php endif; ?></div>
                <label for="promotion-rate">Réduction (%)</label>
                <div class="admin-promotions__field"><input id="promotion-rate" name="pourcentage" type="number" min="0.01" max="99.99" step="0.01" inputmode="decimal" required value="<?= $escape($values['pourcentage']) ?>" placeholder="Ex. 12,50"<?= $formReadOnly?' readonly':'' ?><?= isset($fieldErrors['pourcentage'])?' aria-invalid="true" aria-describedby="promotion-rate-error"':'' ?>><small>Exemple : 12,50 %. La valeur doit rester strictement inférieure à 100 %.</small><?php if (isset($fieldErrors['pourcentage'])): ?><span id="promotion-rate-error" class="admin-promotions__field-error"><?= $escape($fieldErrors['pourcentage']) ?></span><?php endif; ?></div>

                <fieldset class="admin-promotions__target"<?= $formReadOnly?' disabled':'' ?>><legend>Cible de la campagne</legend>
                    <?php if (isset($fieldErrors['type_cible'])): ?><p class="admin-promotions__field-error" role="alert"><?= $escape($fieldErrors['type_cible']) ?></p><?php endif; ?>
                    <div class="admin-promotions__target-modes">
                        <label><input type="radio" name="type_cible" value="products"<?= ($targetType ?? 'products')==='products'?' checked':'' ?>> Un ou plusieurs produits</label>
                        <label><input type="radio" name="type_cible" value="category"<?= ($targetType ?? 'products')==='category'?' checked':'' ?>> Une catégorie</label>
                    </div>
                    <div class="admin-promotions__target-panel" data-promotion-target="products">
                        <label class="admin-promotions__search-label" for="promotion-product-search">Rechercher un produit</label>
                        <div class="admin-promotions__search"><input id="promotion-product-search" type="search" maxlength="100" value="<?= $escape($productQuery ?? '') ?>" placeholder="Nom ou identifiant"><button class="btn btn-secondary" type="button" data-promotion-search>Rechercher</button></div>
                        <p class="admin-promotions__hint" data-promotion-search-status aria-live="polite">Sélectionnez un ou plusieurs produits. Les résultats de recherche s’ajoutent à la liste.</p>
                        <?php if (isset($fieldErrors['id_produits'])): ?><p class="admin-promotions__field-error" role="alert"><?= $escape($fieldErrors['id_produits']) ?></p><?php endif; ?>
                        <div class="admin-promotions__products" data-promotion-products>
                            <?php if (($productOptions ?? [])===[]): ?><p class="admin-promotions__empty">Aucun produit trouvé.</p><?php endif; ?>
                            <?php foreach (($productOptions ?? []) as $product): $productId=(int)$product['id_produit']; ?>
                                <label class="admin-promotions__product" data-product-option data-product-id="<?= $productId ?>"><input type="checkbox" name="id_produits[]" value="<?= $productId ?>"<?= isset($chosenProducts[$productId])?' checked':'' ?><?= $formReadOnly?' disabled':'' ?>><span><strong><?= $escape($product['nom']) ?></strong><small><?= $escape($product['category_name'] ?? 'Sans catégorie') ?> · #<?= $productId ?> · <?= $escape($product['statut']) ?></small></span></label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="admin-promotions__target-panel" data-promotion-target="category">
                        <label for="promotion-category">Catégorie</label>
                        <select id="promotion-category" name="id_categorie"<?= $formReadOnly?' disabled':'' ?><?= isset($fieldErrors['id_categorie'])?' aria-invalid="true" aria-describedby="promotion-category-error"':'' ?>><option value="">Choisir une catégorie</option><?php foreach (($categories ?? []) as $category): ?><option value="<?= (int)$category['id_categorie'] ?>"<?= $selectedCategory===(int)$category['id_categorie']?' selected':'' ?>><?= $escape($category['nom']) ?><?= !in_array(strtolower((string)$category['statut']),['actif','active'],true)?' (inactive)':'' ?></option><?php endforeach; ?></select>
                        <?php if (isset($fieldErrors['id_categorie'])): ?><span id="promotion-category-error" class="admin-promotions__field-error"><?= $escape($fieldErrors['id_categorie']) ?></span><?php endif; ?>
                    </div>
                </fieldset>

                <label for="promotion-start">Début (heure de Kinshasa)</label>
                <div class="admin-promotions__field"><input id="promotion-start" name="date_debut" type="datetime-local" required value="<?= $escape($values['date_debut']) ?>"<?= $formReadOnly?' readonly':'' ?><?= isset($fieldErrors['date_debut'])?' aria-invalid="true" aria-describedby="promotion-start-error"':'' ?>><?php if (isset($fieldErrors['date_debut'])): ?><span id="promotion-start-error" class="admin-promotions__field-error"><?= $escape($fieldErrors['date_debut']) ?></span><?php endif; ?></div>
                <label for="promotion-end">Fin (heure de Kinshasa)</label>
                <div class="admin-promotions__field"><input id="promotion-end" name="date_fin" type="datetime-local" required value="<?= $escape($values['date_fin']) ?>"<?= $formReadOnly?' readonly':'' ?><?= isset($fieldErrors['date_fin'])?' aria-invalid="true" aria-describedby="promotion-end-error"':'' ?>><?php if (isset($fieldErrors['date_fin'])): ?><span id="promotion-end-error" class="admin-promotions__field-error"><?= $escape($fieldErrors['date_fin']) ?></span><?php endif; ?></div>
                <p class="admin-promotions__hint admin-promotions__timezone">Les heures saisies sont converties en UTC pour l’enregistrement. Le début est inclus et la fin n’est pas incluse.</p>
                <?php if (!$formReadOnly): ?><div class="admin-promotions__actions"><button class="btn btn-primary" type="submit"><?= $editing?'Enregistrer les changements':'Créer la promotion' ?></button><a class="btn btn-secondary" href="/admin/promotions">Annuler</a></div><?php endif; ?>
            </form>
        </section>
    <?php endif; ?>

    <section class="admin-promotions__list" aria-labelledby="promotion-list-title">
        <div class="admin-promotions__section-heading"><h2 id="promotion-list-title">Campagnes enregistrées</h2></div>
        <form class="admin-promotions__filters" method="get" action="/admin/promotions" role="search">
            <div class="admin-promotions__filter-field"><label for="promotion-query">Recherche</label><input id="promotion-query" type="search" name="q" maxlength="100" value="<?= $escape($query ?? '') ?>" placeholder="Nom, produit ou catégorie"></div>
            <div class="admin-promotions__filter-field"><label for="promotion-status"><span id="promotion-status-label" data-select-label>Statut</span></label><select id="promotion-status" name="statut" data-select-control><option value="">Tous</option><?php foreach (['programmee'=>'Programmée','en_cours'=>'En cours','terminee'=>'Terminée','desactivee'=>'Désactivée','dates_a_confirmer'=>'Dates à confirmer'] as $key=>$label): ?><option value="<?= $key ?>"<?= ($status ?? '')===$key?' selected':'' ?>><?= $label ?></option><?php endforeach; ?></select></div>
            <button class="btn btn-secondary" type="submit">Filtrer</button><?php if (($query ?? '')!==''||($status ?? '')!==''): ?><a class="btn btn-ghost" href="/admin/promotions">Effacer</a><?php endif; ?>
        </form>
        <?php if (($rows ?? [])===[]): ?><p class="admin-promotions__empty">Aucune promotion<?= (($query ?? '')!==''||($status ?? '')!=='')?' ne correspond à ces critères':'' ?>.</p><?php else: ?>
            <div class="admin-promotions__table-wrap"><table><thead><tr><th scope="col">Campagne</th><th scope="col">Réduction</th><th scope="col">Cible</th><th scope="col">Début</th><th scope="col">Fin</th><th scope="col">Statut</th><th scope="col">Actions</th></tr></thead><tbody>
            <?php foreach ($rows as $row): $statusClass=$statusClasses[$row['calculated_status']]??'is-unconfirmed'; ?>
                <tr><td data-label="Campagne"><strong><?= $escape($row['nom']) ?></strong></td><td data-label="Réduction"><?= $escape(\App\Services\PromotionService::displayPercentage((string)$row['pourcentage'])) ?> %</td><td data-label="Cible"><?= $escape($row['target_summary']) ?></td><td data-label="Début"><?= $escape($row['start_label']) ?></td><td data-label="Fin"><?= $escape($row['end_label']) ?></td><td data-label="Statut"><span class="admin-promotions__status <?= $statusClass ?>"><?= $escape($row['status_label']) ?></span></td><td data-label="Actions"><div class="admin-promotions__row-actions">
                    <?php if ($row['can_edit']): ?><a class="btn btn-secondary" href="/admin/promotions?id=<?= (int)$row['id_promotion'] ?>">Modifier</a><?php else: ?><a class="btn btn-secondary" href="/admin/promotions?id=<?= (int)$row['id_promotion'] ?>">Consulter</a><?php endif; ?>
                    <?php if ($row['can_deactivate']): ?><a class="btn btn-danger admin-promotions__danger" href="/admin/promotions/desactiver?id=<?= (int)$row['id_promotion'] ?>">Désactiver</a><?php elseif ($row['can_reactivate']): ?><form method="post" action="/admin/promotions/reactiver"><input type="hidden" name="_token" value="<?= $escape($csrfToken) ?>"><input type="hidden" name="id_promotion" value="<?= (int)$row['id_promotion'] ?>"><button class="btn btn-secondary" type="submit">Réactiver</button></form><?php endif; ?>
                </div></td></tr>
            <?php endforeach; ?></tbody></table></div>
            <?php if ($pages > 1): ?><nav class="admin-promotions__pagination" aria-label="Pagination des promotions"><?php if ($page>1): ?><a class="btn btn-secondary" href="<?= $escape($paginationUrl.'&page='.($page-1)) ?>">Précédent</a><?php endif; ?><span>Page <?= (int)$page ?> sur <?= (int)$pages ?></span><?php if ($page<$pages): ?><a class="btn btn-secondary" href="<?= $escape($paginationUrl.'&page='.($page+1)) ?>">Suivant</a><?php endif; ?></nav><?php endif; ?>
        <?php endif; ?>
    </section>
</section>
