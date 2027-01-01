# Recette fonctionnelle du serveur MCP 1.15.0

Sur deux démos locales et jetables de Dolibarr 24.0.4 avec PHP 8.4.29 et MariaDB 11.8.9, les deux modes ont permis d’exercer **198 opérations distinctes**. Chaque opération a au moins un cas réussi. Les 198 opérations agrègent plusieurs configurations de modules et de droits. Un compte donné ne les voit pas nécessairement toutes en même temps.

| Contrôle | Standard | Compact |
|---|---:|---:|
| Opérations exercées avec relances désactivées | 197 | 197 |
| Appels réussis comptabilisés dans ce parcours | 805 | 805 |
| Refus attendus comptabilisés dans ce parcours | 456 | 456 |
| Relance sur transport local factice, test séparé | 1 | 1 |
| Mauvaise référence ou mauvaise adresse, test séparé | 2 | 2 |
| E-mails transmis à l’extérieur | 0 | 0 |
| Opérations métier visibles en lecture seule, toutes options de lecture activées | 93 | 93 |
| Écritures indisponibles en lecture seule | 105 | 105 |
| Outils présentés au démarrage, profil maximum simulé par le SDK | 198 | 6 |
| Octets du catalogue initial JSON-RPC, même profil | 109 855 | 2 834 |

## Ce qui a été vérifié

- Les [scénarios cumulés](V115.md#recette-cumulée-des-huit-versions) utilisent le point d’accès MCP local et des pièces fictives. Les compteurs par opération sont identiques dans les deux modes. Ils excluent les appels de découverte, les contrôles d’authentification et les requêtes directes du second compte RH.
- Le serveur a été testé depuis le ZIP d’installation. Une dernière correction des synonymes a modifié uniquement la recherche compacte. Les tests du SDK couvrent les 198 noms, les schémas, les domaines, les comptes externes et 42 recherches métier. Les 93 schémas obtenus en lecture seule par HTTP sont identiques.
- La remise en brouillon, les changements de lignes, les titres et sous-totaux imbriqués ainsi que les conversions ont été testés. Deux livraisons d’une commande avec sous-totaux ont donné deux brouillons distincts de 90 et 210 TTC. Les doubles facturations et doubles clôtures testées ont été refusées.
- La sortie de stock a été contrôlée avec deux réglages distincts, à la validation puis à la clôture du bon. Les tests vérifient les quantités finales et le statut de la commande.
- Les essais de congés et notes de frais emploient deux utilisateurs. Publications de tickets, droits sur les temps d’un collègue et protection des temps liés à une facture ont aussi été contrôlés.
- Les parcours OAuth en HTTPS local couvrent les clients publics et confidentiels, le consentement, les scopes, PKCE, la rotation et la révocation. Chaque démo a été remise dans son état initial sans client ni jeton de test restant.
- Un faux transport local a capturé la relance de devis pour comparer le destinataire, l’objet et le texte décodé à la prévisualisation. Aucun serveur de courrier externe n’a été utilisé.
- PHPStan niveau 9, validation de Composer, exigences de plateforme et intégrité du ZIP ont été vérifiés. Les dépendances de production correspondent au verrou de la 1.7. Dépendances installées hors ligne depuis le cache, sans audit en ligne.

## Limites

Il s’agit des opérations du [catalogue](CATALOGUE.md). Les routes REST de Dolibarr, ses écrans, les modules tiers et les configurations de production peuvent couvrir d’autres cas. Les limites métier sont précisées dans les guides de chaque version. Aucun test de charge, de concurrence exhaustive, d’extension tierce ou de délivrabilité des e-mails n’est inclus.

## Compteurs du parcours principal

Chaque ligne indique les compteurs d’un mode. Zéro refus signifie que le compteur de ce scénario n’enregistre aucun rejet pour cette opération. Pour la relance, le succès et les deux refus du transport factice sont présentés séparément dans le premier tableau.

### Tiers (11)

| Opération | Succès | Refus attendus |
|---|---:|---:|
| `thirdparty_categories` | 2 | 0 |
| `thirdparty_category_set` | 2 | 0 |
| `thirdparty_create` | 23 | 0 |
| `thirdparty_delete` | 1 | 1 |
| `thirdparty_get` | 5 | 2 |
| `thirdparty_list` | 3 | 8 |
| `thirdparty_merge` | 1 | 1 |
| `thirdparty_outstanding` | 1 | 0 |
| `thirdparty_representative_set` | 2 | 0 |
| `thirdparty_representatives` | 2 | 0 |
| `thirdparty_update` | 3 | 1 |

### Contacts (5)

| Opération | Succès | Refus attendus |
|---|---:|---:|
| `contact_create` | 6 | 0 |
| `contact_delete` | 1 | 1 |
| `contact_get` | 2 | 0 |
| `contact_list` | 1 | 0 |
| `contact_update` | 2 | 0 |

### Devis, commandes et factures clients (38)

| Opération | Succès | Refus attendus |
|---|---:|---:|
| `invoice_add_line` | 13 | 4 |
| `invoice_apply_credit` | 1 | 7 |
| `invoice_create` | 11 | 0 |
| `invoice_credit_list` | 3 | 0 |
| `invoice_from_contract` | 1 | 3 |
| `invoice_from_order` | 3 | 10 |
| `invoice_from_shipment` | 4 | 12 |
| `invoice_get` | 40 | 2 |
| `invoice_list` | 7 | 0 |
| `invoice_payment_list` | 3 | 0 |
| `invoice_record_payment` | 2 | 8 |
| `invoice_template_list` | 3 | 1 |
| `invoice_totals` | 2 | 1 |
| `order_add_line` | 11 | 0 |
| `order_create` | 9 | 0 |
| `order_from_proposal` | 3 | 3 |
| `order_get` | 26 | 2 |
| `order_list` | 1 | 0 |
| `order_status` | 2 | 1 |
| `proposal_add_line` | 11 | 0 |
| `proposal_close` | 4 | 12 |
| `proposal_create` | 9 | 5 |
| `proposal_get` | 23 | 2 |
| `proposal_list` | 4 | 0 |
| `proposal_set_validity` | 1 | 4 |
| `sales_add_subtotal` | 13 | 9 |
| `sales_add_title` | 13 | 12 |
| `sales_contact` | 6 | 6 |
| `sales_contacts` | 6 | 0 |
| `sales_extrafields` | 6 | 0 |
| `sales_links` | 2 | 0 |
| `sales_move_line` | 3 | 3 |
| `sales_remove_line` | 1 | 3 |
| `sales_set_extrafield` | 3 | 10 |
| `sales_to_draft` | 3 | 6 |
| `sales_update_header` | 3 | 3 |
| `sales_update_line` | 9 | 27 |
| `sales_validate` | 29 | 20 |

### Produits, services et stocks (29)

| Opération | Succès | Refus attendus |
|---|---:|---:|
| `product_attribute_create` | 4 | 0 |
| `product_attributes` | 2 | 0 |
| `product_barcode_types` | 1 | 0 |
| `product_categories` | 2 | 0 |
| `product_create` | 16 | 0 |
| `product_customer_prices` | 2 | 0 |
| `product_delete` | 1 | 1 |
| `product_get` | 3 | 0 |
| `product_kit_component` | 2 | 2 |
| `product_kit` | 3 | 0 |
| `product_list` | 5 | 0 |
| `product_price_grid` | 4 | 2 |
| `product_sell_price` | 3 | 1 |
| `product_set_category` | 2 | 0 |
| `product_stock` | 6 | 0 |
| `product_update_price` | 4 | 1 |
| `product_update` | 3 | 7 |
| `product_variant_create` | 2 | 6 |
| `product_variants` | 4 | 0 |
| `stock_list` | 12 | 0 |
| `stock_lot_create` | 2 | 4 |
| `stock_lot_get` | 2 | 0 |
| `stock_lot_list` | 2 | 0 |
| `stock_movement_create` | 15 | 6 |
| `stock_movement_list` | 2 | 0 |
| `warehouse_create` | 11 | 0 |
| `warehouse_get` | 1 | 0 |
| `warehouse_list` | 1 | 0 |
| `warehouse_update` | 2 | 2 |

### Contrats et expéditions (14)

| Opération | Succès | Refus attendus |
|---|---:|---:|
| `contract_close` | 1 | 1 |
| `contract_create` | 3 | 0 |
| `contract_get` | 4 | 0 |
| `contract_list` | 1 | 0 |
| `contract_remove_line` | 1 | 1 |
| `contract_save_line` | 3 | 3 |
| `contract_service` | 3 | 2 |
| `contract_validate` | 2 | 1 |
| `shipment_billing_preview` | 4 | 8 |
| `shipment_close` | 1 | 4 |
| `shipment_create` | 8 | 6 |
| `shipment_get` | 14 | 0 |
| `shipment_list` | 2 | 0 |
| `shipment_validate` | 6 | 2 |

### Achats, trésorerie et frais (35)

| Opération | Succès | Refus attendus |
|---|---:|---:|
| `accounting_entry_list` | 1 | 2 |
| `bank_account_list` | 9 | 0 |
| `bank_entry_list` | 1 | 0 |
| `expense_report_add_line` | 1 | 5 |
| `expense_report_create` | 4 | 1 |
| `expense_report_get` | 11 | 0 |
| `expense_report_list` | 2 | 0 |
| `expense_report_status` | 5 | 14 |
| `expense_report_update_line` | 3 | 6 |
| `expense_type_list` | 2 | 0 |
| `invoice_record_transfer` | 3 | 14 |
| `supplier_add_line` | 4 | 6 |
| `supplier_get` | 13 | 0 |
| `supplier_invoice_create` | 3 | 0 |
| `supplier_invoice_list` | 1 | 0 |
| `supplier_invoice_payments` | 1 | 0 |
| `supplier_invoice_record_transfer` | 2 | 6 |
| `supplier_order_approve` | 2 | 5 |
| `supplier_order_create` | 5 | 0 |
| `supplier_order_list` | 1 | 0 |
| `supplier_order_methods` | 1 | 0 |
| `supplier_order_place` | 1 | 2 |
| `supplier_order_refuse` | 2 | 11 |
| `supplier_price_history` | 1 | 0 |
| `supplier_price_list` | 1 | 0 |
| `supplier_price_save` | 2 | 3 |
| `supplier_reception_close` | 2 | 4 |
| `supplier_reception_create` | 2 | 5 |
| `supplier_reception_get` | 2 | 0 |
| `supplier_reception_list` | 1 | 0 |
| `supplier_reception_validate` | 2 | 4 |
| `supplier_request_create` | 1 | 1 |
| `supplier_request_get` | 1 | 0 |
| `supplier_request_list` | 1 | 0 |
| `supplier_validate` | 6 | 4 |

### Projets, tâches et temps (17)

| Opération | Succès | Refus attendus |
|---|---:|---:|
| `project_assign` | 2 | 2 |
| `project_create` | 4 | 0 |
| `project_get` | 2 | 0 |
| `project_list` | 2 | 0 |
| `project_opportunity_stages` | 1 | 0 |
| `project_opportunity_update` | 1 | 1 |
| `project_status` | 5 | 0 |
| `project_update` | 1 | 1 |
| `task_assign` | 3 | 4 |
| `task_create` | 3 | 0 |
| `task_list` | 2 | 0 |
| `task_log_time` | 4 | 0 |
| `task_progress` | 1 | 0 |
| `task_roles` | 2 | 0 |
| `task_time_delete` | 1 | 5 |
| `task_time_list` | 4 | 0 |
| `task_time_update` | 1 | 4 |

### Tickets, interventions et agenda (24)

| Opération | Succès | Refus attendus |
|---|---:|---:|
| `agenda_create` | 2 | 0 |
| `agenda_delete` | 1 | 1 |
| `agenda_get` | 1 | 1 |
| `agenda_list` | 1 | 0 |
| `agenda_update` | 1 | 0 |
| `intervention_close` | 1 | 3 |
| `intervention_contact` | 2 | 4 |
| `intervention_contacts` | 2 | 0 |
| `intervention_create` | 4 | 0 |
| `intervention_get` | 2 | 0 |
| `intervention_list` | 1 | 0 |
| `intervention_remove_line` | 1 | 3 |
| `intervention_save_line` | 3 | 4 |
| `intervention_validate` | 1 | 2 |
| `knowledge_get` | 1 | 1 |
| `knowledge_list` | 1 | 0 |
| `ticket_add_message` | 2 | 1 |
| `ticket_contact` | 2 | 4 |
| `ticket_contacts` | 2 | 0 |
| `ticket_create` | 2 | 0 |
| `ticket_get` | 2 | 0 |
| `ticket_list` | 1 | 0 |
| `ticket_messages` | 2 | 0 |
| `ticket_priority` | 2 | 0 |

### Référentiels, adhérents et congés (16)

| Opération | Succès | Refus attendus |
|---|---:|---:|
| `category_list` | 3 | 1 |
| `currency_list` | 1 | 1 |
| `dictionary_list` | 7 | 1 |
| `holiday_create` | 3 | 12 |
| `holiday_get` | 6 | 0 |
| `holiday_list` | 2 | 2 |
| `holiday_status` | 6 | 11 |
| `holiday_type_list` | 4 | 0 |
| `member_create` | 1 | 2 |
| `member_get` | 2 | 1 |
| `member_list` | 2 | 0 |
| `member_status` | 2 | 2 |
| `member_type_list` | 1 | 0 |
| `subscription_create` | 1 | 4 |
| `subscription_get` | 1 | 0 |
| `subscription_list` | 1 | 1 |

### Contexte, utilisateurs, documents et relances (9)

| Opération | Succès | Refus attendus |
|---|---:|---:|
| `document_attach` | 3 | 6 |
| `document_build` | 6 | 10 |
| `document_download` | 4 | 16 |
| `document_list` | 8 | 0 |
| `dolibarr_help` | 20 | 0 |
| `proposal_reminder_preview` | 1 | 1 |
| `proposal_reminder_send` | 0 | 1 |
| `server_info` | 15 | 0 |
| `user_list` | 3 | 0 |
