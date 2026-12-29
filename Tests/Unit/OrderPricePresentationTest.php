<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
require_once $root . '/App/services/MoneyService.php';
require_once $root . '/App/services/PromotionService.php';
require_once $root . '/App/services/OrderPricePresentation.php';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$presentation = new App\Services\OrderPricePresentation(new App\Services\MoneyService());
$snapshot = ['prix_unitaire_applique'=>'12.00','remise_unitaire_appliquee'=>'3.00','pourcentage_promotion_snapshot'=>null,'quantite'=>5,'total_ligne'=>'60.00'];
$line = $presentation->line($snapshot, 'USD');
$assert($line['originalUnit'] === '$15.00' && $line['appliedUnit'] === '$12.00' && $line['savings'] === '$15.00', 'Montants historiques dérivés uniquement du snapshot unitaire et de la remise enregistrée');
$assert($line['promotionPercentage'] === null && $line['discounted'] === true, 'Aucun pourcentage historique inventé');
$totals = $presentation->totals(['sous_total'=>'60.00','frais_livraison'=>'5.00','total'=>'65.00'], [$snapshot], 'USD');
$assert($totals['hasPromotionSavings'] && $totals['subtotalBeforePromotion'] === '$75.00' && $totals['promotionSavings'] === '$15.00' && $totals['subtotalAfterPromotion'] === '$60.00' && $totals['total'] === '$65.00', 'Totaux historiques cohérents avec les snapshots de ligne');

$currentSnapshot = $snapshot + ['pourcentage_promotion_snapshot'=>'12.50'];
$currentSnapshot['pourcentage_promotion_snapshot'] = '12.50';
$assert($presentation->line($currentSnapshot, 'USD')['promotionPercentage'] === '12.5', 'Pourcentage décimal stocké affiché sans perte de précision');
$unknown = $snapshot;
$unknown['remise_unitaire_appliquee'] = null;
$unknown['total_ligne'] = '60.00';
$unknownLine = $presentation->line($unknown, 'USD');
$unknownTotals = $presentation->totals(['sous_total'=>'60.00','frais_livraison'=>'5.00','total'=>'65.00'], [$unknown], 'USD');
$assert($unknownLine['originalUnit'] === null && $unknownTotals['breakdownUnavailable'] && $unknownTotals['subtotalBeforePromotion'] === null, 'Les données historiques absentes ne sont pas reconstruites');

echo "ORDER_PRICE_PRESENTATION_OK\n";
