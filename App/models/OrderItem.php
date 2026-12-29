<?php

declare(strict_types=1);
namespace App\Models;
use PDO;

final class OrderItem
{
    private ?bool $hasPromotionPercentageSnapshot = null;

    public function __construct(private readonly PDO $database) {}

    public function create(array $line): void
    {
        if ($this->supportsPromotionPercentageSnapshot()) {
            $query = $this->database->prepare('INSERT INTO ligne_commande (id_commande,id_produit,id_variante,nom_produit_snapshot,sku_snapshot,description_variante_snapshot,quantite,prix_unitaire_applique,remise_unitaire_appliquee,pourcentage_promotion_snapshot,total_ligne) VALUES (:order_id,:product_id,:variant_id,:name,:sku,:description,:quantity,:price,:discount,:promotion_percentage,:total)');
            $query->execute($line + ['promotion_percentage' => null]);
            return;
        }

        // Compatibilité transitoire avec une installation qui n'a pas encore reçu la migration.
        // La remise monétaire reste figée comme auparavant ; seul le taux exact ne peut pas l'être.
        $query = $this->database->prepare('INSERT INTO ligne_commande (id_commande,id_produit,id_variante,nom_produit_snapshot,sku_snapshot,description_variante_snapshot,quantite,prix_unitaire_applique,remise_unitaire_appliquee,total_ligne) VALUES (:order_id,:product_id,:variant_id,:name,:sku,:description,:quantity,:price,:discount,:total)');
        unset($line['promotion_percentage']);
        $query->execute($line);
    }

    public function forOrder(int $id): array
    {
        $query = $this->database->prepare('SELECT * FROM ligne_commande WHERE id_commande = ? ORDER BY id_variante');
        $query->execute([$id]);
        return $query->fetchAll();
    }

    public function lockForOrder(int $id): array
    {
        $query=$this->database->prepare('SELECT * FROM ligne_commande WHERE id_commande=? ORDER BY id_variante,id_ligne_commande FOR UPDATE');
        $query->execute([$id]);return $query->fetchAll();
    }

    private function supportsPromotionPercentageSnapshot(): bool
    {
        if ($this->hasPromotionPercentageSnapshot !== null) return $this->hasPromotionPercentageSnapshot;
        $query = $this->database->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=\'ligne_commande\' AND COLUMN_NAME=\'pourcentage_promotion_snapshot\'');
        $query->execute();
        return $this->hasPromotionPercentageSnapshot = (int) $query->fetchColumn() > 0;
    }
}
