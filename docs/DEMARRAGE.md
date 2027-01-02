# Premier accès au serveur MCP

## Installer le ZIP

Prévoyez **Dolibarr 24.0+**, **PHP 8.2+**, un compte administrateur pour le déploiement et un utilisateur interne restreint pour les essais. Sur une installation existante, consultez d’abord les [notes de migration](../CHANGELOG.md).

1. Dans **Configuration → Modules/Applications → Déployer/Installer un module externe**, chargez `module_mcpserver-2.13.0.zip` avec ses dépendances. Si vous avez les sources, suivez [l’installation avec Composer](../README.md#installation-et-mise-à-jour).
2. Activez les modules **API REST**, **Tiers** et **Serveur MCP**. Dans les permissions de l’utilisateur de test, accordez **Accéder au serveur MCP** et la lecture des tiers.
3. Ouvrez **Serveur MCP → Démarrage** dans l’entité à tester. Corrigez les prérequis signalés. Vérifiez que Dolibarr connaît sa véritable URL HTTPS, y compris derrière un proxy. Le diagnostic reste local et ne contacte aucun service extérieur.
4. Sur une installation neuve, le serveur est fermé, tous les domaines sont cochés et le mode standard est sélectionné. Choisissez **Compact** (outils à la demande) ou **Standard** dans l’assistant, puis **Activer la lecture des tiers**. Ce bouton remplace les réglages de l’entité pour limiter le catalogue à **Tiers et contacts**, imposer la lecture seule et désactiver les envois et transferts de fichiers. Il exige déjà le profil **Observateur** et le domaine Tiers et contacts. Les restrictions par compte et application ne changent pas.
5. Copiez l’URL complète du serveur et [configurez votre client](CLIENTS.md) avec une clé utilisateur ou [OAuth](OAUTH.md) en lecture seule. **Fermer le point d’accès MCP** coupe les appels sans effacer vos réglages. Pour une configuration existante, utilisez **Réglages** et **Autorisations** pour conserver vos choix.

## Premier essai

Demandez à l’assistant de lire `server_info`. Comparez `entity` et `user_id` aux identifiants attendus. Vérifiez `profiles`, `read_only: true` et `compact`. Arrêtez si le compte ou l’entité diffère.

Demandez ensuite de lister au plus trois tiers. Pour un client technique, voici le contenu de `params` pour `tools/call`.

**Mode standard**

```json
{"name":"thirdparty_list","arguments":{"limit":3}}
```

**Mode compact** — Recherchez puis décrivez l’opération avant de l’appeler.

```json
{"name":"dolibarr_search","arguments":{"query":"tiers"}}
```

```json
{"name":"dolibarr_describe","arguments":{"name":"thirdparty_list"}}
```

```json
{"name":"dolibarr_read","arguments":{"name":"thirdparty_list","arguments":{"limit":3}}}
```

Une liste vide est possible. Comparez avec les fiches visibles dans Dolibarr **sous le même compte**. `thirdparty_create` et `dolibarr_write` doivent être absents en lecture seule. L’administrateur peut retrouver `thirdparty_list` dans **Journal**, y compris en mode compact.

## Choisir un profil

Dans **Autorisations**, réglez d’abord le maximum pour l’entité. Les règles utilisateur, application OAuth et clés API peuvent seulement le restreindre. La règle des clés s’applique à **toutes les clés de l’entité**. Pour distinguer deux applications, enregistrez deux clients OAuth. **Hériter** enlève la restriction de la règle sélectionnée.

| Besoin | Profil | Limite utile |
|---|---|---|
| Consulter les données autorisées | **Observateur** | Aucune écriture. Réduisez aussi les domaines visibles. |
| Préparer des devis, commandes ou factures clients | **Assistant commercial** | Brouillons et lectures commerciales. Aucune validation ni relance. |
| Convertir, classer un devis, valider un devis ou une commande | **Commercial** | Relances si activées. Validation des factures exclue. |
| [Gérer les contrats et abonnements](CONTRATS.md) | **Contrats** | Services, contrats, PDF et factures récurrentes en brouillon. Envoi exclu. |
| Facturer, valider une facture client, enregistrer un règlement ou imputer un avoir | **Comptabilité** | Validation des devis et commandes exclue. |
| Choisir des opérations précises, par exemple la gestion des expéditions | **Personnalisé** | Cochez aussi les lectures nécessaires au contrôle des pièces. |

Pour partir d’un profil prédéfini, enregistrez-le, ouvrez **Personnaliser les opérations**, ajustez les cases, sélectionnez **Personnalisé** et enregistrez. Les suppressions et fusions exigent une sélection explicite. Une autorisation sur une opération peut donner accès à des données liées.

Pour ouvrir les écritures, commencez sur une base de test avec **Assistant commercial**. Vérifiez les droits métier, les domaines, les restrictions par compte et les plafonds. Désactivez **Lecture seule** en dernier. Avec OAuth, demandez un nouveau consentement pour `mcp.read mcp.write`. Reconnectez le client et exigez sa confirmation pour chaque écriture.

## Plafonds par opération

Dans **Réglages → Plafonds de l’entité**, saisissez les montants en devise de la société, sans séparateur de milliers, puis enregistrez. Un champ vide laisse le plafond désactivé. **Zéro** bloque tout montant non nul couvert. Un montant égal au plafond reste possible sous réserve des autres contrôles.

| Plafond | Opérations couvertes |
|---|---|
| Engagement par document TTC | Validation client et fournisseur, acceptation d’un devis, approbation et passage d’une commande fournisseur, validation de contrat, activation de service, approbation de note de frais. |
| Règlement ou imputation par opération | Virements clients et fournisseurs, paiement client ventilé sur son total, imputation d’avoir, cotisation. |

Le contrôle porte sur la valeur absolue de chaque opération. Les créations de brouillons et les refus restent possibles. Plusieurs paiements distincts ne sont pas cumulés. Un accord ne permet jamais de dépasser un plafond. Un plafond actif bloque les montants invérifiables et les devises étrangères des opérations couvertes.

## Vérifier une vente

1. Dans **Réglages → Ventes de l’entité**, choisissez **Oui** pour exiger l’identité du client, la référence et la révision. Reconnectez l’assistant et vérifiez `sales_strict: true` dans `server_info`. Si un ancien client ne transmet pas les trois champs ci-dessous, mettez-le à jour avant d’activer ce mode.
2. Cherchez le tiers et les articles avec `thirdparty_list` et `product_list`. Si `selection.status` vaut `ambiguous` ou `incomplete`, demandez le code client ou la référence exacte. Même avec un seul résultat affiché, `has_more` peut signaler une suite. Une liste vide ne prouve pas l’absence du tiers.
3. Passez le nom exact ou le code du client dans `expected_customer` pour créer un devis, une commande ou une facture client. Pour ajouter un article du catalogue, passez sa référence dans `expected_product_ref` avec `product_id`. Les lignes libres restent possibles. Même hors mode strict, deux noms identiques parmi les tiers visibles exigent un code unique. Deux libellés identiques exigent la référence.
4. Relisez le brouillon avec `proposal_get`, `order_get` ou `invoice_get`. Contrôlez les dates, les lignes, les sous-totaux et le TTC. Présentez `review.warnings` à l’utilisateur et résolvez `review.blocking`. Transmettez `review.revision` dans `expected_revision` pour `sales_validate`. Après tout changement, relisez la pièce et faites confirmer la nouvelle version. Une révision fournie est toujours vérifiée, même hors mode strict.

Une opération visible indique que le compte peut la demander. Pour répondre à « Puis-je valider ce devis ? », lisez le brouillon avec `proposal_get`. Si `review.blocking` contient un motif, expliquez le blocage. Sinon, contrôlez les règles avec `dolibarr_preview`. Une question sur la faisabilité ne vaut jamais autorisation d’écrire.

### Quand le choix demande un accord

En **mode strict**, même en accès Direct, une décision web est requise dans trois cas.

- À la création d’un devis, d’une commande ou d’une facture client standard, une autre fiche visible présente le même début de nom. Le serveur compare les deux premiers mots si le nom en comporte au moins trois, sinon le premier mot. Le préfixe retenu doit correspondre au nom complet d’une autre fiche ou être suivi d’une espace. Les noms identiques nécessitent toujours un code client unique.
- À l’ajout d’une ligne, même libre, ce client possède plusieurs brouillons standard du même type dans l’entité. Relisez le numéro demandé, le tiers et le total actuel. N’utilisez jamais le dernier brouillon par défaut.
- À l’ajout d’un article du catalogue, le libellé est vide ou partagé avec un autre article visible. Vérifiez la référence, la quantité et le tarif avant d’approuver.

Par exemple, « Atelier Boréal Tours » et « Atelier Boréal Blois » nécessitent une confirmation, même avec le bon code. L’aperçu indique le motif dans `selection_warning`. Contrôlez la ville, le code et la pièce demandée. Après accord, l’assistant reprend une seule fois les mêmes paramètres et la même clé. La décision vaut pour cette opération, sans autorisation permanente du client ou de l’article. Un refus ne doit pas être contourné par une ligne libre.

Le rapprochement repose sur les libellés des fiches visibles. Des noms différents peuvent désigner le même groupe, et des noms proches peuvent désigner des clients sans lien. Si chaque création doit être confirmée, réglez **Accord web** sur les trois créations dans **Confirmations**. Une ligne libre ne déclenche pas la vérification du catalogue. Les conversions depuis une pièce existante restent hors de ces trois vérifications.

### Contrôler les prix

Sur les devis, commandes et factures clients, `unit_price_ht` est le prix unitaire HT de la pièce avant remise. Le champ `price_context` rappelle sa portée. Avec `product_id = 0`, la ligne ne renvoie à aucun article. Même si la ligne est liée à un article, vérifiez son tarif actuel dans le catalogue avant de le citer. Une ligne libre à 100 € HT avec 20 % de remise vaut 80 € HT par unité et ne renseigne aucun tarif catalogue.

La **remise maximale** vise le pourcentage de remise de chaque ligne ordinaire à la validation des ventes standard. Par exemple, avec 15 %, 15 % passe et 15,01 % bloque. Laissez vide pour désactiver. Le **blocage des ventes à perte** compare le prix HT net au coût positif renseigné sur la ligne. Un coût absent ou nul ne permet pas de détecter une perte. Avec ce réglage, les comptes sans accès aux marges ne peuvent pas valider ces pièces par MCP. Les titres, sous-totaux et imputations d’avoirs ne sont pas assimilés à des articles. Ces règles concernent le MCP. Une référence exacte ne prouve pas que le choix correspond à l’intention du demandeur.

### Prévisualiser une écriture

`dolibarr_preview` est une lecture accessible aux profils qui disposent d’écritures. Dans un profil personnalisé, cochez aussi cette consultation. En mode compact, appelez `dolibarr_read` avec ces arguments fictifs après avoir remplacé les exemples par les données relues.

```json
{
  "name": "dolibarr_preview",
  "arguments": {
    "operation": "sales_validate",
    "parameters": {
      "kind": "proposal",
      "id": 42,
      "expected_ref": "(PROV42)",
      "expected_total_ttc": 240,
      "expected_revision": "remplacer-par-review.revision"
    }
  }
}
```

Pour expliquer une décision, reprenez le motif de l’aperçu dans `approval_reason`. Le code `approval_basis` distingue les règles par défaut (`default_web`, `default_direct`), les règles configurées (`configured_web`, `configured_direct`), un seuil (`within_threshold`, `above_threshold`, `amount_unavailable`) et une sélection ambiguë (`strict_selection`). Une règle web déjà applicable reste indiquée comme motif principal, même si `selection_warning` demande aussi de vérifier la cible.

Pour une validation de devis, le mode strict exige la révision du brouillon. La règle de confirmation décide séparément de l’accord web. Avec un seuil inclusif de 500 €, une pièce à 500 € passe ce contrôle et une pièce à 500,01 € nécessite l’accord. Les plafonds bloquants et les droits restent prioritaires.

En mode standard, passez directement l’objet `arguments` à `dolibarr_preview`. Le résultat contient `executed: false`, l’effet prévu et `requires_web_approval`. La prévisualisation contrôle le schéma, la disponibilité de l’opération et les règles de confirmation et de plafond sur les montants déclarés. Pour la validation d’une vente lisible, elle relit aussi la pièce. Elle ne réserve aucun numéro, ne demande aucun accord et ne simule pas les déclencheurs Dolibarr. Les contrôles métier définitifs, notamment ceux des factures liées aux livraisons, ont lieu à l’exécution. N’appelez l’écriture qu’après vérification et accord de l’utilisateur.

Pour un paiement ventilé, contrôlez d’abord les factures et règlements existants. L’aperçu vérifie les parts, les doublons et la somme. Il affiche les soldes calculés à partir des valeurs fournies dans `requested.allocations`. Si le solde indiqué est faux ou a changé, seule la lecture de la pièce à jour permet de le savoir. Pour les expéditions, `requested.all_remaining` indique une demande portant sur tout le reliquat. Les données libres, fichiers et références bancaires restent hors de ce résumé.

## Configurer les confirmations

Dans **Serveur MCP → Confirmations**, choisissez la cible puis cliquez sur **Afficher**. Sans réglage, les 80 opérations sensibles exigent toujours un accord web. Les 36 autres écritures peuvent s’exécuter directement si les droits le permettent. L’onglet **Autorisations** fixe les droits maximums. Un réglage de confirmation ne donne jamais un droit supplémentaire.

**Exemple pour les devis jusqu’à 5 000 € TTC**

1. Sélectionnez **Utilisateur Dolibarr**, saisissez son identifiant et cliquez sur **Afficher**. Pour une intégration unique, vous pouvez plutôt sélectionner son application OAuth.
2. Recherchez « devis » et choisissez la ligne **Devis** `sales_validate.proposal`. Réglez-la sur **Direct jusqu’au seuil**, saisissez `5000` en devise de la société et enregistrez cette ligne.
3. Vérifiez le compte et l’entité dans `server_info`. Si le compte dispose du droit de validation, un devis de 5 000 € TTC peut être validé depuis le client. À 5 000,01 €, un accord web est requis. Les commandes et les factures conservent leurs propres réglages.
4. Pour revenir en arrière, choisissez **Hériter** sur cette ligne et enregistrez. Vérifiez les autres règles applicables. Pour imposer un accord dans tous les cas, sélectionnez **Accord web**.

| Réglage | Effet pour une écriture autorisée |
|---|---|
| Interdit | Masque l’opération et bloque son exécution. Si plusieurs types de pièces partagent un outil, il reste visible pour les types permis. |
| Accord web | Exige une décision personnelle à usage unique dans Dolibarr. |
| Direct jusqu’au seuil | Inclut le montant saisi en valeur absolue. Au-delà ou sans montant connu, un accord web est demandé. Un montant réel incohérent bloque l’exécution. |
| Direct | Exécution sans accord web, sauf pour les [sélections ambiguës en mode strict](#quand-le-choix-demande-un-accord). Videz le champ de seuil avant de choisir cette option. Le client IA peut encore demander une confirmation. |
| Hériter | Retire le réglage de la cible. Sans aucune règle explicite, le comportement par défaut s’applique. |

Les règles explicites de l’entité, des profils appliqués, du compte et de la connexion se cumulent. **Interdit** prime sur **Accord web**, puis sur le seuil le plus bas, puis sur **Direct**. Une règle de profil s’applique dès que l’entité, le compte ou la connexion utilise ce profil. La cible **Tous les profils personnalisés** concerne toutes les sélections personnalisées. La cible **Toutes les clés API** couvre toutes les connexions par clé de cette entité. Seul OAuth distingue les applications.

Le seuil de confirmation est proposé pour les validations clients et fournisseurs, l’acceptation d’un devis, l’approbation et la passation d’une commande fournisseur, la validation d’un contrat, l’approbation d’une note de frais, les virements, le règlement ventilé, l’imputation d’un avoir et les cotisations. Sur une opération partagée, les autres décisions, par exemple un refus de devis, demandent l’accord web si le mode seuil est choisi. Pour l’activation d’un service, le total est connu seulement à l’exécution et aucun seuil de confirmation n’est proposé.

Les [plafonds de l’entité](#plafonds-par-opération) bloquent tout dépassement, même après accord. Le mode Direct conserve les droits natifs, les contrôles de référence et de montant, les circuits de double validation, les options d’envoi et les protections contre les doublons. Conservez une validation humaine dans le client pour les actes sensibles. Si le client ne la propose pas, gardez **Accord web**.

## Approuver une opération

Lorsqu’un accord web est requis, utilisez le même compte Dolibarr que la connexion MCP. Cette confirmation n’instaure pas une validation par un second responsable.

1. Si le serveur répond `MCP_APPROVAL_REQUIRED`, **aucune écriture n’a eu lieu**. L’assistant doit vous présenter le lien. Vérifiez le domaine et ouvrez-le vous-même avec le même compte dans la même entité.
2. Contrôlez l’opération, les identifiants, les montants et les arguments. En cas de doute, choisissez **Refuser**. Après `MCP_APPROVAL_DENIED`, arrêtez.
3. **Autoriser une fois** permet de refaire le même appel. Le clic n’exécute rien. Demandez à l’assistant de le renvoyer **une fois** dans les cinq minutes suivant la demande initiale, avec les mêmes arguments, la même connexion et la même clé d’idempotence si utilisée.
4. Vérifiez la pièce dans Dolibarr. Après une réponse réseau incertaine, relisez la pièce avant toute reprise. Un client capable de fournir `Idempotency-Key` doit garder un UUID par intention. [Détails sur les reprises](QUALITE.md#reprise).

La page présente les valeurs demandées. Comparez-les à la pièce dans l’ERP avant de décider. Pour un PDF, comparez son empreinte SHA-256. Le montant d’une activation de service est contrôlé à l’exécution sur le contrat.

Le serveur conserve au plus 20 demandes actives par compte et entité. L’aperçu chiffré est limité à 32 Kio. Les accords exigent le chiffrement natif de Dolibarr (OpenSSL et clé d’instance), un stockage privé accessible en écriture et des verrous partagés si plusieurs serveurs traitent les requêtes. En cas d’indisponibilité, l’action est bloquée.

## Journal

Dans **Serveur MCP → Journal**, l’administrateur retrouve les 100 derniers appels correspondant au jour UTC et aux filtres de l’entité. Filtrez par compte, application, opération ou état. Un identifiant numérique est affiché quand il est disponible. Les connexions par clé partagent le libellé **Clé API**.

Le journal local est actif par défaut. Il exclut les contenus, clés, paramètres libres et réponses brutes. Les rejets avant sélection d’une opération, dont l’échec d’authentification, n’y figurent pas. Une ligne « À confirmer » indique une demande, jamais la réussite de l’écriture.

La conservation est de **7 jours** par défaut, au choix 1, 7, 14 ou 30 jours. La purge intervient au prochain accès. La rotation à deux fichiers de 1 Mio par jour et par entité peut réduire cet historique. Traitez ce journal comme une aide au suivi opérationnel.

## Dépannage

| Symptôme | Vérification |
|---|---|
| `503` | Consulter **Démarrage**, puis vérifier les modules, le point d’accès et la présence de `vendor/autoload.php`. |
| `401` | Vérifier le mode d’accès, les en-têtes transmis par le proxy et, en OAuth, [la découverte](OAUTH.md). |
| `403` ou `Invalid Host header` | Vérifier les droits, l’entité et l’hôte public de `$dolibarr_main_url_root` dans `htdocs/conf/conf.php`. Le proxy doit préserver `Host` et le protocole et le port publics vus par PHP. |
| Outil absent | Vérifier `server_info` puis les [domaines nécessaires](../README.md#réduire-le-catalogue), profils, droits, portées et restrictions du client. En compact, utiliser `dolibarr_search`. |
| Approbation expirée | Vérifier d’abord la pièce. Si l’opération reste nécessaire, présenter une nouvelle demande à l’utilisateur. |
| Journal inaccessible | Vérifier l’écriture par PHP dans `DOL_DATA_ROOT/mcpserver`. Maintenir les données hors accès web. |

Sur plusieurs serveurs, partagez le répertoire de données avec des verrous de fichiers fiables. Derrière un proxy de confiance, assurez-vous que `REMOTE_ADDR` représente l’adresse réelle pour les restrictions IP. Ne consignez jamais les en-têtes d’authentification.

## Désactiver l’accès

Pour interrompre les appels, désactivez le point d’accès dans **Réglages**. Pour retirer un accès individuel, [révoquez l’autorisation ou remplacez la clé](CLIENTS.md#vérifier-et-révoquer).

Pour désinstaller le module, supprimez d’abord dans **OAuth** les applications dont vous souhaitez retirer les identifiants. Désactiver OAuth ou le module révoque les jetons de l’entité et conserve les applications enregistrées. Désactivez le module avant de retirer son répertoire de code. Les pièces et les opérations créées restent dans Dolibarr.
