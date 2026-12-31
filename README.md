# Serveur MCP pour Dolibarr · 1.6.0

Module PHP natif pour interroger et piloter Dolibarr depuis un client [MCP](https://modelcontextprotocol.io/). Le serveur utilise les classes métier de l’ERP et le [SDK PHP officiel](https://github.com/modelcontextprotocol/php-sdk). Il n’embarque ni agent autonome ni service Node.

**[Connexion OAuth](docs/OAUTH.md)** · **[Opérations avancées et limites de l’API](docs/API-24.md)** · **[Catalogue des 104 outils](docs/CATALOGUE.md)** · **[Audit des 50 cas](docs/AUDIT-MCP.md)** · **[Démo et tests](https://github.com/guiltekmdion/Serveur-MCP-Dolibarr/tree/main/demo)**

## Installation et mise à jour

La version 1.6 requiert **Dolibarr 24.0 ou ultérieur et PHP 8.2 ou ultérieur**. La recette est réalisée sur Dolibarr 24.0.4. Pour une installation depuis les sources, utiliser Composer 2.

```bash
cd htdocs/custom
git clone https://github.com/guiltekmdion/Serveur-MCP-Dolibarr.git mcpserver
cd mcpserver
composer install --no-dev --optimize-autoloader
composer check-platform-reqs --no-dev
```

Pour une mise à jour, remplacer les fichiers du module puis exécuter les deux commandes Composer dans son répertoire. Reconnecter les clients pour rafraîchir le catalogue. Le SDK 0.10 prend en charge les sessions MCP 2025-11-25 et les requêtes autonomes 2026-07-28.

Pour fabriquer le paquet installable depuis les sources, lancer `bash dev/package.sh /tmp/distribution` avec Composer, zip et unzip. L’archive `module_mcpserver-1.6.0.zip` contient les dépendances de production. Installer cette archive dans Dolibarr via **Configuration → Modules/Applications → Déployer/Installer un module externe**.

1. Activer **API REST**, **Serveur MCP** et les modules métier nécessaires.
2. Attribuer **Accéder au serveur MCP** et les droits métier utiles à chaque utilisateur. Réserver les comptes d’automatisation à leur usage.
3. Dans les réglages de **Serveur MCP**, sélectionner les domaines utiles et activer le point d’accès. Commencer en lecture seule.
4. Connecter un client compatible Streamable HTTP à `https://<hôte>/custom/mcpserver/mcp/server.php`. Ajouter le préfixe de l’installation avant `/custom` si nécessaire. Choisir l’une des deux méthodes de connexion ci-dessous.
5. Contrôler `server_info`, puis `thirdparty_list` avec `{"limit": 5}` si le domaine des tiers est activé. Vérifier les droits avec un compte restreint avant d’ouvrir les écritures.

**Mise à jour vers la 1.6** — Les intégrations par clé restent utilisables. OAuth est désactivé par défaut. Les dix domaines restent sélectionnés en l’absence de configuration. L’accès aux outils déjà configurés peut se réduire si les droits nécessaires manquent. Sur une installation neuve, le point d’accès est désactivé et la lecture seule est activée. La version minimale déclarée passe de Dolibarr 19 à 24 afin de correspondre aux fonctions métier utilisées.

**Mise à jour vers la 1.5** — Sur une entité ouverte en écriture, vérifier aussi les droits de modification des devis et d’approbation fournisseur. Les utilisateurs autorisés à approuver peuvent désormais refuser une commande en attente. Sur chaque type de pièce client concerné, activer les titres et les sous-totaux dans le module natif Sous-totaux de Dolibarr 24. Ces options ne sont jamais activées automatiquement par le MCP.

**Mise à jour vers la 1.4** — Les noms de la 1.3 sont conservés. Une entité déjà ouverte en écriture peut désormais autoriser la validation d’expéditions et la création de factures depuis ces expéditions. Vérifier les droits, les règles de déstockage et les automatisations. La lecture seule reste le réglage par défaut. Les relances, le téléchargement et le dépôt de PDF restent désactivés séparément par défaut.

## Connexion et accès distant

**Par clé API** — Générer la clé dans la fiche utilisateur Dolibarr. Transmettre `DOLAPIKEY` à chaque requête HTTPS et, pour une entité précise, `DOLAPIENTITY` avec son identifiant positif. Conserver la clé dans les secrets du client ou de son hébergeur. Ne jamais l’insérer dans une URL ou une conversation.

**Par OAuth optionnel** — Suivre [le guide de configuration avec exemples Apache et Nginx](docs/OAUTH.md). L’administrateur publie la route de découverte du site, active OAuth et enregistre le client avec son adresse de retour exacte. L’utilisateur se connecte sur Dolibarr et consent à la lecture seule ou aux écritures demandées. Il peut révoquer ses accès dans `/custom/mcpserver/oauth/connections.php`. Le serveur MCP accepte un jeton Bearer dédié, sans clé API personnelle. Le client doit gérer PKCE S256, une URI de retour fixe et le paramètre `resource`. La session Web sert uniquement à confirmer ou révoquer un accès.

Le domaine de connexion doit correspondre à celui de `$dolibarr_main_url_root` dans `htdocs/conf/conf.php`. Derrière un reverse proxy, conserver cet hôte dans `Host`. Une erreur `403 Invalid Host header` indique un écart avec le domaine configuré. Si le client envoie `Origin`, vérifier aussi que PHP voit le protocole et le port publics pour que le SDK puisse contrôler l’origine. Les alias de boucle locale sont acceptés ensemble uniquement pour une installation configurée en local.

## Obtenir de l’aide dans le client MCP

Demander par exemple « Comment facturer uniquement les trois articles que je viens d’expédier ? » ou « Comment enregistrer un paiement partiel ? ». Le client peut appeler `dolibarr_help` avec une question courte, un thème ou un nom d’outil. Sans argument, il obtient le sommaire. Pour une consultation complète, ouvrir la ressource `dolibarr://help`.

Le guide local contient 29 fiches en français. Chaque fiche donne les étapes dans l’interface de Dolibarr, un point de vigilance et les outils correspondants visibles pour la session. Cette recherche par mots-clés ne consulte aucun service externe et ne lance aucune opération métier. Les libellés de menu peuvent varier selon les modules et la version.

## Réduire le catalogue

Dans **Serveur MCP → Réglages**, cocher les domaines utiles à l’entité puis reconnecter le client pour rafraîchir son catalogue. Le filtrage s’applique aux outils, à leur appel direct, aux modèles et à l’aide. L’administrateur sélectionne les fonctionnalités proposées. Les permissions Dolibarr déterminent l’accès aux données et peuvent réduire encore cette sélection. Une pièce commerciale peut toujours contenir des informations liées à d’autres domaines.

| Sélection de référence | Outils | Octets de la réponse JSON-RPC `tools/list` |
|---|---:|---:|
| Tous les domaines et droits | 104 | 53 315 |
| Tous les domaines en lecture seule, téléchargement autorisé | 52 | 24 271 |
| Tiers et contacts + Ventes | 42 | 21 919 |
| Tiers et contacts | 12 | 5 536 |
| Tiers et contacts sans droit de modification | 6 | 2 451 |
| Aucun domaine, utilisateur interne | 2 | 933 |

Mesures du SDK avec la configuration simulée de `dev/catalog_test.php`. Le volume réellement chargé dans le contexte dépend du client. L’aide complète et les fichiers sont récupérés à la demande. Les réponses aux appels métier sont distinctes du catalogue.

Pour créer et valider des livraisons, sélectionner **Expéditions**, **Ventes** et **Produits, services, stocks et entrepôts**. La facturation par expédition nécessite **Expéditions** et **Ventes**. L’enregistrement d’un virement client requiert **Ventes** et **Banque et comptabilité**. Sans domaine, un utilisateur interne autorisé garde `server_info` et `dolibarr_help`.

## Capacités et autorisations

Le serveur filtre les domaines selon les modules actifs et les droits de base. Le nombre d’outils visibles peut donc être inférieur aux plafonds ci-dessous. Le contrôle final s’effectue pour chaque appel, sur la pièce et le périmètre commercial. Un utilisateur externe autorisé voit au plus `server_info`, `thirdparty_list` et `thirdparty_get` sur son propre tiers.

| Configuration interne avec tous les domaines actifs et les droits requis | Outils maximum |
|---|---|
| Lecture seule, sans téléchargement | 51 |
| Lecture seule avec téléchargement | 52 |
| Écritures ouvertes, sans transfert de fichiers ni e-mail | 101 |
| Écritures, dépôt et téléchargement de fichiers, relances et courrier autorisés | 104 |

- La ressource `dolibarr://server/info` décrit le contexte de connexion. Les modèles `customer_brief` et `payment_calendar` préparent une analyse en lecture seule.
- Les listes utilisent généralement `limit` (1 à 100, 25 par défaut) et `offset` (à partir de 0). Les dates utilisent le format AAAA-MM-JJ. Certains nombres issus de la base sont des chaînes décimales.
- Le serveur accepte les clés utilisateur et les jetons REST si `API_IN_TOKEN_TABLE` est actif. Pour les restrictions IP, configurer le serveur Web pour que `REMOTE_ADDR` représente l’adresse réelle du client derrière un proxy de confiance.
- Imposer une autorisation humaine dans le client pour les suppressions, validations, mouvements, règlements et envois. Les arguments de confirmation limitent les erreurs de saisie. Ils ne constituent pas une séparation des rôles.
- Le journal Dolibarr reçoit le nom de l’outil, l’utilisateur, l’entité et le résultat. Configurer les niveaux INFO et WARNING pour les consulter. Ne pas journaliser les clés HTTP.

## Titres, validité et décision du client

Pour un devis structuré, ouvrir un titre avec `sales_add_title`, ajouter les lignes commerciales puis passer l’identifiant du titre à `sales_add_subtotal`. Fermer les sous-groupes en premier. Les [exemples détaillés](docs/API-24.md) expliquent comment relire les montants sans les additionner deux fois.

`proposal_create` reprend la durée définie dans Dolibarr. Une date de fin explicite est possible à la création ou avec `proposal_set_validity` sur un brouillon. Relire le devis, confirmer sa référence et son TTC pour `sales_validate`, puis conserver sa référence définitive. Attendre la réponse du client avant `proposal_close`. Une expiration seule ne constitue jamais une décision.

## Exemple de parcours

Pour un article du catalogue, rechercher le client avec `thirdparty_list` et l’article avec `product_list`. Vérifier le prix du client avec `product_sell_price`. Créer le brouillon avec `proposal_create` et ajouter la ligne avec `proposal_add_line`. Le serveur sait calculer le tarif HT simple et la TVA si on fournit `product_id`. Relire `proposal_get` avant de confirmer la référence et le montant à `sales_validate`.

Après réception de la décision du client, `proposal_close` permet de la classer. Une décision favorable permet ensuite de préparer une commande avec `order_from_proposal`. Une fois la commande validée, `shipment_create` prépare un envoi complet ou partiel.

### Facturer une livraison partielle

1. Retrouver la livraison par `shipment_list` avec `order_id`. Lire `shipment_get` pour contrôler les quantités, les lots, les factures liées et la sortie de stock prévue.
2. Si le bon est en brouillon, obtenir l’accord de l’utilisateur avant `shipment_validate`. La référence change à la validation.
3. Appeler `shipment_billing_preview` avec `shipment_id`. Présenter le bon, la commande, les quantités et le TTC au client MCP pour confirmation.
4. Appeler `invoice_from_shipment` avec `shipment_id`, `expected_ref` et `expected_total_ttc` repris de l’aperçu. Vérifier le brouillon avec `invoice_get`. La validation de la facture reste une étape séparée.
5. Pour la livraison suivante, reprendre le parcours sur le nouveau bon. Après une coupure, consulter les factures liées avec `shipment_get` avant de réessayer.

`invoice_from_order` reste réservé à la **commande entière**. Dès qu’une expédition a été validée, cet outil exige `confirm_full_order=true`. Toute facture déjà liée à la commande ou à une de ses expéditions bloque cette conversion intégrale.

Les [exemples d’opérations avancées](docs/API-24.md) détaillent le calcul des prix et des reliquats, les approbations, les paiements et les documents.

## Désactivation

Désactiver le module pour retirer ses droits et constantes. Supprimer ensuite son dossier de code si nécessaire. Les documents et les opérations créés dans Dolibarr restent dans l’ERP. La première activation d’OAuth installe deux tables au préfixe de cette instance, `mcpserver_client` et `mcpserver_token`. La désactivation d’OAuth ou du module révoque les jetons de l’entité. Les applications enregistrées sont conservées. Pour retirer également leurs clés, supprimer les clients de cette entité dans l’onglet OAuth avant la désactivation.
