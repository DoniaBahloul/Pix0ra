# Pix0ra — Boutique WordPress / WooCommerce connectée à Dolibarr ERP

Projet e-commerce **Pix0ra** (Sfax) intégrant un thème WordPress sur mesure et un plugin passerelle vers l'API REST de **Dolibarr** et **WooCommerce**.

## Contenu du dépôt
- `app/public/wp-content/themes/pix0ra/` : Thème WordPress personnalisé (design pixel-art aligné sur le logo Pix0ra, catalogue dynamique, section Contact synchronisée avec les utilisateurs Dolibarr, modal de commande).
- `app/public/wp-content/plugins/pix0ra-dolibarr/` : Plugin **Pix0ra Dolibarr Connect** assurant la liaison via API REST (`DOLAPIKEY`).

## Fonctionnalités de synchronisation
- **Produits (`Dolibarr → WooCommerce + Site`)** : import automatique et manuel des produits actifs, prix, stocks réels, catégories et images (avec proxy média `/wp-json/pix0ra/v1/product-image`).
- **Clients (`Site / WooCommerce → Dolibarr`)** : recherche par email/téléphone avant création dans Dolibarr (`thirdparties`) pour éviter les doublons.
- **Commandes (`Site / WooCommerce → Dolibarr`)** : création de la commande dans WooCommerce et synchronisation automatique vers Dolibarr (`orders` avec `ref_ext = WC-<id>`).
- **Équipe / Contact** : affichage des utilisateurs actifs de Dolibarr (`users`) dans la section Contact du site.

## Installation rapide
1. Copier `themes/pix0ra` dans `wp-content/themes/` et activer le thème **Pix0ra**.
2. Copier `plugins/pix0ra-dolibarr` dans `wp-content/plugins/` et activer **WooCommerce** + **Pix0ra Dolibarr Connect**.
3. Dans WordPress → **Réglages → Pix0ra Dolibarr** :
   - Renseigner l'URL de Dolibarr (ex. `http://localhost:8080/dolibarr` si Dolibarr est déplacé sur le port `8080` pour éviter le conflit avec le port `80` de Local).
   - Renseigner la clé API (`DOLAPIKEY`).
   - Cliquer sur **Sync Produits (Dolibarr → WooCommerce)**.
