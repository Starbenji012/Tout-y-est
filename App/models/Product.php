<?php

declare(strict_types=1);

namespace App\Models;

use PDO;

require_once __DIR__ . '/CatalogVisibility.php';

/** Effectue uniquement les lectures de produits dans la base de données. */
final class Product
{
    private ?string $publicVisibility = null;
    private ?bool $optionsSchema = null;

    private function publicProductSql(): string
    {
        return $this->publicVisibility ??= CatalogVisibility::publicProductSql($this->database);
    }

    private function hasOptionsSchema(): bool
    {
        return $this->optionsSchema ??= CatalogVisibility::hasOptionsTable($this->database);
    }

    private function variableProductSql(): string
    {
        return $this->hasOptionsSchema()
            ? 'EXISTS (SELECT 1 FROM option_produit product_option WHERE product_option.id_produit=p.id_produit)'
            : '1=0';
    }

    private function eligibleVariantSql(string $alias): string
    {
        return CatalogVisibility::activeSql($alias . '.statut')
            . ' AND ' . CatalogVisibility::validVariantSql($this->database, $alias, 'p');
    }

    /** Prix public unique : minimum des variantes vendables, prix de référence habituel sinon. */
    private function catalogBasePriceSql(): string
    {
        if (!$this->hasOptionsSchema()) {
            return 'v.prix_reference';
        }

        return '(CASE WHEN ' . $this->variableProductSql() . '
            THEN (SELECT MIN(price_variant.prix_reference)
                  FROM variante_produit price_variant
                  WHERE price_variant.id_produit=p.id_produit
                    AND ' . $this->eligibleVariantSql('price_variant') . ')
            ELSE v.prix_reference END)';
    }

    private function promotionRateSql(): string
    {
        return "(SELECT MAX(active_promotion.pourcentage)
            FROM beneficier active_benefit
            INNER JOIN promotion active_promotion ON active_promotion.id_promotion=active_benefit.id_promotion
            WHERE active_benefit.id_produit=p.id_produit
              AND active_promotion.statut NOT IN ('inactif','inactive','brouillon','archive')
              AND NOW() BETWEEN active_promotion.date_debut AND active_promotion.date_fin)";
    }
    private const ACTIVE_PROMOTION = "pr.statut NOT IN ('inactif', 'inactive', 'brouillon', 'archive') AND NOW() BETWEEN pr.date_debut AND pr.date_fin";

    /** Reçoit la connexion PDO centralisée. */
    public function __construct(private readonly PDO $database)
    {
    }

    /** Indique rapidement si la table contient au moins un produit. */
    public function hasProducts(): bool
    {
        return (int) $this->database->query('SELECT COUNT(*) FROM produit')->fetchColumn() > 0;
    }

    /** Retourne une page de catalogue filtrée et triée. */
    public function findCatalog(array $filters, string $sort, int $limit, int $offset): array
    {
        [$where, $parameters] = $this->buildFilters($filters);
        $sql = $this->selectSql() . $where . ' ORDER BY ' . $this->sortSql($sort) . ' LIMIT :limit OFFSET :offset';
        $statement = $this->database->prepare($sql);

        $this->bindParameters($statement, $parameters);
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->bindValue(':offset', $offset, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    /** Charge un ensemble limité de candidats pour la recherche tolérante. */
    public function findSuggestionCandidates(string $query, int $limit = 80): array
    {
        $query = trim($query);
        $statement = $this->database->prepare(
            $this->selectSql(true)
            . ' WHERE ' . $this->publicProductSql()
            . ' AND (
                    p.nom LIKE :candidate_name
                    OR c.nom LIKE :candidate_category
                    OR p.description LIKE :candidate_description
                )
                ORDER BY
                    CASE
                        WHEN p.nom LIKE :candidate_prefix THEN 0
                        WHEN p.nom LIKE :candidate_order_name THEN 1
                        ELSE 2
                    END,
                    p.date_creation DESC
                LIMIT :limit',
        );
        $statement->bindValue(':candidate_name', '%' . $query . '%');
        $statement->bindValue(':candidate_category', '%' . $query . '%');
        $statement->bindValue(':candidate_description', '%' . $query . '%');
        $statement->bindValue(':candidate_prefix', $query . '%');
        $statement->bindValue(':candidate_order_name', '%' . $query . '%');
        $statement->bindValue(':limit', max(1, min(100, $limit)), PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    /** Compte les produits correspondant aux mêmes filtres que le catalogue. */
    public function countCatalog(array $filters): int
    {
        [$where, $parameters] = $this->buildFilters($filters);
        $statement = $this->database->prepare(
            'SELECT COUNT(DISTINCT p.id_produit)
             FROM produit p
             INNER JOIN categorie c ON c.id_categorie = p.id_categorie
             INNER JOIN variante_produit v ON v.id_variante = ' . $this->representativeVariantSql() . $where,
        );

        $this->bindParameters($statement, $parameters);
        $statement->execute();

        return (int) $statement->fetchColumn();
    }

    /** Lecture publique uniquement ; le futur Admin aura une lecture distincte. */
    public function findById(int $productId): ?array
    {
        $statement = $this->database->prepare($this->selectSql() . ' WHERE p.id_produit = :product_id AND ' . $this->publicProductSql() . ' LIMIT 1');
        $statement->bindValue(':product_id', $productId, PDO::PARAM_INT);
        $statement->execute();
        $product = $statement->fetch();

        return is_array($product) ? $product : null;
    }

    /** Recherche plusieurs produits à partir des identifiants reçus. */
    public function findByIds(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $placeholders = [];
        $parameters = [];

        foreach (array_values($productIds) as $index => $productId) {
            $key = 'product_id_' . $index;
            $placeholders[] = ':' . $key;
            $parameters[$key] = (int) $productId;
        }

        $statement = $this->database->prepare(
            $this->selectSql()
            . ' WHERE p.id_produit IN (' . implode(', ', $placeholders) . ')'
            . ' AND ' . $this->publicProductSql(),
        );
        $this->bindParameters($statement, $parameters);
        $statement->execute();

        return $statement->fetchAll();
    }

    /** Recherche les produits correspondant aux variantes demandées. */
    public function findByVariantIds(array $variantIds): array
    {
        if ($variantIds === []) {
            return [];
        }

        $placeholders = [];
        $parameters = [];

        foreach (array_values($variantIds) as $index => $variantId) {
            $key = 'variant_id_' . $index;
            $placeholders[] = ':' . $key;
            $parameters[$key] = (int) $variantId;
        }

        $statement = $this->database->prepare(
            $this->selectSql(false, true)
            . ' WHERE v.id_variante IN (' . implode(', ', $placeholders) . ')'
            . ' AND ' . $this->eligibleVariantSql('v')
            . ' AND ' . $this->publicProductSql(),
        );
        $this->bindParameters($statement, $parameters);
        $statement->execute();

        return $statement->fetchAll();
    }

    /** Lecture exacte des lignes du panier, y compris si elles sont maintenant indisponibles. */
    public function findCartProductsByVariantIds(array $variantIds): array
    {
        if ($variantIds === []) {
            return [];
        }

        $placeholders = [];
        $parameters = [];
        foreach (array_values($variantIds) as $index => $variantId) {
            $key = 'cart_variant_id_' . $index;
            $placeholders[] = ':' . $key;
            $parameters[$key] = (int) $variantId;
        }

        $statement = $this->database->prepare(
            $this->selectSql(false, true)
            . ' WHERE v.id_variante IN (' . implode(', ', $placeholders) . ')',
        );
        $this->bindParameters($statement, $parameters);
        $statement->execute();

        return $statement->fetchAll();
    }

    /** Options et associations exactes réutilisées par le sélecteur client. */
    public function variantPickerData(int $productId): array
    {
        if (!$this->hasOptionsSchema() || $productId < 1) {
            return ['options' => [], 'variants' => []];
        }

        $query = $this->database->prepare(
            'SELECT o.id_option, o.nom, v.id_valeur, v.libelle
             FROM option_produit o
             LEFT JOIN valeur_option_produit v ON v.id_option=o.id_option
             WHERE o.id_produit=?
             ORDER BY o.position, o.id_option, v.ordre_affichage, v.id_valeur',
        );
        $query->execute([$productId]);
        $options = [];
        foreach ($query->fetchAll() as $row) {
            $optionId = (int) $row['id_option'];
            $options[$optionId] ??= [
                'id' => $optionId,
                'name' => (string) $row['nom'],
                'values' => [],
            ];
            if ($row['id_valeur'] !== null) {
                $options[$optionId]['values'][] = [
                    'id' => (int) $row['id_valeur'],
                    'label' => (string) $row['libelle'],
                ];
            }
        }

        $query = $this->database->prepare(
            'SELECT v.id_variante, v.sku, v.prix_reference, v.devise_reference, v.stock, v.statut,
                    v.cle_combinaison, vv.id_option, vv.id_valeur
             FROM variante_produit v
             LEFT JOIN variante_valeur_option vv
               ON vv.id_variante=v.id_variante AND vv.id_produit=v.id_produit
             WHERE v.id_produit=?
             ORDER BY v.id_variante, vv.id_option',
        );
        $query->execute([$productId]);
        $variants = [];
        foreach ($query->fetchAll() as $row) {
            $variantId = (int) $row['id_variante'];
            $variants[$variantId] ??= [
                'id' => $variantId,
                'sku' => (string) $row['sku'],
                'price' => (string) $row['prix_reference'],
                'currency' => $row['devise_reference'],
                'stock' => (int) $row['stock'],
                'status' => (string) $row['statut'],
                'key' => $row['cle_combinaison'],
                'selection' => [],
            ];
            if ($row['id_option'] !== null) {
                $variants[$variantId]['selection'][(int) $row['id_option']] = (int) $row['id_valeur'];
            }
        }

        return ['options' => array_values($options), 'variants' => array_values($variants)];
    }

    /** Libellés actuels des options pour les lignes de panier et le checkout. */
    public function variantOptionsForIds(array $variantIds): array
    {
        if (!$this->hasOptionsSchema() || $variantIds === []) {
            return [];
        }

        $variantIds = array_values(array_unique(array_filter(array_map('intval', $variantIds), static fn (int $id): bool => $id > 0)));
        if ($variantIds === []) {
            return [];
        }

        $query = $this->database->prepare(
            'SELECT vv.id_variante, o.nom, value_option.libelle
             FROM variante_valeur_option vv
             INNER JOIN option_produit o
               ON o.id_option=vv.id_option AND o.id_produit=vv.id_produit
             INNER JOIN valeur_option_produit value_option
               ON value_option.id_option=vv.id_option AND value_option.id_valeur=vv.id_valeur
             WHERE vv.id_variante IN (' . implode(',', array_fill(0, count($variantIds), '?')) . ')
             ORDER BY vv.id_variante, o.position, o.id_option',
        );
        $query->execute($variantIds);

        return $query->fetchAll();
    }

    /** Retourne les catégories actives proposées aux filtres publics. */
    public function categories(): array
    {
        $statement = $this->database->query(
            "SELECT c.slug, c.nom
             FROM categorie c
             WHERE " . CatalogVisibility::activeSql('c.statut') . "
               ORDER BY c.nom",
        );

        return $statement->fetchAll();
    }

    /** Lecture groupée sans filtre de statut : les commandes historiques restent lisibles. */
    public function imagesForProducts(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === []) return [];
        $query = $this->database->prepare('SELECT id_produit, chemin FROM image_produit WHERE id_produit IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY ordre_affichage, id_image');
        $query->execute($ids);
        return $query->fetchAll();
    }

    /** Ordre stable, sans changer les prix : disponible d'abord, puis plus petit ID actif. */
    private function representativeVariantSql(): string
    {
        return "(SELECT vr.id_variante FROM variante_produit vr
            WHERE vr.id_produit = p.id_produit AND " . $this->eligibleVariantSql('vr') . "
            ORDER BY (vr.stock > 0) DESC, vr.id_variante LIMIT 1)";
    }

    /** Construit la sélection SQL commune aux différentes lectures de produits. */
    private function selectSql(bool $includeSearchAttributes = false, bool $exactVariant = false): string
    {
        $promotionCondition = self::ACTIVE_PROMOTION;
        $searchAttributes = $includeSearchAttributes
            ? "''"
            : "''";
        // Le prix, le stock et l'ajout panier concernent la même variante.
        $stockSelection = 'v.stock';
        $variantJoin = $exactVariant
            ? 'v.id_variante'
            : $this->representativeVariantSql();
        $hasOptions = $this->hasOptionsSchema()
            ? 'CASE WHEN ' . $this->variableProductSql() . ' THEN 1 ELSE 0 END'
            : '0';
        $combinationKey = $this->hasOptionsSchema() ? 'v.cle_combinaison' : 'NULL';
        $minimumVariantPrice = $this->hasOptionsSchema()
            ? '(SELECT MIN(price_variant.prix_reference)
                FROM variante_produit price_variant
                WHERE price_variant.id_produit=p.id_produit
                  AND ' . $this->eligibleVariantSql('price_variant') . ')'
            : 'v.prix_reference';
        $maximumVariantPrice = $this->hasOptionsSchema()
            ? '(SELECT MAX(price_variant.prix_reference)
                FROM variante_produit price_variant
                WHERE price_variant.id_produit=p.id_produit
                  AND ' . $this->eligibleVariantSql('price_variant') . ')'
            : 'v.prix_reference';

        return "SELECT
                    p.id_produit,
                    p.nom,
                    p.slug,
                    p.description,
                    p.statut AS product_status,
                    c.statut AS category_status,
                    v.id_variante,
                    v.sku,
                    v.prix_reference,
                    v.devise_reference,
                    v.statut AS variant_status,
                    {$combinationKey} AS cle_combinaison,
                    CASE WHEN " . CatalogVisibility::combinationSql($this->database, 'v', 'p') . " THEN 1 ELSE 0 END AS variant_combination_valid,
                    {$hasOptions} AS has_options,
                    {$minimumVariantPrice} AS variant_min_price,
                    {$maximumVariantPrice} AS variant_max_price,
                    p.date_creation,
                    c.nom AS categorie,
                    c.slug AS categorie_slug,
                    (SELECT ip.chemin FROM image_produit ip WHERE ip.id_produit = p.id_produit
                     ORDER BY ip.image_principale DESC, ip.ordre_affichage, ip.id_image LIMIT 1) AS image,
                    {$searchAttributes} AS search_attributes,
                    {$stockSelection} AS stock,
                    (SELECT MAX(pr.pourcentage)
                     FROM beneficier b
                     INNER JOIN promotion pr ON pr.id_promotion = b.id_promotion
                     WHERE b.id_produit = p.id_produit AND {$promotionCondition}) AS reduction
                FROM produit p
                INNER JOIN categorie c ON c.id_categorie = p.id_categorie
                INNER JOIN variante_produit v ON v.id_variante = {$variantJoin} AND v.id_produit = p.id_produit";
    }

    /** Transforme les filtres validés en clauses SQL et paramètres préparés. */
    private function buildFilters(array $filters): array
    {
        $conditions = [$this->publicProductSql()];
        $parameters = [];

        if (($filters['search'] ?? '') !== '') {
            $conditions[] = '(p.nom LIKE :search_name
                OR p.description LIKE :search_description
                OR c.nom LIKE :search_category)';
            $search = '%' . $filters['search'] . '%';
            $parameters['search_name'] = $search;
            $parameters['search_description'] = $search;
            $parameters['search_category'] = $search;
        }

        if (($filters['categories'] ?? []) !== []) {
            $placeholders = [];

            foreach ($filters['categories'] as $index => $category) {
                $key = 'category_' . $index;
                $placeholders[] = ':' . $key;
                $parameters[$key] = $category;
            }

            $conditions[] = 'c.slug IN (' . implode(', ', $placeholders) . ')';
        }

        if ($filters['priceMin'] !== null) {
            $conditions[] = $this->catalogEffectivePriceSql() . ' >= :price_min';
            $parameters['price_min'] = $filters['priceMin'];
        }

        if ($filters['priceMax'] !== null) {
            $conditions[] = $this->catalogEffectivePriceSql() . ' <= :price_max';
            $parameters['price_max'] = $filters['priceMax'];
        }

        $statusConditions = $this->statusConditions($filters['statuses'] ?? []);

        if ($statusConditions !== []) {
            $conditions[] = '(' . implode(' OR ', $statusConditions) . ')';
        }

        if (($filters['availability'] ?? '') === 'in-stock') {
            $conditions[] = 'EXISTS (SELECT 1 FROM variante_produit va WHERE va.id_produit = p.id_produit AND '
                . $this->eligibleVariantSql('va') . ' AND va.stock > 0)';
        } elseif (($filters['availability'] ?? '') === 'out-of-stock') {
            $conditions[] = 'NOT EXISTS (SELECT 1 FROM variante_produit va WHERE va.id_produit = p.id_produit AND '
                . $this->eligibleVariantSql('va') . ' AND va.stock > 0)';
        }

        return [' WHERE ' . implode(' AND ', $conditions), $parameters];
    }

    /** Traduit les statuts métier en conditions SQL. */
    private function statusConditions(array $statuses): array
    {
        $conditions = [];
        $promotionCondition = self::ACTIVE_PROMOTION;

        if (in_array('promotion', $statuses, true)) {
            $conditions[] = "EXISTS (SELECT 1 FROM beneficier b INNER JOIN promotion pr ON pr.id_promotion = b.id_promotion WHERE b.id_produit = p.id_produit AND {$promotionCondition})";
        }

        if (in_array('new', $statuses, true)) {
            $conditions[] = 'p.date_creation >= DATE_SUB(NOW(), INTERVAL 30 DAY)';
        }

        if (in_array('limited', $statuses, true)) {
            $conditions[] = 'EXISTS (SELECT 1 FROM variante_produit limited_variant
                WHERE limited_variant.id_produit=p.id_produit
                  AND ' . $this->eligibleVariantSql('limited_variant') . '
                  AND limited_variant.stock BETWEEN 1 AND 5)';
        }

        return $conditions;
    }

    /** Construit un ordre stable à partir d'un tri autorisé. */
    private function sortSql(string $sort): string
    {
        // Le prix affiché tient compte de la meilleure promotion active.
        $effectivePrice = $this->catalogBasePriceSql() . ' * (1 - (COALESCE(reduction, 0) / 100))';

        return match ($sort) {
            'price-asc' => $effectivePrice . ' ASC, p.nom ASC, p.id_produit DESC',
            'price-desc' => $effectivePrice . ' DESC, p.nom ASC, p.id_produit DESC',
            'promotion' => 'reduction DESC, p.date_creation DESC, p.id_produit DESC',
            default => 'p.date_creation DESC, p.id_produit DESC',
        };
    }

    private function catalogEffectivePriceSql(): string
    {
        return $this->catalogBasePriceSql() . ' * (1 - (COALESCE(' . $this->promotionRateSql() . ', 0) / 100))';
    }

    /** Lie chaque valeur avec le type PDO adapté avant l'exécution. */
    private function bindParameters(\PDOStatement $statement, array $parameters): void
    {
        foreach ($parameters as $key => $value) {
            $statement->bindValue(':' . $key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
    }
}
