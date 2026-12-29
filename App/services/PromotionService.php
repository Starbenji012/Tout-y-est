<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;

/** Règles communes de résolution des campagnes et conversion des dates Admin. */
final class PromotionService
{
    private const KINSHASA = 'Africa/Kinshasa';
    private const UTC = 'UTC';

    public function __construct(private readonly PDO $database)
    {
    }

    /** Dates locales HTML interprétées en Kinshasa puis converties en UTC. */
    public static function adminDateToUtc(string $value): string
    {
        $withSeconds = preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/D', $value) === 1;
        $format = $withSeconds ? '!Y-m-d\\TH:i:s' : '!Y-m-d\\TH:i';
        $expected = $withSeconds ? 'Y-m-d\\TH:i:s' : 'Y-m-d\\TH:i';
        $date = DateTimeImmutable::createFromFormat($format, $value, new DateTimeZone(self::KINSHASA));
        $errors = DateTimeImmutable::getLastErrors();

        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format($expected) !== $value) {
            throw new InvalidArgumentException('Date ou heure invalide.');
        }

        return $date->setTimezone(new DateTimeZone(self::UTC))->format('Y-m-d H:i:s');
    }

    /** Valide des limites déjà normalisées en UTC. */
    public static function validateUtcPeriod(string $start, string $end): void
    {
        if ($start === '' || $end === '' || $end <= $start) {
            throw new InvalidArgumentException('La fin doit être postérieure au début.');
        }
    }

    /** DECIMAL(5,2), strictement compris entre 0 et 100, sans float. */
    public static function normalizePercentage(string $value): string
    {
        $value = trim($value);
        if (!preg_match('/^(?:0|[1-9][0-9]?)(?:\.[0-9]{1,2})?$/D', $value)) {
            throw new InvalidArgumentException('Le pourcentage doit être un nombre entre 0 et 100, avec au plus deux décimales.');
        }

        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        $basisPoints = ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
        if ($basisPoints < 1 || $basisPoints >= 10000) {
            throw new InvalidArgumentException('Le pourcentage doit être strictement supérieur à 0 et inférieur à 100.');
        }

        return sprintf('%d.%02d', intdiv($basisPoints, 100), $basisPoints % 100);
    }

    public static function displayPercentage(string $value): string
    {
        return rtrim(rtrim($value, '0'), '.');
    }

    /** Cibles produit + catégorie, avec ordre stable et période [début, fin). */
    public static function bestCampaignsSql(bool $useDatabaseUtcClock = false): string
    {
        $start = $useDatabaseUtcClock ? 'UTC_TIMESTAMP()' : ':promotion_start';
        $end = $useDatabaseUtcClock ? 'UTC_TIMESTAMP()' : ':promotion_end';

        return "SELECT ranked.id_produit, ranked.id_promotion, ranked.nom, ranked.pourcentage, ranked.date_fin
            FROM (
                SELECT eligible.id_produit, eligible.id_promotion, eligible.nom, eligible.pourcentage, eligible.date_fin,
                       ROW_NUMBER() OVER (
                           PARTITION BY eligible.id_produit
                           ORDER BY eligible.pourcentage DESC, eligible.date_fin DESC, eligible.id_promotion ASC
                       ) AS promotion_rank
                FROM (" . self::eligibleCampaignRowsSql($start, $end) . ") eligible
            ) ranked
            WHERE ranked.promotion_rank=1";
    }

    /** Candidats dédupliqués et filtrés ; partagé par le ranking et le checkout. */
    private static function eligibleCampaignRowsSql(string $start, string $end): string
    {
        return 'SELECT target.id_produit, pr.id_promotion, pr.nom, pr.pourcentage, pr.date_fin FROM '
            . self::targetProductsSql() . ' target INNER JOIN promotion pr ON pr.id_promotion=target.id_promotion '
            . self::eligibilityPredicateSql($start, $end);
    }

    private static function targetProductsSql(): string
    {
        return "(
            SELECT benefit.id_produit, benefit.id_promotion FROM beneficier benefit
            UNION
            SELECT product_target.id_produit, category_target.id_promotion
            FROM promotion_categorie category_target
            INNER JOIN produit product_target ON product_target.id_categorie=category_target.id_categorie
        )";
    }

    private static function eligibilityPredicateSql(string $start, string $end): string
    {
        return "WHERE pr.statut='actif' AND pr.dates_utc_confirmees=1
            AND pr.date_debut <= {$start} AND {$end} < pr.date_fin";
    }

    /** Une seule requête traite les lignes d'une commande au même instant UTC. */
    public function resolveForProducts(array $productIds, ?DateTimeImmutable $at = null): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $productIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $instant = ($at ?? new DateTimeImmutable('now', new DateTimeZone(self::UTC)))
            ->setTimezone(new DateTimeZone(self::UTC))->format('Y-m-d H:i:s');
        $placeholders = [];
        foreach ($ids as $index => $_id) {
            $placeholders[] = ':product_' . $index;
        }

        $sql = 'SELECT target.id_produit, pr.id_promotion, pr.nom, pr.pourcentage, pr.date_fin FROM '
            . self::targetProductsSql() . ' target INNER JOIN promotion pr ON pr.id_promotion=target.id_promotion '
            . self::eligibilityPredicateSql(':promotion_start', ':promotion_end')
            . ' AND target.id_produit IN (' . implode(',', $placeholders) . ')'
            . ' ORDER BY target.id_produit, pr.pourcentage DESC, pr.date_fin DESC, pr.id_promotion ASC'
            . ' LOCK IN SHARE MODE';
        $query = $this->database->prepare($sql);
        $query->bindValue(':promotion_start', $instant);
        $query->bindValue(':promotion_end', $instant);
        foreach ($ids as $index => $id) {
            $query->bindValue(':product_' . $index, $id, PDO::PARAM_INT);
        }
        $query->execute();

        $promotions = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $productId = (int) $row['id_produit'];
            if (isset($promotions[$productId])) continue;
            $promotions[$productId] = [
                'id' => (int) $row['id_promotion'],
                'name' => (string) $row['nom'],
                'percentage' => (string) $row['pourcentage'],
                'endsAtUtc' => (string) $row['date_fin'],
            ];
        }

        return $promotions;
    }
}
