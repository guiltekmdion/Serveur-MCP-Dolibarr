<?php

/** Vérifications sur les outils et annotations réellement publiés. Lancé par dev/catalog_test.php. */
use Dolibarr\McpServer\CompactSearch;
use Mcp\Schema\Tool;
use Mcp\Server\Exception\ToolCallException;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/** @param array<string,Tool> $tools */
function verifyCompactSearch(array $tools): void
{
    $names = array_keys($tools);
    sort($names, SORT_STRING);
    $found = [];
    $offset = 0;
    do {
        $page = CompactSearch::search(array_reverse($tools, true), '', 13, $offset);
        verify($page['total'] === count($names) && count($page['tools']) <= 13, 'Pagination de recherche incorrecte');
        foreach ($page['tools'] as $entry) {
            $name = $entry['name'];
            $found[] = $name;
            $expected = ['name' => $name, 'description' => $tools[$name]->description, 'readOnlyHint' => $tools[$name]->annotations->readOnlyHint];
            verify($entry === $expected, 'Résumé incorrect ou schéma chargé prématurément pour '.$name);
            verify(CompactSearch::search($tools, $name)['tools'] === [$entry], 'Recherche exacte incorrecte pour '.$name);
        }
        $offset = $page['next_offset'];
        verify($offset === null || ($offset === count($found) && $page['tools']), 'Décalage de recherche incorrect');
    } while ($offset !== null);
    verify($found === $names, 'Catalogue compact non exhaustif ou ordre instable');

    $cases = [
        'échéances contrats' => ['contract_alerts'],
        'résilier une prestation' => ['contract_service'],
        'renouveler un contrat' => ['contract_amend_service'],
        'facturation partielle contrat' => ['contract_billing_preview'],
        'prorata contrat' => ['contract_billing_preview'],
        'simuler facturation contrat' => ['contract_billing_preview'],
        'modifier prix abonnement' => ['invoice_template_price'],
        'créer abonnement' => ['invoice_template_create'],
        'mrr' => ['invoice_template_analysis'],
        'générer pdf contrat' => ['contract_pdf_build'],
        'envoyer contrat' => ['contract_email_send'],
        'devis en contrat' => ['contract_from_sale'],
        'suspendre abonnement' => ['invoice_template_schedule'],
        'prévisualiser validation devis proposal_preview' => ['dolibarr_preview'],
        'simuler une validation de facture' => ['dolibarr_preview'],
        'aperçu relance devis' => ['proposal_reminder_preview'],
        'prévisualiser facturation livraison' => ['shipment_billing_preview'],
        'sous-totaux' => ['sales_add_subtotal', 'sales_add_title'],
        'sous total devis' => ['sales_add_subtotal'],
        'VALIDITÉ du devis' => ['proposal_set_validity'],
        'refuser un devis' => ['proposal_close'],
        'valider un devis' => ['sales_validate'],
        'refus commande fournisseur' => ['supplier_order_refuse'],
        'échéances' => ['invoice_list', 'supplier_invoice_list'],
        'facturation partielle' => ['shipment_billing_preview', 'invoice_from_shipment'],
        'facturer les produits livrés' => ['shipment_billing_preview', 'invoice_from_shipment'],
        'partial invoice from shipment' => ['shipment_billing_preview', 'invoice_from_shipment'],
        'supplier invoices due' => ['supplier_invoice_list'],
        'paiement partiel' => ['invoice_record_transfer'],
        'enregistrer un virement fournisseur' => ['supplier_invoice_record_transfer'],
        'générer le PDF' => ['document_build'],
        'grand livre' => ['accounting_entry_list'],
        'ajouter un rendez-vous' => ['agenda_create'],
        'stock movements' => ['stock_movement_list', 'stock_movement_create'],
        'quote validity' => ['proposal_set_validity'],
        'create customer' => ['thirdparty_create'],
        'tâches projet' => ['task_list'],
        'rappel devis' => ['proposal_reminder_preview', 'proposal_reminder_send'],
        'purchase order approval' => ['supplier_order_approve'],
        'paiement d’une facture client' => ['invoice_payment_list', 'invoice_record_payment', 'invoice_record_transfer'],
        'ventiler un règlement client' => ['invoice_record_payment'],
        'factures en retard' => ['invoice_list', 'supplier_invoice_list'],
        'modifier une ligne de devis' => ['sales_update_line'],
        'réception fournisseur' => ['supplier_reception_get', 'supplier_reception_list'],
        'activer un service' => ['contract_service'],
        'opportunité' => ['project_opportunity_stages', 'project_opportunity_update'],
        'modifier un temps' => ['task_time_update'],
        'affecter une tâche' => ['task_assign'],
        'article de la base de connaissances' => ['knowledge_get', 'knowledge_list'],
        'champs supplémentaires' => ['sales_extrafields', 'sales_set_extrafield'],
        'clôturer une expédition' => ['shipment_close'],
        'cotisation' => ['subscription_get', 'subscription_list', 'subscription_create'],
        'demande de congé' => ['holiday_get', 'holiday_list', 'holiday_create'],
        'variante de produit' => ['product_variants', 'product_variant_create'],
        'stock théorique' => ['product_stock'],
        'fusionner deux tiers' => ['thirdparty_merge'],
        'historique des règlements' => ['invoice_payment_list'],
        'ajouter une ligne de contrat' => ['contract_save_line'],
        'dépenses' => ['expense_report_get'],
        'prolonger un devis' => ['proposal_set_validity'],
        'décaler la date limite du devis' => ['proposal_set_validity'],
        'quelle est la date limite du devis ?' => ['proposal_get'],
        'créer un sous-total dans un devis' => ['sales_add_subtotal'],
        'ajoute un sous-total à la commande' => ['sales_add_subtotal'],
        'crée une section dans la facture' => ['sales_add_title'],
        'créer une ligne de devis' => ['proposal_add_line'],
        'quel est le reste à livrer ?' => ['order_get'],
        'combien reste-t-il à expédier sur la commande ?' => ['order_get'],
        'consulter le reliquat de livraison' => ['order_get'],
        'créer une expédition du reliquat' => ['shipment_create'],
        'passe ce devis en commande' => ['order_from_proposal'],
        'transforme mon devis accepté en commande' => ['order_from_proposal'],
        'facture ce qui a été livré' => ['shipment_billing_preview', 'invoice_from_shipment'],
        'passe le devis en refusé' => ['proposal_close'],
        'remets le devis en brouillon' => ['sales_to_draft'],
        'combien me doit ce client ?' => ['thirdparty_outstanding'],
        'ajoute 30 min sur cette tâche' => ['task_log_time'],
        'quelles factures restent impayées ?' => ['invoice_list'],
        'lister les devis refusés' => ['proposal_list'],
    ];
    $results = CompactSearch::search($tools, 'simulation validation devis', 20);
    foreach ($results['tools'] as $entry) {
        verify($entry['readOnlyHint'], 'Une simulation propose une écriture');
    }
    foreach ($cases as $query => $expected) {
        $result = CompactSearch::search($tools, $query, count($expected));
        verify(array_column($result['tools'], 'name') === $expected, 'Classement à revoir pour « '.$query.' » '.json_encode(array_column($result['tools'], 'name')));
    }

    $writes = array_filter($tools, static fn (Tool $tool): bool => $tool->annotations->readOnlyHint === false);
    foreach (['reste à livrer', 'quels devis sont refusés ?', 'combien me doit ce client ?', 'affiche les délais de livraison'] as $query) {
        verify(CompactSearch::search($writes, $query)['total'] === 0, 'Écriture suggérée pour une lecture : '.$query);
    }
    $reads = array_filter($tools, static fn (Tool $tool): bool => $tool->annotations->readOnlyHint === true);
    verify(CompactSearch::search($reads, 'invoice_from_shipment')['total'] === 0, 'Identifiant masqué remplacé par un autre');
    foreach (CompactSearch::search($reads, 'facturation partielle')['tools'] as $entry) {
        verify(isset($reads[$entry['name']]) && $entry['readOnlyHint'], 'Une écriture a été révélée en lecture seule');
    }
    foreach ([CompactSearch::search([], ''), CompactSearch::search($tools, 'zzzxyz'), CompactSearch::search($tools, '', 20, count($names))] as $empty) {
        verify($empty['tools'] === [] && $empty['next_offset'] === null, 'Page vide attendue');
    }
    verify(CompactSearch::search($tools, str_repeat('é', 512))['total'] === 0, 'Longueur Unicode incorrecte');
    foreach ([['', 0, 0], ['', 21, 0], ['', 10, -1], [str_repeat('z', 513), 1, 0], ["x\0y", 1, 0]] as $invalid) {
        try {
            CompactSearch::search($tools, ...$invalid);
            throw new RuntimeException('Paramètres de recherche invalides acceptés');
        } catch (ToolCallException) {
            // Refus attendu.
        }
    }
    printf("Recherche compacte — %d noms et %d requêtes métier vérifiés\n", count($found), count($cases));
}
