<?php
$promotionProduct = is_array($promotionProduct ?? null) ? $promotionProduct : [];
$promotionEndIso = $promotionProduct['promotionEndsAtIso'] ?? null;
$promotionActive = !empty($promotionProduct['discount']) && is_string($promotionEndIso) && $promotionEndIso !== '';
if ($promotionActive):
    $promotionServerNowIso = (string) ($promotionProduct['promotionServerNowIso'] ?? '');
    $promotionIsSoon = !empty($promotionProduct['promotionEndsSoon']);
?>
<span class="promotion-expiry-note<?= $promotionIsSoon ? ' is-soon' : '' ?>" data-promotion-card-note data-promotion-end="<?= htmlspecialchars($promotionEndIso, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" data-promotion-server-now="<?= htmlspecialchars($promotionServerNowIso, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"<?= $promotionIsSoon ? '' : ' hidden' ?>>Offre bientôt terminée</span>
<?php endif; unset($promotionProduct, $promotionEndIso, $promotionActive, $promotionServerNowIso, $promotionIsSoon); ?>
