<?php

namespace Dolibarr\McpServer\Tools;

use Dolibarr\McpServer\Access;
use Dolibarr\McpServer\Limits;
use Dolibarr\McpServer\Selection;
use Dolibarr\McpServer\ToolRegistry;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Exception\ToolCallException;

/** Les opérations portent sur un seul contrat verrouillé, avec ses lignes natives. */
final class ContractTools
{
    public function load(int $id, string $ref, string $right, bool $draft, bool $lock = true): \Contrat
    {
        global $db, $conf;
        Access::check('contrat', 'lire');
        Access::check('contrat', $right);
        require_once DOL_DOCUMENT_ROOT.'/contrat/class/contrat.class.php';
        require_once DOL_DOCUMENT_ROOT.'/core/lib/price.lib.php';
        $sql = 'SELECT rowid, fk_soc FROM '.MAIN_DB_PREFIX.'contrat WHERE rowid = '.Access::id($id)
            .' AND entity = '.((int) $conf->entity).Access::scope('fk_soc');
        $locked = Access::rows($sql, 1, 0, $lock)['rows'][0] ?? throw new ToolCallException('Contrat inaccessible.');
        if (!is_numeric($locked['fk_soc'])) {
            throw new ToolCallException('Tiers du contrat introuvable.');
        }
        $lines = Access::rows('SELECT rowid, multicurrency_code FROM '.MAIN_DB_PREFIX.'contratdet WHERE fk_contrat = '.$id.' ORDER BY rowid', 100, 0, $lock);
        Access::party((int) $locked['fk_soc']);
        foreach ($lines['rows'] as $row) {
            if (!empty($row['multicurrency_code']) && $row['multicurrency_code'] !== getDolCurrency()) {
                throw new ToolCallException('Seuls les contrats en devise société sont pris en charge.');
            }
        }
        $c = new \Contrat($db);
        if ($lines['count'] === 100 || $c->fetch($id) <= 0 || count($c->lines) !== $lines['count']
            || $ref === '' || $c->ref !== $ref || (int) $c->status !== ($draft ? \Contrat::STATUS_DRAFT : \Contrat::STATUS_VALIDATED)
            || $c->fetch_thirdparty() <= 0 || !$c->thirdparty) {
            throw new ToolCallException('Relire la référence, le statut et les lignes du contrat (99 au maximum).');
        }
        if ($draft && $c->signed_status) {
            throw new ToolCallException('Brouillon déjà signé. Vérifier le contrat dans Dolibarr.');
        }
        $c->societe = $c->thirdparty;
        return $c;
    }

    private function line(\Contrat $c, int $id, int ...$statuses): \ContratLigne
    {
        foreach ($c->lines as $line) {
            if ((int) $line->id === Access::id($id) && in_array((int) $line->statut, $statuses, true)) {
                return $line;
            }
        }
        throw new ToolCallException('Ligne absente de ce contrat ou statut incompatible.');
    }

    /** @return array<string,int> */
    #[McpTool(name: 'contract_save_line', description: 'Ajouter (add) ou remplacer (update avec line_id) une ligne de brouillon. Prix HT, TVA et dates contractuels. Sans end, aucune fin prévue. Pour un service du catalogue, fournir product_id et expected_product_ref sans changer le service lié.')]
    public function save(int $id, string $expected_ref, string $action, string $description, float $unit_price_ht, float $quantity, float $vat_rate, string $start, ?string $end = null, ?int $line_id = null, ?int $product_id = null, ?string $expected_product_ref = null): array
    {
        if ($action !== ($line_id === null ? 'add' : 'update')) {
            throw new ToolCallException('Vérifier action et line_id.');
        }
        $saved = Access::transaction(function () use ($id, $expected_ref, $line_id, $description, $unit_price_ht, $quantity, $vat_rate, $start, $end, $product_id, $expected_product_ref): int {
            $c = $this->load($id, $expected_ref, 'creer', true);
            return $this->saveLine($c, $line_id, $description, $unit_price_ht, $quantity, $vat_rate, $start, $end, $product_id, $expected_product_ref);
        });
        return ['id' => $id, 'line_id' => $saved];
    }

    private function saveLine(\Contrat $c, ?int $lineId, string $description, float $price, float $qty, float $vat, string $start, ?string $end, ?int $productId, ?string $productRef): int
    {
        $from = Access::date($start);
        $until = $end === null ? 0 : Access::date($end);
        $description = Access::text($description, 4000);
        if (($until && $until < $from) || !is_finite($qty) || $qty <= 0 || !is_finite($price) || $price < 0
            || !is_finite($vat) || $vat < 0 || $vat > 100) {
            throw new ToolCallException('Vérifier dates, quantité, prix et TVA.');
        }
        $product = Selection::contractService($productId, $productRef);
        if ($lineId === null) {
            if (count($c->lines) >= 99) {
                throw new ToolCallException('Terminer ce contrat dans Dolibarr.');
            }
            return $c->addline($description, $price, $qty, $vat, 0, 0, $product, 0, $from, $until);
        }
        $line = $this->line($c, $lineId, \ContratLigne::STATUS_INITIAL);
        if ((int) $line->fk_product !== $product || $line->fk_fournprice || $line->info_bits || $line->fk_unit || $line->vat_src_code
            || (float) $line->localtax1_tx || (float) $line->localtax2_tx || $line->date_start_real || $line->date_end_real) {
            throw new ToolCallException('Utiliser une prestation simple, sans changer le service lié.');
        }
        $ok = $c->updateline($lineId, $description, $price, $qty, (float) $line->remise_percent,
            $from, $until, $vat, pa_ht: (float) $line->pa_ht, rang: (int) $line->rang);
        return $ok > 0 ? $lineId : -1;
    }

    private function editable(int $id, string $ref, string $revision, bool $draft = false): \Contrat
    {
        $c = $this->load($id, $ref, 'creer', $draft);
        if ($c->signed_status) {
            throw new ToolCallException('Contrat signé. Traiter un avenant dans Dolibarr.');
        }
        $current = (new FulfillmentTools())->contract($id);
        if ($revision !== ($current['revision'] ?? null)) {
            throw new ToolCallException('Contrat modifié. Relire contract_get et confirmer à nouveau.');
        }
        return $c;
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'contract_update_header', description: 'Changer customer_ref ou contract_date (AAAA-MM-JJ) sur un contrat non signé. Un champ par appel. draft=true sur brouillon. expected_revision vient de contract_get.')]
    public function header(int $id, string $expected_ref, string $expected_revision, ?string $customer_ref = null, ?string $contract_date = null, bool $draft = false): array
    {
        if (($customer_ref === null) === ($contract_date === null)) {
            throw new ToolCallException('Préciser uniquement customer_ref ou contract_date.');
        }
        Access::transaction(function () use ($id, $expected_ref, $expected_revision, $customer_ref, $contract_date, $draft): int {
            global $user;
            $c = $this->editable($id, $expected_ref, $expected_revision, $draft);
            $c->oldcopy = dol_clone($c, 2);
            if ($customer_ref !== null) {
                return $c->setValueFrom('ref_customer', Access::text($customer_ref), '', null, 'text', '', $user, 'CONTRACT_MODIFY');
            }
            return $c->setValueFrom('date_contrat', Access::date((string) $contract_date), '', null, 'date', '', $user, 'CONTRACT_MODIFY');
        });
        return (new FulfillmentTools())->contract($id);
    }

    private function verifyAmount(int $id, string $ref, float $expected): void
    {
        $updated = $this->load($id, $ref, 'creer', false);
        $this->confirmTotal($updated, $expected);
        Limits::contract($updated->lines);
    }

    private const BILLING_NOTICE = 'Les factures et modèles récurrents restent inchangés. Vérifier séparément la facturation.';

    /** Un ancien modèle peut ne porter que le lien d’en-tête, sans rattachement fiable des prestations. */
    private function requireSuspended(int $id, ?int $lineId = null): void
    {
        $p = MAIN_DB_PREFIX;
        $direct = "SELECT d.rowid FROM {$p}contratdet c JOIN {$p}facturedet_rec d ON d.fk_contract_line = c.rowid"
            ." LEFT JOIN {$p}facture_rec t ON t.rowid = d.fk_facture WHERE c.fk_contrat = $id AND COALESCE(t.suspended, 0) <> 1"
            .($lineId === null ? '' : " AND c.rowid = $lineId");
        $linked = "SELECT e.rowid FROM {$p}element_element e LEFT JOIN {$p}facture_rec t"
            ." ON t.rowid = CASE WHEN e.sourcetype = 'contrat' THEN e.fk_target ELSE e.fk_source END"
            ." LEFT JOIN {$p}facturedet_rec d ON d.fk_facture = t.rowid"
            ." LEFT JOIN {$p}contratdet c ON c.rowid = d.fk_contract_line AND c.fk_contrat = $id"
            ." WHERE ((e.sourcetype = 'contrat' AND e.fk_source = $id AND e.targettype = 'facturerec')"
            ." OR (e.targettype = 'contrat' AND e.fk_target = $id AND e.sourcetype = 'facturerec'))"
            ." AND COALESCE(t.suspended, 0) <> 1".($lineId === null ? '' : ' AND c.rowid IS NULL');
        if (Access::rows($direct, 1, 0, true)['count'] || Access::rows($linked, 1, 0, true)['count']) {
            throw new ToolCallException('Vérifier et suspendre d’abord le modèle récurrent lié. Aucun changement sur le contrat.');
        }
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'contract_add_service', description: 'Ajouter une prestation initiale sans l’activer sur un contrat validé non signé. Prix HT, TVA en %, dates AAAA-MM-JJ. Pour le catalogue, fournir product_id et expected_product_ref. Reprendre revision de contract_get et confirmer le TTC de toutes les lignes APRÈS ajout. Aucun modèle modifié.')]
    public function addService(int $id, string $expected_ref, string $expected_revision, float $expected_total_ttc, string $description, float $quantity, float $unit_price_ht, float $vat_rate, string $start, ?string $end = null, ?int $product_id = null, ?string $expected_product_ref = null): array
    {
        $saved = Access::transaction(function () use ($id, $expected_ref, $expected_revision, $expected_total_ttc, $description, $quantity, $unit_price_ht, $vat_rate, $start, $end, $product_id, $expected_product_ref): int {
            $c = $this->editable($id, $expected_ref, $expected_revision);
            $lineId = $this->saveLine($c, null, $description, $unit_price_ht, $quantity, $vat_rate, $start, $end, $product_id, $expected_product_ref);
            if ($lineId <= 0) {
                throw new ToolCallException('Ajout de prestation refusé.');
            }
            $this->verifyAmount($id, $expected_ref, $expected_total_ttc);
            return $lineId;
        });
        return ['id' => $id, 'line_id' => $saved, 'line_status' => 0, 'total_ttc' => $expected_total_ttc, 'warning' => self::BILLING_NOTICE];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'contract_amend_service', description: 'Modifier quantité, prix unitaire HT ou fin prévue end (AAAA-MM-JJ, aujourd’hui ou après) d’une prestation initiale ou active sur contrat validé non signé. Reprendre revision de contract_get et confirmer le TTC de toutes les lignes APRÈS modification. Historique en note privée. Suspendre d’abord le modèle récurrent lié.')]
    public function amend(int $id, int $line_id, string $expected_ref, string $expected_revision, float $expected_total_ttc, ?float $quantity = null, ?float $unit_price_ht = null, ?string $end = null): array
    {
        if (($quantity === null && $unit_price_ht === null && $end === null)
            || ($quantity !== null && (!is_finite($quantity) || $quantity <= 0))
            || ($unit_price_ht !== null && (!is_finite($unit_price_ht) || $unit_price_ht < 0))) {
            throw new ToolCallException('Préciser une quantité positive, un prix HT positif ou nul ou une nouvelle date de fin.');
        }
        Access::transaction(function () use ($id, $line_id, $expected_ref, $expected_revision, $expected_total_ttc, $quantity, $unit_price_ht, $end): int {
            global $user;
            $c = $this->editable($id, $expected_ref, $expected_revision);
            $line = $this->line($c, $line_id, \ContratLigne::STATUS_INITIAL, \ContratLigne::STATUS_OPEN);
            $this->requireSuspended($id, $line_id);
            if ($line->fk_fournprice || $line->info_bits || $line->fk_unit || $line->vat_src_code
                || (float) $line->localtax1_tx || (float) $line->localtax2_tx || $line->date_end_real) {
                throw new ToolCallException('Modifier cette ligne complexe dans Dolibarr.');
            }
            if ($line->fk_product) {
                if (!ToolRegistry::available('product_get')) {
                    throw new ToolCallException('Consultation du catalogue requise.');
                }
                Access::one('SELECT p.rowid FROM '.MAIN_DB_PREFIX.'product p WHERE '.Selection::productScope(true)
                    .' AND p.fk_product_type = 1 AND p.rowid = '.Access::id((int) $line->fk_product), true);
            }
            $qty = $quantity ?? (float) $line->qty;
            $price = $unit_price_ht ?? (float) $line->subprice;
            $oldEnd = $line->date_end ? dol_print_date($line->date_end, '%Y-%m-%d') : '';
            $until = $end === null ? (int) $line->date_end : Access::date($end);
            if (($end !== null && ($end < dol_print_date(dol_now(), '%Y-%m-%d') || $until < max((int) $line->date_start, (int) $line->date_start_real)))
                || ($qty === (float) $line->qty && $price === (float) $line->subprice && ($end === null || $end === $oldEnd))) {
                throw new ToolCallException('Aucune modification ou nouvelle échéance incompatible.');
            }
            $raw = Access::one('SELECT buy_price_ht, fk_remise_except FROM '.MAIN_DB_PREFIX.'contratdet WHERE rowid = '.$line_id);
            $cost = $raw['buy_price_ht'] ?? 0;
            if ($raw['fk_remise_except'] || !is_numeric($cost) || $c->updateline($line_id, (string) $line->desc, $price, $qty, (float) $line->remise_percent,
                (int) $line->date_start, $until, (float) $line->tva_tx, date_start_real: (int) $line->date_start_real,
                pa_ht: (float) $cost, rang: (int) $line->rang) <= 0) {
                throw new ToolCallException('Modification de prestation impossible.');
            }
            $this->verifyAmount($id, $expected_ref, $expected_total_ttc);
            $after = Access::one('SELECT buy_price_ht, qty, subprice FROM '.MAIN_DB_PREFIX.'contratdet WHERE rowid = '.$line_id);
            if (!is_numeric($after['buy_price_ht']) || !is_numeric($after['qty']) || !is_numeric($after['subprice'])
                || (float) $after['buy_price_ht'] !== (float) $cost || (float) $after['qty'] !== $qty || (float) $after['subprice'] !== $price) {
                throw new ToolCallException('Coût, quantité ou prix altéré par le recalcul. Vérifier dans Dolibarr.');
            }
            $entry = sprintf('[MCP %s utilisateur %d] Ligne %d, quantité %s → %s, prix HT %s → %s, fin prévue %s → %s',
                dol_print_date(dol_now(), '%Y-%m-%d %H:%M:%S'), $user->id, $line_id, (float) $line->qty, $qty, (float) $line->subprice, $price,
                $oldEnd ?: 'sans fin', ($end ?? $oldEnd) ?: 'sans fin');
            $note = (string) $c->note_private;
            $note .= ($note === '' ? '' : "\n").$entry;
            if (strlen($note) > 65535 || $c->update_note($note, '_private') <= 0) {
                throw new ToolCallException('Impossible de conserver l’historique sur la note privée.');
            }
            return $line_id;
        });
        return ['id' => $id, 'line_id' => $line_id, 'total_ttc' => $expected_total_ttc, 'warning' => self::BILLING_NOTICE];
    }

    /** @return array<string,int> */
    #[McpTool(name: 'contract_remove_line', description: 'Retirer une ligne initiale d’un contrat brouillon après accord sur sa référence, son identifiant et son montant TTC. Conserver au moins une ligne.')]
    public function remove(int $id, int $line_id, string $expected_ref, float $expected_line_ttc): array
    {
        global $user;
        Access::transaction(function () use ($id, $line_id, $expected_ref, $expected_line_ttc, $user): int {
            $c = $this->load($id, $expected_ref, 'creer', true);
            $line = $this->line($c, $line_id, \ContratLigne::STATUS_INITIAL);
            if (count($c->lines) < 2 || (float) $line->total_ttc !== $expected_line_ttc) {
                throw new ToolCallException('Vérifier le montant de la ligne et conserver une prestation.');
            }
            return $c->deleteLine($line_id, $user);
        });
        return ['id' => $id, 'deleted_line_id' => $line_id];
    }

    private function confirmTotal(\Contrat $c, float $expected): void
    {
        if (!$c->lines || (float) price2num(array_sum(array_column($c->lines, 'total_ttc')), 'MT') !== $expected) {
            throw new ToolCallException('Relire toutes les lignes et confirmer leur total TTC.');
        }
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'contract_validate', description: 'Après accord sur la référence et le TTC de toutes les lignes, valider le contrat brouillon, sans activer les services. Le tiers peut devenir client.')]
    public function validate(int $id, string $expected_ref, float $expected_total_ttc): array
    {
        global $user;
        Access::transaction(function () use ($id, $expected_ref, $expected_total_ttc, $user): int {
            $c = $this->load($id, $expected_ref, 'creer', true);
            $this->confirmTotal($c, $expected_total_ttc);
            Limits::contract($c->lines);
            return $c->validate($user);
        });
        return (new FulfillmentTools())->contract($id);
    }

    /** @return array<string,int> */
    #[McpTool(name: 'contract_service', description: 'Après accord, activer (activate) une ligne initiale ou arrêter (stop) une ligne active de contrat validé. Date effective AAAA-MM-JJ, fin prévue conservée. Avant arrêt, suspendre le modèle récurrent lié.')]
    public function service(int $id, int $line_id, string $expected_ref, string $action, string $date, ?string $comment = null): array
    {
        $day = Access::date($date);
        $note = $comment === null ? '' : Access::text($comment, 500);
        if (!in_array($action, ['activate', 'stop'], true) || $date > dol_print_date(dol_now(), '%Y-%m-%d')) {
            throw new ToolCallException('Action ou date effective incorrecte.');
        }
        $status = Access::transaction(function () use ($id, $line_id, $expected_ref, $action, $date, $day, $note): int {
            global $user;
            $activate = $action === 'activate';
            $c = $this->load($id, $expected_ref, $activate ? 'activer' : 'desactiver', false);
            $line = $this->line($c, $line_id, $activate ? \ContratLigne::STATUS_INITIAL : \ContratLigne::STATUS_OPEN);
            if (($activate && $line->date_end && $date > dol_print_date($line->date_end, '%Y-%m-%d'))
                || (!$activate && $line->date_start_real && $date < dol_print_date($line->date_start_real, '%Y-%m-%d'))) {
                throw new ToolCallException('Date incompatible avec la prestation.');
            }
            if ($activate) {
                Limits::contract($c->lines);
            } else {
                $this->requireSuspended($id, $line_id);
            }
            $ok = $activate ? $c->active_line($user, $line_id, $day, $line->date_end ? (int) $line->date_end : '', $note)
                : $c->close_line($user, $line_id, $day, $note);
            $status = $activate ? \ContratLigne::STATUS_OPEN : \ContratLigne::STATUS_CLOSED;
            Access::one('SELECT rowid FROM '.MAIN_DB_PREFIX.'contratdet WHERE rowid = '.$line_id.' AND fk_contrat = '.$id.' AND statut = '.$status);
            return $ok > 0 ? $status : -1;
        });
        return ['id' => $id, 'line_id' => $line_id, 'line_status' => $status];
    }

    /** @return array<string,int> */
    #[McpTool(name: 'contract_close', description: 'Après accord, clôturer maintenant tous les services non clôturés du contrat validé, y compris les lignes jamais activées. Confirmer leur nombre exact dans expected_count. Suspendre d’abord tout modèle récurrent lié.')]
    public function close(int $id, string $expected_ref, int $expected_count): array
    {
        global $user;
        Access::check('contrat', 'creer');
        Access::transaction(function () use ($id, $expected_ref, $expected_count, $user): int {
            $c = $this->load($id, $expected_ref, 'desactiver', false);
            $open = array_filter($c->lines, static fn ($l) => (int) $l->statut !== \ContratLigne::STATUS_CLOSED);
            if (!$open || count($open) !== $expected_count) {
                throw new ToolCallException('Relire les services non clôturés.');
            }
            $this->requireSuspended($id);
            return $c->closeAll($user);
        });
        return ['id' => $id, 'closed_lines' => $expected_count];
    }

    /** @return array<string,int> */
    #[McpTool(name: 'invoice_from_contract', description: 'Après accord sur le contrat et son total TTC, créer une première facture brouillon de toutes ses lignes actives. Refus si ligne inactive, expirée ou facture déjà liée. Pour une sélection ou un prorata, utiliser contract_billing_preview puis invoice_from_services.')]
    public function invoice(int $contract_id, string $expected_ref, float $expected_total_ttc): array
    {
        Access::check('facture', 'lire');
        Access::check('facture', 'creer');
        $invoiceId = Access::transaction(function () use ($contract_id, $expected_ref, $expected_total_ttc): int {
            $c = $this->load($contract_id, $expected_ref, 'lire', false);
            $this->confirmTotal($c, $expected_total_ttc);
            $links = 'SELECT rowid FROM '.MAIN_DB_PREFIX.'element_element WHERE '
                ."(sourcetype = 'contrat' AND fk_source = ".$contract_id." AND targettype IN ('facture','facturerec'))"
                ." OR (targettype = 'contrat' AND fk_target = ".$contract_id." AND sourcetype IN ('facture','facturerec'))";
            if (Access::rows($links, 1)['count']) {
                throw new ToolCallException('Une facture est déjà liée à ce contrat.');
            }
            foreach (['facturedet', 'facturedet_rec'] as $table) {
                if (Access::rows('SELECT d.rowid FROM '.MAIN_DB_PREFIX.$table.' d JOIN '.MAIN_DB_PREFIX.'contratdet l'
                    .' ON l.rowid = d.fk_contract_line WHERE l.fk_contrat = '.$contract_id, 1)['count']) {
                    throw new ToolCallException('Ligne déjà associée à une facture ou un modèle.');
                }
            }
            $today = dol_print_date(dol_now(), '%Y-%m-%d');
            foreach ($c->lines as $line) {
                if ((int) $line->statut !== \ContratLigne::STATUS_OPEN || !$line->date_start_real
                    || dol_print_date($line->date_start_real, '%Y-%m-%d') > $today
                    || ($line->date_end && dol_print_date($line->date_end, '%Y-%m-%d') < $today)) {
                    throw new ToolCallException('Toutes les prestations doivent être actives à ce jour.');
                }
                // Sans produit prédéfini, la jointure catalogue renvoie un type nul.
                if (!$line->fk_product) {
                    $line->product_type = (int) $line->type;
                }
            }
            return ContractBillingTools::createDraft($c, $expected_total_ttc);
        });
        return ['id' => $invoiceId, 'contract_id' => $contract_id, 'status' => 0];
    }
}
