# Connecter un client MCP à Dolibarr avec OAuth

OAuth permet à chaque utilisateur de se connecter à Dolibarr dans son navigateur, puis d’autoriser une application à agir avec ses droits. L’application reçoit des jetons révocables. Elle n’a besoin ni du mot de passe Dolibarr ni d’une clé `DOLAPIKEY`.

**Avant de commencer**, vérifiez que le client accepte un identifiant fourni par l’administrateur, le flux `authorization_code` avec PKCE `S256`, une URI de retour fixe et le paramètre `resource`. L’enregistrement dynamique des clients et les ports de retour aléatoires ne sont pas pris en charge.

## 1. Préparer Dolibarr

1. Suivez [l’installation du module](../README.md#installation-et-mise-à-jour), avec les dépendances Composer incluses dans le ZIP ou installées depuis les sources. Activez les modules **API REST** et **Serveur MCP**, puis le point d’accès MCP dans les réglages. Gardez la lecture seule pour le premier essai.
2. Attribuez **Accéder au serveur MCP** et les droits métier utiles aux comptes concernés. Chaque appel vérifie à nouveau le compte, ses droits et l’entité.
3. Configurez `$dolibarr_main_url_root` dans `htdocs/conf/conf.php` avec l’URL publique HTTPS de Dolibarr. Incluez le port hors 443 et le préfixe éventuel, par exemple `https://erp.example.org/dolibarr`.
4. Ouvrez la configuration de **Serveur MCP → OAuth** avec un compte administrateur. Relevez les URL de la ressource MCP, de l’émetteur, de la découverte et de la destination de réécriture.

### HTTPS et proxy

PHP doit recevoir `HTTPS=on` ou `HTTPS=1` et le `Host` public exact, port compris. Si un proxy termine TLS, réservez l’accès au serveur interne à ce proxy de confiance. Faites-lui transmettre le nom public et l’en-tête `Authorization` sans le modifier. Il porte le jeton Bearer sur les appels MCP et peut porter les identifiants Basic sur le point d’échange. Conservez aussi `WWW-Authenticate` dans les réponses 401.

Avec Nginx en frontal, dans le bloc qui relaie les requêtes HTTPS vers Dolibarr, vous pouvez utiliser ces directives en adaptant l’hôte.

```nginx
proxy_set_header Host erp.example.org;
proxy_set_header X-Forwarded-Proto https;
proxy_set_header Authorization $http_authorization;
```

Le seul en-tête `X-Forwarded-Proto` ne suffit pas. Sur le serveur interne, configurez le traitement PHP pour indiquer HTTPS uniquement pour les requêtes HTTPS vérifiées par ce proxy. Ne déduisez pas cette valeur d’un en-tête librement envoyé par le client. Évitez de journaliser les en-têtes d’authentification, les codes et les corps des échanges de jetons.

## 2. Publier la découverte à la racine du site

Un premier appel MCP sans authentification reçoit une réponse 401 avec `resource_metadata` pointant sur `oauth/resource.php`. Ce document indique l’émetteur. Pour découvrir ses paramètres, le client interroge ensuite `/.well-known/oauth-authorization-server` suivi du chemin de l’émetteur. Cette route doit renvoyer directement le JSON produit par `oauth/metadata.php`.

Les exemples supposent que Dolibarr est installé à la racine de `https://erp.example.org`, avec le module dans `htdocs/custom/mcpserver`. Choisissez **une seule** règle et conservez le traitement PHP habituel de Dolibarr. Évitez tout alias statique vers un fichier PHP, qui risquerait d’en publier le code source.

### Apache 2.4

Activez `mod_rewrite` sur le serveur, puis placez la règle dans le `VirtualHost` HTTPS avant les réécritures générales. Le drapeau [PT](https://httpd.apache.org/docs/2.4/rewrite/flags.html#flag_pt) fait retraiter la destination comme un chemin d’URL.

```apache
RewriteEngine On
RewriteRule ^/\.well-known/oauth-authorization-server/custom/mcpserver/oauth$ /custom/mcpserver/oauth/metadata.php [PT,L]
```

Si PHP-FPM ne reçoit pas `Authorization`, activez [CGIPassAuth](https://httpd.apache.org/docs/2.4/mod/core.html#cgipassauth) dans le répertoire du module. Adaptez ce chemin au serveur.

```apache
<Directory "/var/www/html/custom/mcpserver">
    CGIPassAuth On
</Directory>
```

### Nginx

Dans le bloc `server` HTTPS, ajoutez cette route exacte. [La directive rewrite avec last](https://nginx.org/en/docs/http/ngx_http_rewrite_module.html#rewrite) relance la recherche du bloc qui exécute les fichiers PHP ou transmet la requête au serveur Dolibarr.

```nginx
location = /.well-known/oauth-authorization-server/custom/mcpserver/oauth {
    rewrite ^ /custom/mcpserver/oauth/metadata.php last;
}
```

Si Nginx termine lui-même TLS et appelle PHP-FPM, vérifiez que le bloc PHP existant transmet ces [paramètres FastCGI](https://nginx.org/en/docs/http/ngx_http_fastcgi_module.html#fastcgi_param) une seule fois.

```nginx
fastcgi_param HTTPS $https if_not_empty;
fastcgi_param HTTP_AUTHORIZATION $http_authorization;
```

**Installation en sous-répertoire.** Pour une URL publique terminée par `/dolibarr`, remplacez `/custom/mcpserver` par `/dolibarr/custom/mcpserver` dans les deux chemins de la règle. La découverte commence toujours par `/.well-known/`. Si le port HTTPS public diffère de 443, transmettez également ce port dans `Host`.

### Contrôler le résultat

Vérifiez la configuration avec `apachectl configtest` ou `nginx -t`, puis rechargez le serveur. Dans l’onglet **OAuth**, choisissez **Activer OAuth**. Adaptez les URL ci-dessous à celles affichées dans l’onglet.

```bash
site=https://erp.example.org
module=/custom/mcpserver
curl -sS -D - -o /dev/null "$site$module/mcp/server.php"
curl -fsS "$site$module/oauth/resource.php" | python3 -m json.tool
curl -fsS "$site/.well-known/oauth-authorization-server$module/oauth" | python3 -m json.tool
```

La première commande doit renvoyer **401** avec `WWW-Authenticate: Bearer`. Les deux suivantes doivent afficher du JSON. Vérifiez que `resource` correspond exactement à l’URL MCP et que `authorization_servers[0]` correspond à `issuer`. Si seul le dernier appel échoue, comparez avec `$site$module/oauth/metadata.php` et contrôlez la règle de réécriture. Une page de connexion, une redirection externe ou un 404 empêchent la découverte.

## 3. Enregistrer et connecter une application

1. Dans **Serveur MCP → OAuth**, choisissez **Ajouter un client**. Saisissez un nom identifiable et copiez l’URI de retour exacte de l’application, y compris le chemin, le port et la barre oblique finale éventuelle. Chaque enregistrement accepte une seule URI. Les fragments et les jokers sont refusés.
2. Choisissez **Public avec PKCE** pour une application incapable de conserver un secret, ou **Confidentiel avec secret** pour un serveur qui peut le protéger. PKCE `S256` est obligatoire dans les deux cas. Enregistrez l’identifiant du client et, le cas échéant, copiez immédiatement le secret dans le coffre de l’application. Il ne sera plus affiché.
3. Dans le client, choisissez MCP Streamable HTTP avec OAuth, renseignez l’URL MCP et les identifiants fournis. Utilisez `mcp.read` pour commencer. Pour demander aussi les écritures, indiquez `mcp.read mcp.write` avec un espace entre les deux.
4. Connectez-vous à Dolibarr dans le navigateur. Vérifiez le compte, l’entité, le nom de l’application et l’URI de retour avant de choisir la lecture seule, l’autorisation des écritures ou le refus. La demande expire au bout de cinq minutes. Un refus renvoie `access_denied` à l’application.
5. Vérifiez le périmètre accordé avec `server_info` puis la liste des outils. Le consentement ne donne aucun droit métier supplémentaire. Les domaines sélectionnés, la lecture seule et les options de fichiers ou d’envoi de courriels restent applicables.

**Retour local.** L’URI de retour doit être en HTTPS, sauf pour `http://127.0.0.1` ou `http://[::1]`. Par exemple, `http://127.0.0.1:49192/callback` reste lié au port 49192. Le nom `localhost` ne bénéficie pas de cette exception. Dolibarr doit toujours être servi en HTTPS.

Le [mode compact](../README.md#mode-compact) respecte la même portée. Avec `mcp.read`, la recherche exclut toute écriture et l’entrée `dolibarr_write` est absente. Un changement de domaine, de droits ou de portée est contrôlé à l’appel, même si le client conserve un ancien schéma.

## 4. Paramètres pour les intégrateurs

| Étape | Paramètres attendus |
|---|---|
| Autorisation | GET sur `authorization_endpoint` avec `response_type=code`, `client_id`, `redirect_uri`, `state` aléatoire, `resource`, `scope`, `code_challenge` et `code_challenge_method=S256`. Au retour, contrôlez `state` et `iss`. |
| Échange du code | POST sur `token_endpoint` en `application/x-www-form-urlencoded` avec `grant_type=authorization_code`, `code`, `code_verifier`, `redirect_uri`, `resource` et l’authentification du client. Le code est à usage unique et valable deux minutes. |
| Appel MCP | Envoyez `Authorization: Bearer <jeton>` à chaque appel, sans `DOLAPIKEY`. Le jeton d’accès opaque est valable quinze minutes. Vérifiez le champ `scope` effectivement accordé. |
| Renouvellement | POST au même point d’échange avec `grant_type=refresh_token`, `refresh_token`, `resource` et l’authentification du client. Le jeton de renouvellement est valable sept jours et remplacé à chaque échange réussi. |

`resource` doit toujours être l’URL publique complète de `mcp/server.php`. Pour les deux POST, le client public transmet son `client_id`. Le client confidentiel utilise `client_secret_basic` dans l’en-tête ou `client_secret_post` dans le corps, jamais les deux. L’URL d’échange ne doit contenir aucun paramètre. Sérialisez les renouvellements et remplacez les deux jetons ensemble. La réutilisation d’un code ou d’un jeton de renouvellement déjà consommé peut révoquer les jetons qui en découlent.

`mcp.read` est la portée par défaut et reste obligatoire. `mcp.write` seul est refusé. L’écriture est proposée uniquement à un utilisateur interne si l’application la demande et si le serveur MCP autorise les écritures. L’utilisateur peut toujours limiter sa réponse à la lecture seule.

**Plusieurs entités** — Le consentement, l’échange et les appels doivent aboutir à la même entité. L’échange fonctionne hors session web et ne sélectionne pas une entité à partir du compte connecté dans le navigateur. Vérifiez le routage de chaque URL publique avant usage en environnement multi-société. Pour sélectionner explicitement une entité par en-tête, utilisez la connexion par clé avec `DOLAPIENTITY`.

### Dépannage

| Symptôme | Vérification |
|---|---|
| Le bouton d’activation est indisponible | Vérifiez l’adresse publique dans `conf.php`, le protocole et le port vus par PHP, le module API REST et le point d’accès MCP. |
| `invalid_target` à l’échange | Comparez `resource` avec la valeur exacte annoncée dans `resource.php`, préfixe et port compris. |
| `invalid_grant` | Vérifiez le délai, la valeur PKCE et l’absence de double échange. Reprenez l’autorisation si le code ou le jeton a déjà été utilisé. |
| 401 avec `invalid_token` | Renouvelez un jeton expiré ou recommencez l’autorisation après révocation. |
| 403 ou outil absent | Vérifiez le compte et l’entité, les droits métier, la portée accordée et les réglages du module. |

## 5. Retirer un accès

- **Utilisateur** — Ouvrez le lien **Consulter ou révoquer mes autorisations OAuth** sur la page de consentement, ou allez sur `/custom/mcpserver/oauth/connections.php` sous l’URL de Dolibarr. Révoquer un client retire ses accès pour votre compte dans cette entité.
- **Administrateur** — Dans **Serveur MCP → OAuth**, supprimez le client pour révoquer ses accès pour tous les utilisateurs de l’entité. Si son secret est perdu ou compromis, remplacez l’enregistrement puis reconnectez les utilisateurs.
- **Désactivation générale** — Le bouton **Désactiver OAuth** révoque les jetons de l’entité et conserve les clients enregistrés. Cette action laisse les clés API Dolibarr utilisables selon les réglages MCP. Une nouvelle autorisation sera nécessaire après réactivation.

## 6. Tester sur une démo locale

Utilisez exclusivement une [démo jetable](https://github.com/guiltekmdion/Serveur-MCP-Dolibarr/tree/main/demo) autorisant les écritures, avec les identifiants publics de démonstration. La démo HTTP par défaut nécessite un frontal HTTPS local avant ce test. Configurez l’URL publique sur `https://127.0.0.1:18443`, faites suivre le port dans `Host` et vérifiez que PHP voit HTTPS. Le certificat doit couvrir l’adresse IP `127.0.0.1`. Depuis la racine du dépôt, lancez Python 3 sans optimisation.

```bash
SSL_CERT_FILE=/chemin/vers/autorite-locale.pem python3 dev/oauth_test.py --port 18443 --write-demo
```

Si le mode compact est activé dans cette démo, ajoutez `--compact` à la commande. Omettez `SSL_CERT_FILE` si l’autorité locale est déjà approuvée. Le script teste les clients public et confidentiel, le refus, la lecture seule, l’écriture, les échanges de jetons, leur rotation et la révocation. Il tente de supprimer ses clients et de rétablir l’état initial d’OAuth. Il interroge directement les fichiers de métadonnées. Contrôlez séparément la route publique `/.well-known/` avec les commandes de l’étape 2.
