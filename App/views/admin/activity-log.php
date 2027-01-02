<?php
$e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
?>
<section class="container admin-security-page" aria-labelledby="activity-title">
    <header class="admin-page-heading">
        <div>
            <p class="admin-page-heading__eyebrow">Sécurité</p>
            <h1 id="activity-title">Journal d’activité</h1>
            <p>Historique chronologique des actions administratives importantes.</p>
            <p class="admin-security-hint">Les dates sont affichées en heure de Kinshasa (<?= $e($displayTimezone) ?>).</p>
        </div>
    </header>

    <form class="admin-security-filters" method="get" action="/admin/journal-activite" aria-label="Filtres du journal">
        <input type="hidden" name="taille" value="<?= $e($pageSizeKey) ?>">
        <label>Administrateur ou identifiant
            <input name="q" type="search" value="<?= $e($filters['q']) ?>" maxlength="100" placeholder="Nom ou numéro du compte">
        </label>
        <label for="activity-action"><span id="activity-action-label" data-select-label>Action</span>
            <select id="activity-action" name="action" data-select-control>
                <option value="">Toutes les actions</option>
                <?php foreach($actions as $option): ?>
                    <option value="<?= $e($option['value']) ?>"<?= $filters['action']===$option['value']?' selected':'' ?>><?= $e($option['label']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Du (Kinshasa)<input type="date" name="du" value="<?= $e($filters['du']) ?>"></label>
        <label>Au (Kinshasa)<input type="date" name="au" value="<?= $e($filters['au']) ?>"></label>
        <div class="admin-security-filter-actions">
            <button class="btn btn-primary" type="submit">Filtrer</button>
            <a class="btn btn-secondary" href="/admin/journal-activite">Effacer</a>
        </div>
    </form>

    <?php if(($rows??[])===[]): ?>
        <p class="admin-security-card">Aucune activité ne correspond aux filtres.</p>
    <?php else: ?>
        <?php
            $activitySizeUrl=static fn(string $size):string=>'/admin/journal-activite?'.http_build_query($filters+['taille'=>$size,'page'=>'1']);
        ?>
        <div class="admin-activity-toolbar">
            <p class="admin-security-hint"><?= (int)$total ?> événement<?= (int)$total===1?'':'s' ?> · affichage par lots de <?= (int)$pageSize ?></p>
            <details class="admin-activity-menu" data-activity-menu>
                <summary class="btn btn-secondary">Voir plus</summary>
                <div class="admin-activity-menu__options" aria-label="Choisir le nombre d’événements">
                    <a href="<?= $e($activitySizeUrl('15')) ?>"<?= $pageSizeKey==='15'?' aria-current="page"':'' ?>>15 événements</a>
                    <a href="<?= $e($activitySizeUrl('30')) ?>"<?= $pageSizeKey==='30'?' aria-current="page"':'' ?>>30 événements</a>
                    <a href="<?= $e($activitySizeUrl('all')) ?>"<?= $pageSizeKey==='all'?' aria-current="page"':'' ?>>Historique complet, paginé</a>
                </div>
            </details>
        </div>
        <div class="admin-security-table-wrap" data-activity-table>
            <table>
                <thead><tr><th>Date (Kinshasa)</th><th>Auteur</th><th>Action</th><th>Élément</th><th>Résumé</th><th>Résultat</th></tr></thead>
                <tbody id="activity-log-rows" data-activity-rows>
                <?php foreach($rows as $row): ?>
                    <tr data-activity-id="<?= (int)$row['id_activite'] ?>">
                        <td data-label="Date (Kinshasa)"><time datetime="<?= $e($row['date_iso']) ?>"><?= $e($row['date_display']) ?></time></td>
                        <td data-label="Auteur"><?= $e($row['author_label']) ?></td>
                        <td data-label="Action"><?= $e($row['action_label']) ?></td>
                        <td data-label="Élément"><?= $e($row['target_label']) ?><?= $row['id_cible']!==null?' · n°'.(int)$row['id_cible']:'' ?></td>
                        <td data-label="Résumé"><?= $e($row['resume']) ?></td>
                        <td data-label="Résultat"><span class="admin-security-status<?= $row['resultat']==='success'?' is-active':($row['resultat']==='refused'?' is-warning':'') ?>"><?= $row['resultat']==='success'?'Réussi':($row['resultat']==='refused'?'Refusé':'Échoué') ?></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="admin-activity-load-more">
            <button class="btn btn-secondary" type="button" hidden data-activity-more aria-controls="activity-log-rows" data-page="<?= (int)$page ?>" data-pages="<?= (int)$pages ?>">Afficher les suivants</button>
            <p class="admin-security-hint" role="status" aria-live="polite" data-activity-load-status></p>
        </div>
        <?php if($pages>1): ?>
            <nav class="admin-security-pagination" aria-label="Pages du journal" data-activity-pagination>
                <?php if($page>1): ?><a href="/admin/journal-activite?<?= $e(http_build_query($filters+['taille'=>$pageSizeKey,'page'=>(string)($page-1)])) ?>">Page précédente</a><?php endif; ?>
                <span>Page <?= (int)$page ?> sur <?= (int)$pages ?></span>
                <?php if($page<$pages): ?><a href="/admin/journal-activite?<?= $e(http_build_query($filters+['taille'=>$pageSizeKey,'page'=>(string)($page+1)])) ?>">Page suivante</a><?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</section>
