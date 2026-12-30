<?php
$errorTitle = is_string($errorTitle ?? null) ? $errorTitle : 'Une erreur est survenue';
$errorMessage = is_string($errorMessage ?? null) ? $errorMessage : 'Réessayez dans quelques instants.';
$errorSecondaryAction = is_array($errorSecondaryAction ?? null) ? $errorSecondaryAction : null;
$escapeErrorText = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?= $escapeErrorText($errorTitle) ?> | Tout y est</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="/assets/css/variables.css">
    <link rel="stylesheet" href="/assets/css/reset.css">
    <link rel="stylesheet" href="/assets/css/errors.css">
</head>
<body class="error-page">
    <a class="error-page__skip-link" href="#error-main">Aller au message</a>
    <main class="error-page__main" id="error-main" aria-labelledby="error-title">
        <a class="error-page__brand" href="/" aria-label="Tout y est, retour à l’accueil">
            <img src="/assets/images/logo/nouveau_logo.jpeg" alt="" width="640" height="640">
        </a>
        <section class="error-page__card" aria-describedby="error-description">
            <span class="error-page__mark" aria-hidden="true">!</span>
            <h1 id="error-title"><?= $escapeErrorText($errorTitle) ?></h1>
            <p id="error-description"><?= $escapeErrorText($errorMessage) ?></p>
            <div class="error-page__actions">
                <a class="error-page__action error-page__action--primary" href="/boutique">Retour à la boutique</a>
                <?php if ($errorSecondaryAction !== null && is_string($errorSecondaryAction['label'] ?? null) && is_string($errorSecondaryAction['href'] ?? null)): ?>
                    <a class="error-page__action error-page__action--secondary" href="<?= $escapeErrorText($errorSecondaryAction['href']) ?>"><?= $escapeErrorText($errorSecondaryAction['label']) ?></a>
                <?php endif; ?>
            </div>
        </section>
    </main>
</body>
</html>
<?php unset($errorTitle, $errorMessage, $errorSecondaryAction, $escapeErrorText); ?>
