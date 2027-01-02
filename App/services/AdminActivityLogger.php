<?php
declare(strict_types=1);

namespace App\Services;

use PDO;

/** Append-only audit writer. Call inside the domain transaction whenever the write path has one. */
final class AdminActivityLogger
{
    public function __construct(private readonly PDO $database) {}

    public function record(?int $actorId, string $actorRole, string $action, string $targetType, ?int $targetId, string $summary, string $result = 'success'): void
    {
        if (!in_array($actorRole, ['admin','super_admin','system'], true)
            || preg_match('/^[a-z][a-z0-9_]{1,79}$/D', $action) !== 1
            || preg_match('/^[a-z][a-z0-9_]{1,39}$/D', $targetType) !== 1
            || !in_array($result, ['success','failure','refused'], true)) {
            throw new \InvalidArgumentException('Événement d’audit invalide.');
        }
        $safe = self::safeSummary($summary);
        $statement = $this->database->prepare(
            'INSERT INTO journal_activite_admin (id_auteur,role_auteur,action,type_cible,id_cible,resume,resultat,date_creation_utc)
             VALUES (:actor,:role,:action,:target_type,:target_id,:summary,:result,UTC_TIMESTAMP())',
        );
        $statement->execute(['actor'=>$actorId,'role'=>$actorRole,'action'=>$action,'target_type'=>$targetType,'target_id'=>$targetId,'summary'=>$safe,'result'=>$result]);
    }

    /** Avoid filling the append-only journal when one suspended session repeatedly retries a blocked route. */
    public function recordRouteRefusal(int $actorId, string $actorRole, string $path): void
    {
        $path = substr($path, 0, 160);
        $summary = 'Accès refusé à la route ' . $path . '; droits Admin suspendus.';
        $recent = $this->database->prepare(
            "SELECT 1 FROM journal_activite_admin WHERE id_auteur=:actor AND action='admin_route_access_refused' AND resultat='refused' AND resume=:summary AND date_creation_utc>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 5 MINUTE) LIMIT 1",
        );
        $recent->execute(['actor'=>$actorId,'summary'=>$summary]);
        if (!$recent->fetchColumn()) {
            $this->record($actorId, $actorRole, 'admin_route_access_refused', 'user', $actorId, $summary, 'refused');
        }
    }

    /** Redacts common credentials even if a future caller accidentally includes them in a human summary. */
    private static function safeSummary(string $value): string
    {
        $value = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[adresse masquée]', $value) ?? '';
        $value = preg_replace('/\b(password|mot_de_passe|token|secret|session)\s*[:=]\s*\S+/i', '$1=[masqué]', $value) ?? '';
        $value = preg_replace('/\b(?:[a-f0-9]{48,}|[A-Z0-9+\/_=-]{48,})\b/i', '[valeur masquée]', $value) ?? '';
        $value = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) ?? '';
        $value=trim($value);
        return function_exists('mb_substr')?mb_substr($value,0,500,'UTF-8'):substr($value,0,500);
    }
}
