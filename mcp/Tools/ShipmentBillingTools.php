<?php

namespace Dolibarr\McpServer\Tools;

use Dolibarr\McpServer\Access;
use Dolibarr\McpServer\Subtotals;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Exception\ToolCallException;

/** Même origine et mêmes lignes que la création depuis la fiche Expédition de Dolibarr 24. */
final class ShipmentBillingTools
{
    /** @return array{\Expedition,\Commande,array{warnings:list<string>,order_total_ttc:float,cumulative_ttc:float,difference_ttc:?float}} */
    private function source(int $id, bool $lock, ?int $draftId = null): array
    {
        global $db, $conf;
        Access::check('expedition', 'lire');
        Access::check('commande', 'lire');
        Access::check('facture', 'lire');
        Access::check('societe', 'lire');
        if (getDolGlobalString('WORKFLOW_BILL_ON_SHIPMENT') === '0') {
            throw new ToolCallException('Facturation depuis les expéditions désactivée dans Dolibarr.');
        }
        if (isModEnabled('workflow') && (getDolGlobalString('WORKFLOW_ORDER_AUTOCREATE_INVOICE')
            || getDolGlobalString('WORKFLOW_SHIPPING_CLASSIFY_CLOSED_INVOICE')
            || (getDolGlobalString('WORKFLOW_CLASSIFY_IF_AMOUNTS_ARE_DIFFERENTS')
                && (getDolGlobalString('WORKFLOW_INVOICE_AMOUNT_CLASSIFY_BILLED_ORDER')
                    || getDolGlobalString('WORKFLOW_INVOICE_CLASSIFY_BILLED_ORDER')
                    || getDolGlobalString('WORKFLOW_SUM_INVOICES_AMOUNT_CLASSIFY_BILLED_ORDER'))))) {
            throw new ToolCallException('Une automatisation peut facturer ou clôturer la commande entière. Vérifier le workflow dans Dolibarr.');
        }

        // La première lecture dans la transaction verrouille aussi la commande, comme invoice_from_order.
        $sql = 'SELECT c.rowid AS order_id, c.fk_soc FROM '.MAIN_DB_PREFIX.'commande c'
            .' JOIN '.MAIN_DB_PREFIX."element_element l ON l.fk_source = c.rowid AND l.sourcetype = 'commande' AND l.targettype = 'shipping'"
            .' JOIN '.MAIN_DB_PREFIX.'expedition e ON e.rowid = l.fk_target AND e.entity = c.entity AND e.fk_soc = c.fk_soc'
            .' WHERE e.rowid = '.Access::id($id).' AND c.entity = '.(int) $conf->entity.Access::scope('c.fk_soc');
        $rows = Access::rows($sql, 2, forUpdate: $lock)['rows'];
        if (count($rows) !== 1 || !is_numeric($rows[0]['fk_soc']) || !is_numeric($rows[0]['order_id'])) {
            throw new ToolCallException('Une expédition accessible liée à une seule commande est requise.');
        }
        Access::party((int) $rows[0]['fk_soc']);
        require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
        require_once DOL_DOCUMENT_ROOT.'/expedition/class/expedition.class.php';
        require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
        $order = new \Commande($db);
        if ($order->fetch((int) $rows[0]['order_id']) <= 0 || !in_array((int) $order->status, [1, 2, 3], true)
            || $order->billed || (!empty($order->multicurrency_code) && $order->multicurrency_code !== getDolCurrency())
            || $order->fetchObjectLinked(loadalsoobjects: 0) < 0) {
            throw new ToolCallException('Commande validée non facturée en devise société requise.');
        }
        Subtotals::check($order);
        $shipment = $this->shipment($id, $order);
        $linkedInvoices = array_map('intval', array_values($shipment->linkedObjectsIds['facture'] ?? []));
        if ($shipment->billed || $linkedInvoices !== ($draftId === null ? [] : [$draftId])) {
            throw new ToolCallException('Expédition déjà facturée ou liée à une facture, y compris en brouillon.');
        }

        // Les liens de facture sont au niveau du document. Une facture de la commande
        // ne peut être écartée que si elle correspond intégralement à un autre envoi.
        $seen = [$id => true];
        $totals = [];
        $cumulative = (float) $shipment->total_ttc;
        $warnings = [];
        $this->countQuantities($shipment, $totals);
        foreach ($order->linkedObjectsIds['facture'] ?? [] as $invoiceId) {
            if ((int) $invoiceId === $draftId) {
                continue;
            }
            $invoice = new \Facture($db);
            if ($invoice->fetch((int) $invoiceId) <= 0 || $invoice->fetchObjectLinked(loadalsoobjects: 0) < 0
                || count($invoice->linkedObjectsIds['shipping'] ?? []) !== 1) {
                throw new ToolCallException('Facturation antérieure sans expédition unique. Vérifier dans Dolibarr.');
            }
            $otherId = (int) current($invoice->linkedObjectsIds['shipping']);
            if (isset($seen[$otherId])) {
                throw new ToolCallException('Plusieurs pièces concernent la même expédition.');
            }
            $seen[$otherId] = true;
            $other = $this->shipment($otherId, $order);
            $this->checkInvoice($invoice, $other, $order);
            $cumulative += (float) $invoice->total_ttc;
            $this->countQuantities($other, $totals);
        }
        $complete = true;
        $services = false;
        $structured = false;
        foreach ($order->lines as $item) {
            if ($item->fk_remise_except || (float) $item->localtax1_tx != 0 || (float) $item->localtax2_tx != 0
                || (float) $item->total_localtax1 != 0 || (float) $item->total_localtax2 != 0) {
                throw new ToolCallException('Remise globale ou taxe locale. Vérifier la commande dans Dolibarr.');
            }
            if (Subtotals::isNative($item)) {
                // La quantité d’un marqueur représente son niveau, jamais un nombre d’articles à livrer.
                if ($item->info_bits || (float) $item->remise_percent != 0 || isset($totals[$item->id])) {
                    throw new ToolCallException('Titre ou sous-total avec remise, option ou livraison. Vérifier la commande dans Dolibarr.');
                }
                $structured = true;
                continue;
            }
            $complete = $complete && round($totals[$item->id] ?? 0, 8) === (float) $item->qty;
            $services = $services || (int) $item->product_type === 1;
            if (!in_array((int) $item->product_type, [0, 1], true) || $item->subprice < 0 || $item->qty < 0 || $item->special_code
                || round($totals[$item->id] ?? 0, 8) > (float) $item->qty) {
                throw new ToolCallException('Ligne spéciale, valeur négative ou quantité excédentaire. Vérifier la commande dans Dolibarr.');
            }
            unset($totals[$item->id]);
        }
        if ($totals) {
            throw new ToolCallException('Ligne étrangère à la commande.');
        }
        if ($structured) {
            $warnings[] = 'La facture reprendra uniquement les produits du bon de livraison, sans les titres ni les sous-totaux de la commande.';
        }
        if ($services) {
            $warnings[] = 'La commande contient des services hors de cette expédition. Vérifier leur facturation séparément.';
        }
        $cumulative = (float) price2num($cumulative, 'MT');
        $orderTotal = (float) price2num($order->total_ttc, 'MT');
        // Une livraison partielle ou des services hors BL ne constituent pas un écart d’arrondi.
        $difference = $complete ? (float) price2num($cumulative - $orderTotal, 'MT') : null;
        if ($difference !== null && $difference != 0) {
            $warnings[] = 'Le cumul TTC diffère de la commande. Vérifier les arrondis par facture avant validation.';
        }
        return [$shipment, $order, ['warnings' => $warnings, 'order_total_ttc' => $orderTotal,
            'cumulative_ttc' => $cumulative, 'difference_ttc' => $difference]];
    }

    private function shipment(int $id, \Commande $order): \Expedition
    {
        global $db;
        $doc = new \Expedition($db);
        if ($doc->fetch(Access::id($id)) <= 0 || (int) $doc->entity !== (int) $order->entity || (int) $doc->socid !== (int) $order->socid
            || $doc->origin_type !== 'commande' || (int) $doc->origin_id !== (int) $order->id
            || !in_array((int) $doc->status, [\Expedition::STATUS_VALIDATED, \Expedition::STATUS_CLOSED], true)
            || $doc->fetchObjectLinked(loadalsoobjects: 0) < 0 || count($doc->linkedObjectsIds['commande'] ?? []) !== 1
            || !$doc->lines || $doc->total_ttc <= 0 || count($doc->lines) > 100) {
            throw new ToolCallException('Expédition validée ou clôturée, rattachée à cette commande et valorisée requise.');
        }
        // fetch_lines() peut grouper plusieurs prélèvements. Refuser toute correspondance ambiguë.
        $raw = Access::one('SELECT COUNT(*) AS n, SUM(CASE WHEN COALESCE(fk_parent,0) = 0'
            ." AND element_type IN ('commande','order') THEN 0 ELSE 1 END) AS invalid_lines FROM "
            .MAIN_DB_PREFIX.'expeditiondet WHERE fk_expedition = '.$id);
        if ($raw['n'] != count($doc->lines) || $raw['invalid_lines']) {
            throw new ToolCallException('Expédition groupée ou composée. Utiliser la fiche Dolibarr.');
        }
        return $doc;
    }

    /** @param array<int,float> $totals */
    private function countQuantities(\Expedition $shipment, array &$totals): void
    {
        foreach ($shipment->lines as $line) {
            if ((int) $line->product_type === 9) {
                throw new ToolCallException('Bon de livraison avec titres ou lignes spéciales. Facturer depuis Dolibarr.');
            }
            if ($line->qty <= 0 || $line->product_type != 0 || (int) $line->info_bits || $line->special_code) {
                throw new ToolCallException('Seules les lignes de produits simples à quantité positive sont prises en charge.');
            }
            $key = (int) $line->origin_line_id;
            $totals[$key] = ($totals[$key] ?? 0) + (float) $line->qty;
        }
    }

    private function checkInvoice(\Facture $invoice, \Expedition $shipment, \Commande $order): void
    {
        if ((!empty($invoice->multicurrency_code) && $invoice->multicurrency_code !== getDolCurrency())
            || (int) $invoice->type !== \Facture::TYPE_STANDARD || !in_array((int) $invoice->status, [0, 1, 2], true)
            || (int) $invoice->socid !== (int) $order->socid || (int) $invoice->entity !== (int) $order->entity
            || array_map('intval', array_values($invoice->linkedObjectsIds['commande'] ?? [])) !== [(int) $order->id]
            || array_map('intval', array_values($invoice->linkedObjectsIds['shipping'] ?? [])) !== [(int) $shipment->id]
            || count($invoice->lines) !== count($shipment->lines)
            || abs($invoice->total_ht - $shipment->total_ht) > 0.000001 || abs($invoice->total_ttc - $shipment->total_ttc) > 0.000001) {
            throw new ToolCallException('Facture ou liaisons incohérentes avec l’expédition. Vérifier dans Dolibarr.');
        }
        foreach ($shipment->lines as $i => $line) {
            $actual = $invoice->lines[$i];
            if ($actual->product_type != 0 || $actual->special_code || !empty($actual->fk_remise_except)
                || (int) $actual->fk_product !== (int) $line->fk_product || (float) $actual->qty !== (float) $line->qty
                || (float) $actual->subprice !== (float) $line->subprice || (float) $actual->tva_tx !== (float) $line->tva_tx
                || (float) $actual->remise_percent !== (float) $line->remise_percent) {
                throw new ToolCallException('Les lignes de facture et d’expédition diffèrent. Vérifier dans Dolibarr.');
            }
        }
    }

    /**
     * Réexaminer la pièce au dernier moment, même si le brouillon a été modifié dans Dolibarr.
     * @return array<string,mixed>|null Null si la facture ne provient pas d’une expédition.
     */
    public function checkBeforeValidation(\Facture $invoice, ?float $expectedDifference): ?array
    {
        $id = (int) $invoice->id;
        $links = Access::rows('SELECT rowid FROM '.MAIN_DB_PREFIX."element_element WHERE "
            ."(sourcetype = 'shipping' AND targettype = 'facture' AND fk_target = ".$id.')'
            ." OR (targettype = 'shipping' AND sourcetype = 'facture' AND fk_source = ".$id.')', 2, forUpdate: true);
        if (!$links['count']) {
            return null;
        }
        if ($links['count'] !== 1 || $invoice->fetchObjectLinked(loadalsoobjects: 0) < 0
            || count($invoice->linkedObjectsIds['shipping'] ?? []) !== 1) {
            throw new ToolCallException('Expédition d’origine ambiguë ou inaccessible. Valider dans Dolibarr.');
        }
        [$shipment, $order, $review] = $this->source((int) current($invoice->linkedObjectsIds['shipping']), true, $id);
        $this->checkInvoice($invoice, $shipment, $order);
        $difference = $review['difference_ttc'];
        if ($difference !== null && $difference != 0) {
            if ($expectedDifference !== $difference) {
                throw new ToolCallException('Cumul TTC '.$review['cumulative_ttc'].' contre '.$review['order_total_ttc']
                    .' sur la commande. Après accord explicite sur cet écart, indiquer expected_difference_ttc = '.$difference.'.');
            }
        } elseif ($expectedDifference !== null) {
            throw new ToolCallException('Aucun écart TTC à confirmer. Vérifier les factures liées à la commande.');
        }
        return $review;
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'shipment_billing_preview', description: 'Vérifier la facturation des seuls produits du bon de livraison validé ou clôturé. Lire les quantités, prix, totaux et avertissements. Aucun brouillon créé.')]
    public function preview(int $shipment_id): array
    {
        [$shipment, $order, $review] = $this->source($shipment_id, false);
        $lines = [];
        foreach ($shipment->lines as $line) {
            $lines[] = ['order_line_id' => (int) $line->origin_line_id, 'product_id' => (int) $line->fk_product,
                'description' => $line->desc, 'quantity' => (float) $line->qty, 'unit_price_ht' => (float) $line->subprice,
                'discount_percent' => (float) $line->remise_percent, 'vat_rate' => (float) $line->tva_tx,
                'total_ht' => (float) $line->total_ht, 'total_ttc' => (float) $line->total_ttc];
        }
        return ['shipment_id' => $shipment_id, 'ref' => $shipment->ref, 'order_id' => (int) $order->id,
            'order_ref' => $order->ref, 'thirdparty_id' => (int) $order->socid, 'currency' => getDolCurrency(),
            'total_ht' => (float) price2num($shipment->total_ht, 'MT'), 'total_ttc' => (float) price2num($shipment->total_ttc, 'MT'),
            'lines' => $lines] + $review;
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'invoice_from_shipment', description: 'Créer une facture brouillon des seuls produits expédiés, sans titres ni sous-totaux de commande, après accord sur la référence et le TTC lus avec shipment_billing_preview.')]
    public function create(int $shipment_id, string $expected_ref, float $expected_total_ttc): array
    {
        global $db;
        Access::check('facture', 'creer');
        require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
        $invoice = new \Facture($db);
        $review = [];
        $id = Access::transaction(function () use ($shipment_id, $expected_ref, $expected_total_ttc, $invoice, &$review): int {
            global $user;
            [$shipment, $order, $review] = $this->source($shipment_id, true);
            if ($shipment->ref !== $expected_ref || !is_finite($expected_total_ttc)
                || abs($shipment->total_ttc - $expected_total_ttc) > 0.000001) {
                throw new ToolCallException('Relire la référence et le montant TTC avec shipment_billing_preview.');
            }
            $invoice->socid = Access::id((int) $order->socid);
            $invoice->date = dol_now();
            $invoice->type = \Facture::TYPE_STANDARD;
            $invoice->ref_customer = $order->ref_customer;
            $invoice->fk_project = $order->fk_project;
            $invoice->cond_reglement_id = $order->cond_reglement_id;
            $invoice->mode_reglement_id = $order->mode_reglement_id;
            $invoice->origin = $invoice->origin_type = 'shipping';
            $invoice->origin_id = $shipment_id;
            $invoice->linked_objects = ['shipping' => $shipment_id, 'commande' => $order->id];
            if ($invoice->fetch_thirdparty() <= 0 || empty($invoice->thirdparty->client) || $invoice->create($user) <= 0) {
                throw new ToolCallException('Création de la facture impossible.');
            }
            $source = [];
            foreach ($order->lines as $original) {
                $source[$original->id] = $original;
            }
            foreach ($shipment->lines as $line) {
                $item = $source[$line->origin_line_id];
                $vat = (string) $line->tva_tx.($item->vat_src_code ? ' ('.$item->vat_src_code.')' : '');
                if ($invoice->addline((string) $line->desc, $line->subprice, $line->qty, $vat,
                    fk_product: (int) $line->fk_product, remise_percent: (float) $line->remise_percent,
                    origin: 'shipping', origin_id: (int) $line->id, fk_fournprice: $item->fk_fournprice,
                    pa_ht: (float) $item->pa_ht, fk_unit: $line->fk_unit) <= 0) {
                    throw new ToolCallException('Ligne refusée par Dolibarr. Création annulée.');
                }
            }
            if ($invoice->fetch($invoice->id) <= 0 || (int) $invoice->status !== 0 || $invoice->fetchObjectLinked(loadalsoobjects: 0) < 0) {
                throw new ToolCallException('Brouillon non confirmé.');
            }
            $this->checkInvoice($invoice, $shipment, $order);
            return (int) $invoice->id;
        });
        return ['id' => $id, 'shipment_id' => $shipment_id, 'status' => 0, 'total_ttc' => (float) $invoice->total_ttc] + $review;
    }
}
