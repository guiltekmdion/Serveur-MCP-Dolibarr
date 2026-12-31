<?php

namespace Dolibarr\McpServer\Tools;

use Dolibarr\McpServer\Access;
use Dolibarr\McpServer\Subtotals;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Exception\ToolCallException;

final class PurchaseTools
{
    /** La lecture et les transitions portent sur la même entité et le même périmètre commercial. */
    private function load(string $kind, int $id, ?int $requiredStatus = null, bool $forRefusal = false): \CommandeFournisseur|\FactureFournisseur
    {
        global $db, $conf;
        [$right, $table] = match ($kind) {
            'order' => ['commande', 'commande_fournisseur'],
            'invoice' => ['facture', 'facture_fourn'],
            default => throw new ToolCallException('Type attendu order ou invoice.'),
        };
        Access::check('fournisseur', $right, 'lire');
        Access::check('societe', 'lire');
        $sql = 'SELECT fk_soc FROM '.MAIN_DB_PREFIX.$table.' WHERE rowid = '.Access::id($id)
            .' AND entity = '.(int) $conf->entity.Access::scope('fk_soc');
        if ($requiredStatus !== null) {
            $sql .= ' AND fk_statut = '.$requiredStatus.' FOR UPDATE';
        }
        $result = $db->query($sql);
        if (!$result || $result === true || !($row = $db->fetch_object($result))) {
            throw new ToolCallException('Achat inaccessible ou statut incompatible.');
        }
        $db->free($result);
        Access::party((int) $row->fk_soc);
        require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.commande.class.php';
        require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
        require_once DOL_DOCUMENT_ROOT.'/core/lib/price.lib.php';
        $doc = $kind === 'order' ? new \CommandeFournisseur($db) : new \FactureFournisseur($db);
        if ($doc->fetch($id) <= 0 || (int) $doc->socid !== (int) $row->fk_soc || (int) $doc->entity !== (int) $conf->entity) {
            throw new ToolCallException('Achat inaccessible.');
        }
        // Un refus ne crée aucun engagement, même si le fournisseur a été désactivé.
        if ($requiredStatus !== null && !$forRefusal) {
            if ((!empty($doc->multicurrency_code) && $doc->multicurrency_code !== getDolCurrency())
                || ($doc instanceof \FactureFournisseur && (int) $doc->type !== 0)
                || $doc->fetch_thirdparty() <= 0 || !$doc->thirdparty || !$doc->thirdparty->fournisseur || !$doc->thirdparty->status) {
                throw new ToolCallException('Achat standard en devise société et fournisseur actif requis.');
            }
        }
        return $doc;
    }

    private function doubleApproval(\CommandeFournisseur $order): bool
    {
        return getDolGlobalString('SUPPLIER_ORDER_3_STEPS_TO_BE_APPROVED')
            && $order->total_ht >= getDolGlobalFloat('SUPPLIER_ORDER_3_STEPS_TO_BE_APPROVED');
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'supplier_get', description: 'Lire une commande (order) ou facture (invoice) fournisseur de l’entité active, ses lignes, ses montants et ses approbations ou son solde.')]
    public function get(string $kind, int $id, int $limit = 25, int $offset = 0): array
    {
        if ($limit < 1 || $limit > 100 || $offset < 0) {
            throw new ToolCallException('Pagination invalide.');
        }
        $doc = $this->load($kind, $id);
        $data = ['id' => $id, 'ref' => $doc->ref, 'ref_supplier' => $doc->ref_supplier, 'supplier_id' => (int) $doc->socid,
            'status' => (int) $doc->status, 'total_ht' => (float) $doc->total_ht, 'total_ttc' => (float) $doc->total_ttc,
            'currency' => getDolCurrency(), 'line_count' => count($doc->lines), 'lines' => []];
        [$markers, $summary] = Subtotals::read($doc);
        foreach (array_slice($doc->lines, $offset, $limit) as $line) {
            if ((int) $line->product_type === 9) {
                $data['lines'][] = Subtotals::presentation($line, $markers);
                continue;
            }
            $data['lines'][] = ['id' => (int) $line->id, 'product_id' => (int) $line->fk_product ?: null,
                'description' => $line->desc, 'quantity' => (float) $line->qty, 'unit_price_ht' => (float) $line->subprice,
                'vat_rate' => (float) $line->tva_tx, 'total_ht' => (float) $line->total_ht];
        }
        if ($doc instanceof \CommandeFournisseur) {
            $data['double_approval'] = $this->doubleApproval($doc);
            $data['first_approver_id'] = (int) $doc->user_approve_id ?: null;
            $data['second_approver_id'] = (int) $doc->user_approve_id2 ?: null;
        } else {
            $data['remaining_balance'] = $doc->getRemainToPay();
        }
        return $data + $summary;
    }

    /** @return array{id:int,line_id:int} */
    #[McpTool(name: 'supplier_add_line', description: 'Ajouter une ligne libre à un brouillon fournisseur (order ou invoice). Prix unitaire HT et taux de TVA explicites. Relire le total avec supplier_get.')]
    public function addLine(string $kind, int $id, string $description, float $quantity, float $unit_price_ht, float $vat_rate, bool $service = true): array
    {
        Access::check('fournisseur', $kind === 'order' ? 'commande' : 'facture', 'creer');
        if (!is_finite($quantity) || $quantity <= 0 || !is_finite($unit_price_ht) || $unit_price_ht <= 0
            || !is_finite($vat_rate) || $vat_rate < 0 || $vat_rate > 100
            || getDolGlobalString($kind === 'order' ? 'SUPPLIER_ORDER_WITH_PREDEFINED_PRICES_ONLY' : 'SUPPLIER_INVOICE_WITH_PREDEFINED_PRICES_ONLY')) {
            throw new ToolCallException('Vérifier quantité, prix libre autorisé et TVA.');
        }
        $desc = Access::text($description, 4000);
        $line = Access::transaction(function () use ($kind, $id, $desc, $quantity, $unit_price_ht, $vat_rate, $service): int {
            $doc = $this->load($kind, $id, 0);
            return $doc instanceof \CommandeFournisseur
                ? $doc->addline($desc, $unit_price_ht, $quantity, $vat_rate, type: (int) $service)
                : $doc->addline($desc, $unit_price_ht, $vat_rate, 0, 0, $quantity, type: (int) $service);
        });
        return ['id' => $id, 'line_id' => $line];
    }

    private function confirm(\CommandeFournisseur|\FactureFournisseur $doc, string $ref, float $total, bool $forRefusal = false): void
    {
        if ((!$forRefusal && (!$doc->lines || $total <= 0)) || $doc->ref !== $ref || !is_finite($total) || abs($doc->total_ttc - $total) > 0.000001) {
            throw new ToolCallException('Relire la pièce et confirmer la référence et le montant TTC exacts.');
        }
    }

    /** Reprendre les liens et les montants HT du déclencheur BILL_SUPPLIER_VALIDATE. */
    private function checkAutomaticBilling(\FactureFournisseur $invoice): void
    {
        if (!isModEnabled('workflow') || !getDolGlobalString('WORKFLOW_INVOICE_AMOUNT_CLASSIFY_BILLED_SUPPLIER_ORDER')
            || !getDolGlobalString('WORKFLOW_CLASSIFY_IF_AMOUNTS_ARE_DIFFERENTS')) {
            return;
        }
        if ($invoice->fetchObjectLinked(0, 'order_supplier', $invoice->id, $invoice->element) < 0) {
            throw new ToolCallException('Vérification des commandes liées impossible.');
        }
        $total = 0.0;
        $willBill = false;
        foreach ($invoice->linkedObjects['order_supplier'] ?? [] as $order) {
            if (!$order instanceof \CommandeFournisseur || (int) $order->entity !== (int) $invoice->entity
                || (int) $order->socid !== (int) $invoice->socid) {
                throw new ToolCallException('Vérifier les commandes liées dans Dolibarr.');
            }
            $status = (int) $order->status;
            if ($status >= \CommandeFournisseur::STATUS_ACCEPTED && $status <= \CommandeFournisseur::STATUS_RECEIVED_COMPLETELY) {
                $total += $order->total_ht;
            }
            if ($status > \CommandeFournisseur::STATUS_DRAFT && !$order->billed) {
                $willBill = true;
            }
        }
        if ($willBill && price2num($total, 'MT') != price2num($invoice->total_ht, 'MT')) {
            throw new ToolCallException('Le workflow classerait les commandes comme facturées malgré un écart HT. Valider dans Dolibarr.');
        }
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'supplier_validate', description: 'Après accord humain, valider un brouillon fournisseur (order ou invoice) au montant TTC et à la référence relus. Aucune approbation automatique.')]
    public function validate(string $kind, int $id, string $expected_ref, float $expected_total_ttc): array
    {
        if (getDolGlobalString('MAIN_USE_ADVANCED_PERMS')) {
            Access::check('fournisseur', $kind === 'order' ? 'supplier_order_advance' : 'supplier_invoice_advance', 'validate');
        } else {
            Access::check('fournisseur', $kind === 'order' ? 'commande' : 'facture', 'creer');
        }
        Access::transaction(function () use ($kind, $id, $expected_ref, $expected_total_ttc): int {
            global $user;
            $doc = $this->load($kind, $id, 0);
            $this->confirm($doc, $expected_ref, $expected_total_ttc);
            if ($kind === 'invoice' && isModEnabled('stock') && getDolGlobalString('STOCK_CALCULATE_ON_SUPPLIER_BILL')
                && $doc->hasProductsOrServices(getDolGlobalString('STOCK_SUPPORTS_SERVICES') ? 1 : 2) > 0) {
                throw new ToolCallException('Sélectionner l’entrepôt dans Dolibarr pour valider cette facture.');
            }
            if ($doc instanceof \CommandeFournisseur) {
                return $doc->valid($user);
            }
            $this->checkAutomaticBilling($doc);
            return $doc->validate($user);
        });
        return $this->get($kind, $id);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'supplier_order_approve', description: 'Approuver une commande fournisseur validée après accord humain, sans la transmettre. second_level=true uniquement pour un second approbateur distinct si requis.')]
    public function approve(int $id, string $expected_ref, float $expected_total_ttc, bool $second_level = false): array
    {
        Access::check('fournisseur', 'commande', 'approuver');
        if ($second_level) {
            Access::check('fournisseur', 'commande', 'approve2');
        }
        Access::transaction(function () use ($id, $expected_ref, $expected_total_ttc, $second_level): int {
            global $user;
            $doc = $this->load('order', $id, 1);
            if (!$doc instanceof \CommandeFournisseur || $doc->user_approve_id2
                || ($second_level ? (!$this->doubleApproval($doc) || !$doc->user_approve_id || (int) $doc->user_approve_id === (int) $user->id)
                    : $doc->user_approve_id)) {
                throw new ToolCallException('Niveau d’approbation ou approbateur incompatible.');
            }
            $this->confirm($doc, $expected_ref, $expected_total_ttc);
            if (isModEnabled('stock') && getDolGlobalString('STOCK_CALCULATE_ON_SUPPLIER_VALIDATE_ORDER')
                && $doc->hasProductsOrServices(getDolGlobalString('STOCK_SUPPORTS_SERVICES') ? 1 : 2) > 0) {
                throw new ToolCallException('Sélectionner l’entrepôt dans Dolibarr pour approuver cette commande.');
            }
            return $doc->approve($user, 0, (int) $second_level);
        });
        return $this->get('order', $id);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'supplier_order_refuse', description: 'Refuser après accord humain une commande fournisseur validée en attente d’approbation. Confirmer sa référence et son TTC. Le motif facultatif est transmis aux déclencheurs Dolibarr.')]
    public function refuse(int $id, string $expected_ref, float $expected_total_ttc, ?string $reason = null): array
    {
        Access::check('fournisseur', 'commande', 'approuver');
        Access::transaction(function () use ($id, $expected_ref, $expected_total_ttc, $reason): int {
            global $user;
            $order = $this->load('order', $id, 1, forRefusal: true);
            if (!$order instanceof \CommandeFournisseur || (int) $order->status !== \CommandeFournisseur::STATUS_VALIDATED) {
                throw new ToolCallException('Commande fournisseur validée requise.');
            }
            $this->confirm($order, $expected_ref, $expected_total_ttc, forRefusal: true);
            if ($reason !== null && trim($reason) !== '') {
                $order->refuse_note = Access::text($reason, 4000);
            }
            // refuse() renvoie le résultat du déclencheur, parfois zéro, sans mettre à jour l’objet.
            if ($order->refuse($user) < 0 || $order->fetch($id) <= 0 || (int) $order->status !== \CommandeFournisseur::STATUS_REFUSED) {
                throw new ToolCallException('Le refus de la commande n’a pas été confirmé par Dolibarr.');
            }
            return $id;
        });
        return $this->get('order', $id);
    }
}
