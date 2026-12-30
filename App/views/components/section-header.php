<?php

$sectionHeaderConfig = $sectionHeader ?? [];
$sectionHeaderId = (string) ($sectionHeaderConfig['id'] ?? 'section-title');
$sectionHeaderTitle = (string) ($sectionHeaderConfig['title'] ?? '');
$sectionHeaderDescription = (string) ($sectionHeaderConfig['description'] ?? '');
$sectionHeaderBadge = $sectionHeaderConfig['badge'] ?? null;
$sectionHeaderAction = $sectionHeaderConfig['action'] ?? null;
$sectionHeaderCountdown = is_array($sectionHeaderConfig['countdown'] ?? null) ? $sectionHeaderConfig['countdown'] : null;
$sectionHeaderHeadingLevel = (int) ($sectionHeaderConfig['headingLevel'] ?? 2);
$sectionHeaderHeadingTag = $sectionHeaderHeadingLevel === 1 ? 'h1' : 'h2';
$sectionHeaderCountdownEnd = $sectionHeaderCountdown['end'] ?? null;
$sectionHeaderCountdownNow = $sectionHeaderCountdown['serverNow'] ?? null;
$sectionHeaderCountdownLabel = trim((string) ($sectionHeaderCountdown['label'] ?? 'Fin de campagne'));
$sectionHeaderCountdownName = trim((string) ($sectionHeaderCountdown['campaignName'] ?? $sectionHeaderTitle));
$sectionHeaderHasCountdown = is_string($sectionHeaderCountdownEnd) && $sectionHeaderCountdownEnd !== ''
    && is_string($sectionHeaderCountdownNow) && $sectionHeaderCountdownNow !== '';
?>

<div class="section-header" data-motion="section">
    <div class="section-header__content">
        <?php if (is_array($sectionHeaderBadge)): ?>
            <?php $badge = $sectionHeaderBadge + ['class' => 'section-badge']; ?>
            <?php require __DIR__ . '/badge.php'; ?>
        <?php endif; ?>

        <<?= $sectionHeaderHeadingTag ?> class="section-header__title" id="<?= htmlspecialchars($sectionHeaderId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
            <?= htmlspecialchars($sectionHeaderTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
        </<?= $sectionHeaderHeadingTag ?>>

        <?php if ($sectionHeaderDescription !== ''): ?>
            <p class="section-header__description"><?= htmlspecialchars($sectionHeaderDescription, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>
        <?php endif; ?>
    </div>

    <?php if ($sectionHeaderHasCountdown): ?>
        <div class="section-header__countdown" role="group" aria-label="<?= htmlspecialchars($sectionHeaderCountdownLabel . ' — ' . $sectionHeaderCountdownName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
            <span class="section-header__countdown-label"><?= htmlspecialchars($sectionHeaderCountdownLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
            <div class="section-header__countdown-units" data-promotion-countdown data-promotion-banner-countdown data-promotion-end="<?= htmlspecialchars($sectionHeaderCountdownEnd, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" data-promotion-server-now="<?= htmlspecialchars($sectionHeaderCountdownNow, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" aria-hidden="true">
                <span class="section-header__countdown-unit"><strong data-promotion-days>—</strong><small>j</small></span>
                <span class="section-header__countdown-unit"><strong data-promotion-hours>—</strong><small>h</small></span>
                <span class="section-header__countdown-unit"><strong data-promotion-minutes>—</strong><small>min</small></span>
                <span class="section-header__countdown-unit"><strong data-promotion-seconds>—</strong><small>s</small></span>
            </div>
        </div>
    <?php endif; ?>

    <?php if (is_array($sectionHeaderAction)): ?>
        <div class="section-header__action">
            <?php $button = $sectionHeaderAction; ?>
            <?php require __DIR__ . '/button.php'; ?>
        </div>
    <?php endif; ?>
</div>

<?php unset($sectionHeader, $sectionHeaderConfig, $sectionHeaderId, $sectionHeaderTitle, $sectionHeaderDescription, $sectionHeaderBadge, $sectionHeaderAction, $sectionHeaderCountdown, $sectionHeaderHeadingLevel, $sectionHeaderHeadingTag, $sectionHeaderCountdownEnd, $sectionHeaderCountdownNow, $sectionHeaderCountdownLabel, $sectionHeaderCountdownName, $sectionHeaderHasCountdown); ?>
