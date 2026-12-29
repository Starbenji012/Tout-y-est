# Promotions V1 - migration de socle

## Precontrole obligatoire

Avant application, verifier les campagnes historiques sans modifier leurs dates :

```sql
SELECT id_promotion, pourcentage, date_debut, date_fin, statut
FROM promotion
WHERE pourcentage <= 0 OR pourcentage >= 100 OR date_fin <= date_debut;
```

La migration refuse notamment les campagnes a 100 % lors du remplacement du CHECK. Il faut une decision metier explicite avant de corriger une telle ligne.

## Fuseau des lignes existantes

La migration ne convertit pas `date_debut` ni `date_fin` : leur fuseau historique n'est pas presume. Les campagnes existantes recoivent `dates_utc_confirmees = 0`, et leurs dates de creation/modification restent `NULL` (inconnues). Elles ne sont pas appliquees au calcul public/checkout tant qu'une validation ulterieure ne confirme pas leur origine et leur conversion vers UTC.

Les campagnes creees avec le futur parcours Admin devront convertir les champs `datetime-local` depuis `Africa/Kinshasa`, enregistrer les bornes, `date_creation_utc` et `date_mise_a_jour_utc` en UTC, puis poser `dates_utc_confirmees = 1`. Le CHECK refuse une confirmation UTC sans les deux metadonnees UTC. L'intervalle effectif est inclusif au debut et exclusif a la fin.

## Application

Appliquer explicitement `V1_promotions_foundation.sql` apres sauvegarde et precontrole. La migration est rejouable sur MariaDB 10.4+ et n'est pas lancee automatiquement par l'application. Elle cree l'association categorie, les index et les metadonnees UTC sans supprimer de campagne ni d'association produit.
