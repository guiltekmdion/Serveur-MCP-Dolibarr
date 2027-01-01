# Audit historique du serveur MCP Dolibarr 1.2

> Les 50 cas métier, les 85 outils et les limites décrites ici concernent la version 1.2. Pour la version installée, consulter le [catalogue livré](CATALOGUE.md), les [opérations avancées avec Dolibarr 24](API-24.md) et les [réglages des autorisations](QUALITE.md#profils).

Audit du 31 décembre 2026 sur la branche principale après la fusion de la PR 3, commit `70f44c1`. Le périmètre de développement retenu pour la version 1.2 est celui des [50 demandes métier](https://github.com/guiltekmdion/Serveur-MCP-Dolibarr/blob/main/docs/50-USE-CASES.md) et du catalogue historique [03-tools](https://github.com/guiltekmdion/Serveur-MCP-Dolibarr/blob/main/docs/03-tools.md). Les références REST regroupent davantage de fonctions et restent une source d'idées.

## Comment fonctionne le serveur

Un client MCP envoie des requêtes JSON-RPC à `mcp/server.php`. Le SDK gère la découverte et les schémas des outils, les appels et les réponses structurées. Le client choisit le modèle, présente les permissions à la personne et décide d'exécuter un appel. Le serveur Dolibarr ne contient aucun modèle et ne lance aucune tâche planifiée. Les données retournées peuvent être transmises au fournisseur du client IA. Limiter les droits du compte en conséquence.

Le protocole distingue trois usages.

- Les [outils](https://modelcontextprotocol.io/specification/2026-07-28/server/tools) permettent de lire ou de modifier l’ERP. Chaque outil a ses propres paramètres. La liste visible dépend du mode du serveur. L’autorisation effective est contrôlée à l’appel.
- Une ressource donne au client un contexte consultable. La version 1.2 expose `dolibarr://server/info`, avec version, identifiant utilisateur, entité, devise et politique d’écriture.
- Les modèles de requêtes `customer_brief` et `payment_calendar` aident l’utilisateur à préparer un rendez-vous ou à analyser les échéances. Leur récupération n’exécute aucun appel métier.

Le [transport HTTP](https://modelcontextprotocol.io/specification/2026-07-28/basic/transports) sert les échanges historiques avec session et les requêtes modernes autonomes. Le SDK utilise les en-têtes et les métadonnées du protocole. Chaque requête passe par l’authentification Dolibarr. Les sessions sont rangées par entité et utilisateur. Aucune clé ne doit entrer dans un prompt ou dans un argument d’outil.

## État initial et changements

| Constat en 1.1 | Réponse en 1.2 |
|---|---|
| Cinq méthodes PHP annotées, toutes sur les tiers. Les anciens noms dolibarr_* correspondent à la version TypeScript retirée. | 85 outils nommés, dont les cinq noms existants. Pas de passerelle SQL libre ni de route REST générique. |
| Le SDK avec découverte automatique annonçait des capacités sans ressource ni modèle métier. | Inscription explicite des méthodes annotées, des modèles et de la ressource. Le client peut distinguer lectures et modifications. |
| Absence de filtre commercial sur les tiers internes et de limites de page strictes. | Périmètre commercial sur listes et fiches, restriction des contacts privés, contrôle des projets, pagination bornée. |
| Les comptes externes pouvaient tenter des écritures sur les tiers. | Un compte externe disposant du droit MCP ne reçoit que server_info et les deux lectures de son tiers, soumises aux droits natifs. |
| Les clés de la table des jetons étaient vérifiées sans leur expiration ni les restrictions IP. | Contrôle de la date, de l’entité, des utilisateurs actifs, des IP et des réseaux CIDR sur l’adresse réseau de confiance. |
| Les messages métier remontaient sous forme d’erreurs internes génériques. | Les refus explicites utilisent ToolCallException. Les erreurs imprévues restent masquées. La trace ajoutée via dol_syslog contient entité, utilisateur, nom d’outil et succès ou échec. |
| Le bootstrap ignorait la société courante, nécessaire pour certaines opérations de TVA. | Chargement natif de la société, tests de conservation des montants et des taux. |
| La démo pouvait réinitialiser une clé si son script était exécuté par le Web. | Script limité à la ligne de commande et à MCPSERVER_DEMO=1. Les identifiants de démo sont publics et réservés au poste local. |

## Couverture des 50 demandes

Les numéros suivent la liste des demandes métier citée en introduction. Le tableau indique ce que la version 1.2 permettait de faire.

| Cas | Parcours | Conditions ou limites |
|---|---|---|
| 1–4 | Recherche et création de tiers, contacts professionnels | La recherche utilise nom, code, e-mail ou SIREN. Les données de société ne sont pas envoyées à un annuaire externe. |
| 5–6 | Créer un devis, ajouter des lignes et contrôler les totaux | Prix HT, taux de TVA et quantités explicites. |
| 7–8 | Transformer un devis signé, relire la commande | La signature doit déjà être enregistrée dans Dolibarr. Une conversion répétée est refusée. |
| 9–10 | Factures par tiers et statut, facturation d’une commande | Conversion intégrale vers un brouillon. Relire le solde de chaque facture pour tenir compte des règlements partiels. |
| 11–14, 19–20 | Recherche, création, prix HT, TVA et suppression du catalogue | Grille simple. Référence exacte et produit supprimable requis pour la suppression. |
| 15–18 | Entrepôts, stock physique et historique par période | Correction manuelle hors lots, entrée positive, sortie négative. Ne remplace pas une réception liée à une commande. |
| 21–24 | Projets, tâches et progression | Projet privé en brouillon puis ouverture avant création de tâches. |
| 25–30 | Temps, affectation, échéances et clôture | Temps propre en minutes. L’affectation ajoute un contributeur interne. |
| 31–32 | Comptes ouverts et soldes | Solde comptable calculé sur les écritures Dolibarr, sans accès bancaire externe. |
| 33–34 | Facture fournisseur et liste par échéance | Une ligne par création, en brouillon. La liste renvoie les totaux de la pièce. |
| 35 | Enregistrer un virement reçu | Règlement intégral du solde d’une facture client standard validée, en devise de la société. Vérification du compte, du solde, de la référence et de la confirmation. Aucune émission de virement. |
| 36–37 | Notes de frais et détail | Dépenses personnelles, création en brouillon à une ligne. |
| 38–39 | Commandes fournisseurs | Préparation d’un brouillon à une ligne. Approbation et transmission au fournisseur dans Dolibarr. |
| 40 | Somme des factures sur une période | Factures validées ou clôturées, types 0, 1, 2 et 5. Il s’agit du total facturé selon ce filtre, distinct des encaissements ou du chiffre comptable de clôture. |
| 41–43, 48 | Tickets et priorités | Lecture du message initial, filtres, total et priorité. Pas de synchronisation GLPI. |
| 44–46 | Interventions | Fiche avec une ligne datée, en brouillon. L’agenda possède ses propres outils. |
| 47 | Voir les pièces d’une facture, commande ou proposition | Métadonnées des fichiers directs uniquement. Aucun chemin arbitraire, téléchargement ou téléversement. |
| 49 | Version et contexte | server_info et ressource MCP équivalente. |
| 50 | Relance d’un devis | Prévisualisation puis envoi optionnel du texte fixe à l’adresse du tiers pour un devis validé en attente. L’envoi nécessite l’activation explicite par l’administrateur. |

Autres parcours livrés : contrats de service en brouillon, expédition complète en brouillon sur un entrepôt hors lots, agenda personnel, annuaire des utilisateurs actifs, catégories, adhérents et cotisations, congés personnels et devises.

## Vérifications et risques résiduels

- Dolibarr 24.0.4, PHP 8.4.29 et MariaDB 11.8.9 sur une installation locale jetable. Vérification des deux générations de MCP, de PHPStan niveau 9, des opérations et des refus. Le [test d’intégration du dépôt](https://github.com/guiltekmdion/Serveur-MCP-Dolibarr/blob/main/dev/integration.py) a évolué depuis cette recette. Les données supplémentaires de recette ne sont pas livrées.
- Essais complémentaires sur données fictives avec un commercial limité, des utilisateurs inactifs ou sans droit MCP, des jetons expirés et des IP refusées. Contrôle du mode lecture seule. La gestion MultiCompany réelle et les modules tiers du client restent à qualifier.
- Pour la conversion complète, le statut signé a été préparé en base de test. Le devis de 360 € TTC a conservé le même total en commande puis facture. La simulation d’un règlement de 120 € a clôturé une facture et le second appel a été refusé.
- Le test de relance utilisait une capture locale à la place du transport de courrier. Aucune livraison externe n’a été testée. En version 1.2, les confirmations reposaient sur les valeurs saisies par le client MCP. Pour les opérations sensibles, la version 2.2 a ajouté un [accord dans la session Dolibarr](QUALITE.md#accord).
- Les appels à Dolibarr déclenchent les automatisations métier locales. Examiner notamment les notifications et les mouvements automatiques avant d’ouvrir les écritures. En cas de coupure pendant une création, relire la pièce avant de réessayer.
- La version 1.2 ne couvrait pas encore les opérations avancées de la référence REST, notamment les tarifs complexes, les livraisons partielles ou par lots, l’approbation des achats, les paiements partiels, la signature, les fichiers binaires et la comptabilité complète. Les versions antérieures à Dolibarr 24 et le démarrage Docker n’ont pas été validés dans cette recette.
