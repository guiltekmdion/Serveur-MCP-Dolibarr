# Serveur MCP pour Dolibarr · 1.5.0

Module PHP natif pour interroger et piloter Dolibarr depuis un client [MCP](https://modelcontextprotocol.io/). Le serveur utilise les classes métier de l’ERP et le [SDK PHP officiel](https://github.com/modelcontextprotocol/php-sdk). Il n’embarque ni agent autonome ni service Node.

**[Opérations avancées et limites de l’API](docs/API-24.md)** · **[Catalogue des 104 outils](docs/CATALOGUE.md)** · **[Audit des 50 cas](docs/AUDIT-MCP.md)** · **[Démo et tests](demo/README.md)**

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

**Mise à jour vers la 1.5** — Sur une entité ouverte en écriture, vérifier aussi les droits de modification des devis et d’approbation fournisseur. Les utilisateurs autorisés à approuver peuvent désormais refuser une commande en attente. Sur chaque type de pièce client concerné, activer les titres et les sous-totaux dans le module natif Sous-totaux de Dolibarr 24. Ces options ne sont jamais activées automatiquement par le MCP.

**Mise à jour vers la 1.4** — Les noms de la 1.3 sont conservés. Une entité déjà ouverte en écriture peut désormais autoriser la validation d’expéditions et la création de factures depuis ces expéditions. Vérifier les droits, les règles de déstockage et les automatisations. La lecture seule reste le réglage par défaut. Les relances, le téléchargement et le dépôt de PDF restent désactivés séparément par défaut.

## Connexion et accès distant

Le client doit envoyer `DOLAPIKEY` à chaque requête HTTPS. Le module ne reprend pas la session web et ne propose pas de connexion OAuth. Un client limité à OAuth ne peut donc pas se connecter directement. Enregistrer la clé dans les secrets du client ou de son hébergeur. Ne jamais la placer dans une URL ou une conversation. Utiliser une clé par utilisateur et un compte distinct pour chaque automatisation.

Le domaine de connexion doit correspondre à celui de `$dolibarr_main_url_root` dans `htdocs/conf/conf.php`. Derrière un reverse proxy, conserver cet hôte dans `Host`. Une erreur `403 Invalid Host header` indique un écart avec le domaine configuré. Si le client envoie `Origin`, vérifier aussi que PHP voit le protocole et le port publics pour que le SDK puisse contrôler l’origine. Les alias de boucle locale sont acceptés ensemble uniquement pour une installation configurée en local.

## Obtenir de l’aide dans le client MCP

Demander par exemple « Comment facturer uniquement les trois articles que je viens d’expédier ? » ou « Comment enregistrer un paiement partiel ? ». Le client peut appeler `dolibarr_help` avec une question courte, un thème ou un nom d’outil. Sans argument, il obtient le sommaire. Pour une consultation complète, ouvrir la ressource `dolibarr://help`.

Le guide local contient 29 fiches en français. Chaque fiche donne les étapes dans l’interface de Dolibarr, un point de vigilance et les outils correspondants visibles pour la session. Cette recherche par mots-clés ne consulte aucun service externe et ne lance aucune opération métier. Les libellés de menu peuvent varier selon les modules et la version.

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

Désactiver le module pour retirer ses droits et constantes. Supprimer ensuite son dossier de code si nécessaire. Les documents et les opérations créés dans Dolibarr restent dans l’ERP. Aucune table spécifique n’est ajoutée.
