<?php
declare(strict_types=1);
namespace App\Models;

use PDO;

/** Contrat public : seul un état explicitement actif autorise l'exposition. */
final class CatalogVisibility
{
    public static function isActive(string $status): bool
    {
        return in_array(strtolower($status), ['actif', 'active'], true);
    }

    /** Expression interne uniquement, jamais un nom de colonne fourni par le client. */
    public static function activeSql(string $column): string
    {
        return "LOWER($column) IN ('actif', 'active')";
    }

    public static function productSql(): string
    {
        return self::activeSql('p.statut') . ' AND ' . self::activeSql('c.statut');
    }

    /** Garde les lectures compatibles avec les installations antérieures à S1.16. */
    public static function hasOptionsTable(PDO $database): bool
    {
        $variantColumns = $database->query('SHOW COLUMNS FROM variante_produit')->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('cle_combinaison', $variantColumns, true)) {
            return false;
        }

        foreach (['option_produit', 'valeur_option_produit', 'variante_valeur_option'] as $table) {
            if ($database->query("SHOW TABLES LIKE '{$table}'")->fetchColumn() === false) {
                return false;
            }
        }

        return true;
    }

    /** Expression SQL interne vérifiant identité, appartenance et complétude d'une variante. */
    public static function combinationSql(PDO $database, string $variantAlias, string $productAlias): string
    {
        if (!self::hasOptionsTable($database)) {
            return '1=1';
        }

        $hasOptions = "EXISTS (SELECT 1 FROM option_produit combination_option
            WHERE combination_option.id_produit={$productAlias}.id_produit)";

        return "(
            (NOT {$hasOptions}
                AND ({$variantAlias}.cle_combinaison IS NULL OR {$variantAlias}.cle_combinaison='simple'))
            OR
            ({$hasOptions}
                AND {$variantAlias}.cle_combinaison IS NOT NULL
                AND {$variantAlias}.cle_combinaison<>'simple'
                AND (SELECT COUNT(*) FROM option_produit expected_option
                     WHERE expected_option.id_produit={$productAlias}.id_produit)
                    = (SELECT COUNT(*) FROM variante_valeur_option selected_option
                       WHERE selected_option.id_variante={$variantAlias}.id_variante
                         AND selected_option.id_produit={$productAlias}.id_produit)
                AND {$variantAlias}.cle_combinaison = (
                    SELECT GROUP_CONCAT(CONCAT(selected_option.id_option, ':', selected_option.id_valeur)
                                        ORDER BY selected_option.id_option SEPARATOR '|')
                    FROM variante_valeur_option selected_option
                    WHERE selected_option.id_variante={$variantAlias}.id_variante
                      AND selected_option.id_produit={$productAlias}.id_produit
                )
            )
        )";
    }

    /** Une variante à options n'est vendable publiquement qu'avec un prix USD défini. */
    public static function validVariantSql(PDO $database, string $variantAlias, string $productAlias): string
    {
        $combination = self::combinationSql($database, $variantAlias, $productAlias);
        if (!self::hasOptionsTable($database)) {
            return $combination;
        }

        return '(' . $combination . ' AND (NOT EXISTS (
            SELECT 1 FROM option_produit priced_option
            WHERE priced_option.id_produit=' . $productAlias . '.id_produit
        ) OR ' . $variantAlias . ".devise_reference='USD'))";
    }

    /** Clé canonique partagée avec ProductVariantWriter. */
    public static function combinationKey(array $selection): string
    {
        ksort($selection, SORT_NUMERIC);
        $parts = [];
        foreach ($selection as $optionId => $valueId) {
            $parts[] = (int) $optionId . ':' . (int) $valueId;
        }
        return implode('|', $parts);
    }

    /** Vérifie qu'une combinaison client correspond à chaque option enregistrée exactement une fois. */
    public static function hasValidCombination(array $optionIds, array $selection, ?string $key): bool
    {
        if ($optionIds === []) {
            return $selection === [] && ($key === null || $key === 'simple');
        }

        $expected = array_map('intval', $optionIds);
        $actual = array_map('intval', array_keys($selection));
        sort($expected, SORT_NUMERIC);
        sort($actual, SORT_NUMERIC);

        return $expected === $actual
            && $key !== null
            && $key !== 'simple'
            && self::combinationKey($selection) === $key;
    }

    public static function publicProductSql(PDO $database): string
    {
        return self::productSql()
            . ' AND EXISTS (SELECT 1 FROM variante_produit public_variant
                WHERE public_variant.id_produit=p.id_produit
                  AND ' . self::activeSql('public_variant.statut')
            . ' AND ' . self::validVariantSql($database, 'public_variant', 'p') . ')';
    }
}
