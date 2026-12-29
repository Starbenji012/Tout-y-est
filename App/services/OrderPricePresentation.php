<?php
declare(strict_types=1);

namespace App\Services;

/** Builds order price displays strictly from historical order-item and order snapshots. */
final class OrderPricePresentation
{
    public function __construct(private readonly MoneyService $money) {}

    public function line(array $line, string $currency): array
    {
        $appliedMinor = $this->money->minor((string) $line['prix_unitaire_applique']);
        $quantity = max(0, (int) ($line['quantite'] ?? 0));
        $discountSnapshot = $line['remise_unitaire_appliquee'] ?? null;
        $discountMinor = $discountSnapshot === null ? null : $this->money->minor((string) $discountSnapshot);
        $percentage = $line['pourcentage_promotion_snapshot'] ?? null;
        if (is_string($percentage)) {
            try { $percentage = PromotionService::displayPercentage(PromotionService::normalizePercentage($percentage)); }
            catch (\InvalidArgumentException) { $percentage = null; }
        } else { $percentage = null; }
        $savings = $discountMinor === null ? null : $discountMinor * $quantity;
        $discounted = $discountMinor !== null && $discountMinor > 0;

        return [
            'appliedUnit' => $this->format($appliedMinor, $currency),
            'lineTotal' => $this->format($this->money->minor((string) ($line['total_ligne'] ?? '0')), $currency),
            'originalUnit' => $discounted ? $this->format($appliedMinor + $discountMinor, $currency) : null,
            'savings' => $savings === null ? null : $this->format($savings, $currency),
            'promotionPercentage' => $discounted ? $percentage : null,
            'discounted' => $discounted,
            'discountSnapshotKnown' => $discountMinor !== null,
        ];
    }

    /** No catalogue reads: subtotal and line discount snapshots are the only inputs. */
    public function totals(array $order, array $lines, string $currency): array
    {
        $subtotalMinor = $this->money->minor((string) $order['sous_total']);
        $shippingMinor = $this->money->minor((string) $order['frais_livraison']);
        $totalMinor = $this->money->minor((string) $order['total']);
        $complete = true;
        $savingsMinor = 0;
        $lineTotalsMinor = 0;
        foreach ($lines as $line) {
            $lineTotalsMinor += $this->money->minor((string) $line['total_ligne']);
            if (($line['remise_unitaire_appliquee'] ?? null) === null) {
                $complete = false;
                continue;
            }
            $savingsMinor += $this->money->minor((string) $line['remise_unitaire_appliquee']) * max(0, (int) ($line['quantite'] ?? 0));
        }
        $complete = $complete && $lineTotalsMinor === $subtotalMinor;
        return [
            'hasDiscountBreakdown' => $complete,
            'breakdownUnavailable' => !$complete,
            'hasPromotionSavings' => $complete && $savingsMinor > 0,
            'subtotalBeforePromotion' => $complete ? $this->format($subtotalMinor + $savingsMinor, $currency) : null,
            'promotionSavings' => $complete ? $this->format($savingsMinor, $currency) : null,
            'subtotalAfterPromotion' => $this->format($subtotalMinor, $currency),
            'shipping' => $this->format($shippingMinor, $currency),
            'total' => $this->format($totalMinor, $currency),
        ];
    }

    private function format(int $minor, string $currency): string
    {
        if (in_array($currency, [MoneyService::REFERENCE, MoneyService::ALTERNATIVE], true)) return $this->money->format($minor, $currency);
        return $this->money->decimal($minor) . ' — devise non renseignée';
    }
}
