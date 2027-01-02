# Serveur MCP pour Dolibarr · notes de migration

Avant de déployer, sauvegardez le code, la base et les données de l’instance. Suspendez les automatisations. Lisez toutes les sections depuis votre version. Après mise à jour, vérifiez l’entité et les profils avec `server_info`, puis actualisez les catalogues des clients. [Reprendre les contrôles en lecture seule](docs/DEMARRAGE.md).

## 2.13.0 · Contrats et abonnements

Livraison groupée des chantiers 2.8 à 2.13. Les 15 opérations supplémentaires concernent les contrats validés, les prestations catalogue, les échéances, la récurrence, la facturation partielle et le prorata, la conversion des ventes, le PDF, le courriel et les indicateurs. Voir le [guide des contrats](docs/CONTRATS.md).

- Aucun changement de table. Les profils existants ne reçoivent aucune nouvelle écriture. Le profil **Contrats** est facultatif. Les nouvelles écritures demandent un accord web par défaut. Les paramètres de confirmation et les plafonds existants restent applicables.
- Les prochaines factures de contrat conservent les liens de prestations. Les pièces anciennes ne sont pas réécrites. Pour une facture liée sans correspondance fiable, rapprocher manuellement les lignes avant toute reprise.
- Une vente convertie en contrat est protégée contre une seconde conversion intégrale. Les lignes de facture issues d’un contrat ne sont plus librement rééditables par le MCP.
- Le serveur ne change pas la planification de Dolibarr lors de l’installation. Vérifier les modèles existants, les tâches et les envois avant ouverture.

## 2.7.1 · Motif de confirmation

L’aperçu fournit `approval_reason` et `approval_basis` en plus de `requires_web_approval`. Le motif provient de la même décision que l’écriture. Sur les validations de ventes, l’exigence de révision en mode strict est indiquée séparément. Les règles de confirmation et les droits restent inchangés. Actualisez le catalogue du client.

## 2.7.0 · Vérification du choix et des montants

**Si le mode strict est déjà actif**, les [sélections ambiguës](docs/DEMARRAGE.md#quand-le-choix-demande-un-accord) nécessitent désormais un accord web, même en mode Direct. Les clients automatisés doivent s’arrêter à `MCP_APPROVAL_REQUIRED` et présenter le lien. Si le mode strict est désactivé, ce changement ne l’active pas. Les 69 règles web par défaut et les six entrées compactes sont conservées.

L’aperçu affiche les montants et mouvements déclarés. Les contrôles de ventilation des règlements sont partagés avec l’écriture. La lecture des ventes précise la différence entre le prix de la pièce et le tarif catalogue. Les outils de documents sont isolés dans leur propre classe. Aucun changement de table. Représenter les demandes d’accord ouvertes avant la mise à jour après vérification des données, puis actualiser le catalogue.

## 2.6.0 · Relecture des ventes et aperçu

Les recherches filtrées signalent les ambiguïtés et les brouillons clients exposent une révision. Les homonymes visibles demandent une identité précise même hors mode strict. Mettez à jour les clients qui sélectionnent automatiquement le premier résultat. Les nouvelles options de [contrôle des ventes](docs/DEMARRAGE.md#vérifier-une-vente) sont désactivées à la mise à jour. Aucun changement de table, de profil existant ou des 69 accords web par défaut. Dans les profils personnalisés, autorisez explicitement la nouvelle consultation `dolibarr_preview` pour l’utiliser.

## 2.5.0 · Confirmations par écriture

Les 69 accords web par défaut sont conservés sans intervention. Le nouvel onglet [Confirmations](docs/DEMARRAGE.md#configurer-les-confirmations) permet de bloquer, de demander un accord, d’autoriser un accès direct ou de fixer un seuil sur les opérations compatibles. Les validations de devis, commandes et factures se règlent séparément. Aucune migration de table n’est nécessaire. Les demandes d’accord ouvertes avant la mise à jour doivent être représentées après vérification de la pièce.

## 2.4.0 · Démarrage

Ouvrez **Démarrage** dans la configuration du module pour vérifier les prérequis. Consultez le [guide du premier accès](docs/DEMARRAGE.md) et les [exemples par client](docs/CLIENTS.md). Le [mode compact](README.md#mode-compact) reste optionnel.

## 2.3.0 · Journal

Le [journal local](docs/DEMARRAGE.md#journal) est actif par entité. Vérifiez le stockage hors accès web et la durée de conservation dans **Journal**. La valeur initiale est de sept jours, sous réserve de la rotation des fichiers.

## 2.2.0 · Accords et plafonds

**Adaptation des automatisations requise** pour les opérations marquées **Accord web**. Le client doit présenter la demande, s’arrêter en cas de refus et ne reprendre qu’après décision humaine. Prévoyez un accès web au même compte. Configurez si nécessaire les deux plafonds en devise société. Les champs vides laissent les plafonds désactivés. [Parcours et opérations couvertes](docs/DEMARRAGE.md#plafonds-par-opération).

## 2.1.0 · Autorisations

Une entité sans profil explicite passe en **Observateur**, même si les écritures étaient ouvertes auparavant. Choisissez un [profil](docs/QUALITE.md#profils) avant de réactiver les automatisations. Contrôlez les restrictions par utilisateur, application OAuth et clés API ainsi que les permissions natives.

## 2.0.0 · Contrôles de vente

Les choix du mode compact et les paramètres OAuth sont conservés. Les clients qui valident une facture issue d’une expédition doivent gérer la confirmation distincte de l’écart TTC final. Un appel de vente avec un type ou une décision hors liste est refusé dès la validation du schéma.

## 1.16 à 1.19 · Fiabilité

Depuis la 1.17, `thirdparty_delete` demande aussi `confirm_name`. Actualisez les schémas côté client. Pour protéger les écritures contre une répétition, transmettez une clé unique par intention. [Reprise après coupure](docs/QUALITE.md#reprise) · [Recherche, schémas, expéditions et contrôles](docs/QUALITE.md).

## 1.8 à 1.15 · Opérations métier

Les nouvelles opérations suivent les domaines déjà activés et les droits des comptes. Avant la reconnexion, réexaminez les autorisations, en particulier les fusions, règlements et approbations. Pour les congés, vérifiez que l’extension PHP `calendar` est disponible. Les recettes d’écriture nécessitent une base jetable.

[1.15 Congés, frais et adhésions](docs/V115.md) · [1.14 Référentiels et documents](docs/V114.md) · [1.13 Produits et stocks](docs/V113.md) · [1.12 Projets, tickets et interventions](docs/V112.md) · [1.11 Suivi commercial](docs/V111.md) · [1.10 Contrats et règlements](docs/V110.md) · [1.9 Achats](docs/V19.md) · [1.8 Correction de vente](docs/V18.md).

## 1.7 · Mode compact

Le mode standard reste activé par défaut. La nouvelle option est propre à chaque entité. La mise à jour conserve les domaines sélectionnés et les autorisations OAuth. Le réglage se trouve dans l’onglet **Réglages** et ne nécessite aucune nouvelle table. [Recette du socle 1.7](docs/RECETTE-1.7.md).

## 1.6 · OAuth et Dolibarr 24

Les intégrations par clé restent utilisables. OAuth est désactivé par défaut. Les dix domaines restent sélectionnés en l’absence de configuration. L’accès aux outils déjà configurés peut se réduire si les droits nécessaires manquent. Sur une installation neuve, le point d’accès est désactivé et la lecture seule est activée. La version minimale déclarée passe de Dolibarr 19 à 24 afin de correspondre aux fonctions métier utilisées.

## 1.5 · Décisions et sous-totaux

Sur une entité ouverte en écriture, vérifiez aussi les droits de modification des devis et d’approbation fournisseur. Les utilisateurs autorisés à approuver peuvent désormais refuser une commande en attente. Sur chaque type de pièce client concerné, activez les titres et les sous-totaux dans le module natif Sous-totaux de Dolibarr 24. Ces options ne sont jamais activées automatiquement par le MCP.

## 1.4 · Expéditions et factures

Les noms de la 1.3 sont conservés. Une entité déjà ouverte en écriture peut désormais autoriser la validation d’expéditions et la création de factures depuis ces expéditions. Vérifiez les droits, les règles de déstockage et les automatisations. La lecture seule reste le réglage par défaut. Les relances, le téléchargement et le dépôt de PDF restent désactivés séparément par défaut.
