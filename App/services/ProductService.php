<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\{CatalogVisibility, Product};
use DateTimeImmutable;
use DateTimeZone;

require_once __DIR__ . '/MoneyService.php';

/** Prépare toutes les données produit destinées aux vues et aux API. */
final class ProductService
{
    private ?bool $databaseAvailable = null;
    private readonly MoneyService $money;
    private ?DateTimeImmutable $promotionClock = null;

    /** Reçoit les modèles sans créer de connexion ou de requête dans le service. */
    public function __construct(
        private readonly ?Product $productModel = null,
        ?MoneyService $money = null,
        private readonly bool $demoEnabled = false,
    ) {
        $this->money = $money ?? new MoneyService();
    }

    /** Refuse les URLs et les chemins sortant des deux dossiers produit autorisés. */
    public static function localProductImage(string $path): ?string
    {
        $path = '/' . ltrim(trim($path), '/');
        if (str_contains($path, '..') || preg_match('/[%\\\\?#\x00-\x1f]/', $path)
            || !preg_match('~^/(assets/images/products|uploads/products)/[^:]+\.(?:jpe?g|png|webp|avif|gif)$~iu', $path)) return null;
        $public = dirname(__DIR__, 2) . '/Public';
        $file = realpath($public . $path);
        $folder = str_starts_with($path, '/uploads/') ? '/uploads/products' : '/assets/images/products';
        $root = realpath($public . $folder);
        if ($file === false || $root === false || !is_file($file) || !str_starts_with($file, $root . DIRECTORY_SEPARATOR)) return null;
        return $path;
    }

    /** Galerie normalisée, groupée par produit ; aucune donnée de commande n'est modifiée. */
    public function productImages(array $ids): array
    {
        if ($this->productModel === null) return [];
        $images = [];
        foreach ($this->productModel->imagesForProducts($ids) as $row) {
            $path = self::localProductImage($row['chemin']);
            if ($path !== null) $images[(int) $row['id_produit']][] = $path;
        }
        return $images;
    }

    /** Retourne les produits présentés comme nouveautés sur l'accueil. */
    public function getNewArrivals(): array
    {
        return $this->withBadge(array_slice($this->allProducts(), 0, 8), 'Nouveau', 'new');
    }

    /** Retourne une sélection variée pour la section de recommandations. */
    public function getRecommendations(): array
    {
        $products = $this->usesDatabase()
            ? array_slice($this->allProducts(), 0, 4)
            : $this->select([9, 2, 10, 6]);

        return $this->withBadge($products, 'À découvrir', 'popular');
    }

    /** Retourne les produits bénéficiant actuellement d'une réduction. */
    public function getPromotions(): array
    {
        $products = array_filter(
            $this->allProducts(),
            static fn (array $product): bool => $product['oldPrice'] !== null,
        );

        return $this->withBadge(array_values($products), 'Promotion', 'promotion');
    }

    /** Résume uniquement les campagnes réellement retenues sur les produits affichés. */
    public function effectivePromotionCampaigns(array $products): array
    {
        $campaigns = [];
        $utc = new DateTimeZone('UTC');

        foreach ($products as $product) {
            if (!is_array($product) || empty($product['discount'])) continue;
            $id = (int) ($product['promotionId'] ?? 0);
            $endValue = $product['promotionEndsAtIso'] ?? null;
            $nowValue = $product['promotionServerNowIso'] ?? null;
            if ($id < 1 || !is_string($endValue) || !is_string($nowValue) || $endValue === '' || $nowValue === '') continue;

            try {
                $end = new DateTimeImmutable($endValue, $utc);
                $serverNow = new DateTimeImmutable($nowValue, $utc);
            } catch (\Exception) {
                continue;
            }
            if ($end <= $serverNow) continue;

            if (!isset($campaigns[$id])) {
                $campaigns[$id] = [
                    'id' => $id,
                    'name' => trim((string) ($product['promotionName'] ?? '')),
                    'percentage' => trim((string) ($product['promotionRate'] ?? $product['discount'])),
                    'promotionEndsAtIso' => $end->setTimezone($utc)->format('Y-m-d\\TH:i:s\\Z'),
                    'promotionServerNowIso' => $serverNow->setTimezone($utc)->format('Y-m-d\\TH:i:s\\Z'),
                    'productCount' => 0,
                    'products' => [],
                ];
            }
            $campaigns[$id]['products'][] = $product;
            $campaigns[$id]['productCount'] = count($campaigns[$id]['products']);
        }

        $campaigns = array_values($campaigns);
        usort($campaigns, static fn (array $first, array $second): int =>
            strcmp($first['promotionEndsAtIso'], $second['promotionEndsAtIso']) ?: ($first['id'] <=> $second['id'])
        );

        return $campaigns;
    }

    /** Limite les promotions au nombre nécessaire sur la page d'accueil. */
    public function getPromotionPreview(): array
    {
        return array_slice($this->getPromotions(), 0, 4);
    }

    /** Retourne l'échéance serveur la plus proche parmi les promotions affichées. */
    public function nextPromotionCountdown(array $products): ?array
    {
        $next = null;
        $nextTimestamp = null;
        foreach ($products as $product) {
            if (!is_array($product) || empty($product['discount'])) continue;
            $endValue = $product['promotionEndsAtIso'] ?? null;
            $serverNowValue = $product['promotionServerNowIso'] ?? null;
            if (!is_string($endValue) || !is_string($serverNowValue) || $endValue === '' || $serverNowValue === '') continue;

            try {
                $end = new DateTimeImmutable($endValue, new DateTimeZone('UTC'));
                $serverNow = new DateTimeImmutable($serverNowValue, new DateTimeZone('UTC'));
            } catch (\Exception) {
                continue;
            }
            $endTimestamp = $end->getTimestamp();
            if ($end <= $serverNow || ($nextTimestamp !== null && $endTimestamp >= $nextTimestamp)) continue;
            $next = [
                'end' => $end->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z'),
                'serverNow' => $serverNow->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z'),
            ];
            $nextTimestamp = $endTimestamp;
        }
        return $next;
    }

    /** Retourne un aperçu représentatif de l'ensemble du catalogue. */
    public function getCatalogPreview(): array
    {
        return $this->usesDatabase()
            ? array_slice($this->allProducts(), 0, 8)
            : $this->withCatalogBadges($this->select([6, 2, 5, 8, 1, 7, 4, 9]));
    }

    /** Retourne le catalogue complet dans son ordre par défaut. */
    public function getCatalog(): array
    {
        return $this->searchCatalog([])['products'];
    }

    /** Choisit les produits courts affichés dans le méga menu. */
    public function getNavigationHighlights(?string $categorySlug = null): array
    {
        $categorySlug = trim((string) $categorySlug);
        $groups = [
            ['label' => 'Nouveauté', 'parameters' => ['sort' => 'newest', 'statuses' => ['new']]],
            ['label' => 'Promotion', 'parameters' => ['sort' => 'promotion', 'statuses' => ['promotion']]],
            ['label' => 'Offre limitée', 'parameters' => ['statuses' => ['limited']]],
            ['label' => 'À découvrir', 'parameters' => ['sort' => 'newest']],
        ];
        $highlights = [];
        $selectedProductIds = [];

        foreach ($groups as $group) {
            $parameters = $group['parameters'];

            if ($categorySlug !== '') {
                $parameters['categories'] = [$categorySlug];
            }

            $product = null;

            foreach ($this->catalogProducts($parameters, 4) as $candidate) {
                $candidateId = (int) ($candidate['id'] ?? 0);

                if (!in_array($candidateId, $selectedProductIds, true)) {
                    $product = $candidate;
                    $selectedProductIds[] = $candidateId;
                    break;
                }
            }

            if ($product === null) {
                continue;
            }

            $highlights[] = [
                'label' => $group['label'],
                'name' => (string) $product['name'],
                'image' => (string) $product['image'],
                'alt' => (string) $product['alt'],
                'url' => (string) $product['url'],
            ];
        }

        return $highlights;
    }

    /** Applique recherche, filtres, tri et pagination au catalogue. */
    public function searchCatalog(array $parameters): array
    {
        $filters = $this->normalizeFilters($parameters);
        $page = max(1, (int) ($parameters['page'] ?? 1));
        $perPage = 12;
        $searchNotice = null;

        if ($this->usesDatabase()) {
            $queryFilters = $filters;
            $total = $this->productModel->countCatalog($queryFilters);

            if ($total === 0 && $filters['search'] !== '') {
                $closestProduct = $this->searchSuggestions($filters['search'], 1)[0] ?? null;

                if (is_array($closestProduct)) {
                    $queryFilters['search'] = (string) $closestProduct['name'];
                    $total = $this->productModel->countCatalog($queryFilters);

                    if ($total > 0) {
                        $searchNotice = 'Aucun résultat exact. Voici les produits les plus proches de votre recherche.';
                    } else {
                        $queryFilters = $filters;
                    }
                }
            }

            $totalPages = max(1, (int) ceil($total / $perPage));
            $page = min($page, $totalPages);
            $rows = $this->productModel->findCatalog($queryFilters, $filters['sort'], $perPage, ($page - 1) * $perPage);
            $products = array_map(fn (array $row): array => $this->mapDatabaseProduct($row), $rows);
        } else {
            $filteredProducts = $this->filterDemoProducts($this->withCatalogBadges($this->demoProducts()), $filters);

            if ($filteredProducts === [] && $filters['search'] !== '') {
                $nearbyProducts = $this->rankSuggestions($this->withCatalogBadges($this->demoProducts()), $filters['search']);
                $filtersWithoutSearch = array_replace($filters, ['search' => '']);
                $filteredProducts = $this->filterDemoProducts($nearbyProducts, $filtersWithoutSearch);
                $searchNotice = $filteredProducts !== []
                    ? 'Aucun résultat exact. Voici les produits les plus proches de votre recherche.'
                    : null;
            }

            $total = count($filteredProducts);
            $totalPages = max(1, (int) ceil($total / $perPage));
            $page = min($page, $totalPages);
            $products = array_slice($filteredProducts, ($page - 1) * $perPage, $perPage);
        }

        return [
            'products' => $products,
            'count' => $total,
            'page' => $page,
            'totalPages' => $totalPages,
            'filters' => $filters,
            'categories' => $this->catalogCategories(),
            'facets' => $this->catalogFacets($filters['categories']),
            'searchNotice' => $searchNotice,
        ];
    }

    /** Les attributs restent masqués jusqu'à leur prise en charge SQL complète. */
    public function catalogFacets(array $categorySlugs = []): array
    {
        return [];
    }

    /** Classe les meilleures suggestions en tolérant les petites fautes de saisie. */
    public function searchSuggestions(string $query, int $limit = 5): array
    {
        $query = trim($query);
        $query = function_exists('mb_substr') ? mb_substr($query, 0, 100) : substr($query, 0, 100);
        $queryLength = function_exists('mb_strlen') ? mb_strlen($query) : strlen($query);

        if ($queryLength < 2) {
            return [];
        }

        $limit = max(1, min(8, $limit));
        if ($this->usesDatabase()) {
            $filters = $this->normalizeFilters(['q' => $query]);
            $directProducts = array_map(
                fn (array $product): array => $this->mapDatabaseProduct($product),
                $this->productModel->findCatalog($filters, 'newest', $limit, 0),
            );

            if (count($directProducts) >= $limit) {
                return $directProducts;
            }

            $candidates = array_map(
                fn (array $product): array => $this->mapDatabaseProduct($product),
                $this->productModel->findSuggestionCandidates($query),
            );
            $suggestionsById = [];

            foreach ([...$directProducts, ...$this->rankSuggestions($candidates, $query)] as $product) {
                $suggestionsById[(int) $product['id']] = $product;
            }

            return array_slice(array_values($suggestionsById), 0, $limit);
        }

        return array_slice(
            $this->rankSuggestions($this->withCatalogBadges($this->demoProducts()), $query),
            0,
            $limit,
        );
    }

    /** Retourne un produit normalisé, quelle que soit sa source de données. */
    public function findProduct(int $productId): ?array
    {
        if ($productId < 1) {
            return null;
        }

        if ($this->usesDatabase()) {
            $product = $this->productModel->findById($productId);

            if (!is_array($product)) return null;
            $result = $this->mapDatabaseProduct($product);
            $gallery = $this->productImages([$productId])[$productId] ?? [];
            if ($gallery !== []) $result['gallery'] = array_map(static fn (string $src): array => ['src' => $src, 'alt' => $result['name']], $gallery);
            return $result;
        }

        foreach ($this->withCatalogBadges($this->demoProducts()) as $product) {
            if ((int) $product['id'] === $productId) {
                return $product;
            }
        }

        return null;
    }

    /** Retourne plusieurs produits dans l'ordre des identifiants demandés. */
    public function findProductsByIds(array $productIds): array
    {
        $productIds = array_values(array_unique(array_slice(array_filter(
            array_map(static fn (mixed $productId): int => (int) $productId, $productIds),
            static fn (int $productId): bool => $productId > 0,
        ), 0, 40)));

        if ($productIds === []) {
            return [];
        }

        $products = $this->usesDatabase()
            ? array_map(
                fn (array $product): array => $this->mapDatabaseProduct($product),
                $this->productModel->findByIds($productIds),
            )
            : $this->withCatalogBadges($this->demoProducts());
        $productsById = [];

        foreach ($products as $product) {
            $productsById[(int) $product['id']] = $product;
        }

        return array_values(array_filter(array_map(
            static fn (int $productId): ?array => $productsById[$productId] ?? null,
            $productIds,
        )));
    }

    /** Retourne les produits correspondant aux variantes demandées par le panier. */
    public function findProductsByVariantIds(array $variantIds): array
    {
        $variantIds = array_values(array_unique(array_slice(array_filter(
            array_map(static fn (mixed $variantId): int => (int) $variantId, $variantIds),
            static fn (int $variantId): bool => $variantId > 0,
        ), 0, 40)));

        if ($variantIds === []) {
            return [];
        }

        if ($this->usesDatabase()) {
            $products = array_map(
                fn (array $product): array => $this->mapDatabaseProduct($product, false),
                $this->productModel->findByVariantIds($variantIds),
            );
        } else {
            $products = $this->withCatalogBadges($this->demoProducts());
        }

        $productsByVariantId = [];
        foreach ($products as $product) {
            $productsByVariantId[(int) ($product['variantId'] ?? 0)] = $product;
        }

        return array_values(array_filter(array_map(
            static fn (int $variantId): ?array => $productsByVariantId[$variantId] ?? null,
            $variantIds,
        )));
    }

    /** Recharge les lignes exactes du panier sans masquer celles devenues indisponibles. */
    public function findCartProductsByVariantIds(array $variantIds): array
    {
        $variantIds = array_values(array_unique(array_slice(array_filter(
            array_map(static fn (mixed $variantId): int => (int) $variantId, $variantIds),
            static fn (int $variantId): bool => $variantId > 0,
        ), 0, 40)));
        if ($variantIds === []) {
            return [];
        }
        if (!$this->usesDatabase() || $this->productModel === null) {
            return $this->findProductsByVariantIds($variantIds);
        }

        $products = array_map(function (array $product): array {
            if (!CatalogVisibility::isActive((string) $product['product_status'])
                || !CatalogVisibility::isActive((string) $product['category_status'])) {
                // Un ID de panier invité n'autorise pas à lire une fiche non publique.
                // Cette ligne explicite reste retirable, mais n'entre jamais dans les totaux.
                return ['id' => 0, 'variantId' => (int) $product['id_variante'],
                    'name' => 'Article indisponible', 'sku' => '', 'price' => 'Prix indisponible',
                    'priceMinor' => 0, 'currencyReference' => MoneyService::REFERENCE,
                    'stock' => 0, 'variantStatus' => 'inactif', 'variantCombinationValid' => false,
                    'image' => '/assets/images/logo/nouveau_logo.jpeg',
                    'alt' => 'Article indisponible', 'url' => '/boutique'];
            }
            return $this->mapDatabaseProduct($product, false);
        }, $this->productModel->findCartProductsByVariantIds($variantIds));
        $optionsByVariant = [];
        foreach ($this->productModel->variantOptionsForIds($variantIds) as $option) {
            $optionsByVariant[(int) $option['id_variante']][] = [
                'name' => (string) $option['nom'],
                'value' => (string) $option['libelle'],
            ];
        }

        foreach ($products as &$product) {
            $product['variantOptions'] = $product['id'] > 0
                ? ($optionsByVariant[(int) $product['variantId']] ?? []) : [];
        }
        unset($product);

        $productsByVariantId = [];
        foreach ($products as $product) {
            $productsByVariantId[(int) $product['variantId']] = $product;
        }

        return array_values(array_filter(array_map(
            static fn (int $variantId): ?array => $productsByVariantId[$variantId] ?? null,
            $variantIds,
        )));
    }

    /** Données des options et combinaisons enregistrées pour le sélecteur partagé. */
    public function getVariantPickerData(array $product): array
    {
        $productId = (int) ($product['id'] ?? 0);
        if (empty($product['hasOptions']) || !$this->usesDatabase() || $this->productModel === null) {
            return ['options' => [], 'variants' => [], 'pricesDiffer' => false];
        }

        $source = $this->productModel->variantPickerData($productId);
        $options = $source['options'];
        $optionIds = array_map(static fn (array $option): int => (int) $option['id'], $options);
        $valueLabels = [];
        foreach ($options as $option) {
            foreach ($option['values'] as $value) {
                $valueLabels[(int) $option['id']][(int) $value['id']] = (string) $value['label'];
            }
        }

        $discountRate = (string) ($product['promotionRate'] ?? '0');
        $variants = [];
        $eligiblePrices = [];
        foreach ($source['variants'] as $variant) {
            if (!CatalogVisibility::hasValidCombination($optionIds, $variant['selection'], $variant['key'])) {
                continue;
            }
            foreach ($variant['selection'] as $optionId => $valueId) {
                if (!isset($valueLabels[(int) $optionId][(int) $valueId])) {
                    continue 2;
                }
            }

            $active = CatalogVisibility::isActive((string) $variant['status']);
            $currencyValid = $variant['currency'] === MoneyService::REFERENCE;
            $price = null;
            $oldPrice = null;
            $priceMinor = null;
            if ($currencyValid) {
                $baseMinor = $this->money->minor((string) $variant['price']);
                $priceMinor = $this->money->discounted($baseMinor, $discountRate);
                $price = $this->money->format($priceMinor);
                $oldPrice = (float) $discountRate > 0 ? $this->money->format($baseMinor) : null;
                if ($active) {
                    $eligiblePrices[] = $priceMinor;
                }
            }

            $status = !$active
                ? 'inactive'
                : (!$currencyValid ? 'price-unavailable' : ((int) $variant['stock'] < 1 ? 'out-of-stock' : 'available'));
            $variants[] = [
                'id' => (int) $variant['id'],
                'selection' => $variant['selection'],
                'sku' => (string) $variant['sku'],
                'price' => $price,
                'oldPrice' => $oldPrice,
                'stock' => (int) $variant['stock'],
                'status' => $status,
            ];
        }

        $minimum = $eligiblePrices === [] ? null : min($eligiblePrices);
        $maximum = $eligiblePrices === [] ? null : max($eligiblePrices);

        return [
            'options' => $options,
            'variants' => $variants,
            'pricesDiffer' => $minimum !== null && $minimum !== $maximum,
        ];
    }

    /** Sélectionne des produits proches sans inclure le produit consulté. */
    public function getRelatedProducts(array $product, int $limit = 4): array
    {
        $productId = (int) ($product['id'] ?? 0);
        $category = (string) ($product['category'] ?? '');
        $products = array_values(array_filter(
            $this->allProducts(),
            static fn (array $candidate): bool => (int) $candidate['id'] !== $productId,
        ));

        usort($products, static function (array $first, array $second) use ($category): int {
            $firstMatches = (string) $first['category'] === $category;
            $secondMatches = (string) $second['category'] === $category;

            return $secondMatches <=> $firstMatches;
        });

        return array_slice($products, 0, max(1, $limit));
    }

    /** Prépare la fiche ; les caractéristiques BDD et avis ne sont pas exposés en V1. */
    public function getProductDetails(int $productId): ?array
    {
        $product = $this->findProduct($productId);

        if ($product === null) {
            return null;
        }

        $product['characteristics'] = $this->usesDatabase() ? [] : $this->productCharacteristics($product);
        $product['variantPicker'] = $this->getVariantPickerData($product);

        return $product;
    }

    /** Prépare les choix affichables, comme les couleurs et les tailles. */
    public function getProductOptions(array $product): array
    {
        $options = [];

        foreach ($this->productCharacteristics($product) as $characteristic) {
            $name = $this->normalizeText((string) $characteristic['name']);

            if (str_contains($name, 'couleur') || str_contains($name, 'taille')) {
                $options[(string) $characteristic['name']][] = (string) $characteristic['value'];
            }
        }

        return array_map('array_values', array_map('array_unique', $options));
    }

    /** Retourne la liste normalisée des catégories disponibles. */
    public function catalogCategories(): array
    {
        if ($this->usesDatabase()) {
            $categories = [];

            foreach ($this->productModel->categories() as $category) {
                $categories[(string) $category['slug']] = (string) $category['nom'];
            }

            return $categories;
        }

        $categories = [];

        foreach ($this->demoProducts() as $product) {
            $categories[$this->slugify((string) $product['category'])] = (string) $product['category'];
        }

        asort($categories);

        return $categories;
    }

    /** Extrait une sélection précise depuis la source de produits courante. */
    private function select(array $ids): array
    {
        $productsById = [];

        foreach ($this->demoProducts() as $product) {
            $productsById[$product['id']] = $product;
        }

        return array_values(array_filter(array_map(
            static fn (int $id): ?array => $productsById[$id] ?? null,
            $ids,
        )));
    }

    /** Charge tous les produits puis applique l'ordre demandé. */
    private function allProducts(string $sort = 'newest'): array
    {
        if (!$this->usesDatabase()) {
            return $this->withCatalogBadges($this->demoProducts());
        }

        $rows = $this->productModel->findCatalog($this->normalizeFilters(['sort' => $sort]), $sort, 100, 0);

        return array_map(fn (array $row): array => $this->mapDatabaseProduct($row), $rows);
    }

    /** Charge uniquement la page de résultats demandée. */
    private function catalogProducts(array $parameters, int $limit): array
    {
        $filters = $this->normalizeFilters($parameters);
        $limit = max(1, min(8, $limit));

        if ($this->usesDatabase()) {
            return array_map(
                fn (array $row): array => $this->mapDatabaseProduct($row),
                $this->productModel->findCatalog($filters, $filters['sort'], $limit, 0),
            );
        }

        return array_slice($this->filterDemoProducts(
            $this->withCatalogBadges($this->demoProducts()),
            $filters,
        ), 0, $limit);
    }

    /** Indique si une base exploitable peut remplacer les données de démonstration. */
    private function usesDatabase(): bool
    {
        if ($this->databaseAvailable === null) {
            $this->databaseAvailable = $this->productModel !== null;
        }

        return $this->databaseAvailable;
    }

    /** Nettoie les paramètres externes avant de les transmettre au modèle. */
    private function normalizeFilters(array $parameters): array
    {
        $categories = is_array($parameters['categories'] ?? null) ? $parameters['categories'] : [];
        $statuses = is_array($parameters['statuses'] ?? null) ? $parameters['statuses'] : [];
        $allowedStatuses = ['promotion', 'new', 'limited'];
        $allowedSorts = ['newest', 'price-asc', 'price-desc', 'promotion'];
        $allowedAvailability = ['in-stock', 'out-of-stock'];
        $sort = (string) ($parameters['sort'] ?? 'newest');
        $availability = (string) ($parameters['availability'] ?? '');
        $normalizedCategories = array_values(array_unique(array_slice(array_filter(
            array_map(static fn (mixed $value): string => substr(trim((string) $value), 0, 120), $categories),
        ), 0, 10)));
        $priceMin = filter_var($parameters['price_min'] ?? null, FILTER_VALIDATE_FLOAT);
        $priceMax = filter_var($parameters['price_max'] ?? null, FILTER_VALIDATE_FLOAT);
        return [
            'search' => substr(trim((string) ($parameters['q'] ?? '')), 0, 100),
            'categories' => $normalizedCategories,
            'statuses' => array_values(array_intersect($allowedStatuses, $statuses)),
            'priceMin' => $priceMin !== false && $priceMin !== null && $priceMin >= 0 ? (float) $priceMin : null,
            'priceMax' => $priceMax !== false && $priceMax !== null && $priceMax >= 0 ? (float) $priceMax : null,
            'availability' => in_array($availability, $allowedAvailability, true) ? $availability : '',
            'sort' => in_array($sort, $allowedSorts, true) ? $sort : 'newest',
        ];
    }

    /** Convertit une ligne SQL vers le format unique compris par les composants. */
    private function mapDatabaseProduct(array $product, bool $catalogListing = true): array
    {
        $hasOptions = (bool) ($product['has_options'] ?? false);
        $baseAmount = $catalogListing && $hasOptions
            ? (string) ($product['variant_min_price'] ?? $product['prix_reference'])
            : (string) $product['prix_reference'];
        $maximumAmount = $catalogListing && $hasOptions
            ? (string) ($product['variant_max_price'] ?? $baseAmount)
            : $baseAmount;
        $baseMinor = $this->money->minor($baseAmount);
        $maximumMinor = $this->money->minor($maximumAmount);
        $percent = (string) ($product['reduction'] ?? '0');
        $currentMinor = $this->money->discounted($baseMinor, $percent);
        $maximumCurrentMinor = $this->money->discounted($maximumMinor, $percent);
        $discount = (float) $percent;
        $currency = $product['devise_reference'] ?? null;
        $stock = (int) ($product['stock'] ?? 0);
        $badge = $this->databaseBadge($product, $discount, $stock);
        $image = self::localProductImage((string) ($product['image'] ?? '')) ?? '/assets/images/logo/nouveau_logo.jpeg';
        $promotionNow = $this->promotionNow($product);
        $promotionEnd = isset($product['promotion_ends_at']) ? (string) $product['promotion_ends_at'] : null;
        $promotionEndIso = $this->promotionEndIso($promotionEnd);
        $promotionEndsSoon = $promotionEndIso !== null
            && ($endTimestamp = strtotime($promotionEndIso)) !== false
            && $endTimestamp > $promotionNow->getTimestamp()
            && ($endTimestamp - $promotionNow->getTimestamp()) < 86400;

        return [
            'id' => (int) $product['id_produit'],
            'variantId' => (int) $product['id_variante'],
            'hasOptions' => $hasOptions,
            'pricesDiffer' => $hasOptions && $currentMinor !== $maximumCurrentMinor,
            'promotionId' => isset($product['promotion_id']) ? (int) $product['promotion_id'] : null,
            'promotionName' => isset($product['promotion_name']) ? (string) $product['promotion_name'] : null,
            'promotionRate' => $percent,
            'promotionEndsAtUtc' => $promotionEnd,
            'promotionEndsAtIso' => $promotionEndIso,
            'promotionEndsSoon' => $promotionEndsSoon,
            'promotionServerNowIso' => $promotionNow->format('Y-m-d\\TH:i:s\\Z'),
            'productStatus' => (string) ($product['product_status'] ?? 'actif'),
            'categoryStatus' => (string) ($product['category_status'] ?? 'actif'),
            'variantStatus' => (string) ($product['variant_status'] ?? 'actif'),
            'variantCombinationValid' => (bool) ($product['variant_combination_valid'] ?? true),
            'sku' => (string) $product['sku'],
            'name' => (string) $product['nom'],
            'description' => trim((string) $product['description']) !== ''
                ? (string) $product['description']
                : 'Un produit sélectionné avec soin pour répondre à vos besoins du quotidien.',
            'searchTerms' => (string) ($product['search_attributes'] ?? ''),
            'category' => (string) $product['categorie'],
            'categorySlug' => (string) $product['categorie_slug'],
            'price' => ($catalogListing && $hasOptions && $currentMinor !== $maximumCurrentMinor ? 'À partir de ' : '')
                . $this->money->format($currentMinor, $currency),
            'priceMinor' => $currentMinor,
            'originalPriceMinor' => $baseMinor,
            'priceAmount' => $this->money->decimal($currentMinor),
            'currencyReference' => $currency,
            'priceValue' => (float) $this->money->decimal($currentMinor),
            'oldPrice' => $discount > 0
                ? (($catalogListing && $hasOptions && $currentMinor !== $maximumCurrentMinor) ? 'À partir de ' : '')
                    . $this->money->format($baseMinor, $currency)
                : null,
            'discount' => $discount > 0 ? PromotionService::displayPercentage($percent) : null,
            'stock' => $stock,
            'image' => $image,
            'alt' => (string) $product['nom'],
            'width' => 1000,
            'height' => 1000,
            'url' => '/produit?id=' . (int) $product['id_produit'],
            'gallery' => [[
                'src' => $image,
                'alt' => (string) $product['nom'],
            ]],
        ] + $badge;
    }

    private function promotionNow(array $product): DateTimeImmutable
    {
        if (isset($product['promotion_server_now']) && is_string($product['promotion_server_now'])) {
            try { return new DateTimeImmutable($product['promotion_server_now'], new DateTimeZone('UTC')); }
            catch (\Exception) {}
        }
        return $this->promotionClock ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    private function promotionEndIso(?string $end): ?string
    {
        if ($end === null || $end === '') return null;
        try {
            return (new DateTimeImmutable($end, new DateTimeZone('UTC')))
                ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z');
        } catch (\Exception) {
            return null;
        }
    }

    /** Transforme les caractéristiques brutes en groupes faciles à afficher. */
    private function productCharacteristics(array $product): array
    {
        return [
            ['name' => 'Référence', 'type' => 'text', 'value' => 'TYE-' . str_pad((string) $product['id'], 4, '0', STR_PAD_LEFT)],
            ['name' => 'Catégorie', 'type' => 'text', 'value' => (string) $product['category']],
            ['name' => 'Disponibilité', 'type' => 'text', 'value' => (int) $product['stock'] > 0 ? 'En stock' : 'Rupture de stock'],
        ];
    }

    /** Détermine le badge prioritaire à partir de la promotion et du stock. */
    private function databaseBadge(array $product, float $discount, int $stock): array
    {
        if ($discount > 0) {
            return ['badge' => 'Promotion', 'badgeVariant' => 'promotion'];
        }

        if ($stock > 0 && $stock <= 5) {
            return ['badge' => 'Offre limitée', 'badgeVariant' => 'limited'];
        }

        if (strtotime((string) $product['date_creation']) >= strtotime('-30 days')) {
            return ['badge' => 'Nouveau', 'badgeVariant' => 'new'];
        }

        return [];
    }

    /** Reproduit les filtres du catalogue sur les données de démonstration. */
    private function filterDemoProducts(array $products, array $filters): array
    {
        $products = array_values(array_filter($products, function (array $product) use ($filters): bool {
            $searchableText = $this->normalizeText(implode(' ', [
                $product['name'],
                $product['category'],
                $product['description'] ?? '',
                $product['searchTerms'] ?? '',
            ]));
            $matchesSearch = $filters['search'] === '' || str_contains($searchableText, $this->normalizeText($filters['search']));
            $matchesCategory = $filters['categories'] === [] || in_array($this->slugify($product['category']), $filters['categories'], true);
            $price = $this->priceValue((string) $product['price']);
            $matchesMinimum = $filters['priceMin'] === null || $price >= $filters['priceMin'];
            $matchesMaximum = $filters['priceMax'] === null || $price <= $filters['priceMax'];
            $matchesStatus = $this->matchesDemoStatuses($product, $filters['statuses']);
            $stock = (int) ($product['stock'] ?? (($product['badgeVariant'] ?? '') === 'limited' ? 3 : 10));
            $matchesAvailability = $filters['availability'] === ''
                || ($filters['availability'] === 'in-stock' && $stock > 0)
                || ($filters['availability'] === 'out-of-stock' && $stock === 0);

            return $matchesSearch && $matchesCategory && $matchesMinimum && $matchesMaximum
                && $matchesStatus && $matchesAvailability;
        }));

        // Garde le même ordre que MySQL lorsque le catalogue de démonstration est utilisé.
        usort($products, function (array $first, array $second) use ($filters): int {
            return match ($filters['sort']) {
                'price-asc' => [$this->priceValue($first['price']), $first['name'], -$first['id']]
                    <=> [$this->priceValue($second['price']), $second['name'], -$second['id']],
                'price-desc' => [$this->priceValue($second['price']), $first['name'], -$first['id']]
                    <=> [$this->priceValue($first['price']), $second['name'], -$second['id']],
                'promotion' => [$second['discount'] ?? 0, $second['id']]
                    <=> [$first['discount'] ?? 0, $first['id']],
                default => (int) $second['id'] <=> (int) $first['id'],
            };
        });

        return $products;
    }

    /** Vérifie qu'un produit de démonstration correspond aux statuts sélectionnés. */
    private function matchesDemoStatuses(array $product, array $statuses): bool
    {
        if ($statuses === []) {
            return true;
        }

        return (in_array('promotion', $statuses, true) && !empty($product['oldPrice']))
            || (in_array('new', $statuses, true) && ($product['badgeVariant'] ?? '') === 'new')
            || (in_array('limited', $statuses, true) && ($product['badgeVariant'] ?? '') === 'limited');
    }

    /** Convertit un prix affiché en nombre utilisable pour les calculs. */
    private function priceValue(string $price): float
    {
        return (float) preg_replace('/[^0-9.]+/', '', str_replace(',', '.', $price));
    }

    /** Transforme un libellé en identifiant lisible dans une URL. */
    private function slugify(string $value): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '-', $this->normalizeText($value)), '-');
    }

    /** Simplifie un texte pour rendre les comparaisons plus tolérantes. */
    private function normalizeText(string $value): string
    {
        $value = strtr($value, [
            'À' => 'A', 'Â' => 'A', 'Ä' => 'A', 'à' => 'a', 'â' => 'a', 'ä' => 'a',
            'Ç' => 'C', 'ç' => 'c',
            'É' => 'E', 'È' => 'E', 'Ê' => 'E', 'Ë' => 'E', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'Î' => 'I', 'Ï' => 'I', 'î' => 'i', 'ï' => 'i',
            'Ô' => 'O', 'Ö' => 'O', 'ô' => 'o', 'ö' => 'o',
            'Ù' => 'U', 'Û' => 'U', 'Ü' => 'U', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
        ]);

        return strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value) ?: $value);
    }

    /** Attribue un score aux candidats et place les plus pertinents en premier. */
    private function rankSuggestions(array $products, string $query): array
    {
        $normalizedQuery = $this->normalizeText($query);
        $queryWords = array_values(array_filter(preg_split('/\s+/', $normalizedQuery) ?: []));
        $ranked = [];

        foreach ($products as $product) {
            $searchable = $this->normalizeText(implode(' ', [
                $product['name'],
                $product['category'],
                $product['description'] ?? '',
                $product['searchTerms'] ?? '',
            ]));
            $score = str_contains($searchable, $normalizedQuery) ? 100 : 0;
            $candidateWords = array_values(array_filter(preg_split('/[^a-z0-9]+/', $searchable) ?: []));

            foreach ($queryWords as $queryWord) {
                $bestDistance = strlen($queryWord);

                foreach ($candidateWords as $candidateWord) {
                    $bestDistance = min($bestDistance, levenshtein($queryWord, $candidateWord));
                }

                $allowedDistance = max(1, (int) floor(strlen($queryWord) * 0.3));

                if ($bestDistance <= $allowedDistance) {
                    $score += 30 - ($bestDistance * 5);
                }
            }

            if ($score > 0) {
                $ranked[] = ['score' => $score, 'product' => $product];
            }
        }

        usort($ranked, static fn (array $first, array $second): int =>
            [$second['score'], $second['product']['id']]
            <=> [$first['score'], $first['product']['id']]
        );

        return array_column($ranked, 'product');
    }

    /** Ajoute un même badge à une sélection sans modifier les données d'origine. */
    private function withBadge(array $products, string $label, string $variant): array
    {
        return array_map(
            static fn (array $product): array => $product + [
                'badge' => $label,
                'badgeVariant' => $variant,
            ],
            $products,
        );
    }

    /** Applique à chaque produit le badge adapté à son état. */
    private function withCatalogBadges(array $products): array
    {
        $badges = [
            6 => ['badge' => 'Offre limitée', 'badgeVariant' => 'limited'],
            2 => ['badge' => 'Nouveau', 'badgeVariant' => 'new'],
            5 => ['badge' => 'Promotion', 'badgeVariant' => 'promotion'],
            8 => ['badge' => 'Nouveau', 'badgeVariant' => 'new'],
            1 => ['badge' => 'Promotion', 'badgeVariant' => 'promotion'],
        ];

        return array_map(
            static fn (array $product): array => $product + [
                'variantId' => (int) ($product['variantId'] ?? $product['id']),
            ] + ($badges[$product['id']] ?? []),
            $products,
        );
    }

    /** Calcule les remises visibles à partir des prix actuels et anciens. */
    private function withDiscounts(array $products): array
    {
        return array_map(
            static function (array $product): array {
                $currentPrice = (int) preg_replace('/\D+/', '', (string) $product['price']);
                $oldPrice = (int) preg_replace('/\D+/', '', (string) ($product['oldPrice'] ?? ''));
                $product['discount'] = $oldPrice > $currentPrice
                    ? (int) round((1 - ($currentPrice / $oldPrice)) * 100)
                    : null;

                return $product;
            },
            $products,
        );
    }

    /** Données fictives disponibles uniquement sur autorisation DEV explicite. */
    private function demoProducts(): array
    {
        if (!$this->demoEnabled) return [];
        $products = $this->withDiscounts([
            [
                'id' => 1,
                'name' => 'Montre Signature',
                'category' => 'Accessoires',
                'price' => '32 000 (devise DEV non définie)',
                'oldPrice' => '38 000 (devise DEV non définie)',
                'image' => '/assets/images/products/watch.jpg',
                'alt' => 'Montre rectangulaire argentée posée sur une surface réfléchissante',
                'width' => 933,
                'height' => 1400,
                'url' => '/boutique',
            ],
            [
                'id' => 2,
                'name' => 'T-shirt Essential',
                'category' => 'Vêtements',
                'price' => '15 000 (devise DEV non définie)',
                'oldPrice' => null,
                'image' => '/assets/images/products/tshirt-card.jpg',
                'alt' => 'T-shirts noir et blanc soigneusement pliés',
                'width' => 1400,
                'height' => 934,
                'url' => '/boutique',
            ],
            [
                'id' => 3,
                'name' => 'Casquette Urbaine',
                'category' => 'Accessoires',
                'price' => '12 500 (devise DEV non définie)',
                'oldPrice' => '15 000 (devise DEV non définie)',
                'image' => '/assets/images/products/hat.jpg',
                'alt' => 'Sélection de casquettes présentées en boutique',
                'width' => 1400,
                'height' => 933,
                'url' => '/boutique',
            ],
            [
                'id' => 4,
                'name' => 'Costume Élégance',
                'category' => 'Vêtements',
                'price' => '95 000 (devise DEV non définie)',
                'oldPrice' => null,
                'image' => '/assets/images/products/suit.jpg',
                'alt' => 'Costume anthracite avec détail doré sur le revers',
                'width' => 933,
                'height' => 1400,
                'url' => '/boutique',
            ],
            [
                'id' => 5,
                'name' => 'Ordinateur Portable Pro',
                'category' => 'Informatique',
                'price' => '650 000 (devise DEV non définie)',
                'oldPrice' => '700 000 (devise DEV non définie)',
                'image' => '/assets/images/products/laptop.jpg',
                'alt' => 'Ordinateur portable utilisé sur un espace de travail',
                'width' => 933,
                'height' => 1400,
                'url' => '/boutique',
            ],
            [
                'id' => 6,
                'name' => 'Téléviseur Smart 4K',
                'category' => 'Électronique',
                'price' => '420 000 (devise DEV non définie)',
                'oldPrice' => null,
                'image' => '/assets/images/products/television.jpg',
                'alt' => 'Téléviseur grand écran installé dans un salon moderne',
                'width' => 933,
                'height' => 1400,
                'url' => '/boutique',
            ],
            [
                'id' => 7,
                'name' => 'Manette Gaming Sans Fil',
                'category' => 'Gaming',
                'price' => '55 000 (devise DEV non définie)',
                'oldPrice' => '65 000 (devise DEV non définie)',
                'image' => '/assets/images/products/gaming-controller.jpg',
                'alt' => 'Manette de jeu sans fil dans une ambiance gaming',
                'width' => 933,
                'height' => 1400,
                'url' => '/boutique',
            ],
            [
                'id' => 8,
                'name' => 'Bague Cœur Dorée',
                'category' => 'Bijoux',
                'price' => '18 000 (devise DEV non définie)',
                'oldPrice' => null,
                'image' => '/assets/images/products/jewelry.jpg',
                'alt' => 'Bagues dorées serties présentées dans un écrin',
                'width' => 1120,
                'height' => 1400,
                'url' => '/boutique',
            ],
            [
                'id' => 9,
                'name' => 'Écouteurs Sans Fil',
                'category' => 'Audio',
                'price' => '28 000 (devise DEV non définie)',
                'oldPrice' => '32 000 (devise DEV non définie)',
                'image' => '/assets/images/products/wireless-earbuds.jpg',
                'alt' => 'Sélection d’écouteurs sans fil dans leurs boîtiers',
                'width' => 1400,
                'height' => 788,
                'url' => '/boutique',
            ],
            [
                'id' => 10,
                'name' => 'Casque Audio Confort',
                'category' => 'Audio',
                'price' => '45 000 (devise DEV non définie)',
                'oldPrice' => '52 000 (devise DEV non définie)',
                'image' => '/assets/images/products/headphones.jpg',
                'alt' => 'Casque audio beige avec finitions dorées',
                'width' => 1050,
                'height' => 1400,
                'url' => '/boutique',
            ],
        ]);

        return array_map(fn (array $product): array => array_replace($product, [
            'categorySlug' => $this->slugify((string) $product['category']),
            'priceValue' => $this->priceValue((string) $product['price']),
            'currencyReference' => null,
            'priceMinor' => $this->money->minor((string) (int) $this->priceValue((string) $product['price'])),
            'description' => sprintf(
                '%s a été sélectionné pour sa qualité, son style et son utilité au quotidien.',
                (string) $product['name'],
            ),
            'stock' => (int) $product['id'] === 6 ? 3 : 10,
            'url' => '/produit?id=' . (int) $product['id'],
            'gallery' => array_map(fn (string $image): array => [
                'src' => $image,
                'alt' => (string) $product['alt'],
            ], $this->demoGallery((int) $product['id'], (string) $product['image'])),
        ]), $products);
    }

    /** Construit une galerie cohérente pour les fiches de démonstration. */
    private function demoGallery(int $productId, string $mainImage): array
    {
        $alternates = [
            1 => '/assets/images/products/montre.jpg',
            2 => '/assets/images/products/tshirt.jpg',
            3 => '/assets/images/products/chapeau.jpg',
            4 => '/assets/images/products/costume.jpg',
            5 => '/assets/images/products/ordinateur.jpg',
            6 => '/assets/images/products/télévision.jpg',
            7 => '/assets/images/products/gaming.jpg',
            8 => '/assets/images/hero/bijoux.jpg',
            9 => '/assets/images/products/airpood.jpg',
            10 => '/assets/images/products/casque.jpg',
        ];

        return array_values(array_unique([$mainImage, $alternates[$productId] ?? $mainImage]));
    }
}
