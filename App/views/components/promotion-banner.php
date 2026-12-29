<?php

$promotionBannerConfig = $promotionBanner ?? [];
$promotionBannerId = (string) ($promotionBannerConfig['id'] ?? 'promotion-banner-title');
$promotionBannerTitle = (string) ($promotionBannerConfig['title'] ?? '');
$promotionBannerText = (string) ($promotionBannerConfig['text'] ?? '');
$promotionBannerAction = $promotionBannerConfig['action'] ?? null;
$promotionBannerEnd = $promotionBannerConfig['promotionEndIso'] ?? null;
$promotionBannerServerNow = $promotionBannerConfig['promotionServerNowIso'] ?? null;
$promotionBannerHasCountdown = is_string($promotionBannerEnd) && $promotionBannerEnd !== ''
    && is_string($promotionBannerServerNow) && $promotionBannerServerNow !== '';
?>

<aside class="promotion-banner" aria-labelledby="<?= htmlspecialchars($promotionBannerId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" data-motion="side">
    <div class="promotion-banner__content">
        <h3 class="promotion-banner__title" id="<?= htmlspecialchars($promotionBannerId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
            <?= htmlspecialchars($promotionBannerTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
        </h3>
        <p class="promotion-banner__text"><?= htmlspecialchars($promotionBannerText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>

        <?php if (is_array($promotionBannerAction)): ?>
            <?php $button = $promotionBannerAction; ?>
            <?php require __DIR__ . '/button.php'; ?>
        <?php endif; ?>
    </div>

    <?php if ($promotionBannerHasCountdown): ?>
    <div class="promotion-banner__timer" aria-label="Compte à rebours jusqu'à la prochaine fin d'offre">
        <p class="promotion-banner__timer-label">Prochaine fin d'offre dans</p>
        <div class="promotion-banner__countdown" data-promotion-countdown data-promotion-banner-countdown data-promotion-end="<?= htmlspecialchars($promotionBannerEnd, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" data-promotion-server-now="<?= htmlspecialchars($promotionBannerServerNow, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" aria-hidden="true">
            <span class="promotion-banner__countdown-item"><strong data-promotion-days>—</strong><small>Jours</small></span>
            <span class="promotion-banner__countdown-item"><strong data-promotion-hours>—</strong><small>Heures</small></span>
            <span class="promotion-banner__countdown-item"><strong data-promotion-minutes>—</strong><small>Minutes</small></span>
            <span class="promotion-banner__countdown-item"><strong data-promotion-seconds>—</strong><small>Secondes</small></span>
        </div>
    </div>
    <?php endif; ?>
</aside>

<?php unset($promotionBanner, $promotionBannerConfig, $promotionBannerId, $promotionBannerTitle, $promotionBannerText, $promotionBannerAction, $promotionBannerEnd, $promotionBannerServerNow, $promotionBannerHasCountdown, $button); ?>
