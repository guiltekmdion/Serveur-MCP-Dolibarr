<?php

namespace Dolibarr\McpServer\Tools;

use Mcp\Server\Exception\ToolCallException;
use Dolibarr\McpServer\Access;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Capability\Attribute\Schema;

/** Les achats et les frais sont enregistrés en brouillon. Aucun ordre bancaire n'est émis. */
final class FinanceTools
{
    /** @return array{count:int,rows:list<array<string,mixed>>} */
    #[McpTool(name: 'bank_account_list', description: 'Lister les comptes ouverts et leurs soldes comptables à la date du jour, par id ou recherche sur référence et libellé. Ne consulte pas la banque en ligne.')]
    public function accounts(?int $id = null, ?string $query = null, int $limit = 25, int $offset = 0): array
    {
        global $db;
        Access::check('banque', 'lire');
        $sql = 'SELECT a.rowid AS id, a.ref, a.label, a.currency_code, a.courant AS account_type,'
            .' COALESCE((SELECT SUM(b.amount) FROM '.MAIN_DB_PREFIX.'bank b WHERE b.fk_account = a.rowid'
            ." AND b.dateo <= '".$db->idate(dol_now())."'),0) AS balance"
            .' FROM '.MAIN_DB_PREFIX.'bank_account a WHERE a.clos = 0 AND a.entity IN ('.getEntity('bank_account').')';
        if ($id !== null) {
            $sql .= ' AND a.rowid = '.Access::id($id);
        }
        if ($query !== null) {
            $like = Access::like($query);
            $sql .= " AND (a.ref LIKE $like OR a.label LIKE $like)";
        }
        return Access::rows($sql.' ORDER BY a.rowid', $limit, $offset);
    }

    private function period(string $column, ?string $from, ?string $to): string
    {
        $filter = '';
        if ($from !== null) {
            Access::date($from);
            $filter .= " AND $column >= '$from'";
        }
        if ($to !== null) {
            Access::date($to);
            $filter .= " AND $column <= '$to'";
        }
        if ($from !== null && $to !== null && $from > $to) {
            throw new ToolCallException('Période inversée.');
        }
        return $filter;
    }

    private function supplierFilter(?int $supplier_id, ?int $status): string
    {
        $sql = ' AND s.entity IN ('.getEntity('societe').')'.Access::scope('d.fk_soc');
        if ($supplier_id !== null) {
            $sql .= ' AND d.fk_soc = '.Access::id($supplier_id);
        }
        if ($status !== null) {
            $sql .= ' AND d.fk_statut = '.$status;
        }
        return $sql;
    }

    /** @return array{count:int,rows:list<array<string,mixed>>} */
    #[McpTool(name: 'supplier_invoice_list', description: 'Lister les factures fournisseurs par échéance incluse AAAA-MM-JJ, fournisseur et statut. unpaid_only limite aux factures validées non soldées. Les montants indiquent les totaux de la pièce.')]
    public function invoices(?int $supplier_id = null, ?string $due_from = null, ?string $due_to = null, bool $unpaid_only = false, ?int $status = null, int $limit = 25, int $offset = 0): array
    {
        Access::check('fournisseur', 'facture', 'lire');
        Access::check('societe', 'lire');
        $sql = 'SELECT d.rowid AS id, d.ref, d.ref_supplier, d.fk_soc AS supplier_id, s.nom AS supplier, d.datef,'
            .' d.date_lim_reglement AS due_date, d.fk_statut AS status, d.paye AS paid, d.type, d.total_ht, d.total_ttc'
            .' FROM '.MAIN_DB_PREFIX.'facture_fourn d JOIN '.MAIN_DB_PREFIX.'societe s ON s.rowid = d.fk_soc'
            .' WHERE d.entity IN ('.getEntity('supplier_invoice').')'.$this->supplierFilter($supplier_id, $status)
            .$this->period('d.date_lim_reglement', $due_from, $due_to);
        if ($unpaid_only) {
            $sql .= ' AND d.paye = 0 AND d.fk_statut = 1 AND d.total_ttc > 0';
        }
        return Access::rows($sql.' ORDER BY d.date_lim_reglement, d.rowid', $limit, $offset);
    }

    /** @return array{count:int,rows:list<array<string,mixed>>} */
    #[McpTool(name: 'supplier_order_list', description: 'Lister les commandes fournisseurs par fournisseur et statut (0 brouillon, 1 validée, 2 approuvée, 3 commandée, 4 réception partielle, 5 réception complète).')]
    public function orders(?int $supplier_id = null, ?int $status = null, int $limit = 25, int $offset = 0): array
    {
        Access::check('fournisseur', 'commande', 'lire');
        Access::check('societe', 'lire');
        $sql = 'SELECT d.rowid AS id, d.ref, d.ref_supplier, d.fk_soc AS supplier_id, s.nom AS supplier,'
            .' d.date_creation, d.date_commande, d.date_livraison, d.fk_statut AS status, d.total_ht, d.total_ttc'
            .' FROM '.MAIN_DB_PREFIX.'commande_fournisseur d JOIN '.MAIN_DB_PREFIX.'societe s ON s.rowid = d.fk_soc'
            .' WHERE d.entity IN ('.getEntity('supplier_order').')'.$this->supplierFilter($supplier_id, $status);
        return Access::rows($sql.' ORDER BY d.rowid DESC', $limit, $offset);
    }

    private function supplier(int $id): void
    {
        Access::party($id);
        Access::one('SELECT rowid FROM '.MAIN_DB_PREFIX.'societe WHERE rowid = '.$id.' AND fournisseur = 1 AND status = 1');
    }

    private function checkPrice(float $price, float $vat_rate): void
    {
        if (!is_finite($price) || $price <= 0 || !is_finite($vat_rate) || $vat_rate < 0 || $vat_rate > 100) {
            throw new ToolCallException('Prix positif et TVA entre 0 et 100 requis.');
        }
    }

    /** @return array{id:int,draft:bool} */
    #[McpTool(name: 'supplier_invoice_create', description: 'Créer une facture fournisseur brouillon à une ligne libre, montant total HT en devise société, TVA en pourcentage, dates AAAA-MM-JJ. Ne pas regrouper des taux différents.')]
    public function addInvoice(int $supplier_id, string $supplier_ref, string $date, string $due_date, string $description, float $amount_ht, float $vat_rate, bool $service = true): array
    {
        Access::check('fournisseur', 'facture', 'creer');
        $this->supplier($supplier_id);
        if (getDolGlobalString('SUPPLIER_INVOICE_WITH_PREDEFINED_PRICES_ONLY')) {
            throw new ToolCallException('Cette configuration exige les tarifs fournisseurs prédéfinis.');
        }
        $this->checkPrice($amount_ht, $vat_rate);
        $invoiceDate = Access::date($date);
        $due = Access::date($due_date);
        if ($due < $invoiceDate) {
            throw new ToolCallException('Échéance antérieure à la facture.');
        }
        $id = Access::transaction(function () use ($supplier_id, $supplier_ref, $invoiceDate, $due, $description, $amount_ht, $vat_rate, $service): int {
            global $db, $user;
            require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
            require_once DOL_DOCUMENT_ROOT.'/core/lib/price.lib.php';
            $doc = new \FactureFournisseur($db);
            $doc->socid = $supplier_id;
            $doc->ref_supplier = Access::text($supplier_ref, 180);
            $doc->date = $invoiceDate;
            $doc->date_echeance = $due;
            if ($doc->create($user) <= 0 || $doc->fetch_thirdparty() <= 0
                || $doc->addline(Access::text($description, 4000), $amount_ht, $vat_rate, 0, 0, 1, type: (int) $service) <= 0) {
                throw new ToolCallException('Création de la facture fournisseur impossible.');
            }
            return $doc->id;
        });
        return ['id' => $id, 'draft' => true];
    }

    /** @return array{id:int,draft:bool} */
    #[McpTool(name: 'supplier_order_create', description: 'Créer une commande fournisseur brouillon à une ligne sans la transmettre. Prix unitaire HT en devise société et TVA en pourcentage. Produit achetable facultatif, sinon préciser service=true pour une prestation libre. Pour un tarif fournisseur, renseigner également price_id et confirmer le prix brut et la remise.')]
    public function addOrder(int $supplier_id, string $description, float $quantity, float $unit_price_ht, float $vat_rate, ?int $product_id = null, ?int $price_id = null, float $discount_percent = 0, bool $service = false): array
    {
        Access::check('fournisseur', 'commande', 'creer');
        $this->supplier($supplier_id);
        $this->checkPrice($unit_price_ht, $vat_rate);
        if (!is_finite($quantity) || $quantity <= 0 || !is_finite($discount_percent) || $discount_percent < 0 || $discount_percent >= 100
            || ($price_id !== null && $product_id === null)
            || ($price_id === null && getDolGlobalString('SUPPLIER_ORDER_WITH_PREDEFINED_PRICES_ONLY'))) {
            throw new ToolCallException('Quantité positive requise et tarifs libres nécessaires.');
        }
        $type = (int) $service;
        if ($product_id !== null) {
            $item = Access::one('SELECT fk_product_type FROM '.MAIN_DB_PREFIX.'product WHERE rowid = '.Access::id($product_id)
                .' AND tobuy = 1 AND entity IN ('.getEntity('product').')');
            $type = in_array($item['fk_product_type'], [1, '1'], true) ? 1 : 0;
            Access::check($type === 1 ? 'service' : 'produit', 'lire');
        }
        $id = Access::transaction(function () use ($supplier_id, $description, $quantity, $unit_price_ht, $vat_rate, $product_id, $type, $price_id, $discount_percent): int {
            global $db, $user;
            require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.commande.class.php';
            require_once DOL_DOCUMENT_ROOT.'/core/lib/price.lib.php';
            $ref = '';
            if ($product_id !== null && $price_id !== null) {
                $ref = SupplierCatalogTools::linePrice($supplier_id, $product_id, $price_id, $quantity, $unit_price_ht, $vat_rate, $discount_percent)['ref'];
            }
            $doc = new \CommandeFournisseur($db);
            $doc->socid = $supplier_id;
            if ($doc->create($user) <= 0 || $doc->fetch_thirdparty() <= 0
                || $doc->addline(Access::text($description, 4000), $unit_price_ht, $quantity, $vat_rate, fk_product: $product_id ?? 0,
                    fk_prod_fourn_price: $price_id ?? 0, ref_supplier: $ref, remise_percent: $discount_percent, type: $type) <= 0) {
                throw new ToolCallException('Création de la commande fournisseur impossible.');
            }
            return $doc->id;
        });
        return ['id' => $id, 'draft' => true];
    }

    /** @return array{count:int,rows:list<array<string,mixed>>} */
    #[McpTool(name: 'expense_type_list', description: 'Lister les catégories de dépenses actives pour créer une note de frais.')]
    public function expenseTypes(int $limit = 25, int $offset = 0): array
    {
        Access::check('expensereport', 'lire');
        return Access::rows('SELECT id, code, label FROM '.MAIN_DB_PREFIX.'c_type_fees WHERE active = 1 ORDER BY id', $limit, $offset);
    }

    /** @return array{count:int,rows:list<array<string,mixed>>} */
    #[McpTool(name: 'expense_report_list', description: 'Lister uniquement mes notes de frais par date de début AAAA-MM-JJ ou id. Statut 0 brouillon, 2 en attente, 4 annulée, 5 approuvée, 6 payée, 99 refusée.')]
    public function expenses(?string $from = null, ?string $to = null, ?int $id = null, int $limit = 25, int $offset = 0): array
    {
        global $user;
        Access::check('expensereport', 'lire');
        $sql = 'SELECT rowid AS id, ref, date_debut, date_fin, fk_statut AS status, total_ttc, paid'
            .' FROM '.MAIN_DB_PREFIX.'expensereport WHERE entity IN ('.getEntity('expensereport').')'
            .' AND fk_user_author = '.Access::id((int) $user->id).$this->period('date_debut', $from, $to);
        if ($id !== null) {
            $sql .= ' AND rowid = '.Access::id($id);
        }
        return Access::rows($sql.' ORDER BY rowid DESC', $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'expense_report_get', description: 'Lire une de mes notes de frais et ses lignes. La pagination ne porte que sur les lignes.')]
    public function expense(int $id, int $limit = 25, int $offset = 0): array
    {
        $summary = $this->expenses(id: $id)['rows'][0] ?? throw new ToolCallException('Note introuvable ou accès refusé.');
        $summary['lines'] = Access::rows('SELECT rowid AS id, date, fk_c_type_fees AS type_id, comments, qty,'
            .' value_unit AS unit_price_ttc, tva_tx AS vat_rate, total_ht, total_ttc'
            .' FROM '.MAIN_DB_PREFIX.'expensereport_det WHERE fk_expensereport = '.Access::id($id).' ORDER BY rowid', $limit, $offset);
        return $summary;
    }

    private function expenseLine(\ExpenseReport $report, int $day, int $typeId, string $description, float $amount, float $vatRate): int
    {
        global $db, $mysoc;
        require_once DOL_DOCUMENT_ROOT.'/core/lib/price.lib.php';
        $this->checkPrice($amount, $vatRate);
        if (getDolGlobalString('EXPENSEREPORT_FILE_IS_REQUIRED')
            || (isModEnabled('project') && getDolGlobalString('EXPENSEREPORT_PROJECT_IS_REQUIRED'))) {
            throw new ToolCallException('Justificatif ou projet obligatoire, saisir la dépense dans Dolibarr.');
        }
        if (!getLocalTaxesFromRate((string) $vatRate, 0, new \Societe($db), $mysoc)) {
            throw new ToolCallException('TVA non configurée pour le pays de la société.');
        }
        $category = Access::one('SELECT type FROM '.MAIN_DB_PREFIX.'c_type_fees WHERE active = 1 AND id = '.Access::id($typeId));
        $type = in_array($category['type'], [1, '1'], true) ? 1 : 0;
        $lineId = $report->addline(1, $amount, $typeId, (string) $vatRate, (string) $day, Access::text($description, 1000), type: $type);
        if ($lineId <= 0) {
            throw new ToolCallException('Ajout de la dépense impossible.');
        }
        return $lineId;
    }

    /** @return array{id:int,draft:bool} */
    #[McpTool(name: 'expense_report_create', description: 'Créer ma note de frais brouillon avec une première dépense TTC au jour de début, en option une date de fin incluse end_date. Dates AAAA-MM-JJ, type_id issu de expense_type_list, TVA en pourcentage.')]
    public function addExpense(string $date, int $type_id, string $description, float $amount_ttc, float $vat_rate, ?string $end_date = null): array
    {
        Access::check('expensereport', 'creer');
        $day = Access::date($date);
        $end = $end_date === null ? $day : Access::date($end_date);
        if ($end < $day) {
            throw new ToolCallException('Date de fin antérieure à la première dépense.');
        }
        $id = Access::transaction(function () use ($day, $end, $type_id, $description, $amount_ttc, $vat_rate): int {
            global $db, $user;
            require_once DOL_DOCUMENT_ROOT.'/expensereport/class/expensereport.class.php';
            require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php';
            $report = new \ExpenseReport($db);
            $report->fk_user_author = $user->id;
            $report->date_debut = $day;
            $report->date_fin = $end;
            if (!getDolGlobalString('EXPENSEREPORT_ALLOW_OVERLAPPING_PERIODS')
                && $report->periodExists($user, dol_get_first_hour($day), $end) != 0) {
                throw new ToolCallException('Période indisponible. Consulter vos notes existantes.');
            }
            if ($report->create($user) <= 0) {
                throw new ToolCallException('Création de la note de frais impossible.');
            }
            $this->expenseLine($report, $day, $type_id, $description, $amount_ttc, $vat_rate);
            return $report->id;
        });
        return ['id' => $id, 'draft' => true];
    }

    /** @return array{id:int,line_id:int} */
    #[McpTool(name: 'expense_report_add_line', description: 'Ajouter une dépense TTC à ma note de frais brouillon. Date AAAA-MM-JJ dans la période de la note, type_id issu de expense_type_list et TVA en pourcentage.')]
    public function addExpenseLine(int $id, string $date, int $type_id, string $description, float $amount_ttc, float $vat_rate): array
    {
        Access::check('expensereport', 'lire');
        Access::check('expensereport', 'creer');
        $day = Access::date($date);
        $lineId = Access::transaction(function () use ($id, $date, $day, $type_id, $description, $amount_ttc, $vat_rate): int {
            global $db, $user, $conf;
            require_once DOL_DOCUMENT_ROOT.'/expensereport/class/expensereport.class.php';
            $sql = 'SELECT rowid FROM '.MAIN_DB_PREFIX.'expensereport WHERE rowid = '.Access::id($id)
                .' AND entity = '.((int) $conf->entity).' AND fk_user_author = '.Access::id((int) $user->id)
                .' AND fk_statut = '.\ExpenseReport::STATUS_DRAFT.' AND paid = 0'
                ." AND '".$db->escape($date)."' BETWEEN date_debut AND date_fin FOR UPDATE";
            $locked = $db->query($sql);
            if (!$locked || $locked === true || !$db->fetch_object($locked)) {
                throw new ToolCallException('Brouillon personnel indisponible ou dépense hors période.');
            }
            $db->free($locked);
            $report = new \ExpenseReport($db);
            if ($report->fetch($id) <= 0) {
                throw new ToolCallException('Note de frais indisponible.');
            }
            return $this->expenseLine($report, $day, $type_id, $description, $amount_ttc, $vat_rate);
        });
        return ['id' => $id, 'line_id' => $lineId];
    }

    /**
     * Le compte et la facture sont déjà verrouillés. La référence doit être unique sur
     * le compte (y compris les écritures manuelles) et pour les paiements de la facture.
     */
    private function checkTransferReference(int $invoiceId, int $accountId, string $reference): void
    {
        global $db;
        $value = "LOWER('".$db->escape($reference)."')";
        $bank = 'SELECT rowid FROM '.MAIN_DB_PREFIX.'bank WHERE fk_account = '.$accountId
            .' AND LOWER(TRIM(num_chq)) = '.$value;
        $payments = 'SELECT p.rowid FROM '.MAIN_DB_PREFIX.'paiement_facture pf'
            .' JOIN '.MAIN_DB_PREFIX.'paiement p ON p.rowid = pf.fk_paiement'
            .' WHERE pf.fk_facture = '.$invoiceId.' AND LOWER(TRIM(p.num_paiement)) = '.$value;
        if (Access::rows($bank, 1)['count'] || Access::rows($payments, 1)['count']) {
            throw new ToolCallException('Référence bancaire déjà utilisée. Vérifier les règlements avant toute nouvelle saisie.');
        }
    }

    /**
     * @param float|null $amount Montant reçu. En son absence, régler tout le solde confirmé.
     * @return array{invoice_id:int,payment_id:int,amount:float,remaining_balance:float,paid:bool}
     */
    #[McpTool(name: 'invoice_record_transfer', description: 'Enregistrer un virement partiel ou total déjà reçu sur une facture client standard validée, en devise société. Confirmer avec l’utilisateur la facture, le solde avant règlement (expected_balance), le montant (amount, solde entier si omis), le compte, la date AAAA-MM-JJ et la référence bancaire unique avant confirm=true. Aucun virement émis.')]
    public function transfer(int $invoice_id, string $expected_ref, float $expected_balance, int $account_id, string $date, string $bank_reference, bool $confirm = false, #[Schema(type: 'number')] ?float $amount = null): array
    {
        Access::check('facture', 'lire');
        Access::check('facture', 'paiement');
        Access::check('banque', 'lire');
        Access::check('banque', 'modifier');
        $day = Access::date($date);
        if (!$confirm || !is_finite($expected_balance) || $expected_balance <= 0 || $date > date('Y-m-d')) {
            throw new ToolCallException('Confirmer un solde positif déjà reçu.');
        }
        $amount ??= $expected_balance;
        if (!is_finite($amount) || $amount <= 0 || $amount > $expected_balance
            || (float) price2num($amount, 'MT') !== $amount || (float) price2num($expected_balance, 'MT') !== $expected_balance) {
            throw new ToolCallException('Vérifier le montant reçu, sa précision et le solde avant règlement.');
        }
        $bank_reference = Access::text($bank_reference, 50);
        if ($bank_reference === '0' || preg_match('/[\x00-\x1f\x7f]/', $bank_reference)) {
            throw new ToolCallException('Référence bancaire invalide.');
        }
        $remaining = (float) price2num($expected_balance - $amount, 'MT');
        $paid = $remaining === 0.0;
        $paymentId = Access::transaction(function () use (
            $invoice_id, $expected_ref, $expected_balance, $account_id, $day, $bank_reference, $amount, $remaining, $paid
        ): int {
            global $db, $user, $conf;
            require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
            require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
            require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
            // Première lecture de la transaction. Deux saisies MCP sur le même compte
            // ou la même facture doivent relire l'état après le premier enregistrement.
            $sql = 'SELECT f.rowid FROM '.MAIN_DB_PREFIX.'facture f JOIN '.MAIN_DB_PREFIX.'bank_account a'
                .' ON a.entity = f.entity AND a.rowid = '.Access::id($account_id)
                .' WHERE f.rowid = '.Access::id($invoice_id).' AND f.entity = '.((int) $conf->entity)
                ." AND a.clos = 0 AND a.courant = 1 AND a.currency_code = '".$db->escape(getDolCurrency())."'"
                .Access::scope('f.fk_soc').' FOR UPDATE';
            $locked = $db->query($sql);
            if (!$locked || $locked === true || !$db->fetch_object($locked)) {
                throw new ToolCallException('Facture ou compte courant inaccessible.');
            }
            $db->free($locked);
            $invoice = new \Facture($db);
            if ($invoice->fetch($invoice_id) <= 0 || (int) $invoice->status !== \Facture::STATUS_VALIDATED
                || (int) $invoice->type !== \Facture::TYPE_STANDARD || $invoice->ref !== $expected_ref
                || (!empty($invoice->multicurrency_code) && $invoice->multicurrency_code !== getDolCurrency())) {
                throw new ToolCallException('Vérifier la facture, son statut et sa devise.');
            }
            Access::party((int) $invoice->socid);
            $balance = (float) $invoice->getRemainToPay();
            if ($balance <= 0 || $balance !== $expected_balance || !empty($invoice->error)) {
                throw new ToolCallException('Le solde actuel diffère du montant confirmé.');
            }
            $this->checkTransferReference($invoice_id, $account_id, $bank_reference);
            $mode = Access::one('SELECT id FROM '.MAIN_DB_PREFIX."c_paiement WHERE code = 'VIR' AND active = 1"
                .' AND type IN (0, 2) AND entity IN ('.getEntity('c_paiement').')');
            if (!is_numeric($mode['id'])) {
                throw new ToolCallException('Mode virement indisponible.');
            }
            $payment = new \Paiement($db);
            $payment->datepaye = $day;
            $payment->amounts = [$invoice_id => $amount];
            $payment->multicurrency_code = [$invoice_id => getDolCurrency()];
            $payment->multicurrency_tx = [$invoice_id => 1.0];
            $payment->paiementid = (int) $mode['id'];
            $payment->paiementcode = 'VIR';
            $payment->num_payment = $bank_reference;
            $id = $payment->create($user, (int) $paid);
            if ($id <= 0 || $payment->addPaymentToBank($user, 'payment', '(CustomerInvoicePayment)', $account_id, '', '') <= 0) {
                throw new ToolCallException('Échec de l’enregistrement du règlement.');
            }
            // Le solde est recalculé par Dolibarr, avoirs et acomptes inclus.
            $status = $paid ? \Facture::STATUS_CLOSED : \Facture::STATUS_VALIDATED;
            Access::one('SELECT f.rowid FROM '.MAIN_DB_PREFIX.'facture f'
                .' JOIN '.MAIN_DB_PREFIX.'paiement_facture pf ON pf.fk_facture = f.rowid'
                .' JOIN '.MAIN_DB_PREFIX.'paiement p ON p.rowid = pf.fk_paiement'
                .' JOIN '.MAIN_DB_PREFIX.'bank b ON b.rowid = p.fk_bank'
                .' WHERE f.rowid = '.$invoice_id.' AND p.rowid = '.$id.' AND b.fk_account = '.$account_id
                .' AND f.fk_statut = '.$status.' AND f.paye = '.((int) $paid));
            if ((float) $invoice->getRemainToPay() !== $remaining || !empty($invoice->error)) {
                throw new ToolCallException('Solde après règlement incohérent, enregistrement annulé.');
            }
            return $id;
        });
        return [
            'invoice_id' => $invoice_id, 'payment_id' => $paymentId, 'amount' => $amount,
            'remaining_balance' => $remaining, 'paid' => $paid,
        ];
    }
}
