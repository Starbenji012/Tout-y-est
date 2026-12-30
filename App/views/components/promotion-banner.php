<?php

$promotionBannerConfig = $promotionBanner ?? [];
$promotionBannerId = (string) ($promotionBannerConfig['id'] ?? 'promotion-banner-title');
$promotionBannerTitle = (string) ($promotionBannerConfig['title'] ?? '');
$promotionBannerText = (string) ($promotionBannerConfig['text'] ?? '');
$promotionBannerAction = $promotionBannerConfig['action'] ?? null;
$promotionBannerCampaigns = is_array($promotionBannerConfig['campaigns'] ?? null) ? $promotionBannerConfig['campaigns'] : [];
$promotionBannerCompact = !empty($promotionBannerConfig['compact']);
$promotionBannerEnd = $promotionBannerConfig['promotionEndIso'] ?? null;
$promotionBannerServerNow = $promotionBannerConfig['promotionServerNowIso'] ?? null;
$promotionBannerHasCountdown = is_string($promotionBannerEnd) && $promotionBannerEnd !== ''
    && is_string($promotionBannerServerNow) && $promotionBannerServerNow !== '';
?>

<aside class="promotion-banner<?= $promotionBannerCampaigns !== [] ? ' promotion-banner--campaigns' : '' ?><?= $promotionBannerCompact ? ' promotion-banner--compact' : '' ?>" aria-labelledby="<?= htmlspecialchars($promotionBannerId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" data-motion="side">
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

    <?php if ($promotionBannerCampaigns !== []): ?>
    <div class="promotion-banner__campaigns" role="list" aria-label="Campagnes promotionnelles en cours">
        <?php foreach ($promotionBannerCampaigns as $promotionCampaign): ?>
            <?php
            if (!is_array($promotionCampaign)) continue;
            $campaignId = (int) ($promotionCampaign['id'] ?? 0);
            $campaignName = trim((string) ($promotionCampaign['name'] ?? ''));
            $campaignName = $campaignName !== '' ? $campaignName : 'Offre en cours';
            $campaignRate = trim((string) ($promotionCampaign['percentage'] ?? ''));
            $campaignEnd = $promotionCampaign['promotionEndsAtIso'] ?? null;
            $campaignNow = $promotionCampaign['promotionServerNowIso'] ?? null;
            $campaignCount = max(0, (int) ($promotionCampaign['productCount'] ?? 0));
            if ($campaignId < 1 || !is_string($campaignEnd) || $campaignEnd === '' || !is_string($campaignNow) || $campaignNow === '' || $campaignRate === '') continue;
            $campaignTitleId = $promotionBannerId . '-campaign-' . $campaignId;
            ?>
            <article class="promotion-banner__campaign" role="listitem" aria-labelledby="<?= htmlspecialchars($campaignTitleId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
                <div class="promotion-banner__campaign-heading">
                    <h4 id="<?= htmlspecialchars($campaignTitleId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"><?= htmlspecialchars($campaignName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></h4>
                    <span class="promotion-banner__rate">−<?= htmlspecialchars(str_replace('.', ',', $campaignRate), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> %</span>
                </div>
                <p class="promotion-banner__campaign-count"><?= $campaignCount ?> produit<?= $campaignCount === 1 ? '' : 's' ?> concerné<?= $campaignCount === 1 ? '' : 's' ?></p>
                <div class="promotion-banner__timer">
                    <p class="promotion-banner__timer-label">Se termine dans</p>
                    <div class="promotion-banner__countdown" data-promotion-countdown data-promotion-banner-countdown data-promotion-end="<?= htmlspecialchars($campaignEnd, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" data-promotion-server-now="<?= htmlspecialchars($campaignNow, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" aria-label="Compte à rebours jusqu'à la fin de <?= htmlspecialchars($campaignName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
                        <span class="promotion-banner__countdown-item"><strong data-promotion-days>—</strong><small>Jours</small></span>
                        <span class="promotion-banner__countdown-item"><strong data-promotion-hours>—</strong><small>Heures</small></span>
                        <span class="promotion-banner__countdown-item"><strong data-promotion-minutes>—</strong><small>Minutes</small></span>
                        <span class="promotion-banner__countdown-item"><strong data-promotion-seconds>—</strong><small>Secondes</small></span>
                    </div>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
    <?php elseif ($promotionBannerHasCountdown): ?>
    <div class="promotion-banner__timer" aria-label="<?= $promotionBannerCompact ? 'Compte à rebours jusqu’à la fin de cette campagne' : 'Compte à rebours jusqu’à la prochaine fin d’offre' ?>">
        <p class="promotion-banner__timer-label"><?= $promotionBannerCompact ? 'Temps restant' : 'Prochaine fin d’offre dans' ?></p>
        <div class="promotion-banner__countdown" data-promotion-countdown data-promotion-banner-countdown data-promotion-end="<?= htmlspecialchars($promotionBannerEnd, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" data-promotion-server-now="<?= htmlspecialchars($promotionBannerServerNow, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" aria-hidden="true">
            <span class="promotion-banner__countdown-item"><strong data-promotion-days>—</strong><small>Jours</small></span>
            <span class="promotion-banner__countdown-item"><strong data-promotion-hours>—</strong><small>Heures</small></span>
            <span class="promotion-banner__countdown-item"><strong data-promotion-minutes>—</strong><small>Minutes</small></span>
            <span class="promotion-banner__countdown-item"><strong data-promotion-seconds>—</strong><small>Secondes</small></span>
        </div>
    </div>
    <?php endif; ?>
</aside>

<?php unset($promotionBanner, $promotionBannerConfig, $promotionBannerId, $promotionBannerTitle, $promotionBannerText, $promotionBannerAction, $promotionBannerEnd, $promotionBannerServerNow, $promotionBannerHasCountdown, $promotionBannerCampaigns, $promotionBannerCompact, $promotionCampaign, $campaignId, $campaignName, $campaignRate, $campaignEnd, $campaignNow, $campaignCount, $campaignTitleId, $button); ?>
