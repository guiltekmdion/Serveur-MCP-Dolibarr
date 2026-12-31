<?php

namespace Dolibarr\McpServer\Tools;

use Mcp\Server\Exception\ToolCallException;
use Dolibarr\McpServer\Access;
use Mcp\Server\Capability\Attribute\McpTool;

/**
 * Documents de vente. Les lectures ne renvoient ni notes privées, ni marges,
 * ni objets Dolibarr bruts. Les écritures passent par les méthodes métier.
 */
final class SalesTools
{
    /** Noms de tables, droits et colonnes internes, jamais fournis par le client. */
    private const TYPES = [
        'proposal' => ['propal', 'datep', 'propal', 'propal_advance'],
        'order' => ['commande', 'date_commande', 'commande', 'order_advance'],
        'invoice' => ['facture', 'datef', 'invoice', 'invoice_advance'],
    ];

    /** @return array{string,string,string,string} */
    private function type(string $kind): array
    {
        return self::TYPES[$kind] ?? throw new ToolCallException('Type attendu : proposal, order ou invoice.');
    }

    private function visibility(string $kind): string
    {
        [$table, , $entityKey] = $this->type($kind);
        Access::check($table, 'lire');
        Access::check('societe', 'lire');
        return ' FROM '.MAIN_DB_PREFIX.$table.' d'
            .' INNER JOIN '.MAIN_DB_PREFIX.'societe s ON s.rowid = d.fk_soc'
            .' WHERE d.entity IN ('.getEntity($entityKey).') AND s.entity IN ('.getEntity('societe').')'
            .Access::scope('d.fk_soc');
    }

    private function period(string $field, ?string $from, ?string $to): string
    {
        $filter = '';
        if ($from !== null) {
            Access::date($from);
            $filter .= " AND $field >= '$from'";
        }
        if ($to !== null) {
            Access::date($to);
            $filter .= " AND $field <= '$to'";
        }
        if ($from !== null && $to !== null && $to < $from) {
            throw new ToolCallException('Intervalle de dates inversé.');
        }
        return $filter;
    }

    /** @return array<string,mixed> */
    private function listing(string $kind, ?int $thirdparty_id, ?int $status, ?string $from, ?string $to, int $limit, int $offset): array
    {
        [, $date] = $this->type($kind);
        $sql = "SELECT d.rowid AS id, d.ref, d.fk_soc AS thirdparty_id, s.nom AS customer, d.$date AS document_date,"
            .' d.fk_statut AS status, d.total_ht, d.total_tva, d.total_ttc'
            .($kind === 'invoice' ? ', d.type, d.date_lim_reglement AS due_date' : '')
            .$this->visibility($kind);
        if ($thirdparty_id !== null) {
            $sql .= ' AND d.fk_soc = '.Access::id($thirdparty_id);
        }
        if ($status !== null) {
            $sql .= ' AND d.fk_statut = '.$status;
        }
        $sql .= $this->period('d.'.$date, $from, $to)." ORDER BY d.$date DESC, d.rowid DESC";
        return Access::rows($sql, $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'proposal_list', description: 'Lister les devis par tiers, dates incluses AAAA-MM-JJ et statut (0 brouillon, 1 validé, 2 signé, 3 refusé, 4 facturé).')]
    public function proposals(?int $thirdparty_id = null, ?int $status = null, ?string $from = null, ?string $to = null, int $limit = 25, int $offset = 0): array
    {
        return $this->listing('proposal', $thirdparty_id, $status, $from, $to, $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'order_list', description: 'Lister les commandes clients par tiers, dates incluses AAAA-MM-JJ et statut (0 brouillon, 1 validée, 2 en cours, 3 clôturée).')]
    public function orders(?int $thirdparty_id = null, ?int $status = null, ?string $from = null, ?string $to = null, int $limit = 25, int $offset = 0): array
    {
        return $this->listing('order', $thirdparty_id, $status, $from, $to, $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'invoice_list', description: 'Lister les factures clients par tiers, dates incluses AAAA-MM-JJ et statut (0 brouillon, 1 impayée, 2 clôturée, 3 abandonnée).')]
    public function invoices(?int $thirdparty_id = null, ?int $status = null, ?string $from = null, ?string $to = null, int $limit = 25, int $offset = 0): array
    {
        return $this->listing('invoice', $thirdparty_id, $status, $from, $to, $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'invoice_totals', description: 'Total des factures clients validées ou clôturées, dates incluses AAAA-MM-JJ. Avoirs signés inclus, hors acomptes et pro forma. Ce total ne mesure pas les encaissements.')]
    public function totals(string $from, string $to, ?int $thirdparty_id = null): array
    {
        $sql = 'SELECT COUNT(*) AS document_count, COALESCE(SUM(d.total_ht),0) AS total_ht,'
            .' COALESCE(SUM(d.total_tva),0) AS total_tva, COALESCE(SUM(d.total_ttc),0) AS total_ttc'
            .$this->visibility('invoice').' AND d.fk_statut IN (1,2) AND d.type IN (0,1,2,5)'
            .$this->period('d.datef', $from, $to);
        if ($thirdparty_id !== null) {
            $sql .= ' AND d.fk_soc = '.Access::id($thirdparty_id);
        }
        return Access::rows($sql, 1)['rows'][0] + ['currency' => getDolCurrency(), 'from' => $from, 'to' => $to];
    }

    private function blank(string $kind): \Propal|\Commande|\Facture
    {
        global $db;
        require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
        require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
        require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
        return match ($kind) {
            'proposal' => new \Propal($db),
            'order' => new \Commande($db),
            'invoice' => new \Facture($db),
            default => throw new ToolCallException('Type de vente inconnu.'),
        };
    }

    private function load(string $kind, ?int $id, ?string $ref = null): \Propal|\Commande|\Facture
    {
        global $db;
        if (($id === null) === ($ref === null) || ($ref !== null && trim($ref) === '')) {
            throw new ToolCallException('Fournir soit id, soit ref.');
        }
        $where = $id !== null ? 'd.rowid = '.Access::id($id) : "d.ref = '".$db->escape((string) $ref)."'";
        $ids = Access::rows('SELECT d.rowid AS id'.$this->visibility($kind).' AND '.$where, 2);
        if ($ids['count'] !== 1 || !is_numeric($ids['rows'][0]['id'])) {
            throw new ToolCallException('Document inaccessible ou référence ambiguë.');
        }
        $doc = $this->blank($kind);
        if ($doc->fetch((int) $ids['rows'][0]['id']) <= 0) {
            throw new ToolCallException('Document introuvable.');
        }
        Access::party((int) $doc->socid);
        return $doc;
    }

    /** @return array<string,mixed> */
    private function details(string $kind, ?int $id, ?string $ref): array
    {
        global $user;
        $doc = $this->load($kind, $id, $ref);
        $data = [
            'id' => (int) $doc->id, 'ref' => $doc->ref, 'thirdparty_id' => (int) $doc->socid,
            'status' => (int) $doc->status, 'date' => dol_print_date($doc->date, '%Y-%m-%d'),
            'total_ht' => $doc->total_ht, 'total_tva' => $doc->total_tva, 'total_ttc' => $doc->total_ttc,
            'currency' => getDolCurrency(), 'lines' => [],
        ];
        if ($doc instanceof \Facture) {
            $data['type'] = (int) $doc->type;
            $data['remaining_balance'] = $doc->getRemainToPay();
            $data['due_date'] = dol_print_date($doc->date_lim_reglement, '%Y-%m-%d');
        }
        $remaining = $doc instanceof \Commande && isModEnabled('expedition') && $user->hasRight('expedition', 'lire')
            ? FulfillmentTools::remaining($doc) : [];
        foreach ($doc->lines as $line) {
            $record = [
                'id' => (int) $line->id, 'product_id' => (int) $line->fk_product,
                'description' => $line->desc, 'quantity' => $line->qty, 'unit_price_ht' => $line->subprice,
                'vat_rate' => $line->tva_tx, 'discount_percent' => $line->remise_percent,
                'total_ht' => $line->total_ht, 'total_ttc' => $line->total_ttc,
            ];
            if (isset($remaining[$line->id])) {
                $record['remaining_to_ship'] = $remaining[$line->id];
            }
            $data['lines'][] = $record;
        }
        return $data;
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'proposal_get', description: 'Lire un devis client et ses lignes par id ou référence exacte.')]
    public function proposal(?int $id = null, ?string $ref = null): array
    {
        return $this->details('proposal', $id, $ref);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'order_get', description: 'Lire une commande client et ses lignes par id ou référence. remaining_to_ship exclut les quantités en brouillon d’expédition.')]
    public function order(?int $id = null, ?string $ref = null): array
    {
        return $this->details('order', $id, $ref);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'invoice_get', description: 'Lire une facture client et ses lignes par id ou référence exacte.')]
    public function invoice(?int $id = null, ?string $ref = null): array
    {
        return $this->details('invoice', $id, $ref);
    }

    /** @return array<string,mixed> */
    private function create(string $kind, int $thirdparty_id, ?string $date, int $valid_days = 30): array
    {
        global $user;
        [$module] = $this->type($kind);
        Access::check($module, 'creer');
        Access::party($thirdparty_id);
        $doc = $this->blank($kind);
        $doc->socid = $thirdparty_id;
        $doc->date = $date === null ? dol_now() : Access::date($date);
        if ($doc instanceof \Propal) {
            if ($valid_days < 1 || $valid_days > 3650) {
                throw new ToolCallException('Validité du devis hors limites.');
            }
            $doc->duree_validite = $valid_days;
        }
        if ($doc->fetch_thirdparty() <= 0 || empty($doc->thirdparty->client)) {
            throw new ToolCallException('Client ou prospect requis.');
        }
        $doc->cond_reglement_id = (int) $doc->thirdparty->cond_reglement_id;
        $doc->mode_reglement_id = (int) $doc->thirdparty->mode_reglement_id;
        if ($doc->create($user) <= 0) {
            throw new ToolCallException('Création du brouillon refusée par Dolibarr.');
        }
        return ['id' => (int) $doc->id, 'status' => 0];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'proposal_create', description: 'Créer un devis en brouillon vide pour un tiers. Date facultative AAAA-MM-JJ. Ajouter ensuite les lignes avec proposal_add_line.')]
    public function createProposal(int $thirdparty_id, ?string $date = null, int $valid_days = 30): array
    {
        return $this->create('proposal', $thirdparty_id, $date, $valid_days);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'order_create', description: 'Créer une commande client en brouillon vide. Date facultative AAAA-MM-JJ.')]
    public function createOrder(int $thirdparty_id, ?string $date = null): array
    {
        return $this->create('order', $thirdparty_id, $date);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'invoice_create', description: 'Créer une facture client standard en brouillon vide. Date facultative AAAA-MM-JJ.')]
    public function createInvoice(int $thirdparty_id, ?string $date = null): array
    {
        return $this->create('invoice', $thirdparty_id, $date);
    }

    /** Les écritures sont sérialisées sur la pièce source dans Access::transaction. */
    private function lock(string $kind, int $id): \Propal|\Commande|\Facture
    {
        global $db, $conf;
        $sql = 'SELECT d.rowid'.$this->visibility($kind).' AND d.rowid = '.Access::id($id)
            .' AND d.entity = '.((int) $conf->entity).' FOR UPDATE';
        $res = $db->query($sql);
        if (!$res || $res === true || !$db->fetch_object($res)) {
            throw new ToolCallException('Document inaccessible dans cette entité.');
        }
        $db->free($res);
        return $this->load($kind, $id);
    }

    private function draft(string $kind, int $id): \Propal|\Commande|\Facture
    {
        Access::check($this->type($kind)[0], 'creer');
        $doc = $this->lock($kind, $id);
        if ((int) $doc->status !== 0 || ($doc instanceof \Facture && (int) $doc->type !== \Facture::TYPE_STANDARD)) {
            throw new ToolCallException('Brouillon standard requis.');
        }
        if (!empty($doc->multicurrency_code) && $doc->multicurrency_code !== getDolCurrency()) {
            throw new ToolCallException('Modifier les pièces en devise étrangère dans Dolibarr.');
        }
        return $doc;
    }

    /** @return array<string,int> */
    private function add(string $kind, int $id, string $description, float $quantity, ?float $unit_price_ht, ?float $vat_rate, ?int $product_id, bool $service): array
    {
        $description = Access::text($description, 4000);
        if (!is_finite($quantity) || $quantity <= 0) {
            throw new ToolCallException('Quantité, prix HT ou taux de TVA invalide.');
        }
        $line_id = Access::transaction(function () use ($kind, $id, $description, $quantity, $unit_price_ht, $vat_rate, $product_id, $service): int {
            global $db, $mysoc;
            $doc = $this->draft($kind, $id);
            if ($doc->fetch_thirdparty() <= 0 || !$doc->thirdparty) {
                throw new ToolCallException('Tiers indisponible.');
            }
            $type = (int) $service;
            $discount = 0.0;
            if ($product_id !== null) {
                require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
                $item = Access::one('SELECT fk_product_type FROM '.MAIN_DB_PREFIX.'product WHERE rowid = '.Access::id($product_id)
                    .' AND tosell = 1 AND entity IN ('.getEntity('product').')');
                $type = match ($item['fk_product_type']) {
                    0, '0' => 0,
                    1, '1' => 1,
                    default => throw new ToolCallException('Produit ou service standard requis.'),
                };
                $module = $type === 1 ? 'service' : 'product';
                Access::check($module, 'lire');
                if (getDolGlobalString('MAIN_USE_ADVANCED_PERMS')) {
                    Access::check($module, $module.'_advance', 'read_prices');
                }
                $product = new \Product($db);
                if ($product->fetch($product_id) <= 0) {
                    throw new ToolCallException('Produit indisponible.');
                }
                $price = $product->getSellPrice($mysoc, $doc->thirdparty);
                if ($unit_price_ht === null || $vat_rate === null) {
                    if ($product->fk_price_expression || $price['price_base_type'] !== 'HT'
                        || !is_numeric($price['tva_tx']) || $price['tva_npr']
                        || !empty($product->default_vat_code) || !empty($price['localtax1']) || !empty($price['localtax2'])) {
                        throw new ToolCallException('Tarif complexe, vérifier le prix et la TVA dans Dolibarr.');
                    }
                    $quote = (new InventoryTools())->quote($product_id, (int) $doc->socid, $quantity);
                    if (!is_numeric($quote['unit_price_ht_before_discount']) || !is_numeric($quote['discount_percent'])
                        || !is_numeric($quote['vat_rate'])) {
                        throw new ToolCallException('Tarif client indisponible.');
                    }
                    // Un prix explicite est déjà net. La remise calculée ne
                    // concerne que le prix brut automatiquement sélectionné.
                    if ($unit_price_ht === null) {
                        $unit_price_ht = (float) $quote['unit_price_ht_before_discount'];
                        $discount = (float) $quote['discount_percent'];
                    }
                    $vat_rate ??= (float) $quote['vat_rate'];
                }
                $minimum = price2num($price['price_min']);
                if (!empty($minimum) && $unit_price_ht * (1 - $discount / 100) < (float) $minimum) {
                    throw new ToolCallException('Prix de vente inférieur au minimum autorisé.');
                }
            }
            if ($unit_price_ht === null || !is_finite($unit_price_ht) || $unit_price_ht < 0
                || $vat_rate === null || !is_finite($vat_rate) || $vat_rate < 0 || $vat_rate > 100) {
                throw new ToolCallException('Prix HT et taux de TVA valides requis.');
            }
            // Les signatures diffèrent selon la position des champs de TVA et de type.
            return match (true) {
                $doc instanceof \Propal => $doc->addline($description, $unit_price_ht, $quantity, $vat_rate, fk_product: $product_id ?? 0, remise_percent: $discount, type: $type),
                $doc instanceof \Commande => $doc->addline($description, $unit_price_ht, $quantity, $vat_rate, fk_product: $product_id ?? 0, remise_percent: $discount, type: $type),
                default => $doc->addline($description, $unit_price_ht, $quantity, $vat_rate, fk_product: $product_id ?? 0, remise_percent: $discount, type: $type),
            };
        });
        return ['id' => $id, 'line_id' => $line_id];
    }

    /** @return array<string,int> */
    #[McpTool(name: 'proposal_add_line', description: 'Ajouter une ligne de devis brouillon, prix unitaire HT et TVA en pourcentage. Sur produit, prix HT omis avec remise client selon product_sell_price, TVA omise selon le tiers. Sinon service libre par défaut.')]
    public function addProposalLine(int $id, string $description, float $quantity, ?float $unit_price_ht = null, ?float $vat_rate = null, ?int $product_id = null, bool $service = true): array
    {
        return $this->add('proposal', $id, $description, $quantity, $unit_price_ht, $vat_rate, $product_id, $service);
    }

    /** @return array<string,int> */
    #[McpTool(name: 'order_add_line', description: 'Ajouter une ligne à une commande client brouillon, prix unitaire HT et TVA en pourcentage. Sur produit, prix HT omis avec remise client selon product_sell_price, TVA omise selon le tiers. Sinon service libre par défaut.')]
    public function addOrderLine(int $id, string $description, float $quantity, ?float $unit_price_ht = null, ?float $vat_rate = null, ?int $product_id = null, bool $service = true): array
    {
        return $this->add('order', $id, $description, $quantity, $unit_price_ht, $vat_rate, $product_id, $service);
    }

    /** @return array<string,int> */
    #[McpTool(name: 'invoice_add_line', description: 'Ajouter une ligne à une facture client brouillon, prix unitaire HT et TVA en pourcentage. Sur produit, prix HT omis avec remise client selon product_sell_price, TVA omise selon le tiers. Sinon service libre par défaut.')]
    public function addInvoiceLine(int $id, string $description, float $quantity, ?float $unit_price_ht = null, ?float $vat_rate = null, ?int $product_id = null, bool $service = true): array
    {
        return $this->add('invoice', $id, $description, $quantity, $unit_price_ht, $vat_rate, $product_id, $service);
    }

    /** @return array<string,int> */
    #[McpTool(name: 'sales_remove_line', description: 'Supprimer une ligne simple d’un brouillon client. Indiquer kind (proposal, order ou invoice), id du document et line_id à supprimer.')]
    public function removeLine(string $kind, int $id, int $line_id): array
    {
        Access::transaction(function () use ($kind, $id, $line_id): int {
            global $user;
            $doc = $this->draft($kind, $id);
            Access::id($line_id);
            foreach ($doc->lines as $line) {
                if ((int) $line->id === $line_id && empty($line->special_code) && empty($line->fk_remise_except)) {
                    return $doc instanceof \Commande ? $doc->deleteLine($user, $line_id) : $doc->deleteLine($line_id);
                }
            }
            throw new ToolCallException('Ligne simple de ce brouillon requise.');
        });
        return ['id' => $id, 'deleted_line_id' => $line_id];
    }

    /** @return array<string,int> */
    #[McpTool(name: 'proposal_close', description: 'Enregistrer la décision déjà reçue du client, accepted ou refused, sur un devis validé. Ce classement ne signe pas le devis. Confirmer la référence et le montant TTC.')]
    public function closeProposal(int $id, string $decision, string $expected_ref, float $expected_total_ttc): array
    {
        Access::check('propal', 'creer');
        if (getDolGlobalString('MAIN_USE_ADVANCED_PERMS')) {
            Access::check('propal', 'propal_advance', 'close');
        }
        $status = Access::transaction(function () use ($id, $decision, $expected_ref, $expected_total_ttc): int {
            global $user;
            $doc = $this->lock('proposal', $id);
            if (!$doc instanceof \Propal || (int) $doc->status !== \Propal::STATUS_VALIDATED || !$doc->lines
                || $doc->ref !== $expected_ref || !is_finite($expected_total_ttc)
                || abs((float) $doc->total_ttc - $expected_total_ttc) > 0.000001) {
                throw new ToolCallException('Vérifier le statut validé, la référence et le montant TTC du devis.');
            }
            $status = match ($decision) {
                'accepted' => \Propal::STATUS_SIGNED,
                'refused' => \Propal::STATUS_NOTSIGNED,
                default => throw new ToolCallException('Décision attendue : accepted ou refused.'),
            };
            if (getDolGlobalString('WORKFLOW_PROPAL_AUTOCREATE_ORDER') || getDolGlobalString('ORDER_VALID_AFTER_CLOSE_PROPAL')
                || (!empty($doc->multicurrency_code) && $doc->multicurrency_code !== getDolCurrency())) {
                throw new ToolCallException('Automatisation ou devise étrangère active, classer le devis dans Dolibarr.');
            }
            $this->ensureUnlinked('propal', $id, 'commande');
            if ($doc->closeProposal($user, $status) <= 0) {
                throw new ToolCallException('Classement refusé par Dolibarr.');
            }
            return $status;
        });
        return ['id' => $id, 'status' => $status];
    }

    /** @return array<string,int> */
    #[McpTool(name: 'order_from_proposal', description: 'Créer une commande brouillon liée à un devis déjà signé. Refuse une deuxième conversion.')]
    public function fromProposal(int $proposal_id): array
    {
        Access::check('commande', 'creer');
        $order_id = Access::transaction(function () use ($proposal_id): int {
            global $db, $user;
            $source = $this->lock('proposal', $proposal_id);
            if (!$source instanceof \Propal || (int) $source->status !== \Propal::STATUS_SIGNED || !$source->lines) {
                throw new ToolCallException('Un devis signé avec lignes est requis.');
            }
            if (!empty($source->multicurrency_code) && $source->multicurrency_code !== getDolCurrency()) {
                throw new ToolCallException('Convertir le devis en devise étrangère dans Dolibarr.');
            }
            if (getDolGlobalString('ORDER_VALID_AFTER_CLOSE_PROPAL')) {
                throw new ToolCallException('Validation automatique active, convertir dans Dolibarr.');
            }
            $this->ensureUnlinked('propal', $proposal_id, 'commande');
            $order = new \Commande($db);
            return $order->createFromProposal($source, $user);
        });
        return ['id' => $order_id, 'status' => 0];
    }

    /** @return array<string,int> */
    #[McpTool(name: 'invoice_from_order', description: 'Facturer la commande ENTIÈRE en brouillon. Si une expédition est validée, exiger un accord explicite via confirm_full_order. Pour les seuls articles expédiés utiliser shipment_billing_preview.')]
    public function fromOrder(int $order_id, bool $confirm_full_order = false): array
    {
        Access::check('facture', 'creer');
        if (getDolGlobalInt('WORKFLOW_DISABLE_CREATE_INVOICE_FROM_ORDER')) {
            throw new ToolCallException('La facturation à partir de la commande est désactivée.');
        }
        $invoiceId = Access::transaction(function () use ($order_id, $confirm_full_order): int {
            global $db, $user;
            $source = $this->lock('order', $order_id);
            if (!$source instanceof \Commande || (int) $source->status < \Commande::STATUS_VALIDATED || $source->billed || !$source->lines) {
                throw new ToolCallException('Une commande validée, non facturée et avec lignes est requise.');
            }
            if (!empty($source->multicurrency_code) && $source->multicurrency_code !== getDolCurrency()) {
                throw new ToolCallException('Facturer la commande en devise étrangère dans Dolibarr.');
            }
            $this->ensureUnlinked('commande', $order_id, 'facture');
            // Une liaison manuelle peut exister dans les deux sens et uniquement sur le bon.
            $sql = 'SELECT MAX(e.fk_statut) AS status, MAX(e.billed) AS billed, COUNT(f.rowid) AS invoices'
                .' FROM '.MAIN_DB_PREFIX.'element_element l JOIN '.MAIN_DB_PREFIX.'expedition e'
                ." ON (l.sourcetype = 'commande' AND l.fk_source = ".$order_id." AND l.targettype = 'shipping' AND e.rowid = l.fk_target)"
                ." OR (l.targettype = 'commande' AND l.fk_target = ".$order_id." AND l.sourcetype = 'shipping' AND e.rowid = l.fk_source)"
                .' LEFT JOIN '.MAIN_DB_PREFIX."element_element f ON (f.sourcetype = 'shipping' AND f.fk_source = e.rowid AND f.targettype = 'facture')"
                ." OR (f.targettype = 'shipping' AND f.fk_target = e.rowid AND f.sourcetype = 'facture')"
                .' WHERE e.entity = '.(int) $source->entity;
            $shipment = Access::one($sql);
            if ($shipment['billed'] || $shipment['invoices']) {
                throw new ToolCallException('Une expédition est déjà facturée ou liée à une facture.');
            }
            if (is_numeric($shipment['status']) && $shipment['status'] > 0 && !$confirm_full_order) {
                throw new ToolCallException('Expédition existante. Utiliser shipment_billing_preview ou confirmer explicitement la facturation intégrale.');
            }
            $invoice = new \Facture($db);
            // createFromOrder renvoie un code de succès, pas l'identifiant.
            if ($invoice->createFromOrder($source, $user) <= 0) {
                throw new ToolCallException('Facturation refusée par Dolibarr.');
            }
            return (int) $invoice->id;
        });
        return ['id' => $invoiceId, 'status' => 0];
    }

    private function ensureUnlinked(string $source, int $id, string $target): void
    {
        global $db;
        // Les liaisons manuelles de Dolibarr peuvent aussi être inversées.
        $result = $db->query('SELECT rowid FROM '.MAIN_DB_PREFIX.'element_element'
            ." WHERE (sourcetype = '$source' AND fk_source = $id AND targettype = '$target')"
            ." OR (targettype = '$source' AND fk_target = $id AND sourcetype = '$target') FOR UPDATE");
        if (!$result || $result === true) {
            throw new ToolCallException('Vérification des pièces liées impossible.');
        }
        $linked = $db->num_rows($result) > 0;
        $db->free($result);
        if ($linked) {
            throw new ToolCallException('Un document cible est déjà lié à cette pièce.');
        }
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'sales_validate', description: 'Valider définitivement un brouillon client après accord explicite. kind vaut proposal, order ou invoice. Confirmer la référence actuelle et le montant TTC attendu.')]
    public function validate(string $kind, int $id, string $expected_ref, float $expected_total_ttc): array
    {
        Access::transaction(function () use ($kind, $id, $expected_ref, $expected_total_ttc): int {
            global $user;
            [$module, , , $advanced] = $this->type($kind);
            if (getDolGlobalString('MAIN_USE_ADVANCED_PERMS')) {
                Access::check($module, $advanced, 'validate');
            }
            $doc = $this->draft($kind, $id);
            if (!$doc->lines || $expected_ref !== $doc->ref || !is_finite($expected_total_ttc)
                || abs((float) $doc->total_ttc - $expected_total_ttc) > 0.000001) {
                throw new ToolCallException('Vérifier la référence, les lignes et le montant TTC du brouillon.');
            }
            if (isModEnabled('stock') && (($kind === 'order' && getDolGlobalString('STOCK_CALCULATE_ON_VALIDATE_ORDER'))
                || ($kind === 'invoice' && getDolGlobalString('STOCK_CALCULATE_ON_BILL')))) {
                throw new ToolCallException('Mouvement de stock automatique, valider dans Dolibarr.');
            }
            if ($doc instanceof \Facture) {
                (new ShipmentBillingTools())->checkBeforeValidation($doc);
                return $doc->validate($user);
            }
            return $doc->valid($user);
        });
        return ['id' => $id, 'validated' => true];
    }
}
