# Origine du checkout V1

Migration additive `V1_buy_now_origin.sql` : un seul champ sur `commande`.
Les commandes historiques prennent `cart`, les nouvelles commandes directes `buy_now`.
Le paiement utilise cette origine persistée pour préserver le panier habituel.

Appliquer une seule fois, après sauvegarde et autorisation, avant déploiement du code.
Le schéma de référence contient déjà la colonne : ne pas appliquer aussi cette migration
sur une base créée avec le nouveau schéma. Aucun changement de lignes de panier.
La migration n'est jamais appliquée automatiquement au démarrage de l'application.
