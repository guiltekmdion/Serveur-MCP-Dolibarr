# Fiabilité du serveur MCP pour Dolibarr 24

## 1.16 — Recherche et schémas de vente

Les deux modes utilisent les mêmes paramètres et les mêmes contrôles métier. Le schéma indique les types de pièce, les décisions de devis, les rôles et actions des contacts commerciaux et les transitions de commande autorisées. Une valeur hors liste produit une erreur de paramètres avant l’appel à Dolibarr. Actualiser le catalogue du client après mise à jour.

| Demande en mode compact | Première opération attendue |
|---|---|
| Quel est le reste à livrer ? | `order_get`, lire `remaining_to_ship` |
| Décaler la date limite du devis | `proposal_set_validity`, sur brouillon |
| Créer un sous-total dans un devis | `sales_add_subtotal`, avec le titre à fermer |
| Transformer un devis accepté en commande | `order_from_proposal` |
| Combien me doit ce client ? | `thirdparty_outstanding`, sans additionner les encours |

La recherche travaille sur les opérations déjà autorisées. La consultation, la recherche et la description ne déclenchent aucune écriture. Si les mots employés ne donnent pas le résultat souhaité, essayer le nom exact, une formulation plus courte ou consulter `dolibarr_help`.

Exécuter `php dev/catalog_test.php /chemin/htdocs` pour contrôler les profils simulés, les schémas, les 214 noms et les 79 formulations françaises et anglaises. Les tests HTTP vérifient en complément les erreurs de saisie et les transitions métier sur une démo locale.

## 1.17 — Écritures et confirmations

Pour supprimer un tiers, afficher le nom lu par `thirdparty_get` et son identifiant, demander confirmation, puis transmettre `id` et `confirm_name` à `thirdparty_delete`. Le serveur relit le tiers sous verrou dans le périmètre autorisé. Un renommage entre la lecture et la suppression interrompt l’opération. Le nom vérifie la cible. Le client reste chargé de recueillir l’accord humain.

<a id="reprise"></a>
### Reprendre après une coupure

Pour chaque écriture, générer un UUID par intention côté client. Envoyer la même valeur en cas de retransmission, dans l’en-tête HTTP `Idempotency-Key` ou dans `params._meta["guiltek.fr/idempotencyKey"]`. En compact, placer la métadonnée sur `dolibarr_write`. Les valeurs doivent coïncider si les deux sont fournies. Format accepté de 16 à 128 caractères ASCII parmi lettres, chiffres et `._:-`.

Le serveur réserve la clé pendant 24 heures par entité et utilisateur avant l’appel métier. Chaque nouvelle utilisation est bloquée, même avec d’autres arguments ou si l’exécution initiale est incertaine. Le client doit alors relire les pièces ou le journal. Ne jamais produire de nouvelle clé pour contourner ce refus. Après un refus métier certain, corriger la demande et obtenir un nouvel accord avant une nouvelle intention. Les lectures ne consomment aucune clé.

Les clients qui omettent la clé conservent les contrôles métier propres à chaque outil. L’envoi d’une relance comporte en plus un délai de cinq minutes par entité et devis, commun aux utilisateurs, même sans clé. Une erreur de transport peut survenir après émission et maintient ce délai.

Le dossier `DOL_DATA_ROOT/mcpserver/requests` conserve uniquement des marqueurs horodatés à nom haché. Les marqueurs expirés peuvent être réutilisés dès l’échéance et leur purge est opportuniste. En environnement multi-serveurs, partager ce dossier avec des verrous de fichiers fiables. Le vider suspend la protection des demandes déjà enregistrées. Aucun résultat métier n’est servi depuis ce dossier.

Exécuter `python3 dev/write_guard_test.py --write-demo` sur la démo locale. Ajouter `--compact` si ce mode est actif.

## 1.18 — Facturer une expédition et clôturer les bons

L’aperçu, la création du brouillon puis la validation d’une facture issue d’un bon de livraison renvoient les mêmes champs de contrôle, recalculés à chaque étape. Lire `warnings` pour identifier les services à traiter séparément et l’absence de reprise des titres et sous-totaux. Le MCP conserve la présentation native de la facture Dolibarr issue du bon.

- `order_total_ttc` indique le TTC de la commande.
- `cumulative_ttc` additionne la livraison contrôlée et la facturation antérieure retenue pour cette commande.
- `difference_ttc` vaut `null` tant que la quantité totale de chaque ligne n’est pas couverte. Ensuite, il vaut le cumul moins le TTC de la commande.

Deux factures de 1,22 € pour une commande de 2,45 € donnent un écart de −0,01 €. Expliquer cet écart à l’utilisateur et obtenir son accord sur le montant signé avant d’appeler `sales_validate` avec `expected_difference_ttc=-0.01`. Sans écart, omettre ce paramètre. La validation refuse un montant périmé, de mauvais signe ou fourni à tort. Ces contrôles ne modifient aucun prix pour compenser les arrondis.

Quand le stock est mouvementé à la validation, la clôture compare les quantités signées cumulées du bon aux mouvements, par produit stockable et entrepôt. Un mouvement anticipé sous le réglage de déstockage ou d’entrée à la clôture bloque aussi la demande. Le rapprochement ne certifie pas la ventilation par lot. Vérifier les écarts dans Dolibarr avant de reprendre.

Sur la démo MariaDB jetable, exécuter `python3 dev/shipment_billing_test.py --write-demo` puis, seul, `python3 dev/stock_policy_test.py --write-demo`. Ce dernier vérifie la base locale, modifie temporairement des bons de test et les réglages de stock, puis les rétablit. Recommencer en mode compact avec `--compact`.

## 1.19 — Automatiser les contrôles

Depuis le module, installer les dépendances de `composer.lock` avec Composer 2. Exécuter `bash dev/check.sh /chemin/htdocs` pour contrôler la syntaxe des sources et des tests, les schémas avec le SDK, les profils d’accès, les requêtes en langage naturel et les paramètres documentés des 214 opérations. Ces contrôles se passent de base et d’identifiants.

Pour la recette HTTP, partir de la [démo MariaDB jetable](V115.md#recette-cumulée-des-huit-versions) avec les envois coupés et plusieurs processus PHP. Exécuter `python3 dev/full_test.py --write-demo --report`, puis répéter sur une base neuve en mode compact avec `--compact`. Le parcours lance aussi les tests de stock, de rejeu et de concurrence. Le rapport comptabilise les appels suivis par le client de test. Les courses simultanées sont vérifiées séparément sur le nombre de pièces créées et le motif des refus.

Pour les seules mesures locales, exécuter `python3 dev/concurrency_test.py --write-demo` sur la même configuration. Huit requêtes avec la même clé doivent produire un tiers. Deux facturations simultanées du même bon, sans clé, doivent produire une seule facture. Quatre clients lisent ensuite chacun dix fois la facture et contrôlent les données. Les durées incluent le transport HTTP local après découverte des schémas. La médiane et le 95e centile sont indicatifs et dépendent du serveur.

## 2.0 — Mise à jour et vérification

Conserver la configuration de l’entité, les droits natifs et les réglages OAuth existants. Aucune nouvelle table n’est nécessaire pour ces changements. Vérifier les droits d’écriture du processus PHP sur le répertoire de données. Le serveur refuse une écriture dont le contexte MCP ne correspond pas à l’opération demandée.

Après avoir actualisé le catalogue du client, vérifier `server_info` avec un compte en lecture seule puis avec un compte métier. La configuration maximale expose 214 opérations, dont 98 lectures. L’aperçu est réservé aux profils disposant d’écritures. En mode compact, le premier catalogue présente six outils au maximum et omet `dolibarr_write` en lecture seule. La recherche et les schémas détaillés sont filtrés selon les droits courants.

Avant de réactiver les automatismes, adapter les appels de suppression de tiers et de validation de factures de livraison. Vérifier le traitement des refus de schéma, des avertissements et de la reprise réseau sur une copie de test. L’envoi de relances doit rester désactivé sur une démo, sauf si un transport de capture strictement local a été installé et vérifié.

Pour vérifier la lecture seule, activer ce réglage sur la démo sans envoi et lancer `python3 dev/readonly_test.py` puis, sur la configuration compacte, `python3 dev/readonly_test.py --compact`. Le nombre de lectures disponibles dépend des modules et tarifs actifs. Le test exige que chaque écriture du catalogue soit masquée et inaccessible. Il ne modifie aucun réglage.

<a id="profils"></a>
## 2.1 — Autorisations

Dans **Configuration → Modules/Applications → Serveur MCP → Autorisations**, partir de l’entité entière et choisir le maximum nécessaire. Les réglages de domaines, les droits natifs, le périmètre commercial et la portée OAuth s’appliquent en plus. La lecture seule globale est prioritaire. Sans profil enregistré, y compris après migration, aucune écriture n’est permise.

| Profil | Périmètre maximal |
|---|---|
| Observateur | Lectures des domaines autorisés |
| Assistant commercial | Lectures commerciales et préparation de devis, commandes et factures clients en brouillon. Aucune validation, suppression, décision ni relance |
| Commercial | Préparation, conversion et validation des devis et commandes, décision sur devis, génération de documents et relances si activées |
| Comptabilité | Lecture commerciale et financière, création de factures, validation de factures clients, règlements et avoirs |
| Personnalisé | Liste positive des opérations cochées. Vérifier les lectures utiles avant d’autoriser une écriture |

Pour réduire les accès, afficher la règle par identifiant utilisateur, par application OAuth enregistrée ou pour toutes les clés API. Choisir un profil puis enregistrer. L’accès effectif correspond à l’intersection des règles. Une restriction sur les clés s’applique à toutes les connexions par clé de cette entité. Seul OAuth distingue chaque application authentifiée. « Hériter » retire la restriction supplémentaire.

Pour affiner un modèle, l’enregistrer puis ouvrir « Personnaliser les opérations », modifier les cases et choisir **Personnalisé**. Les suppressions et fusions sont absentes des profils prédéfinis. Une autorisation filtrée par opération ne masque pas les données liées dans les résultats d’autres opérations. Les informations serveur et l’aide filtrée restent accessibles selon les droits. Reconnecter le client pour rafraîchir la liste et vérifier `server_info`.

Sur une démo jetable uniquement, `MCPSERVER_DEMO=1 php dev/demo_policy.php` imprime la liste exhaustive à utiliser comme valeur de `MCPSERVER_POLICY` pour la recette complète. Ne pas utiliser cette liste en production. Sur une démo neuve sans profil et avec les écritures globales ouvertes, `python3 dev/policy_test.py --write-demo` teste le formulaire et les droits. Le compte de démo doit avoir le mot de passe de démonstration et la clé de la recette.

<a id="accord"></a>
## 2.2 · Accords et plafonds

Dans **Autorisations**, le repère **Accord web par défaut** indique les actions qui exigent normalement un accord dans la session Dolibarr de l’utilisateur. C’est le cas notamment des validations, refus, suppressions, règlements et envois. Il s’agit d’une confirmation par le titulaire du compte. Les circuits de double validation natifs continuent de s’appliquer.

1. À la réponse `MCP_APPROVAL_REQUIRED`, aucune action métier n’a encore eu lieu. Présenter le lien sur le domaine de l’ERP au titulaire du compte. Ne jamais approuver pour lui.
2. Ouvrir le lien avec le même compte, examiner la cible, les paramètres et le montant disponible, puis accepter ou refuser dans les cinq minutes suivant la création. L’ouverture du lien et l’accord seuls n’exécutent rien.
3. Après accord, répéter une seule fois la demande identique, depuis la même connexion logique. Le serveur consomme l’accord puis applique les contrôles métier. Un argument modifié ou un accord expiré exige une nouvelle décision. En cas de `MCP_APPROVAL_DENIED`, arrêter. En cas d’incertitude réseau, relire la pièce avant de décider de la suite.

L’aperçu est chiffré par Dolibarr dans le répertoire de données, avec une empreinte pour les PDF. Les demandes expirées sont nettoyées au prochain accès du compte. Utiliser un stockage privé et partagé avec verrouillage si plusieurs serveurs PHP traitent les requêtes. La clé d’idempotence, lorsqu’elle est fournie, reste une protection distincte contre les répétitions pendant 24 h. Une relance par devis est admise par fenêtre de cinq minutes, tous comptes de l’entité confondus.

**Configuration** propose deux plafonds facultatifs par entité, dans la monnaie de la société. Un champ vide signifie aucune limite. Zéro bloque les montants positifs. Le seuil exact est admis. Il n’y a aucun cumul quotidien.

- **Document TTC** couvre les validations de ventes et d’achats, l’acceptation d’un devis, l’approbation et la passation d’une commande fournisseur, la validation d’un contrat et l’activation d’un service, l’approbation d’une note de frais. Pour une activation, le montant du contrat est contrôlé à l’exécution.
- **Règlement** couvre les virements clients et fournisseurs, le total ventilé d’un paiement, l’application d’un avoir et les cotisations.

Un plafond actif bloque les montants invérifiables et les devises étrangères des opérations concernées. Les contrôles sont refaits sur les données métier avant modification. Les brouillons et les décisions de refus restent possibles avec les autorisations requises.

Pour la recette sur base locale jetable uniquement, `dev/approval_test.py` vérifie les décisions via HTTP et `dev/limits_test.py` vérifie les plafonds. Les scénarios historiques d’écriture exigent désormais `MCP_DEMO_APPROVALS=1` avec `MCPSERVER_DEMO=1` et `--write-demo` pour jouer les accords via les formulaires Dolibarr de la démo.

## 2.3 · Journal de l’entité

L’onglet **Journal**, réservé aux administrateurs internes, affiche les 100 derniers appels correspondant au jour UTC et aux filtres par compte, application, opération et état. En mode compact, il indique l’opération métier appelée. Un appel peut être à confirmer, refusé, réussi ou en erreur. La décision web seule ne signifie jamais que la pièce a été modifiée.

Le serveur conserve l’heure, les identifiants du compte et de l’application, le nom de l’outil, l’état et, lorsqu’il est identifiable, un numéro d’objet. Aucun texte libre, argument complet, résultat métier, clé API ou jeton ne figure dans ce journal. Les noms des comptes sont résolus à l’affichage. Les requêtes écartées avant l’appel d’un outil et les recherches dans le catalogue compact ne sont pas couvertes.

Conservation par défaut de sept jours UTC, réglable à 1, 7, 14 ou 30 jours. L’ancienne tranche est supprimée au prochain accès au journal après l’échéance. Deux fichiers de 1 Mio par jour au maximum sont conservés par entité, les appels les plus anciens pouvant être remplacés plus tôt. Le journal est local, modifiable par l’administrateur système. En cas d’échec de journalisation, un signalement part dans le journal technique de Dolibarr et le résultat métier est préservé.


## 2.5 · Règles de confirmation

Les [réglages de confirmation](DEMARRAGE.md#configurer-les-confirmations) se limitent aux écritures. En mode compact, le serveur contrôle le nom de l’opération métier et les arguments délégués. Le client ne choisit ni son profil ni son mode d’accord. Une règle invalide bloque l’opération concernée. Les seuils de confirmation sont vérifiés sur la demande puis sur les montants métier pendant la transaction.

Sur une démo locale de recette complète avec les plafonds initialement vides, lancez `MCPSERVER_DEMO=1 python3 dev/confirmations_test.py --write-demo`, puis ajoutez `--compact` sur une démo neuve configurée pour ce mode. Ce test modifie les règles, les plafonds et des pièces fictives.

## 2.6 · Identité, révision et aperçu

Sur une démo locale jetable entièrement configurée avec le profil de recette, les confirmations par défaut et les nouvelles options désactivées, lancer `python3 dev/reliability_test.py --write-demo`. Repartir d’une démo neuve en mode compact et ajouter `--compact`. La recette change temporairement les réglages et effectue des approbations web de démonstration. Ne jamais la lancer sur une base réelle.

Les assertions contrôlent les résultats paginés, le rejet des identités inexactes, l’absence d’effet métier de l’aperçu, une ligne modifiée à TTC constant après accord, le dépassement de remise, le prix inférieur au coût connu puis leurs corrections. Le test PHP `dev/sales_review_test.php` complète ces parcours avec les marges, le coût absent et les lignes de présentation. Ces contrôles ne mesurent pas la capacité d’un modèle à comprendre chaque demande. Pour un nouvel assistant, refaire des essais sur données fictives et vérifier séparément ses choix et les refus du serveur.

## 2.7 · Cas ambigus et charge en lecture

La recette `dev/reliability_test.py` contrôle également le cas où l’assistant a copié un code cohérent sur la mauvaise fiche. Elle vérifie la priorité sur Direct, le rejet, le changement de paramètres, l’accord à usage unique et l’absence de demande pour une fiche unique. Deux devis du même client servent à vérifier le refus d’un ajout sur le dernier brouillon puis l’ajout sur le devis choisi, même en ligne libre. Les tests de paiement et de stock comparent l’aperçu au résultat attendu, sans écriture métier.

Pour mesurer les lectures, utiliser une **démo MariaDB locale entièrement jetable**, vide, avec le profil Observateur, les modules de recette et plusieurs processus PHP. Les identifiants de démonstration et la variable `MCPSERVER_DEMO=1` sont réservés au banc de test. Lancer `python3 dev/scale_test.py --write-demo`, puis sur une seconde base neuve en mode compact ajouter `--compact`. Le jeu synthétique de 20 000 tiers, 10 000 articles et 50 000 factures à une ligne est inséré en SQL et reste dans la démo. Le test relève la médiane et le 95ᵉ percentile de sept séries de 40 consultations HTTP, quatre connexions concurrentes avec le même compte. Ces mesures locales ne prédisent ni les délais en production ni le débit en écriture.

## 2.13 · Contrats et abonnements

La suite complète sur démo locale MariaDB couvre les contrats et la récurrence avec les confirmations de test activées. Les scripts `contract_life_test.py`, `contract_billing_test.py`, `contract_conversion_test.py` et `recurring_test.py` vérifient les identifiants, montants, périodes, liens et états relus. La simulation du planificateur cible le seul modèle de la démo et annule sa transaction. Les deux opérations de courriel se vérifient séparément sur un collecteur local isolé, sans réseau. Les données de démonstration et les accords automatiques sont interdits sur une instance réelle.

Le plafond TTC couvre aussi les ajouts et modifications sur contrat validé, la conversion depuis une vente, la facture partielle et les modèles lors de leur création, modification de prix ou de prestation, replanification et reprise. Le plafond est appliqué au montant de chaque opération. Il ne limite pas le cumul des échéances futures.
