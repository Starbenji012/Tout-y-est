# V1 — Suspension indépendante des accès Admin

Appliquer cette migration après `V1_super_admin_activity.sql`. Elle ajoute deux colonnes à `utilisateur` :

- `admin_access_suspended_at` : `NULL` signifie que les accès Admin ne sont pas suspendus; une date UTC signifie suspension.
- `admin_access_version` : version dédiée aux autorisations administratives. Elle est incrémentée à la suspension et au rétablissement.

Cette migration ne modifie ni `statut`, ni `auth_session_version`, ni les comptes, commandes, paniers ou favoris. Une session boutique reste donc valide lors d'une suspension administrative. Le serveur vérifie le rôle, le statut global et la suspension dans chaque garde Admin. L'autorisation Admin mémorise aussi `admin_access_version`; suspension et rétablissement invalident définitivement toute ancienne autorisation, même si les deux actions ont lieu avant la requête suivante. Le compte doit alors confirmer à nouveau son mot de passe.

`statut='inactif'` reste réservé aux comptes utilisateurs globalement désactivés et aux comptes Admin invités non encore activés; l'historique d'invitation distingue ces derniers. La révocation globale des sessions continue d'incrémenter uniquement `auth_session_version`.

La suspension/réactivation et la révocation globale sont journalisées dans `journal_activite_admin`, avec auteur et résultat. La suspension du dernier Super Admin actif non suspendu est refusée. La migration est additive et n'a pas été appliquée aux bases réelles dans ce lot.
