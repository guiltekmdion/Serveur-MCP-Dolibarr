# Serveur MCP pour Dolibarr · 1.3.0

Module PHP natif pour interroger et piloter Dolibarr depuis un client [MCP](https://modelcontextprotocol.io/). Le serveur utilise les classes métier de l’ERP et le [SDK PHP officiel](https://github.com/modelcontextprotocol/php-sdk). Il n’embarque ni agent autonome ni service Node.

**[Opérations avancées et limites de l’API](docs/API-24.md)** · **[Catalogue des 96 outils](docs/CATALOGUE.md)** · **[Audit des 50 cas](docs/AUDIT-MCP.md)** · **[Démo et tests](demo/README.md)**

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

**Mise à jour vers la 1.3** — Les noms de la 1.2 restent disponibles. Les arguments inconnus sont refusés. Un serveur déjà ouvert en écriture peut autoriser de nouvelles opérations, dont l’approbation fournisseur et l’enregistrement de règlements partiels. Vérifier les droits du compte et les confirmations du client. Sans réglage, le module démarre en lecture seule. La relance, le téléchargement et le dépôt de PDF sont désactivés séparément par défaut.

## Capacités et autorisations

Le serveur filtre les domaines selon les modules actifs et les droits de base. Le nombre d’outils visibles peut donc être inférieur aux plafonds ci-dessous. Le contrôle final s’effectue pour chaque appel, sur la pièce et le périmètre commercial. Un utilisateur externe autorisé voit au plus `server_info`, `thirdparty_list` et `thirdparty_get` sur son propre tiers.

| Configuration interne avec tous les domaines actifs et les droits requis | Outils maximum |
|---|---|
| Lecture seule, sans téléchargement | 49 |
| Lecture seule avec téléchargement | 50 |
| Écritures ouvertes, sans transfert de fichiers ni e-mail | 93 |
| Écritures, dépôt et téléchargement de fichiers, relances et courrier autorisés | 96 |

- La ressource `dolibarr://server/info` décrit le contexte de connexion. Les modèles `customer_brief` et `payment_calendar` préparent une analyse en lecture seule.
- Les listes utilisent généralement `limit` (1 à 100, 25 par défaut) et `offset` (à partir de 0). Les dates utilisent le format AAAA-MM-JJ. Certains nombres issus de la base sont des chaînes décimales.
- Le serveur accepte les clés utilisateur et les jetons REST si `API_IN_TOKEN_TABLE` est actif. Pour les restrictions IP, configurer le serveur Web pour que `REMOTE_ADDR` représente l’adresse réelle du client derrière un proxy de confiance.
- Imposer une autorisation humaine dans le client pour les suppressions, validations, mouvements, règlements et envois. Les arguments de confirmation limitent les erreurs de saisie. Ils ne constituent pas une séparation des rôles.
- Le journal Dolibarr reçoit le nom de l’outil, l’utilisateur, l’entité et le résultat. Configurer les niveaux INFO et WARNING pour les consulter. Ne pas journaliser les clés HTTP.

## Exemple de parcours

Pour un article du catalogue, rechercher le client avec `thirdparty_list` et l’article avec `product_list`. Vérifier le prix du client avec `product_sell_price`. Créer le brouillon avec `proposal_create` et ajouter la ligne avec `proposal_add_line`. Le serveur sait calculer le tarif HT simple et la TVA si on fournit `product_id`. Relire `proposal_get` avant de confirmer la référence et le montant à `sales_validate`.

Après réception de la décision du client, `proposal_close` permet de la classer. Une décision favorable permet ensuite de préparer une commande avec `order_from_proposal`. Une fois la commande validée, `shipment_create` prépare un envoi complet ou partiel. Attention, `invoice_from_order` facture la commande entière, même si seule une partie a été expédiée.

Les [exemples d’opérations avancées](docs/API-24.md) détaillent le calcul des prix et des reliquats, les approbations, les paiements et les documents.

## Désactivation

Désactiver le module pour retirer ses droits et constantes. Supprimer ensuite son dossier de code si nécessaire. Les documents et les opérations créés dans Dolibarr restent dans l’ERP. Aucune table spécifique n’est ajoutée.
