# Catalogue MCP 1.2.0

Schémas extraits de `tools/list` sur Dolibarr 24.0.4 avec les écritures et les relances activées. Les 46 lectures restent accessibles en mode lecture seule sous réserve des permissions. Les 39 écritures incluent la relance optionnelle.

Les paramètres obligatoires sont en **gras**. Les autres sont facultatifs. Les dates sont au format AAAA-MM-JJ. Pour les types et valeurs par défaut, consulter le schéma JSON retourné par le serveur. Voir aussi les [conditions métier et les résultats de recette](AUDIT-MCP.md).

## Tiers (5)

| Outil | Accès | Paramètres | Effet |
|---|---|---|---|
| `thirdparty_list` | Lecture | `limit`, `offset`, `query` | Lister ou rechercher les tiers par nom, e-mail, code ou SIREN (query). |
| `thirdparty_get` | Lecture | **`id`** | Consulter un tiers par son identifiant. |
| `thirdparty_create` | Écriture | **`name`**, `email`, `client`, `fournisseur`, `address`, `zip`, `town`, `phone` | Créer un tiers. client vaut 0 (aucun), 1 (client), 2 (prospect) ou 3 (les deux). fournisseur vaut 0 ou 1. |
| `thirdparty_update` | Écriture | **`id`**, `name`, `email` | Modifier le nom ou l’adresse électronique du tiers. |
| `thirdparty_delete` | Écriture | **`id`** | Supprimer un tiers après accord explicite de l’utilisateur. |

## Contacts (5)

| Outil | Accès | Paramètres | Effet |
|---|---|---|---|
| `contact_list` | Lecture | `thirdparty_id`, `query`, `limit`, `offset` | Rechercher des contacts accessibles par tiers, nom ou e-mail. |
| `contact_get` | Lecture | **`id`** | Consulter la fiche professionnelle d’un contact. |
| `contact_create` | Écriture | **`thirdparty_id`**, **`lastname`**, `firstname`, `email`, `phone`, `mobile` | Créer un contact professionnel rattaché à un tiers. |
| `contact_update` | Écriture | **`id`**, `email`, `phone`, `mobile` | Modifier les coordonnées professionnelles d’un contact. |
| `contact_delete` | Écriture | **`id`**, **`confirm_lastname`** | Supprimer un contact après confirmation de son nom de famille exact. |

## Devis, commandes et factures clients (17)

| Outil | Accès | Paramètres | Effet |
|---|---|---|---|
| `proposal_list` | Lecture | `thirdparty_id`, `status`, `from`, `to`, `limit`, `offset` | Lister les devis par tiers, dates incluses AAAA-MM-JJ et statut (0 brouillon, 1 validé, 2 signé, 3 refusé, 4 facturé). |
| `order_list` | Lecture | `thirdparty_id`, `status`, `from`, `to`, `limit`, `offset` | Lister les commandes clients par tiers, dates incluses AAAA-MM-JJ et statut (0 brouillon, 1 validée, 2 en cours, 3 clôturée). |
| `invoice_list` | Lecture | `thirdparty_id`, `status`, `from`, `to`, `limit`, `offset` | Lister les factures clients par tiers, dates incluses AAAA-MM-JJ et statut (0 brouillon, 1 impayée, 2 clôturée, 3 abandonnée). |
| `invoice_totals` | Lecture | **`from`**, **`to`**, `thirdparty_id` | Total des factures clients validées ou clôturées, dates incluses AAAA-MM-JJ. Avoirs signés inclus, hors acomptes et pro forma. Ce total ne mesure pas les encaissements. |
| `proposal_get` | Lecture | `id`, `ref` | Lire un devis client et ses lignes par id ou référence exacte. |
| `order_get` | Lecture | `id`, `ref` | Lire une commande client et ses lignes par id ou référence exacte. |
| `invoice_get` | Lecture | `id`, `ref` | Lire une facture client et ses lignes par id ou référence exacte. |
| `proposal_create` | Écriture | **`thirdparty_id`**, `date`, `valid_days` | Créer un devis en brouillon vide pour un tiers. Date facultative AAAA-MM-JJ. Ajouter ensuite les lignes avec proposal_add_line. |
| `order_create` | Écriture | **`thirdparty_id`**, `date` | Créer une commande client en brouillon vide. Date facultative AAAA-MM-JJ. |
| `invoice_create` | Écriture | **`thirdparty_id`**, `date` | Créer une facture client standard en brouillon vide. Date facultative AAAA-MM-JJ. |
| `proposal_add_line` | Écriture | **`id`**, **`description`**, **`quantity`**, **`unit_price_ht`**, **`vat_rate`**, `product_id`, `service` | Ajouter une ligne de devis brouillon, prix unitaire HT et TVA en pourcentage. Sans product_id, ligne libre de service par défaut. |
| `order_add_line` | Écriture | **`id`**, **`description`**, **`quantity`**, **`unit_price_ht`**, **`vat_rate`**, `product_id`, `service` | Ajouter une ligne à une commande client brouillon, prix unitaire HT et TVA en pourcentage. Sans product_id, service libre par défaut. |
| `invoice_add_line` | Écriture | **`id`**, **`description`**, **`quantity`**, **`unit_price_ht`**, **`vat_rate`**, `product_id`, `service` | Ajouter une ligne à une facture client brouillon, prix unitaire HT et TVA en pourcentage. Sans product_id, service libre par défaut. |
| `sales_remove_line` | Écriture | **`kind`**, **`id`**, **`line_id`** | Supprimer une ligne simple d’un brouillon client. Indiquer kind (proposal, order ou invoice), id du document et line_id à supprimer. |
| `order_from_proposal` | Écriture | **`proposal_id`** | Créer une commande brouillon liée à un devis déjà signé. Refuse une deuxième conversion. |
| `invoice_from_order` | Écriture | **`order_id`** | Créer une facture client brouillon pour toute une commande validée, non facturée et sans facture liée. |
| `sales_validate` | Écriture | **`kind`**, **`id`**, **`expected_ref`**, **`expected_total_ttc`** | Valider définitivement un brouillon client après accord explicite. kind vaut proposal, order ou invoice. Confirmer la référence actuelle et le montant TTC attendu. |

## Produits, services et stocks (11)

| Outil | Accès | Paramètres | Effet |
|---|---|---|---|
| `product_list` | Lecture | `query`, `type`, `limit`, `offset` | Chercher par référence ou libellé, type 0 produit ou 1 service. Tarifs de base. |
| `product_get` | Lecture | **`id`** | Consulter le prix standard HT, TTC et le taux de TVA d’un produit ou service. |
| `product_create` | Écriture | **`ref`**, **`label`**, **`price_ht`**, **`vat_rate`**, `service` | Créer un produit ou service en vente avec tarif HT simple et TVA en %. |
| `product_update_price` | Écriture | **`id`**, **`price_ht`** | Modifier le tarif de base HT à TVA constante. Refuse les tarifs complexes. |
| `product_delete` | Écriture | **`id`**, **`confirm_ref`** | Supprimer un produit inutilisé après confirmation de sa référence exacte. |
| `warehouse_list` | Lecture | `limit`, `offset` | Lister les entrepôts et leur statut. |
| `warehouse_get` | Lecture | **`id`** | Consulter un entrepôt. |
| `warehouse_create` | Écriture | **`ref`**, `town` | Créer un entrepôt ouvert. |
| `stock_list` | Lecture | `product_id`, `warehouse_id`, `limit`, `offset` | Quantités physiques par produit et entrepôt, y compris les emplacements fermés. |
| `stock_movement_list` | Lecture | `product_id`, `warehouse_id`, `from`, `until`, `limit`, `offset` | Historique des mouvements avec auteur, dates AAAA-MM-JJ incluses. |
| `stock_movement_create` | Écriture | **`product_id`**, **`warehouse_id`**, **`quantity`**, **`label`**, **`confirm_ref`** | Correction manuelle hors lot, quantité signée (+ entrée, − sortie). Confirmer la référence produit. |

## Contrats et expéditions (6)

| Outil | Accès | Paramètres | Effet |
|---|---|---|---|
| `contract_list` | Lecture | `thirdparty_id`, `limit`, `offset` | Lister les contrats par tiers, du plus récent au plus ancien. |
| `contract_get` | Lecture | **`id`**, `limit`, `offset` | Contrat et lignes de service avec statut, tarifs et dates. Pagination appliquée aux lignes. |
| `contract_create` | Écriture | **`thirdparty_id`**, **`description`**, **`unit_price_ht`**, **`vat_rate`**, **`start`**, `end`, `quantity`, `contract_date`, `signature_user_id`, `followup_user_id` | Créer un contrat brouillon avec une ligne de service HT, TVA en %, dates AAAA-MM-JJ. Les commerciaux de signature et suivi sont par défaut l’utilisateur courant. |
| `shipment_list` | Lecture | `thirdparty_id`, `limit`, `offset` | Lister les expéditions par tiers, dates et numéros de suivi inclus. |
| `shipment_get` | Lecture | **`id`**, `limit`, `offset` | Consulter une expédition et ses lignes avec quantités et entrepôts. Pagination appliquée aux lignes. |
| `shipment_create` | Écriture | **`order_id`**, **`warehouse_id`**, `delivery_date` | Préparer un brouillon pour tous les produits physiques d’une commande validée sans expédition. Un entrepôt ouvert, hors lots, livraison facultative AAAA-MM-JJ. |

## Achats, trésorerie et frais (10)

| Outil | Accès | Paramètres | Effet |
|---|---|---|---|
| `bank_account_list` | Lecture | `id`, `query`, `limit`, `offset` | Lister les comptes ouverts et leurs soldes comptables à la date du jour, par id ou recherche sur référence et libellé. Ne consulte pas la banque en ligne. |
| `supplier_invoice_list` | Lecture | `supplier_id`, `due_from`, `due_to`, `unpaid_only`, `status`, `limit`, `offset` | Lister les factures fournisseurs par échéance incluse AAAA-MM-JJ, fournisseur et statut. unpaid_only limite aux factures validées non soldées. Les montants indiquent les totaux de la pièce. |
| `supplier_order_list` | Lecture | `supplier_id`, `status`, `limit`, `offset` | Lister les commandes fournisseurs par fournisseur et statut (0 brouillon, 1 validée, 2 approuvée, 3 commandée, 4 réception partielle, 5 réception complète). |
| `supplier_invoice_create` | Écriture | **`supplier_id`**, **`supplier_ref`**, **`date`**, **`due_date`**, **`description`**, **`amount_ht`**, **`vat_rate`**, `service` | Créer une facture fournisseur brouillon à une ligne libre, montant total HT en devise société, TVA en pourcentage, dates AAAA-MM-JJ. Ne pas regrouper des taux différents. |
| `supplier_order_create` | Écriture | **`supplier_id`**, **`description`**, **`quantity`**, **`unit_price_ht`**, **`vat_rate`**, `product_id` | Créer une commande fournisseur brouillon à une ligne sans la transmettre. Prix unitaire HT en devise société et TVA en pourcentage. Produit achetable facultatif. |
| `expense_type_list` | Lecture | `limit`, `offset` | Lister les catégories de dépenses actives pour créer une note de frais. |
| `expense_report_list` | Lecture | `from`, `to`, `id`, `limit`, `offset` | Lister uniquement mes notes de frais par date de début AAAA-MM-JJ ou id. Statut 0 brouillon, 2 en attente, 4 annulée, 5 approuvée, 6 payée, 99 refusée. |
| `expense_report_get` | Lecture | **`id`**, `limit`, `offset` | Lire une de mes notes de frais et ses lignes. La pagination ne porte que sur les lignes. |
| `expense_report_create` | Écriture | **`date`**, **`type_id`**, **`description`**, **`amount_ttc`**, **`vat_rate`** | Créer pour moi une note de frais brouillon à une dépense TTC, date AAAA-MM-JJ, catégorie issue de expense_type_list, TVA en pourcentage. |
| `invoice_record_transfer` | Écriture | **`invoice_id`**, **`expected_ref`**, **`expected_balance`**, **`account_id`**, **`date`**, **`bank_reference`**, `confirm` | Enregistrer un virement reçu soldant une facture client standard validée, dans la devise société. Confirmer explicitement avec l’utilisateur la référence, le solde, le compte, la date AAAA-MM-JJ et la référence bancaire avant confirm=true. Aucun virement émis. |

## Projets, tâches et temps (10)

| Outil | Accès | Paramètres | Effet |
|---|---|---|---|
| `project_list` | Lecture | `thirdparty_id`, `status`, `limit`, `offset` | Lister les projets accessibles. Statut 0 brouillon, 1 ouvert, 2 clôturé. |
| `project_get` | Lecture | **`id`** | Détail d’un projet avec description et dates prévisionnelles. |
| `project_create` | Écriture | **`title`**, **`thirdparty_id`**, `description`, `start_date`, `end_date` | Créer un projet privé en brouillon, avec le demandeur comme chef de projet. Dates AAAA-MM-JJ. |
| `project_update` | Écriture | **`id`**, **`description`** | Modifier la description d’un projet non clôturé. |
| `project_status` | Écriture | **`id`**, **`action`** | Valider un projet en brouillon (action open) ou clôturer un projet ouvert (action close). |
| `project_assign` | Écriture | **`id`**, **`user_id`** | Ajouter un utilisateur interne actif comme contributeur du projet. Donne accès au projet privé. |
| `task_list` | Lecture | `project_id`, `mine_only`, `limit`, `offset` | Lister les tâches des projets accessibles. mine_only limite aux tâches qui me sont affectées. Durées en secondes. |
| `task_create` | Écriture | **`project_id`**, **`label`**, `description` | Créer une tâche dans un projet ouvert et me l’affecter. |
| `task_progress` | Écriture | **`id`**, **`progress`** | Mettre à jour la progression d’une tâche de 0 à 100 %. |
| `task_log_time` | Écriture | **`id`**, **`date`**, **`minutes`**, `note` | Saisir mon temps en minutes sur une tâche affectée à mon compte. Date AAAA-MM-JJ. |

## Tickets, interventions et agenda (10)

| Outil | Accès | Paramètres | Effet |
|---|---|---|---|
| `ticket_list` | Lecture | `thirdparty_id`, `status`, `from`, `to`, `limit`, `offset` | Tickets par client, statut et période de création inclusive AAAA-MM-JJ. total compte tous les résultats. |
| `ticket_get` | Lecture | **`id`** | Consulter le statut, la priorité et le message initial d’un ticket. |
| `ticket_create` | Écriture | **`thirdparty_id`**, **`subject`**, **`message`**, `severity`, `type` | Ouvrir un ticket client sans demander de notification au tiers. Priorités usuelles LOW, NORMAL, HIGH, BLOCKING. |
| `ticket_priority` | Écriture | **`id`**, **`severity`** | Modifier la priorité d’un ticket avec un code actif, par exemple HIGH. |
| `intervention_list` | Lecture | `thirdparty_id`, `from`, `to`, `limit`, `offset` | Lister les fiches par client et date des lignes d’intervention. Période inclusive AAAA-MM-JJ. |
| `intervention_get` | Lecture | **`id`**, `limit`, `offset` | Consulter une fiche et ses lignes paginées, avec les horaires et les durées en secondes. |
| `intervention_create` | Écriture | **`thirdparty_id`**, **`description`**, **`date`**, **`time`**, **`minutes`** | Créer une fiche brouillon avec une ligne datée, sans rendez-vous agenda. Date AAAA-MM-JJ et heure locale HH:MM. |
| `agenda_get` | Lecture | **`id`** | Consulter le lieu et l’horaire d’un événement de mon agenda. |
| `agenda_list` | Lecture | `from`, `to`, `thirdparty_id`, `limit`, `offset` | Lister mes événements par date de début inclusive AAAA-MM-JJ et client. |
| `agenda_create` | Écriture | **`label`**, **`date`**, **`time`**, **`minutes`**, `thirdparty_id` | Ajouter un rendez-vous à mon agenda. Date AAAA-MM-JJ et heure locale HH:MM. |

## Référentiels, adhérents et congés (6)

| Outil | Accès | Paramètres | Effet |
|---|---|---|---|
| `category_list` | Lecture | `type`, `query`, `limit`, `offset` | Lister les catégories et leur parent. Types usuels 0 produit, 1 fournisseur, 2 client, 3 adhérent. |
| `member_list` | Lecture | `query`, `status`, `limit`, `offset` | Rechercher des adhérents par référence, nom ou société. Statut 1 validé, 0 résilié, -1 brouillon, -2 exclu. |
| `member_get` | Lecture | **`id`** | Fiche adhérent, statut et fin de validité. Dernière cotisation si le droit de lecture des cotisations est accordé. |
| `subscription_list` | Lecture | **`member_id`**, `limit`, `offset` | Consulter les cotisations d’un adhérent par date de début décroissante. |
| `holiday_list` | Lecture | `from`, `to`, `limit`, `offset` | Mes demandes de congés uniquement, sur une période inclusive AAAA-MM-JJ. |
| `currency_list` | Lecture | `limit`, `offset` | Lister les devises configurées et le dernier taux enregistré dans Dolibarr avec sa date de synchronisation. |

## Contexte, utilisateurs, documents et relances (5)

| Outil | Accès | Paramètres | Effet |
|---|---|---|---|
| `server_info` | Lecture | Aucun | Identifier Dolibarr, l’entité, mon utilisateur et la politique d’écriture du module. |
| `user_list` | Lecture | `query`, `limit`, `offset` | Rechercher des utilisateurs internes actifs par nom ou identifiant de connexion. |
| `document_list` | Lecture | **`kind`**, **`id`**, `limit`, `offset` | Lister les fichiers associés à une vente (kind = proposal, order ou invoice). Métadonnées uniquement. |
| `proposal_reminder_preview` | Lecture | **`id`** | Préparer une relance sans envoi pour un devis validé en attente de réponse. |
| `proposal_reminder_send` | Écriture | **`id`**, **`confirm_ref`**, **`confirm_email`** | Envoyer le texte de la prévisualisation uniquement après accord humain explicite sur le devis et le destinataire. Ne pas réessayer automatiquement. |
