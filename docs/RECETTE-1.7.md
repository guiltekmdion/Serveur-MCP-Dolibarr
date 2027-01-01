# Recette fonctionnelle du serveur MCP 1.7.0

Sur Dolibarr 24.0.4, PHP 8.4.29 et MariaDB, les deux modes ont permis d’exercer les **104 opérations du module**. La recette concerne les parcours exposés par le MCP. Elle ne certifie pas tous les écrans, extensions, versions de Dolibarr ou clients IA.

| Vérification | Standard | Compact |
|---|---:|---:|
| Opérations avec relances désactivées | 103 | 103 |
| Appels métier réussis comptabilisés dans ce profil | 394 | 394 |
| Refus attendus comptabilisés dans ce profil | 215 | 215 |
| Relance avec confirmation, transport simulé dans une démo séparée | 1 | 1 |
| Refus de relance pour mauvaise référence ou mauvais destinataire dans cette même démo | 2 | 2 |
| E-mails transmis à l’extérieur | 0 | 0 |
| Taille du catalogue initial complet en octets JSON-RPC, mesure SDK | 53 315 | 2 833 |

Le test de parité reconstitue les définitions à partir des résultats paginés et de `dolibarr_describe`. Il vérifie les noms, descriptions, schémas et annotations. Les empreintes des catalogues coïncident à réglages identiques. Les totaux ci-dessus excluent les appels de recherche et de description, les contrôles du protocole et les tests OAuth.

## Cas contrôlés

- Ventes et achats avec validation, refus, contrôles de référence et de TTC. Titres et sous-totaux imbriqués dans les devis, commandes, factures et PDF.
- Facturation de deux livraisons de 3 et 7 unités avec et sans sous-totaux, 90 et 210 € TTC, contrôle des doublons et de la facturation intégrale.
- Prix, stocks, lots, entrepôts, virements partiels, soldes, dépenses, affichage des échéances et pièces jointes. Création et suppression d’objets fictifs dans la démo.
- Relance simulée dans une copie isolée sans transport réseau. Un seul appel au faux transport après confirmation. Adresse, objet et contenu MIME décodé comparés à l’aperçu. Aucun appel au faux transport après les deux confirmations incorrectes.
- Recherche via 104 noms exacts et 24 demandes en français ou en anglais. Rejet des types et paramètres invalides, des appels récursifs et des écritures via l’entrée de consultation.
- Sessions MCP 2025-11-25 et appels autonomes 2026-07-28. Bascule de mode, changement de domaines et de lecture seule dans une session existante. Contrôle des modèles de requêtes et des ressources d’aide et de contexte.
- Connexion OAuth en HTTPS avec deux types de clients, PKCE, portée de lecture, rotation et révocation. Compte interne non administrateur sans clé API limité à son tiers. Le retrait du droit MCP bloque l’appel suivant et le renouvellement du jeton. L’affichage de la liste des autorisations vide après révocation est testé.

## Détail des appels par opération

Chaque ligne indique les compteurs d’un mode. Les deux modes ont produit les mêmes compteurs sur le profil de 103 opérations. Une valeur nulle dans la colonne des refus indique qu’aucun cas de rejet n’est comptabilisé par ce scénario pour cette opération. L’opération `proposal_reminder_send` est bloquée dans ce profil et testée séparément avec le transport simulé.

Pour reproduire les contrôles, consulter [la démo et ses prérequis](https://github.com/guiltekmdion/Serveur-MCP-Dolibarr/tree/main/demo). Pour connaître les paramètres et les limites fonctionnelles, voir [le catalogue](CATALOGUE.md) et [les parcours métier](API-24.md).

### Tiers (5)

| Opération | Succès | Refus attendus |
|---|---:|---:|
| `thirdparty_list` | 3 | 8 |
| `thirdparty_get` | 2 | 1 |
| `thirdparty_create` | 13 | 0 |
| `thirdparty_update` | 1 | 0 |
| `thirdparty_delete` | 1 | 1 |

### Contacts (5)

| Opération | Succès | Refus attendus |
|---|---:|---:|
| `contact_list` | 1 | 0 |
| `contact_get` | 1 | 0 |
| `contact_create` | 1 | 0 |
| `contact_update` | 1 | 0 |
| `contact_delete` | 1 | 1 |

### Devis, commandes et factures clients (22)

| Opération | Succès | Refus attendus |
|---|---:|---:|
| `proposal_list` | 4 | 0 |
| `order_list` | 1 | 0 |
| `invoice_list` | 7 | 0 |
| `invoice_totals` | 2 | 1 |
| `proposal_get` | 15 | 0 |
| `proposal_close` | 3 | 12 |
| `order_get` | 16 | 0 |
| `invoice_get` | 23 | 0 |
| `proposal_create` | 7 | 5 |
| `proposal_set_validity` | 1 | 4 |
| `order_create` | 7 | 0 |
| `invoice_create` | 6 | 0 |
| `proposal_add_line` | 8 | 0 |
| `order_add_line` | 9 | 0 |
| `invoice_add_line` | 8 | 4 |
| `sales_remove_line` | 1 | 3 |
| `sales_add_title` | 7 | 12 |
| `sales_add_subtotal` | 7 | 9 |
| `order_from_proposal` | 2 | 3 |
| `invoice_from_order` | 3 | 10 |
| `invoice_from_shipment` | 4 | 12 |
| `sales_validate` | 22 | 20 |

### Produits, services et stocks (12)

| Opération | Succès | Refus attendus |
|---|---:|---:|
| `product_list` | 3 | 0 |
| `product_get` | 1 | 0 |
| `product_sell_price` | 3 | 1 |
| `product_create` | 8 | 0 |
| `product_update_price` | 4 | 1 |
| `product_delete` | 1 | 1 |
| `warehouse_list` | 1 | 0 |
| `warehouse_get` | 1 | 0 |
| `warehouse_create` | 8 | 0 |
| `stock_list` | 6 | 0 |
| `stock_movement_list` | 2 | 0 |
| `stock_movement_create` | 11 | 5 |

### Contrats et expéditions (8)

| Opération | Succès | Refus attendus |
|---|---:|---:|
| `contract_list` | 1 | 0 |
| `contract_get` | 1 | 0 |
| `contract_create` | 1 | 0 |
| `shipment_list` | 2 | 0 |
| `shipment_get` | 13 | 0 |
| `shipment_create` | 8 | 6 |
| `shipment_validate` | 6 | 2 |
| `shipment_billing_preview` | 4 | 8 |

### Achats, trésorerie et frais (17)

| Opération | Succès | Refus attendus |
|---|---:|---:|
| `bank_account_list` | 5 | 0 |
| `accounting_entry_list` | 1 | 2 |
| `supplier_invoice_list` | 1 | 0 |
| `supplier_order_list` | 1 | 0 |
| `supplier_invoice_create` | 2 | 0 |
| `supplier_order_create` | 4 | 0 |
| `supplier_get` | 10 | 0 |
| `supplier_add_line` | 2 | 2 |
| `supplier_validate` | 4 | 4 |
| `supplier_order_approve` | 1 | 5 |
| `supplier_order_refuse` | 2 | 11 |
| `expense_type_list` | 1 | 0 |
| `expense_report_list` | 1 | 0 |
| `expense_report_get` | 2 | 0 |
| `expense_report_create` | 1 | 1 |
| `expense_report_add_line` | 1 | 5 |
| `invoice_record_transfer` | 3 | 14 |

### Projets, tâches et temps (10)

| Opération | Succès | Refus attendus |
|---|---:|---:|
| `project_list` | 1 | 0 |
| `project_get` | 2 | 0 |
| `project_create` | 2 | 0 |
| `project_update` | 1 | 1 |
| `project_status` | 3 | 0 |
| `project_assign` | 1 | 2 |
| `task_list` | 1 | 0 |
| `task_create` | 1 | 0 |
| `task_progress` | 1 | 0 |
| `task_log_time` | 1 | 0 |

### Tickets, interventions et agenda (10)

| Opération | Succès | Refus attendus |
|---|---:|---:|
| `ticket_list` | 1 | 0 |
| `ticket_get` | 1 | 0 |
| `ticket_create` | 1 | 0 |
| `ticket_priority` | 1 | 0 |
| `intervention_list` | 1 | 0 |
| `intervention_get` | 1 | 0 |
| `intervention_create` | 1 | 0 |
| `agenda_get` | 1 | 0 |
| `agenda_list` | 1 | 0 |
| `agenda_create` | 1 | 0 |

### Référentiels, adhérents et congés (6)

| Opération | Succès | Refus attendus |
|---|---:|---:|
| `category_list` | 1 | 1 |
| `member_list` | 1 | 0 |
| `member_get` | 1 | 1 |
| `subscription_list` | 1 | 1 |
| `holiday_list` | 1 | 2 |
| `currency_list` | 1 | 1 |

### Contexte, utilisateurs, documents et relances (9)

| Opération | Succès | Refus attendus |
|---|---:|---:|
| `server_info` | 9 | 0 |
| `dolibarr_help` | 20 | 0 |
| `user_list` | 1 | 0 |
| `document_list` | 6 | 0 |
| `document_build` | 6 | 9 |
| `document_download` | 3 | 15 |
| `document_attach` | 3 | 6 |
| `proposal_reminder_preview` | 1 | 1 |
| `proposal_reminder_send` | 0 | 1 |
