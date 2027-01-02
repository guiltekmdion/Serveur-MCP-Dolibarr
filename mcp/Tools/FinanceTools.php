<?php

namespace Dolibarr\McpServer\Tools;

use Mcp\Server\Exception\ToolCallException;
use Dolibarr\McpServer\Access;
use Dolibarr\McpServer\Limits;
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
    #[McpTool(name: 'expense_report_list', description: 'Lister mes notes de frais (ou celles à approuver avec to_approve=true) par date de début AAAA-MM-JJ ou id. Statut 0 brouillon, 2 en attente, 4 annulée, 5 approuvée, 6 payée, 99 refusée.')]
    public function expenses(?string $from = null, ?string $to = null, ?int $id = null, int $limit = 25, int $offset = 0, bool $to_approve = false): array
    {
        $sql = 'SELECT rowid AS id, ref, date_debut, date_fin, fk_statut AS status, total_ttc, paid, fk_user_author AS user_id, fk_user_validator AS approver_id'
            .' FROM '.MAIN_DB_PREFIX.'expensereport WHERE entity IN ('.getEntity('expensereport').')'
            .PeopleTools::scope(false, $to_approve).$this->period('date_debut', $from, $to);
        if ($id !== null) {
            $sql .= ' AND rowid = '.Access::id($id);
        }
        return Access::rows($sql.' ORDER BY rowid DESC', $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'expense_report_get', description: 'Lire une de mes notes de frais et ses lignes. to_approve=true pour une note en attente de ma décision. La pagination ne porte que sur les lignes.')]
    public function expense(int $id, int $limit = 25, int $offset = 0, bool $to_approve = false): array
    {
        $summary = $this->expenses(id: $id, to_approve: $to_approve)['rows'][0] ?? throw new ToolCallException('Note introuvable ou accès refusé.');
        $summary['lines'] = Access::rows('SELECT rowid AS id, date, fk_c_type_fees AS type_id, comments, qty,'
            .' value_unit AS unit_price_ttc, tva_tx AS vat_rate, total_ht, total_ttc'
            .' FROM '.MAIN_DB_PREFIX.'expensereport_det WHERE fk_expensereport = '.Access::id($id).' ORDER BY rowid', $limit, $offset);
        return $summary;
    }

    private function expenseLine(\ExpenseReport $report, int $day, int $typeId, string $description, float $amount, float $vatRate, ?int $existing = null): int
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
        if ($existing !== null) {
            $line = ' FROM '.MAIN_DB_PREFIX.'expensereport_det WHERE rowid = '.Access::id($existing)
                .' AND fk_expensereport = '.(int) $report->id.' AND qty = 1 AND COALESCE(fk_projet,0) = 0'
                .' AND COALESCE(fk_ecm_files,0) = 0 AND COALESCE(fk_c_exp_tax_cat,0) = 0 AND COALESCE(fk_facture,0) = 0'
                .' AND COALESCE(remise_percent,0) = 0 AND COALESCE(special_code,0) = 0 AND COALESCE(info_bits,0) = 0'
                ." AND COALESCE(multicurrency_code,'') IN ('','".$db->escape(getDolCurrency())."')";
            $description = Access::text($description, 1000);
            if (!Access::rows('SELECT rowid'.$line, 1, forUpdate: true)['count']
                || $report->updateline($existing, $typeId, 0, (string) $vatRate, $description, 1, $amount, $day, (int) $report->id) <= 0) {
                throw new ToolCallException('Correction limitée aux dépenses simples sans pièce jointe ni projet.');
            }
            $saved = Access::one('SELECT comments, date, value_unit, tva_tx, fk_c_type_fees'.$line);
            if ($saved['comments'] !== $description || $saved['date'] !== dol_print_date($day, '%Y-%m-%d')
                || $saved['value_unit'] != $amount || $saved['tva_tx'] != $vatRate || $saved['fk_c_type_fees'] != $typeId) {
                throw new ToolCallException('Correction non confirmée.');
            }
            return $existing;
        }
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
        return $this->saveExpenseLine($id, $date, $type_id, $description, $amount_ttc, $vat_rate);
    }

    /** @return array{id:int,line_id:int} */
    #[McpTool(name: 'expense_report_update_line', description: 'Corriger une dépense simple dans mon brouillon de note de frais. Relire le TTC de la note et transmettre la ligne complète. Justificatifs, projets et barèmes kilométriques à gérer dans Dolibarr.')]
    public function updateExpenseLine(int $id, int $line_id, float $expected_total_ttc, string $date, int $type_id, string $description, float $amount_ttc, float $vat_rate): array
    {
        return $this->saveExpenseLine($id, $date, $type_id, $description, $amount_ttc, $vat_rate, $line_id, $expected_total_ttc);
    }

    /** @return array{id:int,line_id:int} */
    private function saveExpenseLine(int $id, string $date, int $type_id, string $description, float $amount_ttc, float $vat_rate, ?int $line_id = null, ?float $total = null): array
    {
        Access::check('expensereport', 'lire');
        Access::check('expensereport', 'creer');
        $day = Access::date($date);
        $lineId = Access::transaction(function () use ($id, $date, $day, $type_id, $description, $amount_ttc, $vat_rate, $line_id, $total): int {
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
            if ($report->fetch($id) <= 0 || ($line_id !== null && (float) $report->total_ttc !== $total)) {
                throw new ToolCallException('Note de frais indisponible ou TTC modifié.');
            }
            return $this->expenseLine($report, $day, $type_id, $description, $amount_ttc, $vat_rate, $line_id);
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
    #[McpTool(name: 'invoice_record_transfer', description: 'Enregistrer un paiement par virement partiel ou total déjà reçu sur une facture client standard validée, en devise société. Confirmer avec l’utilisateur la facture, le solde avant règlement (expected_balance), le montant (amount, solde entier si omis), le compte, la date AAAA-MM-JJ et la référence bancaire unique avant confirm=true. Aucun virement émis.')]
    public function transfer(int $invoice_id, string $expected_ref, float $expected_balance, int $account_id, string $date, string $bank_reference, bool $confirm = false, #[Schema(type: 'number')] ?float $amount = null): array
    {
        $amount ??= $expected_balance;
        $payment = $this->record([compact('invoice_id', 'expected_ref', 'expected_balance', 'amount')],
            $account_id, $date, $bank_reference, $amount, 'VIR', $confirm);
        return $payment['allocations'][0] + ['payment_id' => $payment['payment_id']];
    }

    private function outstanding(int $id, string $ref, float $balance): \Facture
    {
        global $db;
        require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
        $invoice = new \Facture($db);
        if ($invoice->fetch($id) <= 0 || (int) $invoice->status !== \Facture::STATUS_VALIDATED
            || (int) $invoice->type !== \Facture::TYPE_STANDARD || $invoice->ref !== $ref
            || (!empty($invoice->multicurrency_code) && $invoice->multicurrency_code !== getDolCurrency())) {
            throw new ToolCallException('Vérifier la facture, son statut et sa devise.');
        }
        Access::party((int) $invoice->socid);
        if ($balance <= 0 || (float) $invoice->getRemainToPay() !== $balance || !empty($invoice->error)) {
            throw new ToolCallException('Le solde actuel diffère du montant confirmé.');
        }
        return $invoice;
    }

    private function positiveMoney(mixed $value): float
    {
        if ((!is_int($value) && !is_float($value)) || !is_finite($value) || $value <= 0
            || (float) price2num($value, 'MT') !== (float) $value) {
            throw new ToolCallException('Montant positif requis dans la précision monétaire de Dolibarr.');
        }
        return (float) $value;
    }

    /** Projection déclarative. Le solde réel est relu à l’écriture. */
    public function projectedBalance(float $balance, float $amount): float
    {
        if ($this->positiveMoney($amount) > $this->positiveMoney($balance)) {
            throw new ToolCallException('Montant supérieur au solde confirmé.');
        }
        return (float) price2num($balance - $amount, 'MT');
    }

    /**
     * Calcul commun à la prévisualisation et au paiement, à partir des soldes déclarés.
     * Seule l’écriture vérifie les valeurs réelles sous verrou.
     * @param array<mixed> $allocations
     * @return array{array<int,array{string,float}>,array<int,float>,list<array{invoice_id:int,amount:float,remaining_balance:float,paid:bool}>}
     */
    public function paymentPlan(array $allocations, float $expected_total, string $mode): array
    {
        if (!in_array($mode, ['VIR', 'CB'], true) || !$allocations || !array_is_list($allocations) || count($allocations) > 20) {
            throw new ToolCallException('Confirmer le mode et les montants reçus sur 1 à 20 factures.');
        }
        $targets = $amounts = $result = [];
        foreach ($allocations as $row) {
            if (!is_array($row) || count($row) !== 4 || !is_int($row['invoice_id'] ?? null) || !is_string($row['expected_ref'] ?? null)) {
                throw new ToolCallException('Ventilation incomplète ou champ inconnu.');
            }
            $id = Access::id($row['invoice_id']);
            $balance = $this->positiveMoney($row['expected_balance'] ?? null);
            $amount = $this->positiveMoney($row['amount'] ?? null);
            if ($amount > $balance || isset($amounts[$id])) {
                throw new ToolCallException('Facture en double ou montant supérieur au solde.');
            }
            $targets[$id] = [$row['expected_ref'], $balance];
            $amounts[$id] = $amount;
            $result[] = ['invoice_id' => $id, 'amount' => $amount, 'remaining_balance' => (float) price2num($balance - $amount, 'MT'), 'paid' => $balance === $amount];
        }
        if ($this->positiveMoney($expected_total) !== (float) price2num(array_sum($amounts), 'MT')) {
            throw new ToolCallException('Le total confirmé ne correspond pas à la ventilation.');
        }
        return [$targets, $amounts, $result];
    }

    /**
     * @param array<mixed> $allocations
     * @return array{payment_id:int,allocations:list<array{invoice_id:int,amount:float,remaining_balance:float,paid:bool}>}
     */
    #[McpTool(name: 'invoice_record_payment', description: 'Enregistrer et ventiler un seul règlement reçu (VIR ou CB) sur 1 à 20 factures standard du même client, en devise société. Faire confirmer chaque solde, part, total, compte, date et référence bancaire unique. Aucun ordre bancaire.')]
    public function record(
        #[Schema(type: 'array', minItems: 1, maxItems: 20, items: [
            'type' => 'object', 'additionalProperties' => false,
            'required' => ['invoice_id', 'expected_ref', 'expected_balance', 'amount'],
            'properties' => [
                'invoice_id' => ['type' => 'integer', 'minimum' => 1],
                'expected_ref' => ['type' => 'string', 'minLength' => 1],
                'expected_balance' => ['type' => 'number', 'exclusiveMinimum' => 0],
                'amount' => ['type' => 'number', 'exclusiveMinimum' => 0],
            ],
        ])]
        array $allocations, int $account_id, string $date, string $bank_reference, float $expected_total, string $mode, bool $confirm = false
    ): array {
        Access::check('facture', 'lire');
        Access::check('facture', 'paiement');
        Access::check('societe', 'lire');
        Access::check('banque', 'lire');
        Access::check('banque', 'modifier');
        $day = Access::date($date);
        if (!$confirm || $date > dol_print_date(dol_now(), '%Y-%m-%d')) {
            throw new ToolCallException('Confirmer le mode et les montants reçus sur 1 à 20 factures.');
        }
        $bank_reference = Access::text($bank_reference, 50);
        if ($bank_reference === '0' || preg_match('/[\x00-\x1f\x7f]/', $bank_reference)) {
            throw new ToolCallException('Référence bancaire invalide.');
        }
        [$targets, $amounts, $result] = $this->paymentPlan($allocations, $expected_total, $mode);

        $paymentId = Access::transaction(function () use ($targets, $amounts, $result, $account_id, $day, $bank_reference, $mode): int {
            global $db, $user, $conf;
            require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
            require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
            require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
            // Verrouiller le compte et toutes les pièces avant la première lecture ordinaire.
            $sql = 'SELECT f.rowid FROM '.MAIN_DB_PREFIX.'facture f JOIN '.MAIN_DB_PREFIX.'bank_account a'
                .' ON a.entity = f.entity AND a.rowid = '.Access::id($account_id)
                .' WHERE f.rowid IN ('.implode(',', array_keys($targets)).') AND f.entity = '.((int) $conf->entity)
                ." AND a.clos = 0 AND a.courant = 1 AND a.currency_code = '".$db->escape(getDolCurrency())."'"
                .Access::scope('f.fk_soc').' ORDER BY f.rowid';
            if (Access::rows($sql, 20, 0, true)['count'] !== count($targets)) {
                throw new ToolCallException('Facture ou compte courant inaccessible.');
            }
            $invoices = [];
            $party = null;
            foreach ($targets as $id => [$ref, $balance]) {
                $invoice = $this->outstanding($id, $ref, $balance);
                $party ??= (int) $invoice->socid;
                if ($party !== (int) $invoice->socid) {
                    throw new ToolCallException('Toutes les factures doivent appartenir au même client.');
                }
                $this->checkTransferReference($id, $account_id, $bank_reference);
                $invoices[$id] = $invoice;
            }
            $method = Access::one('SELECT id FROM '.MAIN_DB_PREFIX."c_paiement WHERE code = '".$db->escape($mode)."' AND active = 1"
                .' AND type IN (0, 2) AND entity IN ('.getEntity('c_paiement').')');
            if (!is_numeric($method['id'])) {
                throw new ToolCallException('Mode de règlement indisponible.');
            }
            Limits::payment(price2num(array_sum($amounts), 'MT'));
            $payment = new \Paiement($db);
            $payment->datepaye = $day;
            $payment->amounts = $amounts;
            $payment->multicurrency_code = array_fill_keys(array_keys($amounts), getDolCurrency());
            $payment->multicurrency_tx = array_fill_keys(array_keys($amounts), 1.0);
            $payment->paiementid = (int) $method['id'];
            $payment->paiementcode = $mode;
            $payment->num_payment = $bank_reference;
            $id = $payment->create($user, 1);
            if ($id <= 0 || $payment->addPaymentToBank($user, 'payment', '(CustomerInvoicePayment)', $account_id, '', '') <= 0) {
                throw new ToolCallException('Échec de l’enregistrement du règlement.');
            }
            foreach ($result as $part) {
                $invoice = $invoices[$part['invoice_id']];
                $status = $part['paid'] ? \Facture::STATUS_CLOSED : \Facture::STATUS_VALIDATED;
                Access::one('SELECT f.rowid FROM '.MAIN_DB_PREFIX.'facture f'
                    .' JOIN '.MAIN_DB_PREFIX.'paiement_facture pf ON pf.fk_facture = f.rowid'
                    .' JOIN '.MAIN_DB_PREFIX.'paiement p ON p.rowid = pf.fk_paiement'
                    .' JOIN '.MAIN_DB_PREFIX.'bank b ON b.rowid = p.fk_bank'
                    .' WHERE f.rowid = '.$part['invoice_id'].' AND p.rowid = '.$id.' AND b.fk_account = '.$account_id
                    .' AND f.fk_statut = '.$status.' AND f.paye = '.((int) $part['paid']));
                if ((float) $invoice->getRemainToPay() !== $part['remaining_balance'] || !empty($invoice->error)) {
                    throw new ToolCallException('Solde après règlement incohérent, enregistrement annulé.');
                }
            }
            return $id;
        });
        return ['payment_id' => $paymentId, 'allocations' => $result];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'bank_entry_list', description: 'Lire les mouvements comptables d’un compte ouvert par date d’opération, référence et montant. Aucun appel à la banque.')]
    public function entries(int $account_id, ?string $from = null, ?string $to = null, int $limit = 25, int $offset = 0): array
    {
        Access::check('banque', 'lire');
        $sql = 'SELECT b.rowid AS id, b.dateo, b.datev, b.label, b.num_chq AS reference, b.amount, a.currency_code, b.rappro AS reconciled'
            .' FROM '.MAIN_DB_PREFIX.'bank b JOIN '.MAIN_DB_PREFIX.'bank_account a ON a.rowid = b.fk_account'
            .' WHERE a.clos = 0 AND a.entity IN ('.getEntity('bank_account').') AND a.rowid = '.Access::id($account_id)
            .$this->period('CAST(b.dateo AS DATE)', $from, $to).' ORDER BY b.dateo DESC, b.rowid DESC';
        return Access::rows($sql, $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'invoice_payment_list', description: 'Historique des règlements d’une facture client. Montant ventilé sur cette facture uniquement, sans les autres factures du paiement.')]
    public function payments(int $invoice_id, int $limit = 25, int $offset = 0): array
    {
        Access::check('facture', 'lire');
        Access::check('societe', 'lire');
        $sql = 'SELECT p.rowid AS id, p.ref, p.datep, p.num_paiement AS reference, t.code AS mode, pf.amount'
            .' FROM '.MAIN_DB_PREFIX.'paiement p JOIN '.MAIN_DB_PREFIX.'paiement_facture pf ON pf.fk_paiement = p.rowid'
            .' JOIN '.MAIN_DB_PREFIX.'facture f ON f.rowid = pf.fk_facture AND f.entity = p.entity'
            .' JOIN '.MAIN_DB_PREFIX.'societe s ON s.rowid = f.fk_soc LEFT JOIN '.MAIN_DB_PREFIX.'c_paiement t ON t.id = p.fk_paiement'
            .' WHERE f.rowid = '.Access::id($invoice_id).' AND f.entity IN ('.getEntity('invoice').') AND s.entity IN ('.getEntity('societe').')'
            .Access::scope('f.fk_soc').' ORDER BY p.datep DESC, p.rowid DESC';
        return Access::rows($sql, $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'invoice_template_list', description: 'Consulter les modèles de factures récurrentes, prochains passages et compteurs. Préciser id pour les lignes et la révision du modèle (limit=100, offset=0 pour relire avant modification). Aucune génération.')]
    public function templates(?int $thirdparty_id = null, ?int $id = null, int $limit = 25, int $offset = 0): array
    {
        Access::check('facture', 'lire');
        Access::check('societe', 'lire');
        $sql = 'SELECT t.rowid AS id, t.titre AS title, t.fk_soc AS thirdparty_id, t.suspended, t.total_ht, t.total_ttc,'
            .' t.frequency, t.unit_frequency, t.date_when, t.date_last_gen, t.nb_gen_done, t.nb_gen_max, t.auto_validate, t.fk_cond_reglement AS payment_term_id, t.usenewprice, t.rule_for_lines_dates, t.multicurrency_code, t.tms'
            .' FROM '.MAIN_DB_PREFIX.'facture_rec t JOIN '.MAIN_DB_PREFIX.'societe s ON s.rowid = t.fk_soc'
            .' WHERE t.entity IN ('.getEntity('invoice').') AND s.entity IN ('.getEntity('societe').')'.Access::scope('t.fk_soc');
        if ($thirdparty_id !== null) {
            $sql .= ' AND t.fk_soc = '.Access::id($thirdparty_id);
        }
        if ($id === null) {
            return Access::rows($sql.' ORDER BY t.rowid DESC', $limit, $offset);
        }
        $template = Access::one($sql.' AND t.rowid = '.Access::id($id));
        $template['lines'] = Access::rows('SELECT rowid AS id, fk_product AS product_id, description, qty, subprice, remise_percent, tva_tx, total_ttc, fk_contract_line, date_start_fill, date_end_fill'
            .' FROM '.MAIN_DB_PREFIX.'facturedet_rec WHERE fk_facture = '.$id.' ORDER BY rang, rowid', $limit, $offset);
        if ($offset === 0 && $template['lines']['count'] < $limit) {
            $template['revision'] = hash('sha256', serialize($template));
        }
        return $template;
    }

    private function creditsQuery(int $party): string
    {
        global $db, $conf;
        $currency = $db->escape(getDolCurrency());
        return 'SELECT r.rowid AS credit_id, r.amount_ttc, f.rowid AS source_id, f.ref AS source_ref, f.type AS source_type'
            .' FROM '.MAIN_DB_PREFIX.'societe_remise_except r JOIN '.MAIN_DB_PREFIX.'facture f'
            .' ON f.rowid = r.fk_facture_source AND f.entity = r.entity AND f.fk_soc = r.fk_soc'
            .' WHERE r.discount_type = 0 AND r.fk_facture_line IS NULL AND r.fk_facture IS NULL AND r.amount_ttc > 0'
            .' AND f.type IN (2,3) AND f.fk_statut = 2 AND f.paye = 1 AND r.entity = '.((int) $conf->entity)
            ." AND COALESCE(f.multicurrency_code,'') IN ('','".$currency."') AND COALESCE(r.multicurrency_code,'') IN ('','".$currency."')"
            .' AND r.fk_soc = '.Access::id($party);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'invoice_credit_list', description: 'Lister les crédits disponibles issus d’avoirs (type 2) et d’acomptes (type 3) clos du client dans la devise société.')]
    public function credits(int $thirdparty_id, int $limit = 25, int $offset = 0): array
    {
        Access::check('facture', 'lire');
        Access::party($thirdparty_id);
        return Access::rows($this->creditsQuery($thirdparty_id).' ORDER BY r.rowid DESC', $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'invoice_apply_credit', description: 'Après accord, imputer en totalité un crédit disponible (avoir ou acompte) à une facture standard validée du même client. Confirmer les deux références, le solde et le crédit TTC. Si solde nul, la facture sera classée payée.')]
    public function apply(int $invoice_id, string $expected_ref, float $expected_balance, int $credit_id, string $source_ref, float $expected_credit, bool $confirm = false): array
    {
        Access::check('facture', 'lire');
        Access::check('facture', 'creer');
        Access::check('facture', 'paiement');
        if (!$confirm) {
            throw new ToolCallException('Confirmer le crédit et contrôler le solde avant imputation.');
        }
        $remaining = $this->projectedBalance($expected_balance, $expected_credit);
        Access::transaction(function () use ($invoice_id, $expected_ref, $expected_balance, $credit_id, $source_ref, $expected_credit, $remaining): int {
            global $db, $user, $conf;
            require_once DOL_DOCUMENT_ROOT.'/core/class/discount.class.php';
            $rows = Access::rows('SELECT fk_soc FROM '.MAIN_DB_PREFIX.'facture WHERE rowid = '.Access::id($invoice_id)
                .' AND entity = '.((int) $conf->entity).Access::scope('fk_soc'), 1, 0, true);
            $party = $rows['rows'][0]['fk_soc'] ?? null;
            if (!is_numeric($party)) {
                throw new ToolCallException('Facture inaccessible.');
            }
            $credit = Access::rows($this->creditsQuery((int) $party).' AND r.rowid = '.Access::id($credit_id), 1, 0, true)['rows'][0] ?? [];
            if (($credit['source_ref'] ?? '') !== $source_ref || !is_numeric($credit['amount_ttc'] ?? null) || (float) $credit['amount_ttc'] !== $expected_credit) {
                throw new ToolCallException('Crédit indisponible ou différent du montant confirmé.');
            }
            $invoice = $this->outstanding($invoice_id, $expected_ref, $expected_balance);
            Limits::payment($credit['amount_ttc']);
            $discount = new \DiscountAbsolute($db);
            if ($discount->fetch($credit_id) <= 0 || $discount->link_to_invoice(0, $invoice_id) <= 0
                || (float) $invoice->getRemainToPay() !== $remaining || !empty($invoice->error)
                || ($remaining === 0.0 && $invoice->setPaid($user) <= 0)) {
                throw new ToolCallException('Imputation refusée ou solde incohérent.');
            }
            return $credit_id;
        });
        return ['invoice_id' => $invoice_id, 'credit_id' => $credit_id, 'remaining_balance' => $remaining, 'paid' => $remaining === 0.0];
    }
}
