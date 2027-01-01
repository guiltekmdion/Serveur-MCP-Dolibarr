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

Exécuter `php dev/catalog_test.php /chemin/htdocs` pour contrôler les profils simulés, les schémas, les 198 noms et les 62 formulations françaises et anglaises. Les tests HTTP vérifient en complément les erreurs de saisie et les transitions métier sur une démo locale.
