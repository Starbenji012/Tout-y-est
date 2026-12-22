<?php
$escape = static fn(mixed $value): string => htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$editing = is_array($category ?? null);
$name = is_string($old['nom'] ?? null) ? $old['nom'] : (string)($category['nom'] ?? '');
$description = is_string($old['description'] ?? null) ? $old['description'] : (string)($category['description'] ?? '');
?>
<section class="admin-categories container" aria-labelledby="categories-title">
    <header class="admin-categories__header"><div><p class="admin-categories__eyebrow">Catalogue</p><h1 id="categories-title">Catégories</h1><p>Organisez les produits affichés dans la boutique.</p></div></header>
    <?php if (is_string($categoryFlash ?? null)): ?><p class="admin-categories__notice admin-categories__notice--success" role="status"><?= $escape($categoryFlash) ?></p><?php endif; ?>
    <?php if (is_string($categoryError ?? null)): ?><p class="admin-categories__notice admin-categories__notice--error" role="alert"><?= $escape($categoryError) ?></p><?php endif; ?>

    <section class="admin-categories__editor" aria-labelledby="category-form-title">
        <h2 id="category-form-title"><?= $editing ? 'Modifier une catégorie' : 'Ajouter une catégorie' ?></h2>
        <form method="post" action="/admin/categories/enregistrer" class="admin-categories__form">
            <input type="hidden" name="_token" value="<?= $escape($csrfToken) ?>">
            <?php if ($editing): ?><input type="hidden" name="id_categorie" value="<?= (int)$category['id_categorie'] ?>"><?php endif; ?>
            <label for="category-name">Nom</label>
            <input id="category-name" name="nom" maxlength="100" required value="<?= $escape($name) ?>"<?= isset($fieldErrors['nom'])?' aria-invalid="true" aria-describedby="category-name-error"':'' ?>>
            <?php if (isset($fieldErrors['nom'])): ?><span id="category-name-error" class="admin-categories__field-error"><?= $escape($fieldErrors['nom']) ?></span><?php endif; ?>
            <label for="category-description">Description <span>(facultatif)</span></label>
            <textarea id="category-description" name="description" rows="3" maxlength="5000"<?= isset($fieldErrors['description'])?' aria-invalid="true" aria-describedby="category-description-error"':'' ?>><?= $escape($description) ?></textarea>
            <?php if (isset($fieldErrors['description'])): ?><span id="category-description-error" class="admin-categories__field-error"><?= $escape($fieldErrors['description']) ?></span><?php endif; ?>
            <?php if ($editing): ?><p class="admin-categories__slug">Lien conservé : <code><?= $escape($category['slug']) ?></code></p><?php else: ?><p class="admin-categories__hint">Le lien de la catégorie sera créé automatiquement à partir de son nom.</p><?php endif; ?>
            <div class="admin-categories__actions"><button class="btn btn-primary" type="submit"><?= $editing ? 'Enregistrer les changements' : 'Créer la catégorie' ?></button><?php if ($editing): ?><a class="btn btn-secondary" href="/admin/categories">Annuler</a><?php endif; ?></div>
        </form>
    </section>

    <section class="admin-categories__list" aria-labelledby="category-list-title">
        <div class="admin-categories__list-heading"><h2 id="category-list-title">Catégories enregistrées</h2><form method="get" action="/admin/categories" role="search"><label class="visually-hidden" for="category-search">Rechercher une catégorie</label><input id="category-search" name="q" type="search" maxlength="100" value="<?= $escape($query) ?>" placeholder="Nom ou lien"><button class="btn btn-secondary" type="submit">Rechercher</button><?php if ($query !== ''): ?><a class="btn btn-ghost" href="/admin/categories">Effacer</a><?php endif; ?></form></div>
        <?php if ($categories === []): ?><p class="admin-categories__empty">Aucune catégorie<?= $query !== ''?' ne correspond à cette recherche':'' ?>.</p><?php else: ?>
            <div class="admin-categories__table-wrap"><table><thead><tr><th scope="col">Catégorie</th><th scope="col">Statut</th><th scope="col">Produits associés</th><th scope="col">Actions</th></tr></thead><tbody>
            <?php foreach ($categories as $item): $active = in_array(strtolower((string)$item['statut']),['actif','active'],true); ?>
                <tr><td data-label="Catégorie"><strong><?= $escape($item['nom']) ?></strong><small><?= $escape($item['slug']) ?></small></td><td data-label="Statut"><span class="admin-categories__status<?= $active?' is-active':' is-inactive' ?>"><?= $active?'Active':'Inactive' ?></span></td><td data-label="Produits associés"><?= (int)$item['product_count'] ?></td><td data-label="Actions"><div class="admin-categories__row-actions"><a class="btn btn-secondary" href="/admin/categories?id=<?= (int)$item['id_categorie'] ?>">Modifier</a><?php if ($active): ?><a class="btn btn-danger admin-categories__danger-link" href="/admin/categories/desactiver?id=<?= (int)$item['id_categorie'] ?>">Désactiver</a><?php else: ?><form method="post" action="/admin/categories/statut"><input type="hidden" name="_token" value="<?= $escape($csrfToken) ?>"><input type="hidden" name="id_categorie" value="<?= (int)$item['id_categorie'] ?>"><input type="hidden" name="statut" value="actif"><button class="btn btn-secondary" type="submit">Réactiver</button></form><?php endif; ?></div></td></tr>
            <?php endforeach; ?></tbody></table></div>
        <?php endif; ?>
    </section>
</section>
