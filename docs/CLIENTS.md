# Connecter son assistant à Dolibarr

Ces exemples s’appuient sur les documentations des éditeurs. **Les clients réels n’ont pas été testés.** Les options dépendent du forfait, de l’administrateur et de la version utilisée.

1. Préparez [Dolibarr en lecture seule](DEMARRAGE.md). Copiez l’URL complète de **Serveur MCP → Réglages**, par exemple `https://erp.example.org/custom/mcpserver/mcp/server.php`.
2. Choisissez **Streamable HTTP**. Vérifiez que le client peut atteindre cette URL en HTTPS. Pour un assistant hébergé, la connexion part de son infrastructure. Vérifiez aussi que votre organisation autorise l’envoi de ces données au fournisseur.
3. Choisissez **une seule** méthode d’accès. N’insérez aucun secret dans une discussion, une URL, une capture d’écran ou un fichier versionné.

| Méthode | Prérequis |
|---|---|
| [OAuth du module](OAUTH.md) | L’administrateur publie la découverte, active OAuth et enregistre l’application avec son **URI de retour exacte**. Le client accepte cet identifiant, le flux code avec PKCE `S256` et le paramètre `resource`. Commencez par `mcp.read`. |
| Clé API utilisateur | Le client sait envoyer la clé de la fiche utilisateur dans l’en-tête **`DOLAPIKEY`** à chaque requête. Utilisez son coffre de secrets. L’en-tête `Authorization: Bearer` est réservé aux jetons OAuth du module. |

Le module ne propose ni enregistrement dynamique des applications (DCR), ni découverte du client par document de métadonnées (CIMD). En cas de retour variable, de client imposé ou d’en-tête refusé, choisissez une autre méthode compatible. Gardez l’authentification obligatoire.

## ChatGPT sur le Web

- Vérifiez que votre espace permet d’ajouter un serveur MCP personnalisé. Sur Business, demandez à un administrateur ou propriétaire de l’ajouter. Sur Enterprise/Edu, la création peut être déléguée.
- Dans **Plugins → + → Ajouter un serveur MCP personnalisé** ou **Applications → Créer** selon l’interface, indiquez l’URL MCP. Choisissez **OAuth** avec les identifiants d’un client préenregistré. ChatGPT ne transmet pas de clé `DOLAPIKEY`.
- Copiez dans l’onglet **OAuth** de Dolibarr l’URI de redirection affichée par ChatGPT pour **cette connexion**. Saisissez dans ChatGPT l’identifiant obtenu et, pour un client confidentiel, le secret via le champ prévu. Si l’interface ne propose pas ces options, la connexion directe peut être impossible.
- Autorisez la lecture sur votre site Dolibarr. Vérifiez la liste des outils avant publication et choisissez **Toujours demander** dans les autorisations de l’application quand ce réglage est disponible.

[Ajout d’un serveur](https://help.openai.com/fr-fr/articles/12584461-connecting-custom-mcp-servers-in-chatgpt) · [Identifiants OAuth](https://developers.openai.com/api/docs/guides/custom-mcp-server) · [Redirection](https://developers.openai.com/plugins/build/auth) · [Autorisations](https://help.openai.com/fr-fr/articles/20001495-managing-app-permissions-in-chatgpt)

## Claude

- Dans **Paramètres → Connecteurs**, ajoutez un connecteur personnalisé distant avec l’URL MCP. Pour un espace géré, vérifiez l’autorisation de l’organisation.
- Choisissez **OAuth → Votre propre client OAuth**. Enregistrez dans Dolibarr l’URI de retour indiquée par Anthropic (`https://claude.ai/api/mcp/auth_callback` selon son guide). Reportez l’identifiant et, le cas échéant, le secret dans les champs dédiés de Claude.
- Autre possibilité si votre organisation l’autorise et si Claude accepte ce nom d’en-tête, utilisez **Clé API → En-tête personnalisé → `DOLAPIKEY`** pour un compte individuel. Évitez les clés partagées.

[Guide Anthropic des connecteurs MCP distants](https://support.claude.com/fr/articles/11175166-commencer-avec-les-connecteurs-personnalises-utilisant-mcp-distant)

## Codex CLI

Exemple avec le **mode compact activé dans Dolibarr**. Faites fournir la variable `DOLIBARR_MCP_KEY` au processus de Codex par votre gestionnaire de secrets. Utilisez un compte restreint et évitez d’exposer cette variable aux commandes exécutées dans le projet.

Ajoutez cette section dans votre fichier personnel `~/.codex/config.toml` en remplaçant l’URL.

```toml
[mcp_servers.dolibarr]
url = "https://erp.example.org/custom/mcpserver/mcp/server.php"
env_http_headers = { DOLAPIKEY = "DOLIBARR_MCP_KEY" }
enabled_tools = ["server_info", "dolibarr_help", "dolibarr_search", "dolibarr_describe", "dolibarr_read"]
default_tools_approval_mode = "prompt"
```

Vérifiez la configuration avec `codex mcp list`, redémarrez Codex et consultez `/mcp`. En mode standard, remplacez `enabled_tools` par une liste de noms métier, par exemple `["server_info", "dolibarr_help", "thirdparty_list"]`. En compact, `dolibarr_read` donne accès à toutes les consultations permises par Dolibarr.

[Configuration et authentification MCP dans Codex](https://developers.openai.com/codex/mcp/)

## Autre client MCP

Renseignez l’URL et la méthode choisie dans le transport HTTP. Avec une clé, vous pouvez préciser l’entité par l’en-tête `DOLAPIENTITY` contenant son identifiant entier positif. Après initialisation, consultez `tools/list` puis appelez `server_info` via `tools/call`.

## Vérifier et révoquer

- Contrôlez l’entité, le compte, `read_only` et `compact` dans `server_info`. Suivez le [premier essai](DEMARRAGE.md#premier-essai). Après tout changement, reconnectez le client et actualisez le catalogue.
- Le mode **Direct** ou **Direct jusqu’au seuil** dans [Confirmations](DEMARRAGE.md#configurer-les-confirmations) évite le retour dans l’ERP pour les opérations admissibles. En mode strict, un accord web est requis pour des noms de clients proches, des libellés partagés ou absents et pour ajouter une ligne en présence de plusieurs brouillons du même type chez ce client. Le client peut toujours demander son propre accord. Un paramètre envoyé par l’assistant ne peut pas modifier la règle du serveur.
- Maintenez une confirmation humaine pour chaque écriture. Si le client filtre par nom d’outil, utilisez le mode standard pour distinguer chaque opération. N’autorisez jamais automatiquement `dolibarr_write`.
- Pour couper l’accès, révoquez l’autorisation sur `/custom/mcpserver/oauth/connections.php` ou remplacez la clé dans Dolibarr. Supprimez ensuite la connexion du client.
