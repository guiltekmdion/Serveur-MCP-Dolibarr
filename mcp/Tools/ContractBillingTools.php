<?php

namespace Dolibarr\McpServer\Tools;

use Dolibarr\McpServer\Access;
use Dolibarr\McpServer\Limits;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Capability\Attribute\Schema;
use Mcp\Server\Exception\ToolCallException;

final class ContractBillingTools
{
    /** Appelé uniquement dans la transaction qui verrouille le contrat et ses lignes. */
    public static function createDraft(\Contrat $contract, float $total): int
    {
        global $db, $user;
        require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
        $invoice = new \Facture($db);
        $source = array_values($contract->lines);
        foreach ($source as $index => $line) {
            $line->rang = $index + 1;
        }
        // Un tableau dense évite les trous d'index lors de la conversion d'une sélection dans Dolibarr 24.
        $contract->lines = $source;
        if (!$source || $invoice->createFromContract($contract, $user) <= 0 || $invoice->fetch((int) $invoice->id) <= 0
            || (int) $invoice->socid !== (int) $contract->socid || (int) $invoice->status !== \Facture::STATUS_DRAFT
            || (float) $invoice->total_ttc !== $total || count($invoice->lines) !== count($source)) {
            throw new ToolCallException('Création de la facture du contrat refusée ou incohérente.');
        }
        $id = (int) $invoice->id;
        Access::one('SELECT rowid FROM '.MAIN_DB_PREFIX.'element_element'
            ." WHERE sourcetype = 'contrat' AND fk_source = ".((int) $contract->id)
            ." AND targettype = 'facture' AND fk_target = ".$id);
        // Le convertisseur natif crée le lien en-tête mais ne renseigne pas fk_contract_line.
        foreach (array_values($invoice->lines) as $index => $dest) {
            $line = $source[$index];
            $day = static fn ($value) => $value ? dol_print_date($value, '%Y-%m-%d') : null;
            if (!$dest instanceof \FactureLigne || $day($dest->date_start) !== $day($line->date_start) || $day($dest->date_end) !== $day($line->date_end)
                || (int) $dest->fk_product !== (int) $line->fk_product || (float) $dest->qty !== (float) $line->qty
                || (float) $dest->total_ttc !== (float) $line->total_ttc || (float) $dest->total_ht !== (float) $line->total_ht
                || (float) $dest->subprice !== (float) $line->subprice || (float) $dest->tva_tx !== (float) $line->tva_tx) {
                throw new ToolCallException('Lignes de facture différentes des prestations. Création annulée.');
            }
            $where = ' WHERE fk_facture = '.$id.' AND rowid = '.Access::id((int) $dest->id);
            $link = 'fk_contract_line = '.Access::id((int) $line->id);
            if (!$db->query('UPDATE '.MAIN_DB_PREFIX.'facturedet SET '.$link.$where.' AND fk_contract_line IS NULL')) {
                throw new ToolCallException('Rattachement de la prestation impossible.');
            }
            Access::one('SELECT rowid FROM '.MAIN_DB_PREFIX.'facturedet'.$where.' AND '.$link);
        }
        return $id;
    }

    /**
     * Refuser les liens historiques sans traçabilité à la ligne, même dans le sens inverse.
     * Une ligne déjà facturée sans période précise ne peut pas être facturée une deuxième fois.
     * @param list<int> $ids
     */
    private function checkHistory(int $contract, array $ids, ?string $start, ?string $end, bool $lock): void
    {
        $p = MAIN_DB_PREFIX;
        $selection = implode(',', $ids);
        foreach (['facture' => 'facturedet', 'facturerec' => 'facturedet_rec'] as $type => $table) {
            $invoice = "CASE WHEN e.sourcetype = 'contrat' THEN e.fk_target ELSE e.fk_source END";
            $sql = "SELECT e.rowid FROM {$p}element_element e LEFT JOIN {$p}{$table} d ON d.fk_facture = $invoice"
                ." LEFT JOIN {$p}contratdet l ON l.rowid = d.fk_contract_line AND l.fk_contrat = $contract"
                ." WHERE ((e.sourcetype = 'contrat' AND e.fk_source = $contract AND e.targettype = '$type')"
                ." OR (e.targettype = 'contrat' AND e.fk_target = $contract AND e.sourcetype = '$type')) AND l.rowid IS NULL";
            if (Access::rows($sql, 1, 0, $lock)['count']) {
                throw new ToolCallException('Pièce liée sans correspondance certaine des prestations. Vérifier la facturation dans Dolibarr.');
            }
            $sql = "SELECT rowid FROM {$p}{$table} WHERE fk_contract_line IN ($selection)";
            if ($type === 'facture' && $start !== null && $end !== null) {
                global $db;
                $from = $db->idate(Access::date($start));
                $until = $db->idate(Access::date($end));
                $sql .= " AND (date_start IS NULL OR date_end IS NULL OR date_end < date_start"
                    ." OR (DATE(date_start) <= DATE('$until') AND DATE(date_end) >= DATE('$from')))";
            }
            if (Access::rows($sql, 1, 0, $lock)['count']) {
                throw new ToolCallException('Prestation déjà liée à un modèle, à une facture sans période ou à une période qui se recouvre.');
            }
        }
    }

    /** @param list<int> $ids
     * @return array{\Contrat,array<string,mixed>}
     */
    private function plan(int $id, string $ref, array $ids, ?string $start, ?string $end, ?string $cycleStart, ?string $cycleEnd, bool $lock): array
    {
        Access::check('facture', 'lire');
        if (!$ids || count($ids) > 99 || count($ids) !== count(array_unique($ids))) {
            throw new ToolCallException('Sélectionner de 1 à 99 prestations distinctes.');
        }
        foreach ($ids as $lineId) {
            Access::id($lineId);
        }
        $c = (new ContractTools())->load($id, $ref, 'lire', false, $lock);
        foreach ([$start, $end, $cycleStart, $cycleEnd] as $date) {
            if ($date !== null) {
                Access::date($date);
            }
        }
        if (($start === null) !== ($end === null) || ($cycleStart === null) !== ($cycleEnd === null)
            || $end < $start || ($cycleStart !== null && ($start === null || $cycleStart > $start || $cycleEnd < $end))) {
            throw new ToolCallException('Fournir les deux bornes incluses. Le cycle de référence doit contenir la période facturée.');
        }
        $days = static fn (string $a, string $b): int => (int) (new \DateTimeImmutable($a))->diff(new \DateTimeImmutable($b))->days + 1;
        $duration = $start !== null && $end !== null ? $days($start, $end) : null;
        $cycle = $cycleStart !== null && $cycleEnd !== null ? $days($cycleStart, $cycleEnd) : $duration;
        $today = dol_print_date(dol_now(), '%Y-%m-%d');
        $selected = $rows = [];
        foreach ($c->lines as $item) {
            if (!in_array((int) $item->id, $ids, true)) {
                continue;
            }
            if ((int) $item->statut !== \ContratLigne::STATUS_OPEN || !$item->date_start_real
                || dol_print_date($item->date_start_real, '%Y-%m-%d') > min($start ?? $today, $today)
                || ($item->date_end && dol_print_date($item->date_end, '%Y-%m-%d') < max($end ?? $today, $today))
                || $item->date_end_real || ($item->fk_product && (int) $item->product_type !== 1)
                || $item->special_code || $item->info_bits || (float) $item->localtax1_tx || (float) $item->localtax2_tx
                || (float) $item->qty <= 0 || (float) $item->subprice < 0 || (float) $item->total_ttc < 0) {
                throw new ToolCallException('Sélectionner une prestation simple active, non expirée et couvrant toute la période.');
            }
            $line = clone $item;
            $line->product_type = 1;
            $line->date_start = $start === null ? 0 : Access::date($start);
            $line->date_end = $end === null ? 0 : Access::date($end);
            if ($duration !== null && $cycle !== null && $duration < $cycle) {
                $line->subprice = (float) price2num((float) $item->subprice * $duration / $cycle, 'MU');
                $totals = calcul_price_total($line->qty, $line->subprice, (float) $line->remise_percent, (float) $line->tva_tx, 0, 0, 0, 'HT', 0, 1);
                $line->total_ht = (float) $totals[0];
                $line->total_tva = (float) $totals[1];
                $line->total_ttc = (float) $totals[2];
                $line->multicurrency_subprice = $line->subprice;
                $line->multicurrency_total_ht = $line->total_ht;
                $line->multicurrency_total_tva = $line->total_tva;
                $line->multicurrency_total_ttc = $line->total_ttc;
            }
            $selected[] = $line;
            $rows[] = ['line_id' => (int) $line->id, 'description' => $line->desc, 'product_id' => (int) $line->fk_product,
                'quantity' => (float) $line->qty, 'unit_price_ht' => (float) $line->subprice, 'vat_rate' => (float) $line->tva_tx,
                'total_ht' => (float) $line->total_ht, 'vat' => (float) $line->total_tva, 'total_ttc' => (float) $line->total_ttc];
        }
        if (count($selected) !== count($ids)) {
            throw new ToolCallException('Prestation absente de ce contrat.');
        }
        $this->checkHistory($id, $ids, $start, $end, $lock);
        $c->lines = $selected;
        $plan = ['contract_id' => $id, 'ref' => $ref, 'thirdparty_id' => (int) $c->socid, 'currency' => getDolCurrency(),
            'lines' => $rows, 'start' => $start, 'end' => $end, 'cycle_start' => $cycleStart, 'cycle_end' => $cycleEnd,
            'days' => $duration, 'cycle_days' => $cycle];
        foreach (['total_ht', 'vat', 'total_ttc'] as $field) {
            $plan[$field] = (float) price2num(array_sum(array_column($rows, $field)), 'MT');
        }
        $plan['revision'] = hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR));
        return [$c, $plan];
    }

    /** @param list<int> $line_ids
     * @return array<string,mixed>
     */
    #[McpTool(name: 'contract_billing_preview', description: 'Simuler la facturation partielle des seules prestations actives choisies. start et end inclus pour la période. Prix entier sauf si cycle_start et cycle_end précisent le cycle de référence du prorata journalier. Vérifier les factures hors contrat.')]
    public function preview(
        int $contract_id, string $expected_ref,
        #[Schema(type: 'array', minItems: 1, maxItems: 99, items: ['type' => 'integer', 'minimum' => 1])]
        array $line_ids, ?string $start = null, ?string $end = null, ?string $cycle_start = null, ?string $cycle_end = null
    ): array {
        return $this->plan($contract_id, $expected_ref, $line_ids, $start, $end, $cycle_start, $cycle_end, false)[1];
    }

    /** @param list<int> $line_ids
     * @return array<string,int>
     */
    #[McpTool(name: 'invoice_from_services', description: 'Créer une facture brouillon partielle des prestations choisies. Reprendre exactement les paramètres de contract_billing_preview et confirmer sa revision et son total TTC. Aucun renouvellement automatique.')]
    public function bill(
        int $contract_id, string $expected_ref,
        #[Schema(type: 'array', minItems: 1, maxItems: 99, items: ['type' => 'integer', 'minimum' => 1])]
        array $line_ids, string $expected_revision, float $expected_total_ttc,
        ?string $start = null, ?string $end = null, ?string $cycle_start = null, ?string $cycle_end = null
    ): array {
        Access::check('facture', 'creer');
        $id = Access::transaction(function () use ($contract_id, $expected_ref, $line_ids, $start, $end, $cycle_start, $cycle_end, $expected_revision, $expected_total_ttc): int {
            [$c, $plan] = $this->plan($contract_id, $expected_ref, $line_ids, $start, $end, $cycle_start, $cycle_end, true);
            if ($expected_revision !== $plan['revision'] || $expected_total_ttc !== $plan['total_ttc']) {
                throw new ToolCallException('Reprendre un aperçu à jour et confirmer le TTC des prestations sélectionnées.');
            }
            Limits::document($expected_total_ttc);
            return self::createDraft($c, $expected_total_ttc);
        });
        return ['id' => $id, 'contract_id' => $contract_id, 'status' => 0];
    }
}
