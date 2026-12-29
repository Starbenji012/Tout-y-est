<?php

declare(strict_types=1);
namespace App\Models;
use PDO;

require_once __DIR__ . '/CatalogVisibility.php';
require_once dirname(__DIR__) . '/services/PromotionService.php';

/** Lectures verrouillées et mouvements de stock sur la connexion de commande. */
final class ProductVariant
{
    public function __construct(private readonly PDO $database) {}

    public function lock(int $id): ?array
    {
        $query = $this->database->prepare('SELECT v.*, p.nom, p.statut AS produit_statut, c.statut AS categorie_statut FROM variante_produit v JOIN produit p ON p.id_produit = v.id_produit JOIN categorie c ON c.id_categorie = p.id_categorie WHERE v.id_variante = ? FOR UPDATE');
        $query->execute([$id]);
        $variant = $query->fetch() ?: null;
        if ($variant !== null) {
            $optionIds = [];
            $selection = [];
            if (CatalogVisibility::hasOptionsTable($this->database)) {
                $options = $this->database->prepare('SELECT id_option FROM option_produit WHERE id_produit=? ORDER BY id_option LOCK IN SHARE MODE');
                $options->execute([(int) $variant['id_produit']]);
                $optionIds = array_map('intval', $options->fetchAll(PDO::FETCH_COLUMN));

                $associations = $this->database->prepare(
                    'SELECT id_option,id_valeur FROM variante_valeur_option
                     WHERE id_variante=? AND id_produit=? ORDER BY id_option LOCK IN SHARE MODE',
                );
                $associations->execute([$id, (int) $variant['id_produit']]);
                foreach ($associations->fetchAll() as $association) {
                    $selection[(int) $association['id_option']] = (int) $association['id_valeur'];
                }
            }
            $variant['options_valid'] = CatalogVisibility::hasValidCombination(
                $optionIds,
                $selection,
                $variant['cle_combinaison'] === null ? null : (string) $variant['cle_combinaison'],
            );
        }
        return $variant;
    }

    public function reserve(int $id, int $quantity): bool
    {
        $query = $this->database->prepare('UPDATE variante_produit SET stock = stock - ? WHERE id_variante = ? AND stock >= ?');
        $query->execute([$quantity, $id, $quantity]);
        return $query->rowCount() === 1;
    }

    public function restore(int $id, int $quantity): void
    {
        $query = $this->database->prepare('UPDATE variante_produit SET stock = stock + ? WHERE id_variante = ?');
        $query->execute([$quantity, $id]);
        if ($query->rowCount() !== 1) throw new \RuntimeException('Variante de réservation introuvable.');
    }

    public function promotion(int $productId): string
    {
        return (new \App\Services\PromotionService($this->database))
            ->resolveForProducts([$productId])[$productId]['percentage'] ?? '0';
    }
}
