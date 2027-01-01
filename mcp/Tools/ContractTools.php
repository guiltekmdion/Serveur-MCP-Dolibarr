<?php

namespace Dolibarr\McpServer\Tools;

use Dolibarr\McpServer\Access;
use Dolibarr\McpServer\Limits;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Exception\ToolCallException;

/** Les opérations portent sur un seul contrat verrouillé, avec ses lignes natives. */
final class ContractTools
{
    private function load(int $id, string $ref, string $right, bool $draft): \Contrat
    {
        global $db, $conf;
        Access::check('contrat', 'lire');
        Access::check('contrat', $right);
        require_once DOL_DOCUMENT_ROOT.'/contrat/class/contrat.class.php';
        require_once DOL_DOCUMENT_ROOT.'/core/lib/price.lib.php';
        $sql = 'SELECT rowid, fk_soc FROM '.MAIN_DB_PREFIX.'contrat WHERE rowid = '.Access::id($id)
            .' AND entity = '.((int) $conf->entity).Access::scope('fk_soc');
        $locked = Access::rows($sql, 1, 0, true)['rows'][0] ?? throw new ToolCallException('Contrat inaccessible.');
        if (!is_numeric($locked['fk_soc'])) {
            throw new ToolCallException('Tiers du contrat introuvable.');
        }
        Access::party((int) $locked['fk_soc']);
        $lines = Access::rows('SELECT rowid, multicurrency_code FROM '.MAIN_DB_PREFIX.'contratdet WHERE fk_contrat = '.$id.' ORDER BY rowid', 100, 0, true);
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
        $c->societe = $c->thirdparty;
        return $c;
    }

    private function line(\Contrat $c, int $id, int $status): \ContratLigne
    {
        foreach ($c->lines as $line) {
            if ((int) $line->id === Access::id($id) && (int) $line->statut === $status) {
                return $line;
            }
        }
        throw new ToolCallException('Ligne absente de ce contrat ou statut incompatible.');
    }

    /** @return array<string,int> */
    #[McpTool(name: 'contract_save_line', description: 'Ajouter (action add) ou remplacer (update avec line_id) une ligne libre simple d’un contrat brouillon. Renseigner toutes les valeurs HT et dates AAAA-MM-JJ. Sans end, aucune fin prévue.')]
    public function save(int $id, string $expected_ref, string $action, string $description, float $unit_price_ht, float $quantity, float $vat_rate, string $start, ?string $end = null, ?int $line_id = null): array
    {
        $from = Access::date($start);
        $until = $end === null ? 0 : Access::date($end);
        $description = Access::text($description, 4000);
        if ($action !== ($line_id === null ? 'add' : 'update') || ($until && $until < $from)
            || !is_finite($quantity) || $quantity <= 0 || !is_finite($unit_price_ht) || $unit_price_ht < 0
            || !is_finite($vat_rate) || $vat_rate < 0 || $vat_rate > 100) {
            throw new ToolCallException('Vérifier action, line_id, dates, quantité, prix et TVA.');
        }
        $saved = Access::transaction(function () use ($id, $expected_ref, $line_id, $description, $unit_price_ht, $quantity, $vat_rate, $from, $until): int {
            $c = $this->load($id, $expected_ref, 'creer', true);
            if ($line_id === null) {
                if (count($c->lines) >= 99) {
                    throw new ToolCallException('Terminer ce contrat dans Dolibarr.');
                }
                return $c->addline($description, $unit_price_ht, $quantity, $vat_rate, 0, 0, 0, 0, $from, $until);
            }
            $line = $this->line($c, $line_id, \ContratLigne::STATUS_INITIAL);
            if ($line->fk_product || $line->fk_fournprice || $line->info_bits || $line->fk_unit || $line->vat_src_code
                || (float) $line->localtax1_tx || (float) $line->localtax2_tx || $line->date_start_real || $line->date_end_real) {
                throw new ToolCallException('Utiliser une ligne libre sans options ni taxes locales.');
            }
            $ok = $c->updateline($line_id, $description, $unit_price_ht, $quantity, (float) $line->remise_percent,
                $from, $until, $vat_rate, pa_ht: (float) $line->pa_ht, rang: (int) $line->rang);
            return $ok > 0 ? $line_id : -1;
        });
        return ['id' => $id, 'line_id' => $saved];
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
    #[McpTool(name: 'contract_service', description: 'Après accord, activer (activate) une ligne initiale ou arrêter (stop) une ligne active de contrat validé. Date effective AAAA-MM-JJ, fin prévue conservée.')]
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
    #[McpTool(name: 'contract_close', description: 'Après accord, clôturer maintenant tous les services non clôturés du contrat validé, y compris les lignes jamais activées. Confirmer leur nombre exact dans expected_count.')]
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
            return $c->closeAll($user);
        });
        return ['id' => $id, 'closed_lines' => $expected_count];
    }

    /** @return array<string,int> */
    #[McpTool(name: 'invoice_from_contract', description: 'Après accord sur le contrat et son total TTC, créer une première facture brouillon de toutes ses lignes actives. Refus si ligne inactive, expirée ou facture déjà liée. Aucun échéancier créé.')]
    public function invoice(int $contract_id, string $expected_ref, float $expected_total_ttc): array
    {
        Access::check('facture', 'lire');
        Access::check('facture', 'creer');
        $invoiceId = Access::transaction(function () use ($contract_id, $expected_ref, $expected_total_ttc): int {
            global $db, $user;
            require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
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
            $invoice = new \Facture($db);
            if ($invoice->createFromContract($c, $user) <= 0 || $invoice->fetch((int) $invoice->id) <= 0
                || (int) $invoice->socid !== (int) $c->socid || (int) $invoice->status !== \Facture::STATUS_DRAFT
                || (float) $invoice->total_ttc !== $expected_total_ttc || count($invoice->lines) !== count($c->lines)) {
                throw new ToolCallException('Création de la facture du contrat refusée ou incohérente.');
            }
            Access::one('SELECT rowid FROM '.MAIN_DB_PREFIX.'element_element'
                ." WHERE sourcetype = 'contrat' AND fk_source = ".$contract_id
                ." AND targettype = 'facture' AND fk_target = ".((int) $invoice->id));
            return (int) $invoice->id;
        });
        return ['id' => $invoiceId, 'contract_id' => $contract_id, 'status' => 0];
    }
}
