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

Le test contrôle aussi les refus en cas d’hôte ou d’origine inconnus. Pour reproduire une installation sur un domaine dans une démo jetable, configurer `$dolibarr_main_url_root` sur `https://erp.example.test` puis lancer `python3 ../dev/integration.py --host erp.example.test`. Seul l’en-tête HTTP change, la connexion reste locale.

Le premier test utilise les identifiants de démonstration et vérifie l’authentification, les schémas, les deux prompts, les ressources de contexte et d’aide, la recherche en français et les limites de pagination. Il accepte les deux modes de lecture. Le second laisse des objets fictifs dans la base de démo et requiert les écritures. Il teste notamment les contacts, les stocks, les trois types de documents de vente, les achats, les tâches, les tickets et l’agenda. Il ne valide aucun paiement et ne transmet aucun message.

La cible est limitée à 127.0.0.1. Utiliser `--port` si le port local diffère de 8080. Le script d’initialisation réserve les écritures à cette démo en les activant explicitement. Les relances restent désactivées. Ne jamais utiliser un volume de production dans cette démo.

## Opérations avancées de la version 1.5

Ces scénarios utilisent une démo locale jetable en euros, avec les écritures ouvertes et les relances désactivées. Ils créent des pièces validées. Utiliser Python 3 sans optimisation. Garder les sorties de stock automatiques à la validation des ventes désactivées pour cette recette.

| Commande depuis le dossier de démo | Conditions et vérifications |
|---|---|
| `python3 ../dev/subtotals_test.py --write-demo` | Démo neuve avec Sous-totaux natif, titres et sous-totaux actifs sur les trois pièces de vente, profondeur 2 et modèles PDF standard. Vérifie les deux niveaux, la conversion du devis en commande puis en facture et la génération des PDF. |
| `python3 ../dev/shipment_test.py --write-demo` | Validation du bon, double appel et contrôle du stock cumulé sur deux lignes du même produit. |
| `python3 ../dev/shipment_billing_test.py --write-demo` | Facturation par expédition autorisée et sans facturation intégrale automatique. Les validations de facture ne doivent pas déclencher de déstockage. Deux expéditions de 3 puis 7 unités, prix modifié au catalogue, factures de 90 et 210 € TTC. |
| `python3 ../dev/sales_test.py --write-demo` | Durée configurée, date explicite, échéance incluse, devis expiré, accepté ou refusé, conversion unique et deux expéditions partielles. |
| `python3 ../dev/purchase_test.py --write-demo` | Fournisseurs actifs, lignes à deux taux de TVA, contrôle des montants, approbation et refus. |
| `python3 ../dev/inventory_test.py --write-demo` | Tarification simple et stocks. Pour tester aussi les lots, préparer le produit décrit en tête du script et définir `MCP_DEMO_LOT=1`. |
| `python3 ../dev/finance_test.py --write-demo` | Créer au préalable un compte courant fictif en EUR de référence `LOCALTEST`. Activer les notes de frais et les taux français. Contrôle du solde après chaque virement, des doublons et de la note à deux lignes. |
| `python3 ../dev/documents_test.py --write-demo` | Modèles PDF standards de devis, commande et facture. Activer les deux options de fichiers dans la démo pour tester aussi le téléchargement, le dépôt et le refus des doublons. |

Pour vérifier le filtrage, repasser le MCP en lecture seule et relancer `python3 ../dev/integration.py` sans option d’écriture. Le test vérifie les annotations du catalogue et les modèles de requêtes. Les essais spécifiques aux droits avancés et à la concurrence sont décrits dans [la recette 1.5](../docs/API-24.md).

## Catalogue et autorisations de la version 1.6

Depuis le dossier de démo, contrôler les droits, les domaines, la lecture seule et mesurer le volume de la réponse MCP. Ce test charge le SDK et les classes Dolibarr sans accéder à la base.

```bash
docker compose exec -w /var/www/html/custom/mcpserver dolibarr php dev/catalog_test.php
```

La [recette OAuth](../docs/OAUTH.md#6-tester-sur-une-démo-locale) utilise un frontal local HTTPS et un certificat approuvé. Le test commence par la page de connexion Dolibarr, crée des clients temporaires et vérifie aussi le maintien des accès par clé API. La démo HTTP standard garde OAuth désactivé.

## Vérifier la parité entre les modes

Voir les [résultats des 198 opérations sur Dolibarr 24.0.4](../docs/RECETTE-1.15.md).

Les tests PHP ci-dessus parcourent les 198 noms et comparent les schémas publiés, les droits et la recherche en français et en anglais. Le test HTTP suivant exécute les opérations sur des données de démonstration. Utiliser uniquement une installation jetable avec les identifiants de démo. Les essais créent et valident des documents, enregistrent des paiements fictifs et modifient le stock.

1. Préparer les conditions de toutes les suites du tableau précédent. Activer la comptabilité en partie double, les commandes et factures fournisseurs, les modules de la démo, les sous-totaux et les options de transmission des PDF. Laisser les relances et le courrier désactivés.
2. Préparer un compte bancaire courant en EUR de référence `LOCALTEST`, un deuxième utilisateur interne actif et un adhérent actif avec une cotisation. Le premier adhérent renvoyé par `member_list` doit avoir une cotisation. Pour couvrir les lots, préparer le stock prévu dans `inventory_test.py` et exporter `MCP_DEMO_LOT=1`.
3. Sélectionner tous les domaines et ouvrir les écritures dans cette démo. Commencer en mode standard. Exécuter la première commande, puis activer le mode compact dans les réglages et exécuter la deuxième.

```bash
python3 ../dev/coverage_test.py --write-demo --report > /tmp/standard.log
python3 ../dev/coverage_test.py --write-demo --report --compact > /tmp/compact.log
```

Les deux commandes doivent se terminer sans erreur. La dernière ligne de chaque fichier contient l’empreinte des schémas, le nombre d’appels réussis et les refus attendus par opération. Comparer les résultats à configuration et données de départ équivalentes.

```bash
python3 - <<'PY'
import json
from pathlib import Path
def bilan(mode):
    report = json.loads(Path('/tmp/' + mode + '.log').read_text().splitlines()[-1])
    assert report.pop('mode') == mode
    return report
assert bilan('standard') == bilan('compact')
print('Parité vérifiée')
PY
```

Ce parcours de base couvre 104 opérations, y compris la clôture d’une expédition, et le refus d’envoi. Pour les 197 opérations hors envoi, consulter la [recette complète](../docs/V115.md#recette-cumulée-des-huit-versions) sur une démo neuve par mode. La [recette détaillée](../docs/RECETTE-1.7.md) distingue l’essai séparé avec un faux transport. Ne jamais activer le courrier réel pour cette recette. Le test OAuth accepte également `--compact` sur la démo HTTPS.

## Contrôler une version 2.4 sur une base jetable

La démo démarre sur le profil Observateur. Pour une première vérification, consultez les [réglages et profils](../docs/DEMARRAGE.md). Les identifiants de cette démo sont publics. Ne l’exposez jamais sur Internet.

- Sans base, lancez `bash dev/check.sh /chemin/htdocs` depuis la racine du dépôt. La vérification inclut les liens locaux du paquet, le catalogue, les règles de profils, les plafonds et le journal.
- Avec une démo HTTPS locale sur le port 18443 et le certificat de test approuvé par Python, `MCPSERVER_DEMO=1 python3 dev/start_test.py --write-demo` teste le démarrage, la fermeture puis la reprise. Ajoutez `--compact` sur une copie neuve pour le mode compact. Le test modifie les réglages de l’entité.
- Pour les scénarios d’écriture en HTTP local, préparez une [base de recette complète](../docs/V115.md#recette-cumulée-des-huit-versions). Les contrôles complémentaires sont `dev/approval_test.py`, `dev/limits_test.py` et `dev/audit_test.py`, chacun avec `--write-demo` et, en mode compact, `--compact`. Utilisez une copie neuve par test. Les formulaires d’accord sont réellement soumis à Dolibarr.
