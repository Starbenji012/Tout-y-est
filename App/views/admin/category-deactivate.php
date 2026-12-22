<?php $escape = static fn(mixed $value): string => htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); $count=(int)($visibleProductCount??0); ?>
<section class="admin-categories container" aria-labelledby="deactivate-title">
    <a class="btn btn-ghost" href="/admin/categories">← Retour aux catégories</a>
    <div class="admin-categories__confirm">
        <h1 class="admin-categories__confirm-title" id="deactivate-title">Désactiver « <?= $escape($category['nom']) ?> » ?</h1>
        <div class="admin-categories__warning" role="note">
            <strong>À savoir</strong>
            <p><?= $count ?> produit<?= $count===1?'':'s' ?> associé<?= $count===1?'':'s' ?> <?= $count===1?'sera':'seront' ?> masqué<?= $count===1?'':'s' ?> de la boutique, de la recherche et des filtres. Les produits et leurs historiques seront conservés.</p>
        </div>
        <div class="admin-categories__actions admin-categories__confirm-actions"><form method="post" action="/admin/categories/desactiver"><input type="hidden" name="_token" value="<?= $escape($csrfToken) ?>"><input type="hidden" name="id_categorie" value="<?= (int)$category['id_categorie'] ?>"><button class="btn btn-danger admin-categories__danger-button" type="submit">Confirmer la désactivation</button></form><a class="btn btn-secondary" href="/admin/categories">Annuler</a></div>
    </div>
</section>
