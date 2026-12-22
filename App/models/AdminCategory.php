<?php
declare(strict_types=1);

namespace App\Models;

use PDO;

require_once __DIR__ . '/CatalogVisibility.php';

/** Lectures et écritures Admin des catégories, séparées du catalogue public. */
final class AdminCategory
{
    public function __construct(private readonly PDO $database) {}

    public function listing(string $query = ''): array
    {
        $public = CatalogVisibility::publicProductSql($this->database);
        $sql = 'SELECT c.id_categorie,c.nom,c.slug,c.description,c.statut,COUNT(p.id_produit) AS product_count,
                       COALESCE(SUM(CASE WHEN p.id_produit IS NOT NULL AND '.$public.' THEN 1 ELSE 0 END),0) AS visible_product_count
                FROM categorie c LEFT JOIN produit p ON p.id_categorie=c.id_categorie';
        $params = [];
        if ($query !== '') {
            $sql .= ' WHERE c.nom LIKE :name_query OR c.slug LIKE :slug_query';
            $params['name_query'] = $params['slug_query'] = '%' . $query . '%';
        }
        $sql .= ' GROUP BY c.id_categorie,c.nom,c.slug,c.description,c.statut ORDER BY c.nom,c.id_categorie';
        $statement = $this->database->prepare($sql);
        $statement->execute($params);
        return $statement->fetchAll();
    }

    public function find(int $id): ?array
    {
        $statement = $this->database->prepare('SELECT id_categorie,nom,slug,description,statut FROM categorie WHERE id_categorie=?');
        $statement->execute([$id]);
        return $statement->fetch() ?: null;
    }

    public function slugExists(string $slug): bool
    {
        $statement = $this->database->prepare('SELECT 1 FROM categorie WHERE slug=? LIMIT 1');
        $statement->execute([$slug]);
        return $statement->fetchColumn() !== false;
    }

    public function productCounts(int $id): array
    {
        $public = CatalogVisibility::publicProductSql($this->database);
        $statement = $this->database->prepare('SELECT COUNT(*) AS associated,COALESCE(SUM(CASE WHEN '.$public.' THEN 1 ELSE 0 END),0) AS visible FROM produit p JOIN categorie c ON c.id_categorie=p.id_categorie WHERE p.id_categorie=?');
        $statement->execute([$id]);
        $row = $statement->fetch() ?: [];
        return ['associated'=>(int)($row['associated']??0),'visible'=>(int)($row['visible']??0)];
    }

    public function create(string $name, string $slug, string $description): int
    {
        $statement = $this->database->prepare("INSERT INTO categorie(nom,slug,description,statut) VALUES(?,?,?,'actif')");
        $statement->execute([$name,$slug,$description === '' ? null : $description]);
        return (int)$this->database->lastInsertId();
    }

    public function update(int $id, string $name, string $description): void
    {
        $statement = $this->database->prepare('UPDATE categorie SET nom=?,description=? WHERE id_categorie=?');
        $statement->execute([$name,$description === '' ? null : $description,$id]);
    }

    public function setStatus(int $id, string $status): void
    {
        $statement = $this->database->prepare('UPDATE categorie SET statut=? WHERE id_categorie=?');
        $statement->execute([$status,$id]);
    }
}
