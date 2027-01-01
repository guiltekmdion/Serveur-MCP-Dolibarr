<?php

namespace Dolibarr\McpServer\Tools;

use Dolibarr\McpServer\Access;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Capability\Attribute\Schema;
use Mcp\Server\Exception\ToolCallException;

/** Un seul circuit. Reception::valid ou setClosed gère le stock, jamais dispatchProduct en parallèle. */
final class ReceptionTools
{
    public static function allowed(string $name): bool
    {
        if (!Access::can('societe', 'lire') || !Access::can('fournisseur', 'commande', 'lire')
            || !Access::can('reception', 'lire') || !Access::can('stock', 'lire') || !Access::can('product', 'lire')) {
            return false;
        }
        if ($name === 'supplier_reception_list' || $name === 'supplier_reception_get') {
            return true;
        }
        if (!Access::can('reception', 'creer') || Access::readOnly()) {
            return false;
        }
        return match ($name) {
            'supplier_reception_create' => true,
            'supplier_reception_validate' => (!getDolGlobalInt('MAIN_USE_ADVANCED_PERMS') || Access::can('reception', 'reception_advance', 'validate'))
                && (!getDolGlobalInt('STOCK_CALCULATE_ON_RECEPTION') || Access::can('stock', 'mouvement', 'creer')),
            'supplier_reception_close' => !getDolGlobalInt('STOCK_CALCULATE_ON_RECEPTION_CLOSE') || Access::can('stock', 'mouvement', 'creer'),
            default => false,
        };
    }

    private function check(string $action): void
    {
        if (!self::allowed('supplier_reception_'.$action)) {
            throw new ToolCallException('Accès aux réceptions refusé.');
        }
    }

    private function scope(): string
    {
        global $conf;
        return ' FROM '.MAIN_DB_PREFIX.'reception r JOIN '.MAIN_DB_PREFIX.'element_element e'
            ." ON e.fk_target = r.rowid AND e.targettype = 'reception' AND e.sourcetype = 'order_supplier'"
            .' JOIN '.MAIN_DB_PREFIX.'commande_fournisseur o ON o.rowid = e.fk_source AND o.entity = r.entity AND o.fk_soc = r.fk_soc'
            .' JOIN '.MAIN_DB_PREFIX.'societe s ON s.rowid = r.fk_soc AND s.entity IN ('.getEntity('societe').')'
            .' WHERE r.entity = '.(int) $conf->entity.Access::scope('r.fk_soc');
    }

    /** @return array{count:int,rows:list<array<string,mixed>>} */
    #[McpTool(name: 'supplier_reception_list', description: 'Lister les bons de réception liés aux commandes fournisseurs, brouillons inclus.')]
    public function listing(?int $order_id = null, ?int $supplier_id = null, int $limit = 25, int $offset = 0): array
    {
        $this->check('list');
        $sql = 'SELECT r.rowid AS id, r.ref, r.ref_supplier AS supplier_ref, o.rowid AS order_id, r.fk_soc AS supplier_id,'
            .' r.fk_statut AS status, r.date_reception AS received_at'.$this->scope();
        if ($supplier_id !== null) {
            $sql .= ' AND r.fk_soc = '.Access::id($supplier_id);
        }
        if ($order_id !== null) {
            $sql .= ' AND o.rowid = '.Access::id($order_id);
        }
        return Access::rows($sql.' ORDER BY r.rowid DESC', $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'supplier_reception_get', description: 'Relire le bon de réception, sa commande, ses lignes et l’effet stock. Utiliser revision après vérification avant validation ou clôture.')]
    public function get(int $id): array
    {
        $this->check('get');
        return $this->read($id, false);
    }

    /** @return array<string,mixed> */
    private function read(int $id, bool $lock): array
    {
        $sql = 'SELECT r.rowid AS id, r.ref, r.ref_supplier AS supplier_ref, r.fk_statut AS status, r.fk_soc AS supplier_id,'
            .' o.rowid AS order_id, o.ref AS order_ref, o.fk_statut AS order_status'.$this->scope().' AND r.rowid = '.Access::id($id);
        $result = Access::rows($sql, 2, 0, $lock);
        if ($result['count'] !== 1) {
            throw new ToolCallException('Bon inaccessible ou origine ambiguë.');
        }
        $data = $result['rows'][0];
        $sql = 'SELECT b.rowid AS id, b.fk_element AS order_id, b.fk_elementdet AS line_id, b.fk_product AS product_id,'
            .' b.fk_entrepot AS warehouse_id, b.qty AS quantity, b.batch, b.cost_price'
            .' FROM '.MAIN_DB_PREFIX.'receptiondet_batch b WHERE b.fk_reception = '.$id.' ORDER BY b.rowid';
        $data['lines'] = Access::rows($sql, 100, 0, $lock)['rows'];
        if (Access::rows($sql, 1, 100, $lock)['count']) {
            throw new ToolCallException('Bon de plus de 100 lignes. Consulter Dolibarr.');
        }
        $data['stock_on_validation'] = (bool) getDolGlobalInt('STOCK_CALCULATE_ON_RECEPTION');
        $data['stock_on_close'] = (bool) getDolGlobalInt('STOCK_CALCULATE_ON_RECEPTION_CLOSE');
        $data['revision'] = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        return $data;
    }

    /** Vérifier la commande et la quantité non réservée, brouillons compris. */
    private function checkLine(int $order, int $line, float $qty, int $warehouse, ?int $existing = null, ?int $product = null): float
    {
        $sql = 'SELECT d.qty, d.total_ht FROM '.MAIN_DB_PREFIX.'commande_fournisseurdet d'
            .' JOIN '.MAIN_DB_PREFIX.'product p ON p.rowid = d.fk_product AND p.entity IN ('.getEntity('product').')'
            .' WHERE d.fk_commande = '.Access::id($order).' AND d.rowid = '.Access::id($line)
            .' AND d.product_type = 0 AND p.fk_product_type = 0 AND p.tobatch = 0 AND d.qty > 0 AND d.total_ht >= 0'
            .($product === null ? '' : ' AND d.fk_product = '.Access::id($product));
        $row = Access::rows($sql, 1, 0, true)['rows'][0] ?? [];
        if (!is_numeric($row['qty'] ?? null) || !is_numeric($row['total_ht'] ?? null) || $qty <= 0 || !is_finite($qty)) {
            throw new ToolCallException('Vérifier la ligne de commande et la quantité. Traiter les lots ou séries dans Dolibarr.');
        }
        Access::one('SELECT rowid FROM '.MAIN_DB_PREFIX.'entrepot WHERE statut = 1 AND rowid = '.Access::id($warehouse)
            .' AND entity IN ('.getEntity('stock').')');
        $picked = 'SELECT SUM(b.qty) AS qty FROM '.MAIN_DB_PREFIX.'receptiondet_batch b WHERE b.fk_element = '.$order
            .' AND b.fk_elementdet = '.$line.' AND b.qty > 0'.($existing === null ? '' : ' AND b.rowid <> '.$existing);
        $used = Access::one($picked)['qty'];
        if (round($qty + (is_numeric($used) ? (float) $used : 0), 8) > round((float) $row['qty'], 8)) {
            throw new ToolCallException('Reliquat dépassé, autres bons et brouillons compris.');
        }
        return (float) price2num((float) $row['total_ht'] / (float) $row['qty'], 'MU');
    }

    private function classes(): void
    {
        require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.commande.class.php';
        require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.commande.dispatch.class.php';
        require_once DOL_DOCUMENT_ROOT.'/product/stock/class/productlot.class.php';
        require_once DOL_DOCUMENT_ROOT.'/reception/class/reception.class.php';
    }

    /**
     * @param array<mixed> $lines Produits sélectionnés pour ce bon.
     * @return array<string,mixed>
     */
    #[McpTool(name: 'supplier_reception_create', description: 'Préparer un bon de réception partiel ou complet pour une commande passée. Indiquer un entrepôt, la référence unique du bon fournisseur et les lignes de supplier_get. Produits hors lots.')]
    public function create(int $order_id, string $expected_ref, int $warehouse_id, string $supplier_ref,
        #[Schema(type: 'array', minItems: 1, maxItems: 100, items: [
            'type' => 'object', 'additionalProperties' => false, 'required' => ['line_id', 'quantity'],
            'properties' => ['line_id' => ['type' => 'integer', 'minimum' => 1], 'quantity' => ['type' => 'number', 'exclusiveMinimum' => 0]],
        ])] array $lines
    ): array {
        $this->check('create');
        $this->classes();
        $ref = Access::text($supplier_ref, 30);
        if (!array_is_list($lines) || !$lines || count($lines) > 100) {
            throw new ToolCallException('Une à cent lignes requises.');
        }
        $id = Access::transaction(function () use ($order_id, $expected_ref, $warehouse_id, $ref, $lines): int {
            global $db, $user, $conf;
            $sql = 'SELECT o.ref, o.fk_soc FROM '.MAIN_DB_PREFIX.'commande_fournisseur o JOIN '.MAIN_DB_PREFIX.'societe s ON s.rowid = o.fk_soc'
                .' WHERE o.rowid = '.Access::id($order_id).' AND o.entity = '.(int) $conf->entity.' AND o.fk_statut IN (3,4)'
                .' AND s.entity IN ('.getEntity('societe').') AND s.status = 1 AND s.fournisseur = 1'.Access::scope('o.fk_soc');
            $order = Access::rows($sql, 1, 0, true)['rows'][0] ?? [];
            if (($order['ref'] ?? null) !== $expected_ref || !is_numeric($order['fk_soc'] ?? null)) {
                throw new ToolCallException('Relire la commande passée et sa référence.');
            }
            $vendor = (int) $order['fk_soc'];
            $duplicates = 'SELECT rowid FROM '.MAIN_DB_PREFIX.'reception WHERE entity = '.(int) $conf->entity
                .' AND fk_soc = '.$vendor." AND LOWER(TRIM(ref_supplier)) = LOWER('".$db->escape($ref)."')";
            if (Access::rows($duplicates, 1, 0, true)['count']) {
                throw new ToolCallException('Cette référence de bon fournisseur existe déjà.');
            }
            $doc = new \Reception($db);
            $doc->socid = $vendor;
            $doc->origin = 'order_supplier';
            $doc->origin_id = $order_id;
            $doc->ref_supplier = $ref;
            $doc->date_reception = dol_now();
            $seen = [];
            foreach ($lines as $item) {
                if (!is_array($item) || count($item) !== 2 || !is_int($item['line_id'] ?? null)
                    || (!is_float($item['quantity'] ?? null) && !is_int($item['quantity'] ?? null)) || isset($seen[$item['line_id']])) {
                    throw new ToolCallException('Ligne dupliquée ou invalide.');
                }
                $line = $item['line_id'];
                $seen[$line] = true;
                $qty = (float) $item['quantity'];
                $cost = $this->checkLine($order_id, $line, $qty, $warehouse_id);
                if ($doc->addline($warehouse_id, $line, $qty, cost_price: $cost) < 0) {
                    throw new ToolCallException('Ligne de réception refusée.');
                }
            }
            return $doc->create($user);
        });
        return $this->get($id);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'supplier_reception_validate', description: 'Valider après accord humain un bon de réception relu avec supplier_reception_get. La validation peut augmenter le stock.')]
    public function validate(int $id, string $expected_ref, string $revision): array
    {
        return $this->advance($id, $expected_ref, $revision, false);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'supplier_reception_close', description: 'Clôturer après accord un bon de réception validé, en confirmant référence et révision relues. La clôture peut augmenter le stock selon le paramétrage.')]
    public function close(int $id, string $expected_ref, string $revision): array
    {
        return $this->advance($id, $expected_ref, $revision, true);
    }

    /** @return array<string,mixed> */
    private function advance(int $id, string $expectedRef, string $revision, bool $close): array
    {
        $this->check($close ? 'close' : 'validate');
        $this->classes();
        Access::transaction(function () use ($id, $expectedRef, $revision, $close): int {
            global $db, $user;
            $data = $this->read($id, true);
            $doc = new \Reception($db);
            if ($data['ref'] !== $expectedRef || $data['revision'] !== $revision || !is_array($data['lines']) || !$data['lines']
                || $data['stock_on_validation'] && $data['stock_on_close']
                || $doc->fetch($id) <= 0 || (int) $doc->status !== (int) $close
                || !is_numeric($data['order_id']) || (int) $doc->origin_id !== (int) $data['order_id']
                || !is_numeric($data['order_status']) || !in_array((int) $data['order_status'], $close ? [4,5] : [3,4], true)) {
                throw new ToolCallException('Relire le bon, la commande et les options de mise en stock.');
            }
            if ($close) {
                Access::checkStockBeforeClose('reception', $id);
            }
            foreach ($data['lines'] as $line) {
                if (!is_array($line) || !empty($line['batch']) || !is_numeric($line['id']) || !is_numeric($line['order_id'])
                    || (int) $line['order_id'] !== (int) $doc->origin_id || !is_numeric($line['product_id'])
                    || !is_numeric($line['line_id']) || !is_numeric($line['quantity']) || !is_numeric($line['warehouse_id'])) {
                    throw new ToolCallException('Bon incompatible. Vérifier ses lignes dans Dolibarr.');
                }
                $this->checkLine((int) $doc->origin_id, (int) $line['line_id'], (float) $line['quantity'], (int) $line['warehouse_id'], (int) $line['id'], (int) $line['product_id']);
            }
            return $close ? $doc->setClosed() : $doc->valid($user);
        });
        return $this->get($id);
    }
}
