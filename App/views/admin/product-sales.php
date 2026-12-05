<?php
$commercialDraft=$commercialDraft??[];
$editingVariant=(int)($commercialDraft['id']??0);
$editVariant=null;
foreach($variants as $candidate)if((int)$candidate['id_variante']===$editingVariant)$editVariant=$candidate;
?>
<section class="admin-product-sales" aria-labelledby="product-variants-title">
    <?php if(count($variants)<=1): ?><h2 id="product-variants-title">Informations de vente</h2><?php endif; ?>
    <?php if ($variants===[]): ?>
        <p>Aucune information de vente enregistrée.</p>
    <?php elseif (count($variants)===1): $variant=$variants[0]; ?>
        <dl class="admin-product-sales__details">
            <div><dt>Référence (SKU)</dt><dd><?= $escape($variant['sku']) ?></dd></div>
            <div><dt>Prix</dt><dd><?= $escape($variant['priceLabel']) ?></dd></div>
            <div><dt>Stock disponible</dt><dd><?= (int)$variant['stock'] ?> unité<?= (int)$variant['stock']===1?'':'s' ?></dd></div>
            <div><dt>Statut</dt><dd><?= $escape($variant['statusLabel']) ?></dd></div>
        </dl>
        <a class="btn btn-secondary" href="/admin/produit?id=<?= (int)$product['id_produit'] ?>&amp;variante=<?= (int)$variant['id_variante'] ?>#product-variant-editor">Modifier</a>
        <?php if($editVariant!==null): require __DIR__.'/product-variant-editor.php'; endif; ?>
    <?php else: ?>
        <details class="ui-disclosure admin-product-disclosure" id="product-sales-details" data-sales-disclosure data-product-disclosure<?= $editVariant!==null?' open':'' ?><?= !empty($commercialDraft['errors'])||isset($commercialDraft['message'])?' data-disclosure-errors':'' ?>>
            <summary class="admin-product-disclosure__heading" role="button" aria-controls="product-sales-variants"><h2 id="product-variants-title">Informations de vente</h2><span class="btn btn-secondary"><span class="ui-disclosure__more">Voir plus</span><span class="ui-disclosure__less">Voir moins</span></span>
            <div class="admin-product-sales__overview">
        <dl class="admin-product-sales__summary">
            <div><dt>Nombre de variantes</dt><dd><?= (int)$salesSummary['count'] ?></dd></div>
            <div><dt>Stock total des variantes actives</dt><dd><?= (int)$salesSummary['stock'] ?> unité<?= (int)$salesSummary['stock']===1?'':'s' ?></dd></div>
            <div><dt>Prix des variantes actives</dt><dd><?= $escape($salesSummary['priceLabel']) ?></dd></div>
        </dl>
            <p class="admin-product-sales__preview"><strong><?= $escape($variants[0]['description_variante']?:'Version simple') ?></strong> · <?= $escape($variants[0]['sku']) ?> · <?= $escape($variants[0]['priceLabel']) ?> · <?= (int)$variants[0]['stock'] ?> en stock · <?= $escape($variants[0]['statusLabel']) ?><br>+ <?= count($variants)-1 ?> autre<?= count($variants)>2?'s':'' ?> version<?= count($variants)>2?'s':'' ?></p>
            </div></summary>
            <div class="admin-product-sales__variants ui-table-region" id="product-sales-variants" tabindex="0" role="region" aria-label="Détails des variantes enregistrées">
                <table class="ui-table ui-table--stacked">
                    <caption>Versions enregistrées</caption>
                    <thead><tr><th scope="col">Version</th><th scope="col">Référence SKU</th><th scope="col">Prix</th><th scope="col">Stock disponible</th><th scope="col">Statut</th><th scope="col">Action</th></tr></thead>
                    <tbody><?php foreach ($variants as $variant): ?>
                        <tr>
                            <td data-label="Version"><?= $escape(trim((string)($variant['description_variante']??''))!==''?$variant['description_variante']:'Version simple') ?></td>
                            <td data-label="Référence SKU"><?= $escape($variant['sku']) ?></td>
                            <td data-label="Prix"><?= $escape($variant['priceLabel']) ?></td>
                            <td data-label="Stock disponible"><?= (int)$variant['stock'] ?></td>
                            <td data-label="Statut"><?= $escape($variant['statusLabel']) ?></td>
                            <td data-label="Action"><a class="btn btn-secondary" href="/admin/produit?id=<?= (int)$product['id_produit'] ?>&amp;variante=<?= (int)$variant['id_variante'] ?>#product-variant-editor" aria-label="Modifier <?= $escape($variant['description_variante']?:$variant['sku']) ?>">Modifier</a></td>
                        </tr>
                        <?php if((int)$variant['id_variante']===$editingVariant): ?><tr class="admin-product-sales__editor-row"><td colspan="6"><?php require __DIR__.'/product-variant-editor.php'; ?></td></tr><?php endif; ?>
                    <?php endforeach; ?></tbody>
                </table>
            </div>
        </details>
    <?php endif; ?>
</section>
