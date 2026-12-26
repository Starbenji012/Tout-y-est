-- Additive : les commandes existantes restent issues du panier.
-- À appliquer explicitement avant le déploiement du code Acheter maintenant.
ALTER TABLE commande
    ADD COLUMN origine_checkout ENUM('cart','buy_now') NOT NULL DEFAULT 'cart';
