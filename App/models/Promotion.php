<?php
declare(strict_types=1);

namespace App\Models;

use PDO;

/** Lectures et écritures transactionnelles des campagnes de promotion. */
final class Promotion
{
    public function __construct(private readonly PDO $database) {}

    public function utcNow(): string
    {
        return (string)$this->database->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
    }

    public function page(string $query, string $status, int $page, int $limit, string $now): array
    {
        $where = [];
        $params = [];
        if ($query !== '') {
            $where[] = '(pr.nom LIKE :campaign_query OR EXISTS (SELECT 1 FROM beneficier b JOIN produit p ON p.id_produit=b.id_produit WHERE b.id_promotion=pr.id_promotion AND p.nom LIKE :product_query) OR EXISTS (SELECT 1 FROM promotion_categorie pc JOIN categorie c ON c.id_categorie=pc.id_categorie WHERE pc.id_promotion=pr.id_promotion AND c.nom LIKE :category_query))';
            $params['campaign_query'] = $params['product_query'] = $params['category_query'] = '%' . $query . '%';
        }
        $statusSql = "CASE WHEN pr.statut <> 'actif' THEN 'desactivee' WHEN pr.dates_utc_confirmees <> 1 THEN 'dates_a_confirmer' WHEN pr.date_fin <= :state_now_end THEN 'terminee' WHEN pr.date_debut > :state_now_start THEN 'programmee' ELSE 'en_cours' END";
        if ($status !== '') {
            $where[] = match ($status) {
                'desactivee' => "pr.statut <> 'actif'",
                'dates_a_confirmer' => "pr.statut = 'actif' AND pr.dates_utc_confirmees <> 1",
                'terminee' => "pr.statut = 'actif' AND pr.dates_utc_confirmees = 1 AND pr.date_fin <= :filter_end",
                'programmee' => "pr.statut = 'actif' AND pr.dates_utc_confirmees = 1 AND pr.date_fin > :filter_end AND pr.date_debut > :filter_start",
                'en_cours' => "pr.statut = 'actif' AND pr.dates_utc_confirmees = 1 AND pr.date_debut <= :filter_start AND pr.date_fin > :filter_end",
                default => '1=1',
            };
            if (in_array($status, ['terminee', 'programmee', 'en_cours'], true)) $params['filter_end'] = $now;
            if (in_array($status, ['programmee', 'en_cours'], true)) $params['filter_start'] = $now;
        }
        $whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $count = $this->database->prepare('SELECT COUNT(*) FROM promotion pr' . $whereSql);
        foreach ($params as $key => $value) $count->bindValue(':' . $key, $value);
        $count->execute();
        $total = (int)$count->fetchColumn();
        $pages = max(1, (int)ceil($total / $limit));
        $page = min(max(1, $page), $pages);
        $sql = 'SELECT pr.id_promotion,pr.nom,pr.pourcentage,pr.date_debut,pr.date_fin,pr.statut,pr.dates_utc_confirmees,' . $statusSql . ' AS calculated_status FROM promotion pr' . $whereSql . ' ORDER BY pr.date_creation_utc DESC,pr.id_promotion DESC LIMIT :limit OFFSET :offset';
        $statement = $this->database->prepare($sql);
        foreach ($params as $key => $value) $statement->bindValue(':' . $key, $value);
        $statement->bindValue(':state_now_end', $now);
        $statement->bindValue(':state_now_start', $now);
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->bindValue(':offset', ($page - 1) * $limit, PDO::PARAM_INT);
        $statement->execute();
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $this->attachTargetSummaries($rows);
        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    public function find(int $id, bool $lock = false): ?array
    {
        $statement = $this->database->prepare('SELECT id_promotion,nom,pourcentage,date_debut,date_fin,statut,date_creation_utc,date_mise_a_jour_utc,dates_utc_confirmees FROM promotion WHERE id_promotion=:id' . ($lock ? ' FOR UPDATE' : ''));
        $statement->execute(['id' => $id]);
        return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function productTargets(int $id): array
    {
        $statement = $this->database->prepare('SELECT id_produit FROM beneficier WHERE id_promotion=:id ORDER BY id_produit');
        $statement->execute(['id' => $id]);
        return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    public function categoryTargets(int $id): array
    {
        $statement = $this->database->prepare('SELECT id_categorie FROM promotion_categorie WHERE id_promotion=:id ORDER BY id_categorie');
        $statement->execute(['id' => $id]);
        return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    public function categories(): array
    {
        return $this->database->query('SELECT id_categorie,nom,statut FROM categorie ORDER BY nom,id_categorie')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function products(string $query = '', int $limit = 30): array
    {
        $statement = $this->database->prepare('SELECT p.id_produit,p.nom,p.statut,c.nom AS category_name FROM produit p LEFT JOIN categorie c ON c.id_categorie=p.id_categorie WHERE (:query_empty = 1 OR p.nom LIKE :name_query OR p.id_produit = :exact_id) ORDER BY p.nom,p.id_produit LIMIT :limit');
        $exact = ctype_digit($query) && $query !== '' ? (int)$query : 0;
        $statement->bindValue(':query_empty', $query === '' ? 1 : 0, PDO::PARAM_INT);
        $statement->bindValue(':name_query', '%' . $query . '%');
        $statement->bindValue(':exact_id', $exact, PDO::PARAM_INT);
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->execute();
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public function productsByIds(array $ids): array
    {
        if ($ids === []) return [];
        $params = [];
        $marks = [];
        foreach (array_values($ids) as $index => $id) {
            $key = 'id_' . $index;
            $marks[] = ':' . $key;
            $params[$key] = (int)$id;
        }
        $statement = $this->database->prepare('SELECT p.id_produit,p.nom,p.statut,c.nom AS category_name FROM produit p LEFT JOIN categorie c ON c.id_categorie=p.id_categorie WHERE p.id_produit IN (' . implode(',', $marks) . ') ORDER BY p.nom,p.id_produit');
        $statement->execute($params);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public function targetExists(string $type, array $productIds, ?int $categoryId): bool
    {
        if ($type === 'category') {
            $statement = $this->database->prepare('SELECT id_categorie FROM categorie WHERE id_categorie=:id LOCK IN SHARE MODE');
            $statement->execute(['id' => $categoryId]);
            return $statement->fetchColumn() !== false;
        }
        if ($productIds === []) return false;
        $marks = [];
        $params = [];
        foreach ($productIds as $index => $id) { $key = 'id_' . $index; $marks[] = ':' . $key; $params[$key] = $id; }
        $statement = $this->database->prepare('SELECT id_produit FROM produit WHERE id_produit IN (' . implode(',', $marks) . ') ORDER BY id_produit LOCK IN SHARE MODE');
        $statement->execute($params);
        return count($statement->fetchAll(PDO::FETCH_COLUMN)) === count($productIds);
    }

    public function overlaps(string $type, array $productIds, ?int $categoryId, string $start, string $end, ?int $excludeId): array
    {
        if ($type === 'category') {
            $proposed = 'SELECT id_produit FROM produit WHERE id_categorie=:target_category';
            $targetParams = ['target_category' => $categoryId];
        } else {
            $marks = [];
            $targetParams = [];
            foreach ($productIds as $index => $id) { $key = 'target_' . $index; $marks[] = ':' . $key; $targetParams[$key] = $id; }
            $proposed = 'SELECT id_produit FROM produit WHERE id_produit IN (' . implode(',', $marks) . ')';
        }
        $existing = '(SELECT b.id_promotion,b.id_produit FROM beneficier b UNION SELECT pc.id_promotion,p.id_produit FROM promotion_categorie pc JOIN produit p ON p.id_categorie=pc.id_categorie)';
        $sql = 'SELECT pr.id_promotion,pr.nom,COUNT(DISTINCT existing_target.id_produit) AS overlapping_products FROM promotion pr JOIN ' . $existing . ' existing_target ON existing_target.id_promotion=pr.id_promotion JOIN (' . $proposed . ') proposed_target ON proposed_target.id_produit=existing_target.id_produit WHERE pr.statut=:active_status AND pr.dates_utc_confirmees=1 AND pr.date_debut < :new_end AND pr.date_fin > :new_start';
        $params = $targetParams + ['active_status' => 'actif', 'new_end' => $end, 'new_start' => $start];
        if ($excludeId !== null) { $sql .= ' AND pr.id_promotion <> :exclude_id'; $params['exclude_id'] = $excludeId; }
        $sql .= ' GROUP BY pr.id_promotion,pr.nom ORDER BY pr.id_promotion LIMIT 5';
        $statement = $this->database->prepare($sql);
        $statement->execute($params);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public function create(string $name, string $percentage, string $start, string $end, string $now): int
    {
        $statement = $this->database->prepare("INSERT INTO promotion(nom,pourcentage,date_debut,date_fin,statut,date_creation_utc,date_mise_a_jour_utc,dates_utc_confirmees) VALUES(:name,:percentage,:start,:end,'actif',:created,:updated,1)");
        $statement->execute(['name' => $name, 'percentage' => $percentage, 'start' => $start, 'end' => $end, 'created' => $now, 'updated' => $now]);
        return (int)$this->database->lastInsertId();
    }

    public function update(int $id, string $name, string $percentage, string $start, string $end, string $now): void
    {
        $statement = $this->database->prepare('UPDATE promotion SET nom=:name,pourcentage=:percentage,date_debut=:start,date_fin=:end,date_mise_a_jour_utc=:updated,dates_utc_confirmees=1 WHERE id_promotion=:id');
        $statement->execute(['name' => $name, 'percentage' => $percentage, 'start' => $start, 'end' => $end, 'updated' => $now, 'id' => $id]);
    }

    public function replaceTargets(int $id, string $type, array $productIds, ?int $categoryId): void
    {
        $deleteProducts = $this->database->prepare('DELETE FROM beneficier WHERE id_promotion=:id');
        $deleteProducts->execute(['id' => $id]);
        $deleteCategories = $this->database->prepare('DELETE FROM promotion_categorie WHERE id_promotion=:id');
        $deleteCategories->execute(['id' => $id]);
        if ($type === 'category') {
            $insert = $this->database->prepare('INSERT INTO promotion_categorie(id_promotion,id_categorie) VALUES(:promotion,:category)');
            $insert->execute(['promotion' => $id, 'category' => $categoryId]);
            return;
        }
        $insert = $this->database->prepare('INSERT INTO beneficier(id_promotion,id_produit) VALUES(:promotion,:product)');
        foreach ($productIds as $productId) $insert->execute(['promotion' => $id, 'product' => $productId]);
    }

    public function setStatus(int $id, string $status): void
    {
        $statement = $this->database->prepare('UPDATE promotion SET statut=:status,date_mise_a_jour_utc=UTC_TIMESTAMP() WHERE id_promotion=:id');
        $statement->execute(['status' => $status, 'id' => $id]);
    }

    private function attachTargetSummaries(array &$rows): void
    {
        if ($rows === []) return;
        $ids = array_map(static fn(array $row): int => (int)$row['id_promotion'], $rows);
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $products = $this->database->prepare('SELECT id_promotion,COUNT(*) AS amount FROM beneficier WHERE id_promotion IN (' . $marks . ') GROUP BY id_promotion');
        $products->execute($ids);
        $productCounts = [];
        foreach ($products->fetchAll(PDO::FETCH_ASSOC) as $row) $productCounts[(int)$row['id_promotion']] = (int)$row['amount'];
        $categories = $this->database->prepare('SELECT pc.id_promotion,c.nom FROM promotion_categorie pc JOIN categorie c ON c.id_categorie=pc.id_categorie WHERE pc.id_promotion IN (' . $marks . ') ORDER BY c.nom,c.id_categorie');
        $categories->execute($ids);
        $categoryNames = [];
        foreach ($categories->fetchAll(PDO::FETCH_ASSOC) as $row) $categoryNames[(int)$row['id_promotion']][] = (string)$row['nom'];
        foreach ($rows as &$row) {
            $parts = [];
            $id = (int)$row['id_promotion'];
            if (($productCounts[$id] ?? 0) > 0) $parts[] = ($productCounts[$id] === 1 ? '1 produit' : $productCounts[$id] . ' produits');
            if (($categoryNames[$id] ?? []) !== []) $parts[] = 'Catégorie : ' . implode(', ', $categoryNames[$id]);
            $row['target_summary'] = $parts === [] ? 'Aucune cible' : implode(' · ', $parts);
        }
        unset($row);
    }
}
