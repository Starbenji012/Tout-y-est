<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/App/services/ProductService.php';

$service = new App\Services\ProductService();
$serverNow = '2026-12-29T16:00:00Z';
$countdown = $service->nextPromotionCountdown([
    ['discount' => '12.50', 'promotionEndsAtIso' => '2026-12-29T19:00:00Z', 'promotionServerNowIso' => $serverNow],
    ['discount' => '20.00', 'promotionEndsAtIso' => '2026-12-29T18:00:00Z', 'promotionServerNowIso' => $serverNow],
    ['discount' => null, 'promotionEndsAtIso' => '2026-12-29T17:00:00Z', 'promotionServerNowIso' => $serverNow],
    ['discount' => '10.00', 'promotionEndsAtIso' => '2026-12-29T15:59:59Z', 'promotionServerNowIso' => $serverNow],
    ['discount' => '5.00', 'promotionEndsAtIso' => 'not-a-date', 'promotionServerNowIso' => $serverNow],
]);

if ($countdown !== ['end' => '2026-12-29T18:00:00Z', 'serverNow' => $serverNow]) {
    throw new RuntimeException('La prochaine échéance doit être la plus proche parmi les campagnes actives et futures.');
}
if ($service->nextPromotionCountdown([['discount' => null, 'promotionEndsAtIso' => '2026-12-29T18:00:00Z', 'promotionServerNowIso' => $serverNow]]) !== null) {
    throw new RuntimeException('Aucun compte à rebours ne doit être produit sans promotion active.');
}

$campaigns = $service->effectivePromotionCampaigns([
    ['id' => 4, 'promotionId' => 12, 'promotionName' => 'Offre A', 'promotionRate' => '12.50', 'discount' => '12.50', 'promotionEndsAtIso' => '2026-12-29T20:00:00Z', 'promotionServerNowIso' => $serverNow],
    ['id' => 5, 'promotionId' => 12, 'promotionName' => 'Offre A', 'promotionRate' => '12.50', 'discount' => '12.50', 'promotionEndsAtIso' => '2026-12-29T20:00:00Z', 'promotionServerNowIso' => $serverNow],
    ['id' => 6, 'promotionId' => 10, 'promotionName' => 'Offre B', 'promotionRate' => '20.00', 'discount' => '20.00', 'promotionEndsAtIso' => '2026-12-29T18:30:00Z', 'promotionServerNowIso' => $serverNow],
    ['id' => 7, 'promotionId' => 99, 'promotionName' => 'Expirée', 'promotionRate' => '5.00', 'discount' => '5.00', 'promotionEndsAtIso' => '2026-12-29T15:59:59Z', 'promotionServerNowIso' => $serverNow],
    ['id' => 8, 'promotionId' => null, 'discount' => '10.00', 'promotionEndsAtIso' => '2026-12-29T19:00:00Z', 'promotionServerNowIso' => $serverNow],
]);
if (count($campaigns) !== 2 || $campaigns[0]['id'] !== 10 || $campaigns[0]['productCount'] !== 1
    || $campaigns[1]['id'] !== 12 || $campaigns[1]['productCount'] !== 2
    || $campaigns[1]['percentage'] !== '12.50' || $campaigns[1]['promotionEndsAtIso'] !== '2026-12-29T20:00:00Z') {
    throw new RuntimeException('Le résumé ne conserve que les campagnes actives retenues et regroupe leurs produits.');
}
if (array_column($campaigns[0]['products'], 'id') !== [6] || array_column($campaigns[1]['products'], 'id') !== [4, 5]) {
    throw new RuntimeException('Chaque section doit contenir uniquement les produits dont cette campagne détermine réellement le prix.');
}
if ($service->effectivePromotionCampaigns([['promotionId' => 12, 'discount' => '0', 'promotionEndsAtIso' => '2026-12-29T20:00:00Z', 'promotionServerNowIso' => $serverNow]]) !== []) {
    throw new RuntimeException('Aucun résumé commercial sans réduction actuellement appliquée.');
}

echo "PROMOTION_COUNTDOWN_OK\n";
