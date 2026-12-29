<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\{Cart, CatalogVisibility};

/** Transforme les articles mémorisés côté client en un panier fiable. */
final class CartService
{
    private readonly MoneyService $money;
    /** Reçoit les dépendances du panier invité et du panier connecté. */
    public function __construct(
        private readonly ProductService $productService,
        private readonly ?Cart $connectedCart = null,
        ?MoneyService $money = null,
    )
    {
        $this->money = $money ?? new MoneyService();
    }

    /** Reconstruit le panier connecté depuis les lignes persistées et le catalogue courant. */
    public function buildConnectedCart(int $userId): array
    {
        if ($this->connectedCart === null || $userId < 1) {
            return $this->emptyCart();
        }

        $cartId = $this->connectedCart->findOrCreateForUser($userId);
        $requestedItems = [];

        foreach ($this->connectedCart->lines($cartId) as $line) {
            $variantId = (int) ($line['variant_id'] ?? 0);
            $quantity = min(99, max(1, (int) ($line['quantity'] ?? 0)));

            if ($variantId > 0 && $quantity > 0) {
                $requestedItems[$variantId] = $quantity;
            }
        }

        return $this->buildFromRequestedItems($requestedItems);
    }

    /** Fusionne une seule fois le panier invité avec le panier persistant. */
    public function mergeGuestCart(int $userId, string $serializedItems): bool
    {
        if ($this->connectedCart === null || $userId < 1) {
            return false;
        }

        $cartId = $this->connectedCart->findOrCreateForUser($userId);
        if ($cartId < 1) {
            return false;
        }

        $guestItems = $this->normalizeItems($serializedItems);
        $connectedItems = [];
        foreach ($this->connectedCart->lines($cartId) as $line) {
            $variantId = (int) ($line['variant_id'] ?? 0);
            $quantity = min(99, max(1, (int) ($line['quantity'] ?? 0)));
            if ($variantId > 0 && $quantity > 0) {
                $connectedItems[$variantId] = $quantity;
            }
        }

        $combinedItems = $connectedItems;
        foreach ($guestItems as $variantId => $quantity) {
            $combinedItems[$variantId] = min(99, ($combinedItems[$variantId] ?? 0) + $quantity);
        }

        $products = $this->productService->findCartProductsByVariantIds(array_keys($combinedItems));
        $validQuantities = [];
        foreach ($products as $product) {
            $variantId = (int) ($product['variantId'] ?? 0);
            if ($variantId < 1 || !isset($combinedItems[$variantId])) {
                continue;
            }
            $validQuantities[$variantId] = $combinedItems[$variantId];
        }

        $this->connectedCart->mergeLines($cartId, $validQuantities);

        return true;
    }

    /** Applique une mutation validée au panier connecté puis laisse le service le reconstruire. */
    public function mutateConnectedCart(int $userId, string $action, int $variantId = 0, int $quantity = 1): bool
    {
        if ($this->connectedCart === null || $userId < 1 || !in_array($action, ['add', 'set', 'remove', 'clear'], true)) {
            return false;
        }

        $cartId = $this->connectedCart->findOrCreateForUser($userId);
        if ($cartId < 1) {
            return false;
        }

        if ($action === 'clear') {
            $this->connectedCart->clearLines($cartId);
            return true;
        }

        if ($variantId < 1) {
            return false;
        }

        if ($action === 'remove') {
            $this->connectedCart->removeLine($cartId, $variantId);
            return true;
        }

        $product = $this->productService->findProductsByVariantIds([$variantId])[0] ?? null;
        $stock = max(0, (int) ($product['stock'] ?? 0));
        if (!is_array($product) || $stock < 1) {
            return false;
        }

        $quantity = min(99, max(1, $quantity));
        return $this->connectedCart->saveLine(
            $cartId,
            $variantId,
            $quantity,
            $stock,
            $action === 'add',
        ) > 0;
    }

    /** Reconstruit le panier à partir des données sérialisées du navigateur. */
    public function buildCart(string $serializedItems): array
    {
        $requestedItems = $this->normalizeItems($serializedItems);
        return $this->buildFromRequestedItems($requestedItems);
    }

    /** Recalcule prix, promotions, stock et totaux depuis les variantes actuelles. */
    public function buildFromRequestedItems(array $requestedItems): array
    {
        $products = $this->productService->findCartProductsByVariantIds(array_keys($requestedItems));
        $items = [];
        $subtotal = 0;
        $subtotalBeforePromotion = 0;
        $promotionSavings = 0;
        $promotionRates = [];
        $knownCurrency = true;
        $count = 0;

        foreach ($products as $product) {
            $variantId = (int) ($product['variantId'] ?? $product['id']);
            if (!isset($requestedItems[$variantId])) {
                continue;
            }
            $stock = max(0, (int) ($product['stock'] ?? 0));
            $quantity = $requestedItems[$variantId];
            $hasDatabaseStatus = isset($product['variantStatus']);
            $currencyValid = !$hasDatabaseStatus || ($product['currencyReference'] ?? null) === MoneyService::REFERENCE;
            $variantEligible = CatalogVisibility::isActive((string) ($product['productStatus'] ?? 'actif'))
                && CatalogVisibility::isActive((string) ($product['categoryStatus'] ?? 'actif'))
                && CatalogVisibility::isActive((string) ($product['variantStatus'] ?? 'actif'))
                && ($product['variantCombinationValid'] ?? true);
            $available = $variantEligible && $currencyValid && $stock > 0 && $quantity <= $stock;
            $canAdjust = $variantEligible && $currencyValid && $stock > 0;
            $unitPrice = (int) $product['priceMinor'];
            $originalUnitPrice = (int) ($product['originalPriceMinor'] ?? $unitPrice);
            $unitSavings = max(0, $originalUnitPrice - $unitPrice);
            $knownCurrency = $knownCurrency && ($product['currencyReference'] ?? null) === MoneyService::REFERENCE;
            $availability = $this->availability($stock, $available, $variantEligible, $currencyValid);
            $subtotal += $available ? $unitPrice * $quantity : 0;
            $subtotalBeforePromotion += $available ? $originalUnitPrice * $quantity : 0;
            $promotionSavings += $available ? $unitSavings * $quantity : 0;
            if ($available && $unitSavings > 0 && !empty($product['discount'])) $promotionRates[(string) $product['discount']] = true;
            $count += $quantity;
            $items[] = [
                'product' => $product,
                'quantity' => $quantity,
                'available' => $available,
                'canAdjust' => $canAdjust,
                'availability' => $availability,
                'unitOriginalPrice' => $knownCurrency ? $this->money->format($originalUnitPrice) : null,
                'unitSavings' => $knownCurrency ? $this->money->format($unitSavings) : null,
                'lineSavings' => $knownCurrency ? $this->money->format($unitSavings * $quantity) : null,
            ];
        }

        return [
            'items' => $items,
            'count' => $count,
            'subtotalMinor' => $knownCurrency ? $subtotal : null,
            'subtotalBeforePromotionMinor' => $knownCurrency ? $subtotalBeforePromotion : null,
            'promotionSavingsMinor' => $knownCurrency ? $promotionSavings : null,
            'subtotalBeforePromotion' => $knownCurrency ? $this->money->format($subtotalBeforePromotion) : null,
            'promotionSavings' => $knownCurrency ? $this->money->format($promotionSavings) : null,
            'promotionRateLabel' => count($promotionRates) === 1 ? ' (' . str_replace('.', ',', (string) array_key_first($promotionRates)) . ' %)' : '',
            'currencyReference' => $knownCurrency ? MoneyService::REFERENCE : null,
            'subtotal' => $knownCurrency ? $this->money->format($subtotal) : 'À déterminer (devise DEV non définie)',
            'total' => $knownCurrency ? $this->money->format($subtotal) : 'À déterminer (devise DEV non définie)',
            'canCheckout' => $items !== [] && array_reduce(
                $items,
                static fn (bool $available, array $item): bool => $available && $item['available'],
                true,
            ),
            'storedItems' => array_map(
                static fn (array $item): array => [
                    'id' => (int) ($item['product']['variantId'] ?? $item['product']['id']),
                    'variantId' => (int) ($item['product']['variantId'] ?? $item['product']['id']),
                    'quantity' => (int) $item['quantity'],
                ],
                $items,
            ),
            'notice' => null,
        ];
    }

    /** Retourne une structure stable lorsque le panier connecté est indisponible. */
    private function emptyCart(): array
    {
        return [
            'items' => [],
            'count' => 0,
            'subtotalMinor' => 0,
            'subtotalBeforePromotionMinor' => 0,
            'promotionSavingsMinor' => 0,
            'currencyReference' => MoneyService::REFERENCE,
            'subtotal' => $this->money->format(0),
            'subtotalBeforePromotion' => $this->money->format(0),
            'promotionSavings' => $this->money->format(0),
            'promotionRateLabel' => '',
            'total' => $this->money->format(0),
            'canCheckout' => false,
            'storedItems' => [],
            'notice' => null,
        ];
    }

    /** Prépare un message de stock précis uniquement lorsqu'il reste cinq articles ou moins. */
    private function availability(int $stock, bool $available, bool $variantEligible, bool $currencyValid): array
    {
        if (!$variantEligible) {
            return ['state' => 'unavailable', 'label' => 'Version indisponible', 'icon' => 'circle-x'];
        }
        if (!$currencyValid) {
            return ['state' => 'unavailable', 'label' => 'Prix indisponible', 'icon' => 'circle-x'];
        }

        if ($stock < 1) {
            return ['state' => 'unavailable', 'label' => 'Rupture de stock', 'icon' => 'circle-x'];
        }

        if (!$available) {
            return $stock <= 5
                ? ['state' => 'limited', 'label' => 'Réduisez à ' . $stock . ' maximum', 'icon' => 'triangle-alert']
                : ['state' => 'limited', 'label' => 'Stock insuffisant pour cette quantité', 'icon' => 'triangle-alert'];
        }

        if ($stock <= 5) {
            return [
                'state' => 'limited',
                'label' => 'Plus que ' . $stock . ' disponible' . ($stock > 1 ? 's' : ''),
                'icon' => 'triangle-alert',
            ];
        }

        return ['state' => 'available', 'label' => 'En stock', 'icon' => 'circle-check'];
    }

    /** Ignore les lignes invalides et normalise identifiants et quantités. */
    private function normalizeItems(string $serializedItems): array
    {
        $items = [];

        foreach (array_slice(explode(',', $serializedItems), 0, 40) as $serializedItem) {
            if (!preg_match('/^(\d+):(\d+)$/', trim($serializedItem), $matches)) {
                continue;
            }

            $productId = (int) $matches[1];
            $quantity = min(99, max(1, (int) $matches[2]));

            if ($productId > 0) {
                $items[$productId] = $quantity;
            }
        }

        return $items;
    }

}
