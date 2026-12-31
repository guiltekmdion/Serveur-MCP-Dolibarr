<?php

namespace Dolibarr\McpServer\Tools;

use Mcp\Server\Exception\ToolCallException;
use Dolibarr\McpServer\Access;
use Mcp\Server\Capability\Attribute\McpTool;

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
    #[McpTool(name: 'contract_get', description: 'Contrat et lignes de service avec statut, tarifs et dates. Pagination appliquée aux lignes.')]
    public function contract(int $id, int $limit = 25, int $offset = 0): array
    {
        $sql = $this->query('contrat', 'd.statut AS status, d.date_contrat, d.signed_status');
        $data = Access::one($sql.' AND d.rowid = '.Access::id($id));
        $data['lines'] = Access::rows('SELECT rowid AS id, fk_product AS product_id, statut AS status, description,'
            .' date_ouverture_prevue, date_ouverture, date_fin_validite, date_cloture, qty, subprice, tva_tx, total_ht, total_ttc'
            .' FROM '.MAIN_DB_PREFIX.'contratdet WHERE fk_contrat = '.$id.' ORDER BY rowid', $limit, $offset);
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
    #[McpTool(name: 'contract_create', description: 'Créer un contrat brouillon avec une ligne de service HT, TVA en %, dates AAAA-MM-JJ. Les commerciaux de signature et suivi sont par défaut l’utilisateur courant.')]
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
        ?int $followup_user_id = null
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
        $id = Access::transaction(function () use ($contract, $user, $description, $unit_price_ht, $quantity, $vat_rate, $from, $until): int {
            if ($contract->fetch_thirdparty() <= 0 || $contract->create($user) <= 0 || !$contract->thirdparty) {
                throw new ToolCallException('Création du contrat impossible.');
            }
            $contract->societe = $contract->thirdparty;
            if ($contract->addline($description, $unit_price_ht, $quantity, $vat_rate, 0, 0, 0, 0, $from, $until) <= 0) {
                throw new ToolCallException('Création de la ligne du contrat impossible.');
            }
            return (int) $contract->id;
        });
        return ['id' => $id, 'status' => 0];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'shipment_list', description: 'Lister les expéditions par tiers, dates et numéros de suivi inclus.')]
    public function shipments(?int $thirdparty_id = null, int $limit = 25, int $offset = 0): array
    {
        $sql = $this->query('expedition', 'd.fk_statut AS status, d.date_expedition, d.date_delivery, d.tracking_number', $thirdparty_id);
        return Access::rows($sql.' ORDER BY d.rowid DESC', $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'shipment_get', description: 'Consulter une expédition et ses lignes avec quantités et entrepôts. Pagination appliquée aux lignes.')]
    public function shipment(int $id, int $limit = 25, int $offset = 0): array
    {
        $sql = $this->query('expedition', 'd.fk_statut AS status, d.date_expedition, d.date_delivery, d.tracking_number');
        $data = Access::one($sql.' AND d.rowid = '.Access::id($id));
        $data['lines'] = Access::rows('SELECT rowid AS id, fk_product AS product_id, fk_entrepot AS warehouse_id,'
            .' element_type, fk_elementdet AS source_line_id, qty, description FROM '.MAIN_DB_PREFIX
            .'expeditiondet WHERE fk_expedition = '.$id.' ORDER BY rang, rowid', $limit, $offset);
        return $data;
    }

    /** @return array<string,int> */
    #[McpTool(name: 'shipment_create', description: 'Préparer un brouillon pour tous les produits physiques d’une commande validée sans expédition. Un entrepôt ouvert, hors lots, livraison facultative AAAA-MM-JJ.')]
    public function createShipment(int $order_id, int $warehouse_id, ?string $delivery_date = null): array
    {
        Access::check('expedition', 'creer');
        Access::check('commande', 'lire');
        Access::check('stock', 'lire');
        Access::check('produit', 'lire');
        require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
        require_once DOL_DOCUMENT_ROOT.'/expedition/class/expedition.class.php';
        require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
        $id = Access::transaction(function () use ($order_id, $warehouse_id, $delivery_date): int {
            global $db, $user, $conf;
            $sql = 'SELECT c.rowid FROM '.MAIN_DB_PREFIX.'commande c WHERE c.rowid = '.Access::id($order_id)
                .' AND c.entity = '.((int) $conf->entity).' AND c.fk_statut = 1'.Access::scope('c.fk_soc').' FOR UPDATE';
            $res = $db->query($sql);
            if (!$res || $res === true || !$db->fetch_object($res)) {
                throw new ToolCallException('Commande validée de l’entité courante requise.');
            }
            $db->free($res);
            $order = new \Commande($db);
            if ($order->fetch($order_id) <= 0) {
                throw new ToolCallException('Commande inaccessible.');
            }
            Access::party((int) $order->socid);
            Access::one('SELECT rowid FROM '.MAIN_DB_PREFIX.'entrepot WHERE statut = 1 AND rowid = '
                .Access::id($warehouse_id).' AND entity IN ('.getEntity('stock').')');
            $linked = Access::rows('SELECT rowid FROM '.MAIN_DB_PREFIX."element_element WHERE sourcetype = 'commande'"
                ." AND targettype IN ('shipping','expedition') AND fk_source = ".$order_id, 1);
            if ($linked['count']) {
                throw new ToolCallException('Cette commande a déjà une expédition.');
            }
            $shipment = new \Expedition($db);
            $shipment->socid = $order->socid;
            $shipment->origin = 'commande';
            $shipment->origin_id = $order_id;
            if ($delivery_date !== null) {
                $shipment->date_delivery = Access::date($delivery_date);
            }
            foreach ($order->lines as $line) {
                if ((int) $line->product_type !== 0 || (float) $line->qty <= 0) {
                    continue;
                }
                if (!empty($line->fk_product)) {
                    Access::one('SELECT rowid FROM '.MAIN_DB_PREFIX.'product WHERE rowid = '.Access::id((int) $line->fk_product)
                        .' AND entity IN ('.getEntity('product').') AND tobatch = 0');
                }
                if ($shipment->addline($warehouse_id, (int) $line->id, (float) $line->qty) <= 0) {
                    throw new ToolCallException('Ligne non expédiable depuis cet entrepôt.');
                }
            }
            if (!$shipment->lines || $shipment->create($user) <= 0) {
                throw new ToolCallException('Aucune ligne expédiable ou création impossible.');
            }
            return (int) $shipment->id;
        });
        return ['id' => $id, 'status' => 0];
    }
}
