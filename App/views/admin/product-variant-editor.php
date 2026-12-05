<?php
$commercialOld=$commercialDraft['old']??[];
$commercialErrors=$commercialDraft['errors']??[];
$editValue=static fn(string $key,string $default=''):string=>is_string($commercialOld[$key]??null)?$commercialOld[$key]:$default;
$commercialConflict=(bool)($commercialDraft['conflict']??false);
$status=in_array($editVariant['statut'],['actif','active'],true)?'actif':'inactif';
$commercialError=static function(string $key)use($commercialErrors,$escape):string {
    return isset($commercialErrors[$key])?'<small class="admin-product-form__error" id="commercial-error-'.$escape($key).'" role="alert">'.$escape($commercialErrors[$key]).'</small>':'';
};
$commercialAttributes=static fn(string $key):string=>isset($commercialErrors[$key])?' aria-invalid="true" aria-describedby="commercial-error-'.$key.'"':'';
?>
<section class="admin-product-commercial" id="product-variant-editor" aria-labelledby="commercial-title">
    <h3 id="commercial-title">Modifier cette version</h3>
    <p><strong><?= $escape($editVariant['description_variante']?:'Version simple') ?></strong> · Référence : <?= $escape($editVariant['sku']) ?></p>
    <?php if(isset($commercialDraft['message'])): ?><div class="ui-message ui-message--error" role="alert"><?= $escape($commercialDraft['message']) ?></div><?php endif; ?>
    <?php if($commercialConflict): ?><p><a class="btn btn-secondary" href="/admin/produit?id=<?= (int)$product['id_produit'] ?>&amp;variante=<?= (int)$editVariant['id_variante'] ?>#product-variant-editor">Recharger les valeurs actuelles</a></p><?php endif; ?>
    <form method="post" action="/admin/produits/variante" data-commercial-form>
        <input type="hidden" name="_token" value="<?= $escape($csrfToken) ?>">
        <input type="hidden" name="id_produit" value="<?= (int)$product['id_produit'] ?>">
        <input type="hidden" name="id_variante" value="<?= (int)$editVariant['id_variante'] ?>">
        <input type="hidden" name="variant_request" value="<?= $escape($editValue('variant_request',bin2hex(random_bytes(16)))) ?>">
        <?php foreach(['expected_price'=>(string)$editVariant['prix_reference'],'expected_currency'=>(string)($editVariant['devise_reference']??''),'expected_stock'=>(string)$editVariant['stock'],'expected_status'=>(string)$editVariant['statut']] as $key=>$original): ?>
        <input type="hidden" name="<?= $key ?>" value="<?= $escape($editValue($key,$original)) ?>">
        <?php endforeach; ?>
        <div class="admin-product-commercial__fields">
            <label>Prix<input name="prix" value="<?= $escape($editValue('prix',(string)$editVariant['prix_reference'])) ?>" inputmode="decimal" required<?= $commercialAttributes('prix') ?>><?= $commercialError('prix') ?></label>
            <label><span id="commercial-currency-label" data-select-label>Devise</span><select id="commercial-currency" name="devise" data-select-control required<?= $commercialAttributes('devise') ?>><option value="">Choisir</option><?php foreach(['USD','CDF'] as $currency): ?><option<?= $editValue('devise',(string)($editVariant['devise_reference']??''))===$currency?' selected':'' ?>><?= $currency ?></option><?php endforeach; ?></select><?= $commercialError('devise') ?></label>
            <label>Stock disponible<input name="stock" type="number" value="<?= $escape($editValue('stock',(string)$editVariant['stock'])) ?>" min="0" max="4294967295" step="1" required<?= $commercialAttributes('stock') ?>><?= $commercialError('stock') ?></label>
            <label><span id="commercial-status-label" data-select-label>Statut</span><select id="commercial-status" name="statut" data-select-control required<?= $commercialAttributes('statut') ?>><?php foreach(['actif'=>'Actif','inactif'=>'Inactif'] as $key=>$label): ?><option value="<?= $key ?>"<?= $editValue('statut',$status)===$key?' selected':'' ?>><?= $label ?></option><?php endforeach; ?></select><?= $commercialError('statut') ?></label>
        </div>
        <p>Les prix en francs sont convertis au taux de la boutique et conservés en dollars. Le stock disponible exclut déjà les unités engagées dans les commandes.</p>
        <div class="admin-product-commercial__actions"><button class="btn btn-primary" type="submit"<?= $commercialConflict?' disabled':'' ?>>Enregistrer</button><a class="btn btn-secondary" href="/admin/produit?id=<?= (int)$product['id_produit'] ?>#product-sales-details">Annuler</a></div>
        <p data-commercial-pending role="status" hidden>Enregistrement en cours…</p>
    </form>
</section>
