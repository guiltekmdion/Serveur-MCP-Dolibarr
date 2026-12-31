# Démo Docker — Dolibarr + MCP Server

Démo locale sur Dolibarr 24.0.4 et MariaDB LTS, avec des identifiants publics.
Utiliser un projet Compose neuf pour éviter de migrer un ancien volume MariaDB de démonstration.

## Lancer

```bash
cd demo
export COMPOSE_PROJECT_NAME=mcpserver24
docker compose run --rm composer            # installe vendor/ dans le module
docker compose up -d                        # MariaDB + Dolibarr (données de démo)
# attendre la fin de l'install (logs) :
docker compose logs -f dolibarr             # Ctrl-C quand "MCP demo pret" apparait
```

- Dolibarr : http://localhost:8080 (admin / admin)
- Endpoint MCP : http://localhost:8080/custom/mcpserver/mcp/server.php
- Clé de démo : `DOLAPIKEY: demo-mcp-key-123`

## Démo MCP

```bash
bash run-demo.sh
```

Vérifie la négociation MCP 2025-11-25, liste les outils et appelle
`thirdparty_list`. La dernière requête liste les outils sans session en MCP 2026-07-28.

## Analyse statique (PHPStan niveau 9)

PHPStan s'exécute dans le conteneur Dolibarr (les sources Dolibarr servent à résoudre
les classes/fonctions du cœur via `scanDirectories`) :

```bash
docker compose exec -w /var/www/html/custom/mcpserver dolibarr \
  php -d memory_limit=1G vendor/bin/phpstan analyse -c phpstan.neon.dist --no-progress
```

Résultat attendu : `[OK] No errors`.

## Arrêt / nettoyage

```bash
docker compose down -v
```

## Tests HTTP reproductibles

Dans le dossier de la démo, avec Python 3 et le serveur démarré, exécuter les commandes suivantes.

```bash
python3 ../dev/integration.py
python3 ../dev/integration.py --write-demo
```

Le premier test utilise les identifiants de démonstration et vérifie l’authentification, les schémas, les deux prompts, la ressource et les limites de pagination. Il accepte les deux modes de lecture. Le second laisse des objets fictifs dans la base de démo et requiert les écritures. Il teste notamment les contacts, les stocks, les trois types de documents de vente, les achats, les tâches, les tickets et l’agenda. Il ne valide aucun paiement et ne transmet aucun message.

La cible est limitée à 127.0.0.1. Utiliser `--port` si le port local diffère de 8080. Le script d’initialisation réserve les écritures à cette démo en les activant explicitement. Les relances restent désactivées. Ne jamais utiliser un volume de production dans cette démo.
