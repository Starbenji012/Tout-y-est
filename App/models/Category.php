<?php

declare(strict_types=1);

namespace App\Models;

use PDO;

require_once __DIR__ . '/CatalogVisibility.php';

/** Lit les catégories actives et leur éventuelle hiérarchie en base. */
final class Category
{
    private ?array $columns = null;

    /** Reçoit la connexion PDO centralisée. */
    public function __construct(private readonly PDO $database)
    {
    }

    /** Retourne les catégories actives sous une forme exploitable par la navigation. */
    public function findActiveHierarchy(): array
    {
        $columns = $this->columns();
        $parentColumn = $this->firstAvailableColumn([
            'id_categorie_parent',
            'id_categorie_parente',
            'id_parent',
            'parent_id',
            'categorie_parent_id',
            'parent_categorie_id',
        ]);
        $statusCondition = in_array('statut', $columns, true)
            ? ' WHERE ' . CatalogVisibility::activeSql('category.statut')
            : '';
        $parentSelect = $parentColumn !== null
            ? 'category.`' . $parentColumn . '` AS parent_id'
            : 'NULL AS parent_id';
        $productVisibility = CatalogVisibility::activeSql('p.statut');
        if (in_array('statut', $columns, true)) {
            $productVisibility .= ' AND ' . CatalogVisibility::activeSql('product_category.statut');
        }
        $productVisibility .= ' AND EXISTS (
            SELECT 1 FROM variante_produit public_variant
            WHERE public_variant.id_produit=p.id_produit
              AND ' . CatalogVisibility::activeSql('public_variant.statut')
            . ' AND ' . CatalogVisibility::validVariantSql($this->database, 'public_variant', 'p') . ')';
        $statement = $this->database->query(
            'SELECT category.id_categorie, category.nom, category.slug, ' . $parentSelect . ',
                    (SELECT COUNT(*) FROM produit p
                     INNER JOIN categorie product_category ON product_category.id_categorie=p.id_categorie
                     WHERE p.id_categorie = category.id_categorie
                       AND ' . $productVisibility . ') AS product_count
             FROM categorie category' . $statusCondition . '
             ORDER BY category.nom',
        );

        return $statement->fetchAll();
    }

    /** Détecte les colonnes réellement disponibles dans la table des catégories. */
    private function columns(): array
    {
        if ($this->columns === null) {
            $this->columns = $this->database
                ->query('SHOW COLUMNS FROM categorie')
                ->fetchAll(PDO::FETCH_COLUMN);
        }

        return $this->columns;
    }

    /** Choisit la première colonne compatible parmi plusieurs noms possibles. */
    private function firstAvailableColumn(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (in_array($candidate, $this->columns(), true)) {
                return $candidate;
            }
        }

        return null;
    }
}
