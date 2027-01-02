# Serveur MCP pour Dolibarr · 2.13.0

Interrogez Dolibarr, préparez un devis ou rapprochez une facture de ses expéditions depuis un assistant compatible [MCP](https://modelcontextprotocol.io/). Ce module PHP utilise les classes métier de Dolibarr et le [SDK PHP officiel](https://github.com/modelcontextprotocol/php-sdk).

**[Démarrer en lecture seule](docs/DEMARRAGE.md)** · [Configurer le client](docs/CLIENTS.md) · [OAuth](docs/OAUTH.md) · [Catalogue des 214 opérations](docs/CATALOGUE.md) · [Contrats et abonnements](docs/CONTRATS.md) · [Confirmations](docs/DEMARRAGE.md#configurer-les-confirmations) · [Migrations](CHANGELOG.md)

## Installation et mise à jour

**Dolibarr 24.0+ et PHP 8.2+**. Pour le premier essai, utilisez une instance de test et un compte interne sans droits d’administration.

1. Déployez `module_mcpserver-2.13.0.zip` dans **Configuration → Modules/Applications → Déployer/Installer un module externe**. Les dépendances sont incluses. Le ZIP des sources GitHub nécessite Composer.
2. Activez **API REST**, **Serveur MCP** et **Tiers**. Accordez au compte de test **Accéder au serveur MCP** et la lecture des tiers.
3. Ouvrez **Serveur MCP → Démarrage** en HTTPS. Vérifiez le diagnostic, choisissez le mode compact ou standard puis **Activer la lecture des tiers**. Ce bouton ouvre le serveur en lecture seule sur les tiers et contacts et coupe les courriels et transferts de fichiers pour toute l’entité.
4. [Connectez le client](docs/CLIENTS.md) à l’URL affichée via HTTPS et Streamable HTTP, par clé `DOLAPIKEY` ou par [OAuth](docs/OAUTH.md). Ne communiquez jamais de clé à l’assistant.
5. Demandez « Vérifie mon compte et mon entité avec `server_info`. Confirme que je suis en lecture seule, puis liste au plus trois tiers. » [Contrôlez le résultat](docs/DEMARRAGE.md#premier-essai).

**Mise à jour** — Sauvegardez l’installation, suspendez les automatisations et lisez les [changements par version](CHANGELOG.md) avant de remplacer le module. Vérifiez les profils, les plafonds et le parcours d’approbation, puis reconnectez les clients et actualisez le catalogue.

<details>
<summary>Installer depuis les sources avec Composer 2</summary>

```bash
cd htdocs/custom
git clone https://github.com/guiltekmdion/Serveur-MCP-Dolibarr.git mcpserver
cd mcpserver
composer install --no-dev --optimize-autoloader
composer check-platform-reqs --no-dev
```

Après une mise à jour des sources, relancez les deux commandes Composer. Pour créer le ZIP avec Composer, zip et unzip, exécutez `bash dev/package.sh /tmp/distribution` depuis le dépôt.

</details>

## Réduire le catalogue

L’administrateur choisit les domaines dans **Réglages** et les opérations dans **Autorisations**. Commencez par le [profil](docs/DEMARRAGE.md#choisir-un-profil) le plus restreint adapté au besoin. Les modules actifs, les droits métier, le périmètre des fiches et la portée OAuth s’appliquent aussi. Une fiche peut contenir des données associées à d’autres domaines.

| Besoin | Domaines à conserver ensemble |
|---|---|
| Préparer ou valider une expédition | Expéditions, ventes, produits et stocks |
| Facturer un bon de livraison | Expéditions et ventes |
| Enregistrer un virement client | Ventes, banque et comptabilité |

Le mode standard, actif à l’installation, expose un outil par opération disponible. Préférez-le si votre client gère ses autorisations par nom d’outil ou charge déjà les schémas à la demande.

## Mode compact

Activez **Réglages → Mode compact (recherche à la demande)**, puis actualisez le catalogue du client. Vérifiez `compact: true` dans `server_info`. Les mêmes contrôles et les mêmes opérations restent accessibles, avec **six outils au maximum**.

| Outil | Rôle |
|---|---|
| `server_info` | Contrôler le compte, l’entité, les profils et les options. |
| `dolibarr_help` | Obtenir une procédure Dolibarr en français. Sans argument, consulter le sommaire. |
| `dolibarr_search` | Rechercher une opération par mots-clés. Pour trouver une fiche, passer ensuite par `dolibarr_read` et `thirdparty_list` ou `product_list`. Sans `query`, parcourir le catalogue avec `offset` et `next_offset`. |
| `dolibarr_describe` | Lire les paramètres et les précautions d’une opération par son nom exact. |
| `dolibarr_read` | Exécuter une consultation avec `name` et `arguments`. |
| `dolibarr_write` | Exécuter une écriture autorisée. Cet outil disparaît si aucune écriture n’est permise. |

**Exigez une confirmation à chaque appel de `dolibarr_write`** en affichant l’opération et ses arguments. Pour éviter un retour dans Dolibarr à chaque devis, ouvrez **Serveur MCP → Confirmations**. Sélectionnez le compte ou l’application, recherchez « devis » puis réglez `sales_validate.proposal` sur **Direct jusqu’au seuil**. Le [guide des confirmations](docs/DEMARRAGE.md#configurer-les-confirmations) détaille les priorités. Les droits, les plafonds et les contrôles métier restent applicables.

## Vérifier avant d’écrire

Demandez par exemple « Repère le client et les produits, demande-moi de trancher en cas de doute, puis montre-moi la validation du devis sans l’exécuter. » L’opération de lecture `dolibarr_preview` vérifie les paramètres et indique si un accord web sera nécessaire. En mode compact, elle passe par `dolibarr_read`.

Dans **Réglages → Ventes de l’entité**, activez le [mode strict et les contrôles commerciaux](docs/DEMARRAGE.md#vérifier-une-vente) pour faire refuser une référence manquante, un brouillon modifié ou une remise excessive. Le mode strict est facultatif. En 2.7, s’il est actif, un accord web est requis pour les clients aux noms proches, les articles de libellé partagé ou absent et les ajouts quand un client possède plusieurs brouillons du même type, même en accès Direct.

## Du devis à la facture

L’aide locale `dolibarr_help` répond par exemple à « Comment facturer uniquement les articles expédiés ? ». Elle indique les étapes dans Dolibarr et les opérations disponibles. Elle ne modifie aucune donnée.

- **Devis structuré** — Ouvrez un groupe avec `sales_add_title`, ajoutez ses lignes, puis passez l’identifiant du titre à `sales_add_subtotal`. Fermez d’abord les sous-groupes. [Vérifiez les réglages natifs et les montants](docs/API-24.md).
- **Validité et décision** — `proposal_create` reprend la durée définie dans Dolibarr. Fixez la fin de validité à la création ou avec `proposal_set_validity` sur le brouillon. Relisez le devis avant `sales_validate`. Attendez la réponse du client pour `proposal_close`. L’expiration seule ne vaut pas refus.
- **Facturation partielle** — Sur une expédition validée, contrôlez `shipment_get` puis `shipment_billing_preview`. Transmettez la référence et le TTC vérifiés à `invoice_from_shipment` et relisez le brouillon. `invoice_from_order` concerne la commande entière. [Consulter les règles de cumul et de confirmation des écarts](docs/QUALITE.md).

[Référence des opérations](docs/CATALOGUE.md) · [Démo et tests sur base jetable](https://github.com/guiltekmdion/Serveur-MCP-Dolibarr/tree/main/demo) · [Dépannage et désactivation](docs/DEMARRAGE.md#dépannage)
