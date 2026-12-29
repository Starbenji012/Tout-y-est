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

echo "PROMOTION_COUNTDOWN_OK\n";
