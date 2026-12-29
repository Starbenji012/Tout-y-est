# V1 — pourcentage promotionnel figé sur la ligne de commande

Cette migration ajoute `ligne_commande.pourcentage_promotion_snapshot` pour conserver le pourcentage serveur effectivement appliqué à chaque ligne.

- `NULL` sur les commandes déjà enregistrées : le pourcentage historique n'est pas disponible et n'est pas recalculé.
- Pour une nouvelle ligne sans réduction, l'application conserve également `NULL`.
- Pour une nouvelle ligne remisée, l'application enregistre le pourcentage exact de la campagne retenue.
- Le prix unitaire appliqué, la remise monétaire et les totaux historiques ne sont ni modifiés ni recalculés.

Ne pas appliquer cette migration à une base réelle sans autorisation explicite.
