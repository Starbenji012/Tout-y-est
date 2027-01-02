<?php
declare(strict_types=1);

namespace App\Models;

use PDO;

final class AdminActivityLog
{
    public function __construct(private readonly PDO $database) {}

    public function actions(): array
    {
        return $this->database->query('SELECT DISTINCT action FROM journal_activite_admin ORDER BY action')->fetchAll(PDO::FETCH_COLUMN);
    }

    public function page(string $query, string $action, string $fromUtc, string $toExclusiveUtc, int $page, int $pageSize = 25): array
    {
        $where = ['1=1']; $params = [];
        if ($query !== '') { $where[] = '(CAST(a.id_auteur AS CHAR)=:author_id OR u.nom LIKE :author_name OR u.prenom LIKE :author_first)'; $params += ['author_id'=>$query,'author_name'=>'%'.$query.'%','author_first'=>'%'.$query.'%']; }
        if ($action !== '') { $where[] = 'a.action=:action'; $params['action'] = $action; }
        if ($fromUtc !== '') { $where[] = 'a.date_creation_utc>=:from_utc'; $params['from_utc'] = $fromUtc; }
        if ($toExclusiveUtc !== '') { $where[] = 'a.date_creation_utc<:to_exclusive_utc'; $params['to_exclusive_utc'] = $toExclusiveUtc; }
        $clause = implode(' AND ', $where);
        $count = $this->database->prepare('SELECT COUNT(*) FROM journal_activite_admin a LEFT JOIN utilisateur u ON u.id_utilisateur=a.id_auteur WHERE '.$clause);
        $count->execute($params); $total = (int)$count->fetchColumn();
        $statement = $this->database->prepare('SELECT a.id_activite,a.id_auteur,a.role_auteur,a.action,a.type_cible,a.id_cible,a.resume,a.resultat,a.date_creation_utc,u.nom,u.prenom FROM journal_activite_admin a LEFT JOIN utilisateur u ON u.id_utilisateur=a.id_auteur WHERE '.$clause.' ORDER BY a.date_creation_utc DESC,a.id_activite DESC LIMIT :limit OFFSET :offset');
        foreach ($params as $key=>$value) $statement->bindValue(':'.$key,$value);
        $statement->bindValue(':limit',$pageSize,PDO::PARAM_INT); $statement->bindValue(':offset',($page-1)*$pageSize,PDO::PARAM_INT); $statement->execute();
        return ['rows'=>$statement->fetchAll(),'total'=>$total,'page'=>$page,'pageSize'=>$pageSize,'pages'=>max(1,(int)ceil($total/$pageSize))];
    }
}
