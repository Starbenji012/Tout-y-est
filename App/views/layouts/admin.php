<?php $adminUser = \App\Core\Session::get('user'); $adminCurrentPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: ''; $adminRole = is_array($adminUser) ? (string)($adminUser['role'] ?? '') : ''; $adminIsSuper = \App\Services\AdminAccessService::isSuperAdminRole($adminRole); ?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= htmlspecialchars(\App\Middleware\CsrfMiddleware::token(), ENT_QUOTES, 'UTF-8') ?>">
    <title><?= htmlspecialchars($title ?? 'Administration | Tout y est', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet">
    <?php foreach (['variables', 'reset', 'global', 'animations', 'utilities', 'admin'] as $style): ?>
        <link rel="stylesheet" href="/assets/css/<?= $style ?>.css">
    <?php endforeach; ?>
    <?php foreach ($pageStyles ?? [] as $style): ?><link rel="stylesheet" href="<?= htmlspecialchars($style, ENT_QUOTES, 'UTF-8') ?>"><?php endforeach; ?>
</head>
<body class="admin-body admin-shell">
    <a class="admin-skip-link" href="#main-content">Aller au contenu</a>
    <header class="admin-header">
        <div class="admin-header__inner">
            <div class="admin-header__brand">
                <?php require dirname(__DIR__) . '/components/brand.php'; ?>
                <span class="admin-header__label">Administration</span>
            </div>
            <button class="admin-menu-toggle" type="button" hidden data-admin-menu aria-expanded="false" aria-controls="admin-navigation"><i data-lucide="menu" aria-hidden="true"></i><span>Menu</span></button>
            <nav id="admin-navigation" class="admin-header__actions" aria-label="Navigation administration">
                <div class="admin-header__tabs">
                <a href="/admin/commandes"<?= ($adminPage ?? '') === 'orders' ? ' aria-current="page"' : '' ?>><i data-lucide="clipboard-list" aria-hidden="true"></i><span>Commandes</span></a>
                <a href="/admin/produits"<?= ($adminPage ?? '') === 'products' ? ' aria-current="page"' : '' ?>><i data-lucide="package" aria-hidden="true"></i><span>Produits</span></a>
                <a href="/admin/zones-livraison"<?= ($adminPage ?? '') === 'zones' ? ' aria-current="page"' : '' ?>><i data-lucide="map-pin" aria-hidden="true"></i><span>Zones de livraison</span></a>
                <?php if (!defined('APP_DELIVERY_WORKFLOW_MODE') || APP_DELIVERY_WORKFLOW_MODE === 'courier'): ?><a href="/admin/livreurs"<?= ($adminPage ?? '') === 'couriers' ? ' aria-current="page"' : '' ?>><i data-lucide="truck" aria-hidden="true"></i><span>Livreurs</span></a><?php endif; ?>
                  <?php if (($pendingCourierRemittances ?? false) === true): ?><a href="/admin/remises-cash"<?= str_starts_with($adminCurrentPath, '/admin/remises-cash') ? ' aria-current="page"' : '' ?>><i data-lucide="banknote" aria-hidden="true"></i><span>Remises cash</span></a><?php endif; ?>
                <a href="/admin/categories"<?= ($adminPage ?? '') === 'categories' ? ' aria-current="page"' : '' ?>><i data-lucide="tags" aria-hidden="true"></i><span>Catégories</span></a>
                <a href="/admin/promotions"<?= ($adminPage ?? '') === 'promotions' ? ' aria-current="page"' : '' ?>><i data-lucide="badge-percent" aria-hidden="true"></i><span>Promotions</span></a>
                <a href="/admin/reclamations"<?= ($adminPage ?? '') === 'claims' ? ' aria-current="page"' : '' ?>><i data-lucide="message-square-warning" aria-hidden="true"></i><span>Réclamations</span></a>
                <a href="/admin/securite/totp"<?= ($adminPage ?? '') === 'security' ? ' aria-current="page"' : '' ?>><i data-lucide="shield-check" aria-hidden="true"></i><span>Double authentification</span></a>
                <?php if ($adminIsSuper): ?>
                <a href="/admin/administrateurs"<?= ($adminPage ?? '') === 'administrators' ? ' aria-current="page"' : '' ?>><i data-lucide="users-round" aria-hidden="true"></i><span>Administrateurs</span></a>
                <a href="/admin/journal-activite"<?= ($adminPage ?? '') === 'activity' ? ' aria-current="page"' : '' ?>><i data-lucide="scroll-text" aria-hidden="true"></i><span>Journal d’activité</span></a>
                <?php endif; ?>
                </div>
                <div class="admin-header__utilities">
                <a class="admin-header__shop" href="/boutique"><i data-lucide="arrow-up-right" aria-hidden="true"></i><span>Voir la boutique</span></a>
                <a class="admin-header__account" href="/compte" aria-label="Mon compte">
                    <?php $avatarName = is_array($adminUser) ? ($adminUser['name'] ?? '') : ''; $avatarSize = 'compact'; require dirname(__DIR__) . '/components/user-avatar.php'; ?>
                    <span>Mon compte</span>
                </a>
                <span class="admin-role-badge" aria-label="Rôle actuel"><?= $adminIsSuper ? 'Super Admin' : 'Admin' ?></span>
                <form class="admin-header__action-form" method="post" action="/administration/quitter">
                    <input type="hidden" name="_token" value="<?= htmlspecialchars(\App\Middleware\CsrfMiddleware::token(), ENT_QUOTES, 'UTF-8') ?>">
                    <button class="admin-header__utility-button" type="submit"><i data-lucide="panel-left-close" aria-hidden="true"></i><span>Quitter l’administration</span></button>
                </form>
                <form class="admin-header__action-form" method="post" action="/deconnexion">
                    <input type="hidden" name="_token" value="<?= htmlspecialchars(\App\Middleware\CsrfMiddleware::token(), ENT_QUOTES, 'UTF-8') ?>">
                    <button class="admin-header__utility-button" type="submit"><i data-lucide="log-out" aria-hidden="true"></i><span>Se déconnecter</span></button>
                </form>
                </div>
            </nav>
        </div>
    </header>
    <main id="main-content" class="admin-main"><?= $content ?? '' ?></main>
    <script src="https://unpkg.com/lucide@latest"></script>
    <script>window.lucide?.createIcons();</script>
    <script src="/assets/js/admin-navigation.js"></script>
    <?php foreach ($pageScripts ?? [] as $script): ?><script src="<?= htmlspecialchars($script, ENT_QUOTES, 'UTF-8') ?>"></script><?php endforeach; ?>
</body>
</html>

