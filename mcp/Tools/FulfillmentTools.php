<?php

namespace Dolibarr\McpServer\Tools;

use Mcp\Server\Exception\ToolCallException;
use Dolibarr\McpServer\Access;
use Dolibarr\McpServer\Selection;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Capability\Attribute\Schema;

final class FulfillmentTools
{
    /** La table et les colonnes viennent uniquement des appels internes. */
    private function query(string $table, string $columns, ?int $thirdpartyId = null): string
    {
        Access::check($table, 'lire');
        Access::check('societe', 'lire');
        $sql = 'SELECT d.rowid AS id, d.ref, d.fk_soc AS thirdparty_id, '.$columns
            .' FROM '.MAIN_DB_PREFIX.$table.' d JOIN '.MAIN_DB_PREFIX.'societe s ON s.rowid = d.fk_soc'
            .' WHERE d.entity IN ('.getEntity($table).') AND s.entity IN ('.getEntity('societe').')'
            .Access::scope('d.fk_soc');
        if ($thirdpartyId !== null) {
            $sql .= ' AND d.fk_soc = '.Access::id($thirdpartyId);
        }
        return $sql;
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'contract_list', description: 'Lister les contrats par tiers, du plus récent au plus ancien.')]
    public function contracts(?int $thirdparty_id = null, int $limit = 25, int $offset = 0): array
    {
        $sql = $this->query('contrat', 'd.statut AS status, d.date_contrat, d.signed_status', $thirdparty_id);
        return Access::rows($sql.' ORDER BY d.rowid DESC', $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'contract_get', description: 'Contrat et lignes de service paginées, statuts, tarifs et dates. Jusqu’à 99 lignes, revision et total_ttc portent sur toutes les lignes, y compris arrêtées. Relire chaque page avant modification.')]
    public function contract(int $id, int $limit = 25, int $offset = 0): array
    {
        $sql = $this->query('contrat', 'd.statut AS status, d.date_contrat, d.signed_status, d.ref_customer AS customer_ref');
        $data = Access::one($sql.' AND d.rowid = '.Access::id($id));
        $query = 'SELECT rowid AS id, fk_product AS product_id, statut AS status, description,'
            .' date_ouverture_prevue, date_ouverture, date_fin_validite, date_cloture, qty, subprice, remise_percent, tva_tx, total_ht, total_ttc'
            .' FROM '.MAIN_DB_PREFIX.'contratdet WHERE fk_contrat = '.$id.' ORDER BY rowid';
        if ($limit < 1 || $limit > 100 || $offset < 0) {
            throw new ToolCallException('Limite de 1 à 100 et décalage positif ou nul requis.');
        }
        $all = Access::rows($query, 100);
        if ($all['count'] === 100) {
            $data['lines'] = Access::rows($query, $limit, $offset);
            $data['warning'] = 'Contrat de plus de 99 lignes. Effectuer les modifications dans Dolibarr.';
            return $data;
        }
        $data['revision'] = hash('sha256', serialize([$data, $all['rows']]));
        $data['total_ttc'] = (float) price2num(array_sum(array_column($all['rows'], 'total_ttc')), 'MT');
        $data['line_count'] = $all['count'];
        $page = array_slice($all['rows'], $offset, $limit);
        $data['lines'] = ['count' => count($page), 'rows' => $page];
        return $data;
    }

    private function representative(?int $id): int
    {
        global $user, $conf;
        if ($id === null || $id === (int) $user->id) {
            return (int) $user->id;
        }
        Access::check('user', 'user', 'lire');
        Access::one('SELECT rowid FROM '.MAIN_DB_PREFIX.'user WHERE rowid = '.Access::id($id)
            .' AND statut = 1 AND fk_soc IS NULL AND entity IN (0,'.((int) $conf->entity).')');
        return $id;
    }

    /** @return array<string,int> */
    #[McpTool(name: 'contract_create', description: 'Créer un contrat brouillon avec une prestation libre ou un service catalogue (product_id et expected_product_ref), prix HT et TVA contractuels, dates AAAA-MM-JJ. Signature et suivi par défaut par l’utilisateur courant.')]
    public function createContract(
        int $thirdparty_id,
        string $description,
        float $unit_price_ht,
        float $vat_rate,
        string $start,
        ?string $end = null,
        float $quantity = 1,
        ?string $contract_date = null,
        ?int $signature_user_id = null,
        ?int $followup_user_id = null,
        ?int $product_id = null,
        ?string $expected_product_ref = null
    ): array {
        global $db, $user;
        Access::check('contrat', 'creer');
        Access::party($thirdparty_id);
        $description = Access::text($description, 4000);
        $from = Access::date($start);
        $until = $end === null ? 0 : Access::date($end);
        if (($until && $until < $from) || !is_finite($quantity) || $quantity <= 0
            || !is_finite($unit_price_ht) || $unit_price_ht < 0 || !is_finite($vat_rate) || $vat_rate < 0 || $vat_rate > 100) {
            throw new ToolCallException('Vérifier dates, prix HT, quantité et taux de TVA.');
        }
        require_once DOL_DOCUMENT_ROOT.'/contrat/class/contrat.class.php';
        require_once DOL_DOCUMENT_ROOT.'/core/lib/price.lib.php';
        $contract = new \Contrat($db);
        $contract->socid = $thirdparty_id;
        $contract->date_contrat = $contract_date === null ? dol_now() : Access::date($contract_date);
        $contract->commercial_signature_id = $this->representative($signature_user_id);
        $contract->commercial_suivi_id = $this->representative($followup_user_id);
        $id = Access::transaction(function () use ($contract, $user, $description, $unit_price_ht, $quantity, $vat_rate, $from, $until, $product_id, $expected_product_ref): int {
            $product = Selection::contractService($product_id, $expected_product_ref);
            if ($contract->fetch_thirdparty() <= 0 || $contract->create($user) <= 0 || !$contract->thirdparty) {
                throw new ToolCallException('Création du contrat impossible.');
            }
            $contract->societe = $contract->thirdparty;
            if ($contract->addline($description, $unit_price_ht, $quantity, $vat_rate, 0, 0, $product, 0, $from, $until) <= 0) {
                throw new ToolCallException('Création de la ligne du contrat impossible.');
            }
            return (int) $contract->id;
        });
        return ['id' => $id, 'status' => 0];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'shipment_list', description: 'Lister les expéditions par tiers ou commande, dates et numéros de suivi inclus.')]
    public function shipments(?int $thirdparty_id = null, int $limit = 25, int $offset = 0, ?int $order_id = null): array
    {
        $sql = $this->query('expedition', 'd.fk_statut AS status, d.date_expedition, d.date_delivery, d.tracking_number', $thirdparty_id);
        if ($order_id !== null) {
            Access::check('commande', 'lire');
            $sql .= ' AND EXISTS (SELECT 1 FROM '.MAIN_DB_PREFIX.'element_element l'
                .' JOIN '.MAIN_DB_PREFIX.'commande c ON c.rowid = '.Access::id($order_id)
                ." WHERE ((l.fk_target = d.rowid AND l.targettype = 'shipping' AND l.fk_source = c.rowid AND l.sourcetype = 'commande')"
                ." OR (l.fk_source = d.rowid AND l.sourcetype = 'shipping' AND l.fk_target = c.rowid AND l.targettype = 'commande'))"
                .' AND c.fk_soc = d.fk_soc'
                .' AND c.entity = d.entity AND c.entity IN ('.getEntity('commande').'))';
        }
        return Access::rows($sql.' ORDER BY d.rowid DESC', $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'shipment_get', description: 'Consulter une expédition, ses lignes, les factures liées accessibles et les règles de déstockage à la validation et à la clôture. Avec with_batches, inclure les lots, paginés séparément avec batch_offset.')]
    public function shipment(int $id, int $limit = 25, int $offset = 0, bool $with_batches = false, int $batch_offset = 0): array
    {
        $sql = $this->query('expedition', 'd.fk_statut AS status, d.date_expedition, d.date_delivery, d.tracking_number');
        $data = Access::one($sql.' AND d.rowid = '.Access::id($id));
        if (Access::can('facture', 'lire')) {
            $data['invoices'] = Access::rows('SELECT DISTINCT f.rowid AS id, f.ref, f.fk_statut AS status'
                .' FROM '.MAIN_DB_PREFIX.'expedition e JOIN '.MAIN_DB_PREFIX.'element_element l'
                ." ON (l.sourcetype = 'shipping' AND l.fk_source = e.rowid AND l.targettype = 'facture')"
                ." OR (l.targettype = 'shipping' AND l.fk_target = e.rowid AND l.sourcetype = 'facture')"
                .' JOIN '.MAIN_DB_PREFIX."facture f ON f.rowid = CASE WHEN l.sourcetype = 'shipping' THEN l.fk_target ELSE l.fk_source END"
                .' WHERE e.rowid = '.$id.' AND f.fk_soc = e.fk_soc AND f.entity = e.entity'
                .' AND f.entity IN ('.getEntity('facture').') ORDER BY f.rowid', 100);
        }
        $data['stock_on_close'] = isModEnabled('stock') && getDolGlobalString('STOCK_CALCULATE_ON_SHIPMENT_CLOSE');
        $data['stock_on_validation'] = isModEnabled('stock') && getDolGlobalString('STOCK_CALCULATE_ON_SHIPMENT');
        $data['lines'] = Access::rows('SELECT rowid AS id, fk_product AS product_id, fk_entrepot AS warehouse_id,'
            .' element_type, fk_elementdet AS source_line_id, qty, description FROM '.MAIN_DB_PREFIX
            .'expeditiondet WHERE fk_expedition = '.$id.' ORDER BY rang, rowid', $limit, $offset);
        if ($with_batches) {
            Access::check('stock', 'lire');
            Access::check('product', 'lire');
            $data['batches'] = Access::rows('SELECT b.fk_expeditiondet AS shipment_line_id, b.fk_origin_stock AS batch_id,'
                .' b.batch, b.qty, b.eatby, b.sellby FROM '.MAIN_DB_PREFIX.'expeditiondet_batch b'
                .' JOIN '.MAIN_DB_PREFIX.'expeditiondet l ON l.rowid = b.fk_expeditiondet'
                .' JOIN '.MAIN_DB_PREFIX.'entrepot w ON w.rowid = l.fk_entrepot'
                .' JOIN '.MAIN_DB_PREFIX.'product p ON p.rowid = l.fk_product'
                .' WHERE l.fk_expedition = '.$id.' AND w.entity IN ('.getEntity('stock').')'
                .' AND p.entity IN ('.getEntity('product').') ORDER BY b.rowid', $limit, $batch_offset);
        }
        return $data;
    }

    /**
     * Une ligne d'un kit ne doit être comptée qu'une fois. Le reliquat exclut
     * aussi les brouillons, mais une expédition annulée libère ses quantités.
     * @return array<int,float>
     */
    public static function remaining(\Commande $order, bool $lock = false): array
    {
        global $db;
        Access::check('expedition', 'lire');
        $remaining = [];
        foreach ($order->lines as $item) {
            if ((int) $item->product_type === 0 && $item->qty > 0) {
                $remaining[(int) $item->id] = (float) $item->qty;
            }
        }
        // Lecture verrouillante en écriture pour relire le solde après une
        // création concurrente, y compris en isolation REPEATABLE READ.
        $sql = 'SELECT l.fk_elementdet AS line_id, l.qty FROM '.MAIN_DB_PREFIX.'expeditiondet l'
            .' JOIN '.MAIN_DB_PREFIX.'expedition e ON e.rowid = l.fk_expedition'
            .' JOIN '.MAIN_DB_PREFIX.'commandedet cd ON cd.rowid = l.fk_elementdet'
            .' WHERE cd.fk_commande = '.Access::id((int) $order->id)
            ." AND l.element_type IN ('commande','order') AND COALESCE(l.fk_parent,0) = 0"
            .' AND e.fk_statut >= 0 AND e.entity = '.((int) $order->entity)
            .($lock ? ' FOR UPDATE' : '');
        $res = $db->query($sql);
        if (!$res || $res === true) {
            throw new ToolCallException('Vérification des quantités expédiées impossible.');
        }
        while ($row = $db->fetch_object($res)) {
            if (isset($row->line_id, $row->qty, $remaining[$row->line_id])) {
                $left = round($remaining[$row->line_id] - max(0.0, (float) $row->qty), 8);
                if ($lock && $left < 0) {
                    throw new ToolCallException('Quantité commandée dépassée, brouillons inclus.');
                }
                $remaining[$row->line_id] = max(0.0, $left);
            }
        }
        $db->free($res);
        return $remaining;
    }

    /**
     * @param array<mixed> $lines
     * @return array<int,array<int,float>>
     */
    private function selection(array $lines): array
    {
        if (!array_is_list($lines) || !$lines || count($lines) > 100) {
            throw new ToolCallException('Sélection attendue de 1 à 100 lignes.');
        }
        $selected = [];
        foreach ($lines as $line) {
            if (!is_array($line) || array_diff_key($line, array_flip(['line_id', 'quantity', 'batch_id']))
                || !is_int($line['line_id'] ?? null) || (array_key_exists('batch_id', $line) && !is_int($line['batch_id']))) {
                throw new ToolCallException('Renseigner line_id, quantity et éventuellement batch_id.');
            }
            $id = Access::id($line['line_id']);
            $batch = isset($line['batch_id']) ? Access::id($line['batch_id']) : 0;
            $qty = $line['quantity'] ?? null;
            if ((!is_int($qty) && !is_float($qty)) || !is_finite($qty) || $qty <= 0 || round($qty, 8) !== (float) $qty
                || isset($selected[$id][$batch])) {
                throw new ToolCallException('Quantité invalide ou doublon pour cette ligne et ce lot.');
            }
            $selected[$id][$batch] = (float) $qty;
        }
        return $selected;
    }

    /** @return list<\stdClass> */
    private function lockedRows(string $sql): array
    {
        global $db;
        $res = $db->query($sql.' FOR UPDATE');
        if (!$res || $res === true) {
            throw new ToolCallException('Contrôle de l’expédition impossible.');
        }
        $rows = [];
        while ($row = $db->fetch_object($res)) {
            $rows[] = $row;
        }
        $db->free($res);
        return $rows;
    }

    /** Le solde tient déjà compte du brouillon à valider. */
    private function availableBatch(int $batchId, int $productId, int $warehouseId, ?string $number = null): float
    {
        global $db, $conf;
        $today = dol_print_date(dol_now(), '%Y-%m-%d');
        $rows = $this->lockedRows('SELECT b.qty, b.batch FROM '.MAIN_DB_PREFIX.'product_batch b'
            .' JOIN '.MAIN_DB_PREFIX.'product_stock s ON s.rowid = b.fk_product_stock'
            .' JOIN '.MAIN_DB_PREFIX.'product_lot p ON p.fk_product = s.fk_product AND p.batch = b.batch'
            .' WHERE b.rowid = '.Access::id($batchId).' AND s.fk_entrepot = '.$warehouseId.' AND s.fk_product = '.$productId
            .' AND p.entity = '.((int) $conf->entity).' AND p.scrapping_date IS NULL'
            ." AND (p.sellby IS NULL OR p.sellby >= '$today') AND (p.eatby IS NULL OR p.eatby >= '$today')"
            ." AND (p.eol_date IS NULL OR p.eol_date >= '".$db->idate(dol_now())."')");
        if (count($rows) !== 1 || !isset($rows[0]->qty, $rows[0]->batch) || ($number !== null && $rows[0]->batch !== $number)) {
            throw new ToolCallException('Lot absent, expiré ou incompatible avec ce produit et cet entrepôt.');
        }
        $available = (float) $rows[0]->qty;
        $drafts = $this->lockedRows('SELECT b.qty FROM '.MAIN_DB_PREFIX.'expeditiondet_batch b'
            .' JOIN '.MAIN_DB_PREFIX.'expeditiondet l ON l.rowid = b.fk_expeditiondet'
            .' JOIN '.MAIN_DB_PREFIX.'expedition e ON e.rowid = l.fk_expedition'
            .' WHERE b.fk_origin_stock = '.$batchId.' AND e.fk_statut = 0');
        foreach ($drafts as $row) {
            $available -= max(0.0, (float) ($row->qty ?? 0));
        }
        return round($available, 8);
    }

    /**
     * @param array<int,float> $picks
     * @param array<int,float> $used Quantités de ce même envoi, non encore enregistrées.
     */
    private function addBatches(\Expedition $shipment, \OrderLine $line, int $warehouseId, array $picks, int $mode, array &$used): void
    {
        if (!isModEnabled('productbatch') || isset($picks[0]) || !in_array($mode, [1, 2], true)) {
            throw new ToolCallException('Sélectionner un lot ou un numéro de série par batch_id via stock_list.');
        }
        $detail = [];
        foreach ($picks as $batchId => $qty) {
            if ($mode === 2 && ($qty !== 1.0 || isset($used[$batchId]))) {
                throw new ToolCallException('Un numéro de série correspond à exactement une unité.');
            }
            $available = $this->availableBatch($batchId, (int) $line->fk_product, $warehouseId);
            $used[$batchId] = ($used[$batchId] ?? 0.0) + $qty;
            if (round($used[$batchId], 8) > round($available, 8)) {
                throw new ToolCallException('Stock du lot insuffisant après prise en compte des brouillons.');
            }
            $detail[] = ['q' => $qty, 'id_batch' => $batchId];
        }
        $batch = ['qty' => array_sum($picks), 'ix_l' => (int) $line->id, 'detail' => $detail];
        if ($shipment->addline_batch($batch, [], $line) <= 0) {
            throw new ToolCallException('Préparation des lots refusée.');
        }
    }

    /**
     * @param array<mixed>|null $lines Lignes de commande et quantités, une entrée par lot.
     * @return array<string,int>
     */
    #[McpTool(name: 'shipment_create', description: 'Créer un brouillon d’expédition sur un entrepôt. Sans lines, prendre tout le reliquat hors services. Pour une sélection partielle, utiliser les line_id de order_get et les batch_id de stock_list (by_batch) pour les produits suivis.')]
    public function createShipment(
        int $order_id,
        int $warehouse_id,
        ?string $delivery_date = null,
        #[Schema(type: 'array', minItems: 1, maxItems: 100, items: [
            'type' => 'object', 'additionalProperties' => false, 'required' => ['line_id', 'quantity'],
            'properties' => [
                'line_id' => ['type' => 'integer', 'minimum' => 1],
                'quantity' => ['type' => 'number', 'exclusiveMinimum' => 0],
                'batch_id' => ['type' => 'integer', 'minimum' => 1],
            ],
        ])]
        ?array $lines = null
    ): array {
        Access::check('expedition', 'creer');
        Access::check('commande', 'lire');
        Access::check('stock', 'lire');
        Access::check('product', 'lire');
        $selected = $lines === null ? null : $this->selection($lines);
        require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
        require_once DOL_DOCUMENT_ROOT.'/expedition/class/expedition.class.php';
        require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
        $id = Access::transaction(function () use ($order_id, $warehouse_id, $delivery_date, $selected): int {
            global $db, $user, $conf;
            $sql = 'SELECT c.rowid FROM '.MAIN_DB_PREFIX.'commande c WHERE c.rowid = '.Access::id($order_id)
                .' AND c.entity = '.((int) $conf->entity).' AND c.fk_statut IN (1,2)'.Access::scope('c.fk_soc').' FOR UPDATE';
            $res = $db->query($sql);
            if (!$res || $res === true || !$db->fetch_object($res)) {
                throw new ToolCallException('Commande validée ou en cours de livraison requise.');
            }
            $db->free($res);
            $order = new \Commande($db);
            if ($order->fetch($order_id) <= 0) {
                throw new ToolCallException('Commande inaccessible.');
            }
            Access::party((int) $order->socid);
            Access::one('SELECT rowid FROM '.MAIN_DB_PREFIX.'entrepot WHERE statut = 1 AND rowid = '
                .Access::id($warehouse_id).' AND entity IN ('.getEntity('stock').')');
            $remaining = self::remaining($order, true);
            if ($selected !== null && array_diff_key($selected, $remaining)) {
                throw new ToolCallException('Sélectionner uniquement des lignes physiques de cette commande.');
            }
            $shipment = new \Expedition($db);
            $shipment->socid = $order->socid;
            $shipment->origin = 'commande';
            $shipment->origin_id = $order_id;
            if ($delivery_date !== null) {
                $shipment->date_delivery = Access::date($delivery_date);
            }
            $usedBatches = [];
            foreach ($order->lines as $line) {
                $lineId = (int) $line->id;
                $left = $remaining[$lineId] ?? 0.0;
                if ($selected === null ? $left <= 0 : !isset($selected[$lineId])) {
                    continue;
                }
                $picks = $selected[$lineId] ?? [0 => $left];
                $quantity = round(array_sum($picks), 8);
                if ($quantity > $left) {
                    throw new ToolCallException('Quantité supérieure au reliquat, brouillons inclus.');
                }
                $batchMode = 0;
                if (!empty($line->fk_product)) {
                    $product = Access::one('SELECT tobatch FROM '.MAIN_DB_PREFIX.'product WHERE rowid = '.Access::id((int) $line->fk_product)
                        .' AND entity IN ('.getEntity('product').')');
                    if (!is_numeric($product['tobatch'])) {
                        throw new ToolCallException('Mode de suivi inconnu.');
                    }
                    $batchMode = (int) $product['tobatch'];
                }
                if ($batchMode) {
                    $this->addBatches($shipment, $line, $warehouse_id, $picks, $batchMode, $usedBatches);
                } elseif (!isset($picks[0]) || count($picks) !== 1 || $shipment->addline($warehouse_id, $lineId, $quantity) <= 0) {
                    throw new ToolCallException('Ligne hors lot ou non expédiable depuis cet entrepôt.');
                }
            }
            if (!$shipment->lines || $shipment->create($user) <= 0) {
                throw new ToolCallException('Aucune quantité restante ou création impossible.');
            }
            return (int) $shipment->id;
        });
        return ['id' => $id, 'status' => 0];
    }

    /** Expedition::fetch_lines regroupe les lignes. Vérifier les lignes physiques que valid() va réellement traiter. */
    private function checkShipment(int $id, int $orderId, bool $checkStock): void
    {
        global $db;
        $lines = $this->lockedRows('SELECT rowid, fk_product, fk_entrepot, fk_elementdet, element_type, fk_parent, qty'
            .' FROM '.MAIN_DB_PREFIX.'expeditiondet WHERE fk_expedition = '.$id.' ORDER BY rowid');
        if (!$lines) {
            throw new ToolCallException('Expédition vide.');
        }
        $order = new \Commande($db);
        if ($order->fetch($orderId) <= 0) {
            throw new ToolCallException('Commande inaccessible.');
        }
        self::remaining($order, true);
        $used = [];
        $serials = [];
        foreach ($lines as $line) {
            $product = Access::id((int) $line->fk_product);
            $warehouse = Access::id((int) $line->fk_entrepot);
            $qty = (float) $line->qty;
            if ($line->element_type !== 'commande' || !empty($line->fk_parent) || !is_finite($qty) || $qty <= 0 || round($qty, 8) !== $qty) {
                throw new ToolCallException('Lignes physiques positives issues d’une commande requises.');
            }
            $products = $this->lockedRows('SELECT p.tobatch FROM '.MAIN_DB_PREFIX.'product p'
                .' JOIN '.MAIN_DB_PREFIX.'commandedet cd ON cd.fk_product = p.rowid'
                .' JOIN '.MAIN_DB_PREFIX.'entrepot w ON w.rowid = '.$warehouse.' AND w.statut = 1 AND w.entity IN ('.getEntity('stock').')'
                .' WHERE p.rowid = '.$product.' AND p.entity IN ('.getEntity('product').') AND p.fk_product_type = 0 AND p.stockable_product = 1'
                .' AND cd.rowid = '.((int) $line->fk_elementdet).' AND cd.fk_commande = '.$orderId.' AND cd.product_type = 0 AND cd.qty > 0'
                .' AND NOT EXISTS (SELECT 1 FROM '.MAIN_DB_PREFIX.'product_association a WHERE a.fk_product_pere = p.rowid)');
            $mode = (int) ($products[0]->tobatch ?? -1);
            if (!in_array($mode, [0, 1, 2], true) || ($mode && !isModEnabled('productbatch'))) {
                throw new ToolCallException('Vérifier la commande, le produit stockable hors kit, les lots et l’entrepôt ouvert.');
            }
            if ($checkStock || $mode) {
                $stock = $this->lockedRows('SELECT reel FROM '.MAIN_DB_PREFIX.'product_stock WHERE fk_product = '.$product.' AND fk_entrepot = '.$warehouse);
                $used[$product][$warehouse] = round(($used[$product][$warehouse] ?? 0.0) + $qty, 8);
                if ($used[$product][$warehouse] > (float) ($stock[0]->reel ?? 0)) {
                    throw new ToolCallException('Stock insuffisant pour valider l’expédition.');
                }
            }
            $batches = $this->lockedRows('SELECT batch, fk_origin_stock, fk_warehouse, qty FROM '.MAIN_DB_PREFIX
                .'expeditiondet_batch WHERE fk_expeditiondet = '.((int) $line->rowid));
            $total = 0.0;
            foreach ($batches as $batch) {
                $batchId = (int) $batch->fk_origin_stock;
                $picked = (float) $batch->qty;
                if (!$mode || !$batch->batch || (int) $batch->fk_warehouse !== $warehouse || !is_finite($picked) || $picked <= 0
                    || round($picked, 8) !== $picked || ($mode === 2 && ($picked !== 1.0 || isset($serials[$product][$batch->batch])))
                    || $this->availableBatch($batchId, $product, $warehouse, $batch->batch) < 0) {
                    throw new ToolCallException('Lot ou numéro de série incompatible ou insuffisant.');
                }
                $serials[$product][$batch->batch] = true;
                $total += $picked;
            }
            if ($mode && (!$batches || round($total - $qty, 8) != 0)) {
                throw new ToolCallException('La répartition par lot ne correspond pas à la quantité expédiée.');
            }
        }
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'shipment_validate', description: 'Valider définitivement un brouillon d’expédition après accord explicite. Confirmer la référence exacte de shipment_get. Dolibarr peut déduire le stock à la validation. Aucun envoi de courriel demandé.')]
    public function validateShipment(int $id, string $expected_ref): array
    {
        return $this->transitionShipment($id, $expected_ref, null);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'shipment_close', description: 'Clôturer un bon validé après confirmation de la livraison réelle et des références du bon et de la commande. Peut sortir le stock et clôturer la commande si la livraison est complète. Refus si facturation automatique.')]
    public function closeShipment(int $id, string $expected_ref, string $expected_order_ref, bool $confirm_delivery): array
    {
        if (!$confirm_delivery || trim($expected_order_ref) === '') {
            throw new ToolCallException('Confirmer la livraison et la commande liée.');
        }
        return $this->transitionShipment($id, $expected_ref, $expected_order_ref);
    }

    /** @return array<string,mixed> */
    private function transitionShipment(int $id, string $expected_ref, ?string $orderRef): array
    {
        $close = $orderRef !== null;
        require_once DOL_DOCUMENT_ROOT.'/expedition/class/expedition.class.php';
        $status = $close ? \Expedition::STATUS_VALIDATED : \Expedition::STATUS_DRAFT;
        global $db;
        Access::check('expedition', 'lire');
        if ($close) {
            Access::check('expedition', 'creer');
            // setClosed() peut clôturer la commande sans contrôler ce droit en interne.
            if (getDolGlobalString('MAIN_USE_ADVANCED_PERMS')) {
                Access::check('commande', 'order_advance', 'close');
            } else {
                Access::check('commande', 'creer');
            }
        } elseif (getDolGlobalString('MAIN_USE_ADVANCED_PERMS')) {
            Access::check('expedition', 'shipping_advance', 'validate');
        } else {
            Access::check('expedition', 'creer');
        }
        Access::check('commande', 'lire');
        Access::check('societe', 'lire');
        Access::check('stock', 'lire');
        Access::check('product', 'lire');
        if (isModEnabled('workflow') && ($close || getDolGlobalString('WORKFLOW_ORDER_CLASSIFY_SHIPPED_SHIPPING'))
            && getDolGlobalString('WORKFLOW_ORDER_AUTOCREATE_INVOICE')) {
            throw new ToolCallException('Cette opération peut automatiquement facturer la commande. Vérifier le workflow dans Dolibarr.');
        }
        $deduct = isModEnabled('stock') && (bool) getDolGlobalString($close ? 'STOCK_CALCULATE_ON_SHIPMENT_CLOSE' : 'STOCK_CALCULATE_ON_SHIPMENT');
        if ($deduct) {
            Access::check('stock', 'mouvement', 'creer');
            if (getDolGlobalString($close ? 'STOCK_CALCULATE_ON_SHIPMENT' : 'STOCK_CALCULATE_ON_SHIPMENT_CLOSE') || getDolGlobalString('STOCK_CALCULATE_ON_BILL')
                || getDolGlobalString('STOCK_CALCULATE_ON_VALIDATE_ORDER')) {
                throw new ToolCallException('Vérifier les règles de déstockage concurrentes dans Dolibarr.');
            }
        }
        require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
        $shipment = new \Expedition($db);
        Access::transaction(function () use ($id, $expected_ref, $shipment, $deduct, $status, $close, $orderRef): int {
            global $conf, $user;
            $rows = $this->lockedRows('SELECT c.rowid AS order_id, c.ref AS order_ref, e.fk_soc, e.ref FROM '.MAIN_DB_PREFIX.'expedition e'
                .' JOIN '.MAIN_DB_PREFIX."element_element el ON el.fk_target = e.rowid AND el.targettype = 'shipping' AND el.sourcetype = 'commande'"
                .' JOIN '.MAIN_DB_PREFIX.'commande c ON c.rowid = el.fk_source AND c.fk_soc = e.fk_soc AND c.entity = e.entity'
                .' WHERE e.rowid = '.Access::id($id).' AND e.entity = '.((int) $conf->entity).' AND e.fk_statut = '.$status
                .' AND c.fk_statut IN (1,2)'.Access::scope('e.fk_soc'));
            if (count($rows) !== 1 || $expected_ref === '' || $rows[0]->ref !== $expected_ref || ($close && $rows[0]->order_ref !== $orderRef)) {
                throw new ToolCallException('Vérifier le statut, la référence du bon et la commande en cours.');
            }
            Access::party((int) $rows[0]->fk_soc);
            $orderId = Access::id((int) $rows[0]->order_id);
            if ($close) {
                Access::checkStockBeforeClose('shipping', $id);
            }
            if (!$close || $deduct) {
                $this->checkShipment($id, $orderId, $deduct || getDolGlobalString('STOCK_MUST_BE_ENOUGH_FOR_SHIPMENT'));
            }
            if ($shipment->fetch($id) <= 0 || (int) $shipment->status !== $status
                || $shipment->origin !== 'commande' || (int) $shipment->origin_id !== $orderId || $shipment->ref !== $expected_ref) {
                throw new ToolCallException('Expédition ou commande modifiée.');
            }
            return $close ? $shipment->setClosed() : $shipment->valid($user);
        });
        return ['id' => $id, 'ref' => $shipment->ref, 'status' => (int) $shipment->status, ($close ? 'stock_on_close' : 'stock_on_validation') => $deduct];
    }
}
