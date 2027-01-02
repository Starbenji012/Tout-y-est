# Super Admin, invitations et journal — V1

Appliquer `V1_super_admin_activity.sql` après `V1_auth_security_hardening.sql`. Migration additive; elle ne change aucun compte existant et n’attribue aucun rôle. Tester/restaurer les tables sur une base isolée avant application à une base réelle.

## Rôles

- `client` : aucun accès Admin.
- `admin` : fonctions commerciales existantes.
- `super_admin` : mêmes fonctions commerciales, plus gestion des administrateurs et consultation du journal.

Les droits sont relus en base pour chaque requête Admin. Les mutations de gestion des accès demandent une confirmation du mot de passe dans les cinq dernières minutes. L’autorisation Admin continue d’expirer après 15 minutes d’inactivité.

La suspension des accès Admin est distincte de la désactivation complète du compte. Elle laisse le compte boutique, ses commandes, son panier, ses favoris et ses sessions personnelles actifs. La suspension et le rétablissement incrémentent une version dédiée aux accès Admin; toute autorisation Admin antérieure est invalidée, et le rétablissement exige une nouvelle confirmation du mot de passe. La révocation des sessions reste une opération indépendante qui invalide les sessions boutique et Admin. Voir `V1_admin_access_suspension.md` et appliquer sa migration après celle du présent document.

## Création initiale / récupération

Après migration et configuration SMTP valide, depuis la racine :

```powershell
php bin/bootstrap-super-admin.php --create "Nom" "Prenom" adresse@example.com
```

La commande refuse la création si un compte `super_admin` existe déjà. Elle crée un compte inactif, enregistre uniquement le hash SHA-256 d’un jeton aléatoire à usage unique, puis transmet un lien de 24 heures. Aucun mot de passe initial n’est fourni ni stocké en clair.

Pour initialiser le premier Super Admin à partir d’un compte Admin déjà actif, utiliser explicitement son identifiant :

```powershell
php bin/bootstrap-super-admin.php --promote-admin ID_ADMIN
```

Cette opération est refusée si l’identifiant ne correspond pas à un Admin actif ou si un compte `super_admin` existe déjà. Elle conserve l’identifiant, les informations personnelles et le hash du mot de passe, change uniquement le rôle et incrémente `auth_session_version` afin de révoquer les anciennes sessions. Elle est transactionnelle, ne crée pas d’invitation et n’envoie aucun e-mail. Le journal indique une origine CLI sans attribuer l’action à un utilisateur.

En cas de perte d’accès au seul Super Admin (aucun autre Super Admin actif), récupération contrôlée : l’opérateur disposant des identifiants DB locaux/serveur indiqués par la configuration peut révoquer la session du compte ciblé, qui repasse inactif jusqu’à définition d’un nouveau mot de passe. La commande refuse si un autre Super Admin actif existe.

```powershell
php bin/bootstrap-super-admin.php --recover adresse@example.com
```

Après acceptation, se connecter puis confirmer le mot de passe pour entrer en Administration. Ne pas mettre le lien d’invitation dans un ticket ou un journal. Si plusieurs Super Admin existent, une personne encore autorisée doit utiliser le renvoi/réactivation normal; le mode de récupération CLI est volontairement refusé.

## Invitation et correction d’adresse

Depuis **Admin → Administrateurs**, un Super Admin peut inviter un nouvel Admin. Le message français indique que le destinataire choisit lui-même son mot de passe; le compte reste inactif jusque-là. Une même adresse ne crée jamais un second compte. L’interface distingue une invitation expirée, un échec SMTP connu et l’acceptation du message par le serveur (qui ne garantit pas sa réception).

Le renvoi se fait après confirmation explicite, invalide immédiatement le lien précédent et est limité à une tentative par période de 60 secondes. Pour un compte Admin inactif qui n’a jamais accepté d’invitation, **Modifier l’adresse e-mail** conserve le même identifiant, exige la nouvelle adresse deux fois et une confirmation, révoque les liens précédents et journalise l’opération. Une nouvelle invitation peut ensuite être envoyée à cette adresse. Un compte ayant déjà accepté son invitation ne peut pas passer par cette correction.

Le destinataire ouvre le lien unique dans les 24 heures, choisit puis confirme un mot de passe (au moins 8 caractères, avec une lettre et un chiffre), et le compte est activé seulement après validation. Le lien est alors consommé; l’écran confirme l’activation et renvoie vers la connexion. Une invitation expirée, révoquée, déjà utilisée ou inconnue est refusée. La durée s’applique aux invitations créées ou renouvelées après la mise à jour; les invitations déjà émises conservent leur échéance enregistrée.

`APP_URL` doit désigner l’adresse réellement accessible du site. En développement, `http://localhost:8000` convient pour ouvrir le lien sur la même machine seulement; un autre appareil ne peut pas joindre son propre `localhost` vers le PC de développement. En production, une adresse publique HTTPS est requise. Les notifications de non-distribution émises ensuite par Gmail ou un autre fournisseur sont hors du contrôle de l’application.

## Journal

`journal_activite_admin` est append-only au niveau applicatif : aucune route de modification/suppression n’est exposée. Les actions enregistrées incluent les comptes/invitations, création/modification des produits, prix/stock, galeries photos, catégories, promotions et zones/tarifs. Le journal des commandes reste la source pour livraison, paiement, annulation et réclamation afin d’éviter les duplications. Les résumés excluent adresse e-mail, mot de passe, token, session et données SMTP. Les auteurs sont conservés par un instantané de rôle; la suppression d’un utilisateur met uniquement `id_auteur` à `NULL` (les comptes Admin ne sont pas supprimables via l’interface).

Conserver les entrées selon la politique légale et opérationnelle de l’exploitant; V1 n’effectue aucune purge automatique.
