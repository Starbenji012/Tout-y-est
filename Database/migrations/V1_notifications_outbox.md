# Notifications de commande — Outbox V1

Appliquer `V1_notifications_outbox.sql` une fois sur chaque base autorisée avant d'activer les notifications. La table ajoute uniquement des intentions d'e-mail; elle ne réécrit ni commande, ni paiement, ni livraison.

Configuration (variables d'environnement ou `.env` local ignoré par Git) :

- `MAIL_TRANSPORT=smtp`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION`, `MAIL_FROM_ADDRESS` et `MAIL_FROM_NAME` : transport SMTP existant.
- `MANAGER_EMAIL` : boîte de réception du gérant, distincte de l'adresse d'expédition.
- `CONTACT_WHATSAPP` : numéro international du gérant; le lien est masqué si la valeur ne donne pas un numéro de 7 à 15 chiffres.

Le worker n'est pas planifié ni activé automatiquement. Il traite au plus 500 messages par exécution; chaque message dispose de 5 tentatives, séparées par 1, 5, 15 puis 60 minutes. Le verrou expire après 5 minutes afin qu'un autre worker puisse reprendre un processus interrompu.

## Windows local

Créer une tâche dans le Planificateur Windows avec un déclenchement périodique (par exemple toutes les minutes), programme `C:\php\php.exe`, argument `bin\process-notification-outbox.php 50`, et « Démarrer dans » réglé sur le dossier racine du projet. Ne pas activer cette tâche avant validation de l'hébergement et de la configuration SMTP.

## Linux / cron en production

Après validation du chemin PHP et du répertoire de déploiement, une entrée cron peut appeler chaque minute :

```cron
* * * * * cd /chemin/vers/tout-y-est && /usr/bin/php bin/process-notification-outbox.php 50 >/dev/null 2>&1
```

Ne pas mettre les secrets dans la ligne cron. Utiliser l'environnement protégé du service ou le `.env` local ignoré par Git.

## Garantie d'envoi

La contrainte unique empêche l'insertion répétée d'une notification métier et le bail du worker évite deux traitements simultanés. SMTP ne participe pas à la transaction MariaDB : si SMTP accepte un message puis que le worker tombe avant d'enregistrer `sent`, une reprise peut exceptionnellement produire un doublon. Une garantie externe absolue « exactement une fois » n'est pas offerte par SMTP.
