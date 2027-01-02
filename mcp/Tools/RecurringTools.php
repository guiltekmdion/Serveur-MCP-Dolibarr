<?php

namespace Dolibarr\McpServer\Tools;

use Dolibarr\McpServer\Access;
use Dolibarr\McpServer\Limits;
use Dolibarr\McpServer\Selection;
use Dolibarr\McpServer\ToolRegistry;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Capability\Attribute\Schema;
use Mcp\Server\Exception\ToolCallException;

/** Modèles prépayés à prix fixes. Seul le planificateur natif génère les prochaines factures. */
final class RecurringTools
{
    private function rights(): void
    {
        Access::check('facture', 'lire');
        Access::check('facture', 'creer');
        Access::check('societe', 'lire');
        Access::check('contrat', 'lire');
        require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
        require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture-rec.class.php';
        require_once DOL_DOCUMENT_ROOT.'/core/lib/price.lib.php';
        require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php';
    }

    private function contract(int $id, bool $template, int $party): int
    {
        global $conf;
        $type = $template ? 'facturerec' : 'facture';
        $links = Access::rows("SELECT CASE WHEN sourcetype = 'contrat' THEN fk_source ELSE fk_target END AS cid FROM "
            .MAIN_DB_PREFIX."element_element WHERE (sourcetype = 'contrat' AND targettype = '$type' AND fk_target = ".$id
            .") OR (targettype = 'contrat' AND sourcetype = '$type' AND fk_source = ".$id.")", 2, 0, true);
        $cid = $links['rows'][0]['cid'] ?? null;
        if ($links['count'] !== 1 || !is_numeric($cid)) {
            throw new ToolCallException('Un seul contrat lié est nécessaire.');
        }
        $cid = (int) $cid;
        Access::one('SELECT rowid FROM '.MAIN_DB_PREFIX.'contrat WHERE rowid = '.$cid.' AND fk_soc = '.$party
            .' AND entity = '.(int) $conf->entity.($template ? '' : ' AND statut = 1'), true);
        return $cid;
    }

    private function unique(int $cid, int $except = 0): void
    {
        $other = Access::rows('SELECT rowid FROM '.MAIN_DB_PREFIX.'element_element WHERE '
            ."(sourcetype = 'contrat' AND fk_source = ".$cid." AND targettype = 'facturerec' AND fk_target <> ".$except.') OR '
            ."(targettype = 'contrat' AND fk_target = ".$cid." AND sourcetype = 'facturerec' AND fk_source <> ".$except.')', 1, 0, true);
        if ($other['count'] || Access::rows('SELECT r.rowid FROM '.MAIN_DB_PREFIX.'facturedet_rec r JOIN '.MAIN_DB_PREFIX
            .'contratdet c ON r.fk_contract_line = c.rowid WHERE c.fk_contrat = '.$cid.' AND r.fk_facture <> '.$except, 1, 0, true)['count']) {
            throw new ToolCallException('Contrat déjà associé à un autre modèle, même suspendu.');
        }
    }

    private function calendar(string $next, int $months, int $max, int $done): int
    {
        $when = Access::date($next);
        if ($next <= dol_print_date(dol_now(), '%Y-%m-%d') || (int) substr($next, 8) > 28
            || $months < 1 || $months > 12 || ($max !== 0 && ($max <= $done || $max - $done > 240))) {
            throw new ToolCallException('Date future du 1 au 28, fréquence de 1 à 12 mois, plafond total laissant 1 à 240 passages ou 0 pour une durée indéterminée.');
        }
        return $when;
    }

    /** Contrôler chaque ligne contre le contrat avant création et avant reprise. Un prorata ne devient jamais le tarif périodique. */
    private function verify(int $cid, int $id, bool $template, int $when, int $months, int $remaining, ?int $only = null): void
    {
        $lastDay = $remaining > 0
            ? dol_print_date(dol_time_plus_duree(dol_time_plus_duree($when, $months * $remaining, 'm'), -1, 'd'), '%Y-%m-%d')
            : null;
        $table = $template ? 'facturedet_rec' : 'facturedet';
        $rows = Access::rows('SELECT l.fk_contract_line AS service, c.date_fin_validite, c.date_ouverture, c.statut,'
            .' CASE WHEN l.subprice = c.subprice AND l.qty = c.qty AND l.tva_tx = c.tva_tx AND l.total_ttc = c.total_ttc'
            .' AND l.total_ht = c.total_ht AND COALESCE(l.fk_product, 0) = COALESCE(c.fk_product, 0)'
            .' AND COALESCE(l.remise_percent,0) = COALESCE(c.remise_percent,0) AND l.subprice > 0 AND l.qty > 0'
            .' AND l.product_type = 1 AND COALESCE(l.special_code,0) = 0 AND COALESCE(l.fk_parent_line,0) = 0'
            .($template ? ' AND l.date_start_fill = 1 AND l.date_end_fill = 1' : '')
            .' AND COALESCE(l.localtax1_tx,0) = 0 AND COALESCE(l.localtax2_tx,0) = 0'
            .' THEN 1 ELSE 0 END AS matched FROM '.MAIN_DB_PREFIX.$table.' l LEFT JOIN '.MAIN_DB_PREFIX
            .'contratdet c ON l.fk_contract_line = c.rowid AND c.fk_contrat = '.$cid.' WHERE l.fk_facture = '.$id
            .($only !== null ? ' AND l.rowid = '.Access::id($only) : ''), 100, 0, true);
        $seen = [];
        foreach ($rows['rows'] as $row) {
            $line = $row['service'];
            if (!is_numeric($line) || isset($seen[(int) $line]) || $row['matched'] != 1 || $row['statut'] != 4
                || !is_string($row['date_ouverture']) || substr($row['date_ouverture'], 0, 10) > dol_print_date(dol_now(), '%Y-%m-%d')
                || (is_string($row['date_fin_validite']) && (!$lastDay || substr($row['date_fin_validite'], 0, 10) < $lastDay))) {
                throw new ToolCallException('Vérifier le lien de prestation, son état actif, sa durée, le tarif intégral et la quantité de chaque ligne.');
            }
            $seen[(int) $line] = true;
        }
        if (!$seen || count($seen) > 99) {
            throw new ToolCallException('De 1 à 99 lignes de service requises.');
        }
        $this->history($cid, $template ? $id : 0, array_keys($seen), $when);
    }

    /** @param list<int> $services */
    private function history(int $cid, int $templateId, array $services, int $when): void
    {
        $p = MAIN_DB_PREFIX;
        // Dolibarr renseigne fk_fac_rec_source sur les factures générées, pas toujours fk_contract_line.
        // Hors de ce modèle, un simple lien d’en-tête ne permet pas de déduire les prestations facturées.
        $linked = "SELECT e.rowid FROM {$p}element_element e LEFT JOIN {$p}facture f"
            ." ON f.rowid = CASE WHEN e.sourcetype = 'contrat' THEN e.fk_target ELSE e.fk_source END"
            ." LEFT JOIN {$p}facturedet d ON d.fk_facture = f.rowid"
            ." LEFT JOIN {$p}contratdet c ON c.rowid = d.fk_contract_line AND c.fk_contrat = $cid"
            ." WHERE ((e.sourcetype = 'contrat' AND e.fk_source = $cid AND e.targettype = 'facture')"
            ." OR (e.targettype = 'contrat' AND e.fk_target = $cid AND e.sourcetype = 'facture'))"
            .($templateId ? " AND COALESCE(f.fk_fac_rec_source, 0) <> $templateId" : '')
            .' AND c.rowid IS NULL';
        if (Access::rows($linked, 1, 0, true)['count']) {
            throw new ToolCallException('Une facture liée ne permet pas d’identifier les prestations. Vérifier les lignes dans Dolibarr.');
        }
        $from = dol_print_date($when, '%Y-%m-%d');
        $periods = "SELECT f.rowid FROM {$p}facture f LEFT JOIN {$p}facturedet d ON d.fk_facture = f.rowid"
            .' WHERE (d.fk_contract_line IN ('.implode(',', $services).')'.($templateId ? " OR f.fk_fac_rec_source = $templateId" : '').')'
            ." AND (DATE(d.date_end) >= '$from' OR DATE(d.date_start) >= '$from' OR DATE(f.datef) >= '$from'"
            .($templateId ? " OR (f.fk_fac_rec_source = $templateId AND (d.date_start IS NULL OR d.date_end IS NULL OR d.date_end < d.date_start))" : '')
            .')';
        if (Access::rows($periods, 1, 0, true)['count']) {
            throw new ToolCallException('Une facture liée couvre ou dépasse cette date. Vérifier les périodes et choisir un prochain passage ultérieur.');
        }
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'invoice_template_create', description: 'Après accord, créer un modèle suspendu depuis une facture standard liée ligne par ligne à un contrat. Fournir review.revision si brouillon et payment_term_id si condition absente. Tarifs complets, prochain passage futur AAAA-MM-JJ du 1 au 28, months de 1 à 12, max_runs total ou 0 sans fin. Vérifier les périodes puis utiliser resume séparément.')]
    public function create(int $invoice_id, string $expected_ref, float $expected_total_ttc, string $title, string $next_date, int $months, int $max_runs, ?string $expected_revision = null, ?int $payment_term_id = null): array
    {
        global $db, $user, $conf;
        $this->rights();
        $when = $this->calendar($next_date, $months, $max_runs, 0);
        $id = Access::transaction(function () use ($db, $user, $conf, $invoice_id, $expected_ref, $expected_total_ttc, $title, $when, $months, $max_runs, $expected_revision, $payment_term_id): int {
            Access::one('SELECT rowid FROM '.MAIN_DB_PREFIX.'facture WHERE rowid = '.Access::id($invoice_id)
                .' AND entity = '.(int) $conf->entity.' AND COALESCE(fk_fac_rec_source,0) = 0'.Access::scope('fk_soc'), true);
            $lines = Access::rows('SELECT rowid, fk_contract_line, total_ttc, qty, subprice, fk_product FROM '.MAIN_DB_PREFIX
                .'facturedet WHERE fk_facture = '.$invoice_id.' ORDER BY rang, rowid', 100, 0, true);
            $src = new \Facture($db);
            if ($src->fetch($invoice_id) <= 0 || $src->ref !== $expected_ref || (int) $src->type !== 0
                || !in_array((int) $src->status, [0, 1, 2], true) || (float) $src->total_ttc !== $expected_total_ttc
                || $expected_total_ttc <= 0 || (!empty($src->multicurrency_code) && $src->multicurrency_code !== getDolCurrency())
                || count($src->lines) !== $lines['count'] || $when <= $src->date) {
                throw new ToolCallException('Vérifier la facture standard, sa référence, sa date, sa devise et le total TTC.');
            }
            Access::party((int) $src->socid);
            if ((int) $src->status === 0) {
                $review = (new SalesTools())->invoice($invoice_id)['review'] ?? null;
                if (!$expected_revision || !is_array($review) || $expected_revision !== ($review['revision'] ?? null) || !empty($review['blocking'])) {
                    throw new ToolCallException('Relire la facture brouillon et confirmer sa révision sans blocage.');
                }
            } elseif ($expected_revision !== null) {
                throw new ToolCallException('La facture n’est plus un brouillon. Relire sa référence.');
            }
            Limits::document($src->total_ttc, $src->multicurrency_code);
            $cid = $this->contract($invoice_id, false, (int) $src->socid);
            $this->unique($cid);
            $this->verify($cid, $invoice_id, false, $when, $months, $max_runs);
            $tpl = new \FactureRec($db);
            $tpl->title = Access::text($title, 190);
            $tpl->suspended = 1;
            $tpl->auto_validate = 0;
            $tpl->frequency = $months;
            $tpl->unit_frequency = 'm';
            $tpl->nb_gen_max = $max_runs;
            $tpl->date_when = $when;
            $term = (int) $src->cond_reglement_id;
            if (($term < 1 && !$payment_term_id) || ($term > 0 && $payment_term_id !== null && $term !== $payment_term_id)) {
                throw new ToolCallException('Conserver la condition de règlement existante ou fournir payment_term_id si elle manque.');
            }
            $tpl->cond_reglement_id = Access::id($payment_term_id ?? $term);
            Access::one('SELECT rowid FROM '.MAIN_DB_PREFIX.'c_payment_term WHERE active = 1 AND rowid = '.$tpl->cond_reglement_id);
            $tpl->mode_reglement_id = $src->mode_reglement_id;
            $tpl->fk_project = $src->fk_project;
            $tpl->linked_objects = ['contrat' => $cid];
            if ($tpl->create($user, $invoice_id) <= 0) {
                throw new ToolCallException('Création native du modèle refusée. Vérifier titre et conditions de règlement.');
            }
            $id = (int) $tpl->id;
            // FactureRec::create en 24 ne recopie pas fk_contract_line. Conserver la correspondance exacte de chaque ligne.
            $copies = Access::rows('SELECT rowid, subprice, qty, total_ttc, fk_product FROM '.MAIN_DB_PREFIX
                .'facturedet_rec WHERE fk_facture = '.$id.' ORDER BY rang, rowid', 100, 0, true);
            if ($copies['count'] !== $lines['count']) {
                throw new ToolCallException('Nombre de lignes du modèle incohérent.');
            }
            foreach ($copies['rows'] as $i => $copy) {
                $source = $lines['rows'][$i];
                if (!is_numeric($copy['rowid']) || !is_numeric($source['fk_contract_line']) || $copy['qty'] != $source['qty']
                    || $copy['fk_product'] != $source['fk_product'] || $copy['subprice'] != $source['subprice'] || $copy['total_ttc'] != $source['total_ttc']) {
                    throw new ToolCallException('Vérifier les lignes de la facture source.');
                }
                $line = new \FactureLigneRec($db);
                if ($line->fetch((int) $copy['rowid']) <= 0 || $line->setValueFrom('fk_contract_line', (int) $source['fk_contract_line']) <= 0
                    || $line->setValueFrom('date_start_fill', 1) <= 0 || $line->setValueFrom('date_end_fill', 1) <= 0) {
                    throw new ToolCallException('Liaison des prestations impossible.');
                }
            }
            $tpl = new \FactureRec($db);
            if ($this->contract($id, true, (int) $src->socid) !== $cid || $tpl->fetch($id) <= 0 || !$tpl->suspended
                || $tpl->auto_validate || (float) $tpl->total_ttc !== $expected_total_ttc) {
                throw new ToolCallException('Lien, état ou TTC du modèle incohérent.');
            }
            $this->verify($cid, $id, true, $when, $months, $max_runs);
            return $id;
        });
        return (new FinanceTools())->templates(id: $id, limit: 100);
    }

    /** @return array{\FactureRec,int} */
    private function load(int $id, string $revision, bool $suspend = false): array
    {
        global $db, $conf;
        Access::one('SELECT rowid FROM '.MAIN_DB_PREFIX.'facture_rec WHERE rowid = '.Access::id($id)
            .' AND entity = '.(int) $conf->entity.Access::scope('fk_soc'), true);
        Access::rows('SELECT rowid FROM '.MAIN_DB_PREFIX.'facturedet_rec WHERE fk_facture = '.$id, 100, 0, true);
        $data = (new FinanceTools())->templates(id: $id, limit: 100);
        $tpl = new \FactureRec($db);
        if (($data['revision'] ?? null) !== $revision || $tpl->fetch($id) <= 0) {
            throw new ToolCallException('Relire le modèle complet par invoice_template_list avec id et limit=100. Vérifier la révision.');
        }
        Access::party((int) $tpl->socid);
        $cid = $this->contract($id, true, (int) $tpl->socid);
        if (!$suspend && ($tpl->auto_validate || $tpl->usenewprice || $tpl->rule_for_lines_dates !== 'prepaid'
            || (!$tpl->suspended) || (!empty($tpl->multicurrency_code) && $tpl->multicurrency_code !== getDolCurrency()))) {
            throw new ToolCallException('Suspendre d’abord un modèle prépayé à prix fixes en devise société, sans validation automatique.');
        }
        return [$tpl, $cid];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'invoice_template_schedule', description: 'Après accord et relecture de revision, suspendre (suspend), replanifier un modèle suspendu (reschedule avec next_date future du 1 au 28, months de 1 à 12, max_runs total ou 0 sans fin), ou reprendre (resume). Le planificateur Dolibarr doit être actif. Génération en brouillon.')]
    public function schedule(int $id, string $expected_revision, #[Schema(enum: ['suspend', 'resume', 'reschedule'])] string $action, ?string $next_date = null, ?int $months = null, ?int $max_runs = null): array
    {
        global $user;
        $this->rights();
        Access::transaction(function () use ($id, $expected_revision, $action, $next_date, $months, $max_runs, $user): int {
            [$tpl, $cid] = $this->load($id, $expected_revision, $action === 'suspend');
            if ($action === 'reschedule') {
                if ($next_date === null || $months === null || $max_runs === null) {
                    throw new ToolCallException('next_date, months et max_runs requis pour une replanification.');
                }
                $when = $this->calendar($next_date, $months, $max_runs, (int) $tpl->nb_gen_done);
                if ($tpl->setFrequencyAndUnit($months, 'm') <= 0 || $tpl->setMaxPeriod($max_runs) <= 0 || $tpl->setNextDate($when) <= 0) {
                    throw new ToolCallException('Calendrier refusé.');
                }
            } elseif (!in_array($action, ['suspend', 'resume'], true) || $next_date !== null || $months !== null || $max_runs !== null) {
                throw new ToolCallException('Pour suspend ou resume, omettre les paramètres de calendrier.');
            }
            if ($action !== 'suspend') {
                Access::one('SELECT rowid FROM '.MAIN_DB_PREFIX.'contrat WHERE rowid = '.$cid.' AND statut = 1', true);
                $this->unique($cid, $id);
                Limits::document($tpl->total_ttc, $tpl->multicurrency_code);
                $this->checkPeriod($tpl, $cid);
                if ($action === 'reschedule') {
                    return $id;
                }
            }
            $stop = $action === 'suspend' ? 1 : 0;
            if ((int) $tpl->suspended === $stop || $tpl->setValueFrom('suspended', $stop, '', null, 'text', '', $user, 'BILLREC_MODIFY') <= 0) {
                throw new ToolCallException('Vérifier le statut du modèle.');
            }
            return $id;
        });
        return (new FinanceTools())->templates(id: $id, limit: 100);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'invoice_template_price', description: 'Après accord, changer le prix HT et éventuellement la quantité d’une ligne de modèle suspendu. Confirmer sa revision et le nouveau total TTC du modèle. La reprise exigera le même tarif sur la prestation. Ne modifie aucune facture ni le contrat.')]
    public function price(int $id, string $expected_revision, int $line_id, float $unit_price_ht, float $expected_total_ttc, ?float $quantity = null): array
    {
        global $db;
        $this->rights();
        Access::transaction(function () use ($db, $id, $expected_revision, $line_id, $unit_price_ht, $expected_total_ttc, $quantity): int {
            [$tpl, $cid] = $this->load($id, $expected_revision);
            $row = Access::one('SELECT r.buy_price_ht, r.fk_product_fournisseur_price FROM '.MAIN_DB_PREFIX.'facturedet_rec r JOIN '
                .MAIN_DB_PREFIX.'contratdet c ON r.fk_contract_line = c.rowid AND c.fk_contrat = '.$cid
                .' WHERE r.fk_facture = '.$id.' AND r.rowid = '.Access::id($line_id), true);
            $line = new \FactureLigneRec($db);
            if ($line->fetch($line_id) <= 0 || $line->fk_parent_line || $line->special_code || $line->info_bits
                || $line->vat_src_code || (float) $line->localtax1_tx || (float) $line->localtax2_tx
                || ($quantity !== null && (!is_finite($quantity) || $quantity <= 0))
                || !is_finite($unit_price_ht) || $unit_price_ht <= 0 || (int) $line->product_type !== 1
                || ($line->fk_product && $unit_price_ht < (float) $line->subprice) || $tpl->fetch_thirdparty() <= 0) {
                throw new ToolCallException('Utiliser une prestation simple à prix positif. Réductions catalogue à traiter dans Dolibarr.');
            }
            $cost = is_numeric($row['buy_price_ht']) ? (float) $row['buy_price_ht'] : 0;
            $supplier = is_numeric($row['fk_product_fournisseur_price']) ? (int) $row['fk_product_fournisseur_price'] : null;
            if (getDolGlobalString('MCPSERVER_BLOCK_LOSS') === '1' && $unit_price_ht < (float) $line->subprice) {
                throw new ToolCallException('Contrôle des marges actif. Traiter les baisses de prix dans Dolibarr.');
            }
            $qty = $quantity ?? (float) $line->qty;
            if ($tpl->updateline($line_id, (string) $line->desc, $unit_price_ht, $qty, (float) $line->tva_tx,
                fk_product: (int) $line->fk_product, remise_percent: (float) $line->remise_percent, type: 1, rang: (int) $line->rang,
                label: (string) $line->label, fk_unit: $line->fk_unit ? (int) $line->fk_unit : null, date_start_fill: (int) $line->date_start_fill,
                date_end_fill: (int) $line->date_end_fill, fk_fournprice: $supplier, pa_ht: $cost) <= 0
                || $tpl->fetch($id) <= 0 || (float) $tpl->total_ttc !== $expected_total_ttc
                || $line->fetch($line_id) <= 0 || (float) $line->subprice !== $unit_price_ht || (float) $line->qty !== $qty) {
                throw new ToolCallException('Prix ou nouveau total TTC incohérent. Aucune modification enregistrée.');
            }
            Limits::document($tpl->total_ttc, $tpl->multicurrency_code);
            return $id;
        });
        return (new FinanceTools())->templates(id: $id, limit: 100);
    }

    private function checkPeriod(\FactureRec $tpl, int $cid, ?int $only = null): void
    {
        if (!$tpl->date_when || $tpl->unit_frequency !== 'm' || (float) $tpl->total_ttc <= 0) {
            throw new ToolCallException('Vérifier la périodicité mensuelle, la date et le montant.');
        }
        $when = $this->calendar(dol_print_date($tpl->date_when, '%Y-%m-%d'), (int) $tpl->frequency, (int) $tpl->nb_gen_max, (int) $tpl->nb_gen_done);
        $this->verify($cid, (int) $tpl->id, true, $when, (int) $tpl->frequency, (int) $tpl->nb_gen_max - (int) $tpl->nb_gen_done, $only);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'invoice_template_service', description: 'Après accord, ajouter (add) une prestation active au tarif du contrat ou retirer (remove) une prestation active ou arrêtée sur le modèle suspendu. Fournir contract_line_id du contrat, revision du modèle et son TTC après changement. Aucun changement des factures existantes ni du contrat.')]
    public function service(int $id, string $expected_revision, #[Schema(enum: ['add', 'remove'])] string $action, int $contract_line_id, float $expected_total_ttc): array
    {
        global $db, $user;
        $this->rights();
        Access::transaction(function () use ($db, $user, $id, $expected_revision, $action, $contract_line_id, $expected_total_ttc): int {
            [$tpl, $cid] = $this->load($id, $expected_revision);
            $this->unique($cid, $id);
            $ref = Access::one('SELECT ref FROM '.MAIN_DB_PREFIX.'contrat WHERE rowid = '.$cid, true)['ref'];
            if (!is_string($ref) || $tpl->fetch_thirdparty() <= 0) {
                throw new ToolCallException('Contrat ou tiers inaccessible.');
            }
            $contract = (new ContractTools())->load($cid, $ref, 'lire', false);
            $selected = array_filter($contract->lines, static fn ($l) => (int) $l->id === $contract_line_id);
            $service = reset($selected);
            if (!$service || !in_array((int) $service->statut, [\ContratLigne::STATUS_OPEN, \ContratLigne::STATUS_CLOSED], true)) {
                throw new ToolCallException('Prestation active ou arrêtée du même contrat requise.');
            }
            $existing = Access::rows('SELECT rowid FROM '.MAIN_DB_PREFIX.'facturedet_rec WHERE fk_facture = '.$id
                .' AND fk_contract_line = '.Access::id($contract_line_id), 2, 0, true);
            $line = new \FactureLigneRec($db);
            $count = count($tpl->lines);
            if ($action === 'remove') {
                $row = $existing['rows'][0]['rowid'] ?? null;
                if ($count <= 1 || $existing['count'] !== 1 || !is_numeric($row)
                    || $line->fetch((int) $row) <= 0 || $line->fk_parent_line || $line->special_code
                    || Access::rows('SELECT rowid FROM '.MAIN_DB_PREFIX.'facturedet_rec WHERE fk_parent_line = '.(int) $row, 1, 0, true)['count']
                    || $line->delete($user) <= 0 || $tpl->update_price(1) <= 0) {
                    throw new ToolCallException('Retirer une seule prestation liée et en conserver au moins une.');
                }
            } elseif ($action === 'add' && !$existing['count'] && $count < 99) {
                if ((int) $service->statut !== \ContratLigne::STATUS_OPEN || $service->date_end_real || $service->info_bits
                    || $service->special_code || $service->vat_src_code || $service->fk_remise_except
                    || (float) $service->localtax1_tx || (float) $service->localtax2_tx) {
                    throw new ToolCallException('Une prestation simple active est requise.');
                }
                if ($service->fk_product) {
                    if (!ToolRegistry::available('product_get')) {
                        throw new ToolCallException('Consultation du catalogue requise.');
                    }
                    Access::one('SELECT p.rowid FROM '.MAIN_DB_PREFIX.'product p WHERE '.Selection::productScope(true)
                        .' AND p.fk_product_type = 1 AND p.rowid = '.Access::id((int) $service->fk_product), true);
                }
                $added = $tpl->addline((string) $service->desc, (float) $service->subprice, (float) $service->qty,
                    (float) $service->tva_tx, fk_product: (int) $service->fk_product, remise_percent: (float) $service->remise_percent,
                    type: 1, label: (string) $service->label, fk_unit: $service->fk_unit ? (int) $service->fk_unit : null,
                    date_start_fill: 1, date_end_fill: 1, fk_fournprice: $service->fk_fournprice, pa_ht: (float) $service->pa_ht);
                if ($added <= 0 || $line->fetch($added) <= 0 || $line->setValueFrom('fk_contract_line', $contract_line_id) <= 0) {
                    throw new ToolCallException('Ajout de la prestation refusé.');
                }
                // Une autre ligne peut être arrêtée et en attente de retrait. La reprise recontrôle tout le modèle.
                $this->checkPeriod($tpl, $cid, $added);
            } else {
                throw new ToolCallException('Action inconnue, doublon ou maximum de 99 lignes atteint.');
            }
            if ($tpl->fetch($id) <= 0 || !$tpl->suspended || count($tpl->lines) !== $count + ($action === 'add' ? 1 : -1)
                || (float) $tpl->total_ttc !== $expected_total_ttc) {
                throw new ToolCallException('Vérifier le nouveau montant TTC du modèle et ses prestations.');
            }
            Limits::document($tpl->total_ttc, $tpl->multicurrency_code);
            return $id;
        });
        return (new FinanceTools())->templates(id: $id, limit: 100);
    }
}
