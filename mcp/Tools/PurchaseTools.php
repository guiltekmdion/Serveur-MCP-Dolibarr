<?php

namespace Dolibarr\McpServer\Tools;

use Dolibarr\McpServer\Access;
use Dolibarr\McpServer\Limits;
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
                'discount_percent' => (float) $line->remise_percent, 'vat_rate' => (float) $line->tva_tx, 'total_ht' => (float) $line->total_ht];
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
    #[McpTool(name: 'supplier_add_line', description: 'Ajouter une ligne à un brouillon fournisseur order ou invoice. Pour un article du catalogue, préciser product_id et price_id de supplier_price_list et confirmer prix HT brut, remise et TVA. Sinon, ligne libre.')]
    public function addLine(string $kind, int $id, string $description, float $quantity, float $unit_price_ht, float $vat_rate, bool $service = true, ?int $product_id = null, ?int $price_id = null, float $discount_percent = 0): array
    {
        Access::check('fournisseur', $kind === 'order' ? 'commande' : 'facture', 'creer');
        if (!is_finite($quantity) || $quantity <= 0 || !is_finite($unit_price_ht) || $unit_price_ht <= 0
            || !is_finite($vat_rate) || $vat_rate < 0 || $vat_rate > 100
            || !is_finite($discount_percent) || $discount_percent < 0 || $discount_percent >= 100
            || ($product_id === null) !== ($price_id === null)
            || ($price_id === null && getDolGlobalString($kind === 'order' ? 'SUPPLIER_ORDER_WITH_PREDEFINED_PRICES_ONLY' : 'SUPPLIER_INVOICE_WITH_PREDEFINED_PRICES_ONLY'))) {
            throw new ToolCallException('Vérifier quantité, prix libre autorisé et TVA.');
        }
        $desc = Access::text($description, 4000);
        $line = Access::transaction(function () use ($kind, $id, $desc, $quantity, $unit_price_ht, $vat_rate, $service, $product_id, $price_id, $discount_percent): int {
            $doc = $this->load($kind, $id, 0);
            $item = $product_id !== null && $price_id !== null
                ? SupplierCatalogTools::linePrice((int) $doc->socid, $product_id, $price_id, $quantity, $unit_price_ht, $vat_rate, $discount_percent)
                : ['type' => (int) $service, 'ref' => ''];
            return $doc instanceof \CommandeFournisseur
                ? $doc->addline($desc, $unit_price_ht, $quantity, $vat_rate, fk_product: $product_id ?? 0,
                    fk_prod_fourn_price: $price_id ?? 0, ref_supplier: $item['ref'], remise_percent: $discount_percent, type: (int) ($item['type'] === 1))
                : $doc->addline($desc, $unit_price_ht, $vat_rate, 0, 0, $quantity, fk_product: $product_id ?? 0,
                    remise_percent: $discount_percent, type: (int) ($item['type'] === 1), ref_supplier: $item['ref']);
        });
        return ['id' => $id, 'line_id' => $line];
    }

    private function confirm(\CommandeFournisseur|\FactureFournisseur $doc, string $ref, float $total, bool $forRefusal = false): void
    {
        if ((!$forRefusal && (!$doc->lines || $total <= 0)) || $doc->ref !== $ref || !is_finite($total) || abs($doc->total_ttc - $total) > 0.000001) {
            throw new ToolCallException('Relire la pièce et confirmer la référence et le montant TTC exacts.');
        }
        if (!$forRefusal) {
            Limits::document($doc->total_ttc, $doc->multicurrency_code ?? null);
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

    /** @return array{count:int,rows:list<array<string,mixed>>} */
    #[McpTool(name: 'supplier_order_methods', description: 'Lister les moyens de passation de commande fournisseur actifs, avec leur identifiant.')]
    public function methods(): array
    {
        Access::check('fournisseur', 'commande', 'lire');
        return Access::rows('SELECT rowid AS id, code, libelle AS label FROM '.MAIN_DB_PREFIX.'c_input_method WHERE active = 1 ORDER BY rowid', 100);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'supplier_order_place', description: 'Après accord, enregistrer une commande approuvée comme passée à la date AAAA-MM-JJ. Utiliser supplier_order_methods. Aucun e-mail demandé. Des automatisations Dolibarr peuvent se déclencher.')]
    public function place(int $id, string $expected_ref, float $expected_total_ttc, string $date, int $method_id): array
    {
        Access::check('fournisseur', 'commande', 'commander');
        $day = Access::date($date);
        if ($date > date('Y-m-d')) {
            throw new ToolCallException('Date de commande future.');
        }
        Access::transaction(function () use ($id, $expected_ref, $expected_total_ttc, $day, $method_id): int {
            global $user;
            $doc = $this->load('order', $id, 2);
            if (!$doc instanceof \CommandeFournisseur) {
                throw new ToolCallException('Commande approuvée requise.');
            }
            $this->confirm($doc, $expected_ref, $expected_total_ttc);
            Access::one('SELECT rowid FROM '.MAIN_DB_PREFIX.'c_input_method WHERE active = 1 AND rowid = '.Access::id($method_id));
            return $doc->commande($user, $day, $method_id);
        });
        return $this->get('order', $id);
    }

    /** @return array{count:int,rows:list<array<string,mixed>>} */
    #[McpTool(name: 'supplier_invoice_payments', description: 'Lire les règlements imputés à une facture fournisseur, avec dates, montants et références.')]
    public function payments(int $invoice_id, int $limit = 25, int $offset = 0): array
    {
        global $conf;
        Access::check('banque', 'lire');
        $this->load('invoice', $invoice_id);
        return Access::rows('SELECT p.rowid AS payment_id, p.ref, p.num_paiement AS bank_reference, p.datep AS paid_at,'
            .' p.fk_paiement AS mode_id, pf.amount FROM '.MAIN_DB_PREFIX.'paiementfourn p JOIN '.MAIN_DB_PREFIX
            .'paiementfourn_facturefourn pf ON pf.fk_paiementfourn = p.rowid WHERE p.entity = '.(int) $conf->entity
            .' AND pf.fk_facturefourn = '.$invoice_id.' ORDER BY p.datep DESC, p.rowid DESC', $limit, $offset);
    }

    /** @return array{invoice_id:int,payment_id:int,remaining_balance:float} */
    #[McpTool(name: 'supplier_invoice_record_transfer', description: 'Enregistrer un virement déjà payé sur une facture fournisseur standard, même partiellement. Aucun ordre bancaire envoyé. Confirmer référence, solde, compte, montant, date et référence bancaire unique puis confirm=true.')]
    public function transfer(int $invoice_id, string $expected_ref, float $expected_balance, int $account_id, string $date, string $bank_reference, float $amount, bool $confirm = false): array
    {
        Access::check('fournisseur', 'facture', 'creer');
        Access::check('banque', 'lire');
        Access::check('banque', 'modifier');
        $day = Access::date($date);
        $reference = Access::text($bank_reference, 50);
        if (!$confirm || $date > date('Y-m-d') || $reference === '0' || preg_match('/[\x00-\x1f\x7f]/', $reference)
            || !is_finite($amount) || $amount <= 0 || $amount > $expected_balance || (float) price2num($amount, 'MT') !== $amount
            || !is_finite($expected_balance) || (float) price2num($expected_balance, 'MT') !== $expected_balance) {
            throw new ToolCallException('Confirmer le règlement effectué, son montant exact et la référence bancaire.');
        }
        $remaining = (float) price2num($expected_balance - $amount, 'MT');
        $paymentId = Access::transaction(function () use ($invoice_id, $account_id, $expected_ref, $expected_balance, $reference, $day, $amount, $remaining): int {
            global $db, $conf, $user;
            require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
            require_once DOL_DOCUMENT_ROOT.'/fourn/class/paiementfourn.class.php';
            $sql = 'SELECT f.rowid FROM '.MAIN_DB_PREFIX.'facture_fourn f JOIN '.MAIN_DB_PREFIX.'bank_account a ON a.entity = f.entity'
                .' WHERE f.rowid = '.Access::id($invoice_id).' AND f.entity = '.(int) $conf->entity.' AND f.paye = 0'
                .' AND a.rowid = '.Access::id($account_id)." AND a.clos = 0 AND a.courant = 1 AND a.currency_code = '".$db->escape(getDolCurrency())."'"
                .Access::scope('f.fk_soc');
            if (!Access::rows($sql, 1, 0, true)['count']) {
                throw new ToolCallException('Compte ou facture inaccessible.');
            }
            $invoice = $this->load('invoice', $invoice_id, 1);
            if (!$invoice instanceof \FactureFournisseur || $invoice->ref !== $expected_ref
                || (float) $invoice->getRemainToPay() !== $expected_balance || !empty($invoice->error)) {
                throw new ToolCallException('Relire la facture et son solde.');
            }
            $value = "LOWER('".$db->escape($reference)."')";
            $bank = 'SELECT rowid FROM '.MAIN_DB_PREFIX.'bank WHERE fk_account = '.$account_id.' AND LOWER(TRIM(num_chq)) = '.$value;
            $previous = 'SELECT p.rowid FROM '.MAIN_DB_PREFIX.'paiementfourn p JOIN '.MAIN_DB_PREFIX
                .'paiementfourn_facturefourn pf ON pf.fk_paiementfourn = p.rowid WHERE pf.fk_facturefourn = '.$invoice_id
                .' AND LOWER(TRIM(p.num_paiement)) = '.$value;
            if (Access::rows($bank, 1)['count'] || Access::rows($previous, 1)['count']) {
                throw new ToolCallException('Référence bancaire déjà utilisée.');
            }
            $mode = Access::one('SELECT id FROM '.MAIN_DB_PREFIX."c_paiement WHERE code = 'VIR' AND active = 1"
                .' AND type IN (1, 2) AND entity IN ('.getEntity('c_paiement').')');
            if (!is_numeric($mode['id'])) {
                throw new ToolCallException('Mode virement indisponible.');
            }
            Limits::payment($amount);
            $payment = new \PaiementFourn($db);
            $payment->datepaye = $day;
            $payment->amounts = [$invoice_id => $amount];
            $payment->multicurrency_code = [$invoice_id => getDolCurrency()];
            $payment->multicurrency_tx = [$invoice_id => 1.0];
            $payment->fk_account = $account_id;
            $payment->paiementid = (int) $mode['id'];
            $payment->paiementcode = 'VIR';
            $payment->num_payment = $reference;
            $paid = (int) ($remaining === 0.0);
            $id = $payment->create($user, $paid);
            if ($id <= 0 || $payment->addPaymentToBank($user, 'payment_supplier', '(SupplierInvoicePayment)', $account_id, '', '') <= 0
                || (float) $invoice->getRemainToPay() !== $remaining || !empty($invoice->error)) {
                throw new ToolCallException('Paiement non enregistré ou solde incohérent.');
            }
            Access::one('SELECT p.rowid FROM '.MAIN_DB_PREFIX.'paiementfourn p JOIN '.MAIN_DB_PREFIX.'bank b ON b.rowid = p.fk_bank'
                .' WHERE p.rowid = '.$id.' AND b.fk_account = '.$account_id.' AND b.amount = -'.$amount);
            Access::one('SELECT rowid FROM '.MAIN_DB_PREFIX.'facture_fourn WHERE rowid = '.$invoice_id.' AND paye = '.$paid.' AND fk_statut = '.(1 + $paid));
            return $id;
        });
        return ['invoice_id' => $invoice_id, 'payment_id' => $paymentId, 'remaining_balance' => $remaining];
    }
}
