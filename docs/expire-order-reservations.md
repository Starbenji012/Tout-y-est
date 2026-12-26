# Expiration des réservations de commandes

La commande `bin/expire-order-reservations.php` est un point d'entrée CLI vers
`OrderService::expireReservations()`. Elle ne contient aucune règle métier
d'expiration : les transactions, verrous, statuts et restitutions exactement
une fois restent ceux du service. La limite par passage est de 100 commandes
par défaut, configurable entre 1 et 1000.

```sh
php bin/expire-order-reservations.php
php bin/expire-order-reservations.php 250
```

La commande utilise la configuration existante de `Config/database.php`
(variables d'environnement prioritaires, puis `.env`). Garder les identifiants
hors des arguments de commande et des journaux.

## Planification Windows locale (à configurer manuellement)

Dans le Planificateur de tâches Windows, créer une tâche uniquement après
autorisation et choisir une fréquence raisonnable, par exemple toutes les
5 minutes :

- Programme : `C:\php\php.exe`
- Arguments : `"C:\chemin\vers\tout-y-est\bin\expire-order-reservations.php" 100`
- Démarrer dans : `C:\chemin\vers\tout-y-est`

Remplacer le chemin par celui du dépôt local. Vérifier que le PHP CLI utilise
les extensions et la configuration de base de données attendues. Ce document
ne crée ni n'active de tâche Windows.

## Planification cron en production (à configurer manuellement)

Après validation de l'environnement PHP, des variables de connexion et du
chemin de déploiement, une entrée cron possible est :

```cron
*/5 * * * * /usr/bin/php /var/www/tout-y-est/bin/expire-order-reservations.php 100 >> /var/log/tout-y-est-expirations.log 2>&1
```

Adapter les chemins et confier la configuration des variables d'environnement
au mécanisme de secrets de l'hébergement. Cette documentation n'active aucun
cron. Un passage répété est sûr : le service ne cible que les commandes encore
`en_attente_paiement` dont l'échéance est atteinte, et refuse une restitution
si le stock a déjà été rendu ou si la commande a changé d'état.
