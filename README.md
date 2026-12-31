# Serveur MCP pour Dolibarr · 1.2.0

Module PHP natif pour interroger et piloter Dolibarr depuis un client [MCP](https://modelcontextprotocol.io/). Le serveur utilise les classes métier de l’ERP et le [SDK PHP officiel](https://github.com/modelcontextprotocol/php-sdk). Il n’embarque ni agent autonome ni service Node.

**[Audit et couverture des 50 cas](docs/AUDIT-MCP.md)** · **[Catalogue des 85 outils](docs/CATALOGUE.md)** · **[Démo et tests](demo/README.md)**

## Installation et mise à jour

La recette cible **Dolibarr 24.0.4**, PHP 8.2 ou ultérieur et Composer 2. Le minimum historique déclaré dans le descripteur est Dolibarr 19. Les nouveaux domaines ont été testés sur la version 24 uniquement.

```bash
cd htdocs/custom
git clone https://github.com/guiltekmdion/Serveur-MCP-Dolibarr.git mcpserver
cd mcpserver
composer install --no-dev --optimize-autoloader
composer check-platform-reqs --no-dev
```

Pour une mise à jour, remplacer les fichiers du module puis exécuter les deux commandes Composer dans son répertoire. Reconnecter les clients pour rafraîchir le catalogue. Le SDK 0.10 prend en charge les sessions MCP 2025-11-25 et les requêtes autonomes 2026-07-28.

1. Activer **API REST**, **Serveur MCP** et les modules métier nécessaires.
2. Créer un compte interne dédié avec les droits métier utiles, cocher **Accéder au serveur MCP** dans ses permissions et générer sa clé API.
3. Dans les réglages de **Serveur MCP**, vérifier que le point d’accès est actif. Commencer en lecture seule.
4. Connecter un client compatible Streamable HTTP à `https://<hôte>/custom/mcpserver/mcp/server.php`. Ajouter le préfixe de l’installation avant `/custom` si nécessaire. Définir l’en-tête secret `DOLAPIKEY` et, pour une entité précise, `DOLAPIENTITY` avec son identifiant positif.
5. Contrôler `server_info` puis `thirdparty_list` avec `{"limit": 5}`. Vérifier les droits avec un compte restreint avant d’ouvrir les écritures.

**Changement pour la version 1.2** — La lecture seule est activée par défaut, y compris si le réglage est absent après une mise à jour. Pour retrouver les écritures de la 1.1, désactiver **Lecture seule** dans les réglages de l’entité. Cette action ouvre aussi les nouvelles écritures autorisées par les droits natifs. Les relances par e-mail ont un interrupteur séparé, désactivé par défaut.

## Capacités et autorisations

| Configuration | Catalogue pour un utilisateur interne |
|---|---|
| Lecture seule | 46 outils |
| Écritures ouvertes | 84 outils |
| Écritures et relances autorisées, courrier Dolibarr actif | 85 outils |

Le catalogue annonce les opérations possibles. Chaque appel vérifie ensuite les droits applicables et le périmètre des données. Les droits natifs restent nécessaires même quand une opération est visible. Un utilisateur externe autorisé ne dispose que de `server_info`, `thirdparty_list` et `thirdparty_get` sur son propre tiers.

- La ressource `dolibarr://server/info` décrit le contexte de connexion. Les modèles `customer_brief` et `payment_calendar` préparent une analyse en lecture seule.
- Les listes utilisent généralement `limit` (1 à 100, 25 par défaut) et `offset` (à partir de 0). Les dates utilisent le format AAAA-MM-JJ. Certains nombres issus de la base sont des chaînes décimales.
- Le serveur accepte les clés utilisateur et les jetons REST si `API_IN_TOKEN_TABLE` est actif. Pour les restrictions IP, configurer le serveur Web pour que `REMOTE_ADDR` représente l’adresse réelle du client derrière un proxy de confiance.
- Imposer une autorisation humaine dans le client pour les suppressions, validations, mouvements, règlements et envois. Les arguments de confirmation limitent les erreurs de saisie. Ils ne constituent pas une séparation des rôles.
- Le journal Dolibarr reçoit le nom de l’outil, l’utilisateur, l’entité et le résultat. Configurer les niveaux INFO et WARNING pour les consulter. Ne pas journaliser les clés HTTP.

## Exemple de parcours

Pour préparer un devis, chercher le tiers avec `thirdparty_list`, appeler `proposal_create` avec `thirdparty_id`, puis `proposal_add_line` avec `id`, `description`, `quantity`, `unit_price_ht` et `vat_rate`. Relire `proposal_get` et présenter les totaux. Après accord, `sales_validate` vérifie la référence et le montant TTC. Une fois la signature enregistrée dans Dolibarr, `order_from_proposal` prépare la commande. Après validation de celle-ci, `invoice_from_order` prépare la facture.

## Désactivation

Désactiver le module pour retirer ses droits et constantes. Supprimer ensuite son dossier de code si nécessaire. Les documents et les opérations créés dans Dolibarr restent dans l’ERP. Aucune table spécifique n’est ajoutée.
