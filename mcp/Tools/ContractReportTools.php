<?php

namespace Dolibarr\McpServer\Tools;

use Dolibarr\McpServer\Access;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Exception\ToolCallException;

final class ContractReportTools
{
    /** @return array<string,mixed> */
    #[McpTool(name: 'contract_alerts', description: 'Lister les prestations à vérifier sur contrats validés. Échéances et renouvellements à 30 jours par défaut, expirations, activations en retard, tarifs divergents, doublons, absence de facture liée. Un signal ne prouve pas un impayé.')]
    public function alerts(?int $thirdparty_id = null, int $days = 30, int $limit = 25, int $offset = 0): array
    {
        global $conf, $db;
        Access::check('contrat', 'lire');
        Access::check('societe', 'lire');
        Access::check('facture', 'lire');
        if ($days < 0 || $days > 730) {
            throw new ToolCallException('Horizon attendu de 0 à 730 jours.');
        }
        $today = dol_print_date(dol_now(), '%Y-%m-%d');
        $until = (new \DateTimeImmutable($today))->modify('+'.$days.' days')->format('Y-m-d');
        $p = MAIN_DB_PREFIX;
        $entity = (int) $conf->entity;
        $months = "(t.frequency * CASE WHEN t.unit_frequency = 'm' THEN 1 ELSE 12 END)";
        $end = $db->type === 'pgsql' ? "t.date_when + $months * INTERVAL '1 month' - INTERVAL '1 day'"
            : "DATE_SUB(DATE_ADD(t.date_when, INTERVAL $months MONTH), INTERVAL 1 DAY)";
        $sql = "SELECT c.rowid AS contract_id, c.ref, c.fk_soc AS thirdparty_id, l.rowid AS line_id, l.statut AS status,"
            ." l.date_fin_validite AS valid_until, l.date_ouverture_prevue AS planned_start,"
            ." CASE WHEN l.statut = 4 AND DATE(l.date_fin_validite) < '$today' THEN 1 ELSE 0 END AS expired,"
            ." CASE WHEN l.statut = 4 AND DATE(l.date_fin_validite) BETWEEN '$today' AND '$until' THEN 1 ELSE 0 END AS ending_soon,"
            ." CASE WHEN l.statut = 0 AND DATE(l.date_ouverture_prevue) <= '$today' THEN 1 ELSE 0 END AS awaiting_activation,"
            ." CASE WHEN l.statut = 4 AND COALESCE(r.n,0) = 0 AND NOT EXISTS (SELECT 1 FROM {$p}facturedet d"
            ." JOIN {$p}facture f ON f.rowid = d.fk_facture WHERE d.fk_contract_line = l.rowid AND f.entity = c.entity"
            ." AND f.fk_soc = c.fk_soc) THEN 1 ELSE 0 END AS no_line_billing_link,"
            ." CASE WHEN r.n > 1 THEN 1 ELSE 0 END AS duplicate_schedule,"
            ." CASE WHEN r.n > 0 AND (l.statut <> 4 OR DATE(l.date_fin_validite) < DATE(r.covered_until)"
            ." OR r.min_ht <> l.total_ht OR r.max_ht <> l.total_ht OR r.qty <> l.qty OR r.tax <> l.tva_tx"
            ." OR r.product <> COALESCE(l.fk_product, 0) OR r.undated > 0) THEN 1 ELSE 0 END AS schedule_mismatch,"
            ." CASE WHEN r.undated > 0 OR DATE(r.next_run) < '$today' THEN 1 ELSE 0 END AS overdue_schedule"
            ." FROM {$p}contrat c JOIN {$p}contratdet l ON l.fk_contrat = c.rowid"
            ." JOIN {$p}societe s ON s.rowid = c.fk_soc AND s.entity IN (".getEntity('societe').")"
            ." LEFT JOIN (SELECT t.fk_soc, d.fk_contract_line, COUNT(*) AS n, MIN(t.date_when) AS next_run,"
            ." MIN(d.qty) AS qty, MIN(d.tva_tx) AS tax, MIN(COALESCE(d.fk_product,0)) AS product,"
            ." SUM(CASE WHEN t.date_when IS NULL THEN 1 ELSE 0 END) AS undated,"
            ." MAX(CASE WHEN t.unit_frequency IN ('m','y') THEN $end"
            ." ELSE t.date_when END) AS covered_until, MIN(d.total_ht) AS min_ht, MAX(d.total_ht) AS max_ht FROM {$p}facturedet_rec d"
            ." JOIN {$p}facture_rec t ON t.rowid = d.fk_facture WHERE t.entity = $entity AND t.suspended = 0 AND t.frequency > 0"
            ." AND (COALESCE(t.nb_gen_max,0) = 0 OR t.nb_gen_max > COALESCE(t.nb_gen_done,0))"
            ." AND d.fk_contract_line IS NOT NULL GROUP BY t.fk_soc, d.fk_contract_line) r ON r.fk_contract_line = l.rowid AND r.fk_soc = c.fk_soc"
            ." WHERE c.statut = 1 AND c.entity = $entity".Access::scope('c.fk_soc');
        if ($thirdparty_id !== null) {
            $sql .= ' AND c.fk_soc = '.Access::id($thirdparty_id);
        }
        $page = Access::rows("SELECT * FROM ($sql) a WHERE expired + ending_soon + awaiting_activation + no_line_billing_link"
            .' + duplicate_schedule + schedule_mismatch + overdue_schedule > 0 ORDER BY valid_until, contract_id, line_id', $limit, $offset);
        return ['as_of' => $today, 'until' => $until, 'note' => 'Vérifier aussi les factures saisies hors contrat ou sans lien de ligne.'] + $page;
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'invoice_template_analysis', description: 'Revenus récurrents prévisionnels MRR et ARR HT sur modèles actifs mensuels ou annuels à prix fixe, y compris futurs. Aucune preuve d’encaissement. Marge brute indicative uniquement sur demande, si tous les coûts sont connus et les droits suffisants.')]
    public function analysis(?int $thirdparty_id = null, bool $with_margins = false): array
    {
        global $conf, $user, $db;
        Access::check('societe', 'lire');
        Access::check('facture', 'lire');
        if ($with_margins && (!isModEnabled('margin') || !$user->hasRight('margins', 'liretous')
            || !$user->hasRight('margins', 'creer') || !$user->hasRight('margins', 'read', 'all'))) {
            throw new ToolCallException('Accès aux marges de toutes les factures requis.');
        }
        $currency = getDolCurrency();
        $p = MAIN_DB_PREFIX;
        $today = dol_print_date(dol_now(), '%Y-%m-%d');
        $months = "(CASE WHEN t.unit_frequency = 'm' THEN t.frequency WHEN t.unit_frequency = 'y' THEN 12 * t.frequency END)";
        $eligible = "t.suspended = 0 AND t.date_when IS NOT NULL AND COALESCE(t.usenewprice,0) = 0 AND t.total_ht > 0"
            ." AND COALESCE(t.multicurrency_code,'') IN ('','".$db->escape($currency)."') AND $months > 0"
            ." AND (COALESCE(t.nb_gen_max,0) = 0 OR t.nb_gen_max > COALESCE(t.nb_gen_done,0))";
        $fields = "COUNT(*) AS models, SUM(CASE WHEN $eligible THEN 1 ELSE 0 END) AS included,"
            ." SUM(CASE WHEN $eligible AND DATE(t.date_when) < '$today' THEN 1 ELSE 0 END) AS overdue,"
            ." SUM(CASE WHEN $eligible THEN t.total_ht / $months ELSE 0 END) AS monthly";
        $join = '';
        if ($with_margins) {
            $fields .= ", SUM(CASE WHEN $eligible AND (d.cost IS NULL OR d.missing > 0) THEN 1 ELSE 0 END) AS incomplete,"
                ." SUM(CASE WHEN $eligible THEN d.cost / $months ELSE 0 END) AS monthly_cost";
            $join = " LEFT JOIN (SELECT fk_facture, SUM(qty * buy_price_ht) AS cost,"
                ." SUM(CASE WHEN buy_price_ht > 0 AND qty > 0 THEN 0 ELSE 1 END) AS missing"
                ." FROM {$p}facturedet_rec GROUP BY fk_facture) d ON d.fk_facture = t.rowid";
        }
        $sql = "SELECT $fields FROM {$p}facture_rec t JOIN {$p}societe s ON t.fk_soc = s.rowid".$join
            .' WHERE t.entity = '.((int) $conf->entity).' AND s.entity IN ('.getEntity('societe').')'.Access::scope('t.fk_soc');
        if ($thirdparty_id !== null) {
            $sql .= ' AND t.fk_soc = '.Access::id($thirdparty_id);
        }
        $row = Access::one($sql);
        $totals = [];
        foreach ($row as $key => $value) {
            if ($value !== null && !is_numeric($value)) {
                throw new ToolCallException('Donnée de synthèse non numérique.');
            }
            $totals[$key] = (float) ($value ?? 0);
        }
        $monthly = $totals['monthly'];
        $result = ['currency' => $currency, 'models_included' => (int) $totals['included'],
            'models_excluded' => (int) $totals['models'] - (int) $totals['included'], 'overdue' => (int) $totals['overdue'],
            'mrr_ht' => (float) price2num($monthly, 'MT'), 'arr_ht' => (float) price2num(12 * $monthly, 'MT'),
            'basis' => 'Rythme théorique des modèles actifs, même à démarrage futur. Les doublons éventuels sont inclus. Ni encaissements ni prévision garantie sur 12 mois.'];
        if ($with_margins) {
            $result['incomplete_cost_models'] = (int) $totals['incomplete'];
            $result['monthly_gross_margin'] = $totals['incomplete'] || !$totals['included'] ? null
                : (float) price2num($monthly - (float) $totals['monthly_cost'], 'MT');
        }
        return $result;
    }
}
