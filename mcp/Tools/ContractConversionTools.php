<?php

namespace Dolibarr\McpServer\Tools;

use Dolibarr\McpServer\Access;
use Dolibarr\McpServer\Limits;
use Dolibarr\McpServer\Subtotals;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Capability\Attribute\Schema;
use Mcp\Server\Exception\ToolCallException;

/** Correspond au parcours de création depuis une vente de contrat/card.php. */
final class ContractConversionTools
{
    /** @return array<string,mixed> */
    #[McpTool(name: 'contract_from_sale', description: 'Créer un contrat brouillon lié au devis signé ou à la commande validée. Confirmer le TTC de la vente. Vente mixte : confirmer aussi expected_services_ttc pour exclure les biens. Dates AAAA-MM-JJ si absentes des services. Si une commande est liée, partir de celle-ci.')]
    public function convert(#[Schema(enum: ['proposal', 'order'])] string $kind, int $id, string $expected_ref, float $expected_total_ttc, string $start, ?string $end = null, ?float $expected_services_ttc = null): array
    {
        Access::check('contrat', 'lire');
        Access::check('contrat', 'creer');
        $from = Access::date($start);
        $until = $end === null ? 0 : Access::date($end);
        if ($until && $until < $from) {
            throw new ToolCallException('Dates de prestation inversées.');
        }
        $ttc = $expected_services_ttc ?? $expected_total_ttc;
        $contractId = Access::transaction(function () use ($kind, $id, $expected_ref, $expected_total_ttc, $from, $until, $expected_services_ttc, $ttc): int {
            global $db, $user;
            require_once DOL_DOCUMENT_ROOT.'/contrat/class/contrat.class.php';
            require_once DOL_DOCUMENT_ROOT.'/core/lib/price.lib.php';
            $source = $this->source($kind, $id);
            if ($source->ref !== $expected_ref || (float) $source->total_ttc !== $expected_total_ttc
                || (!empty($source->multicurrency_code) && $source->multicurrency_code !== getDolCurrency())) {
                throw new ToolCallException('Relire la référence, le total TTC et la devise de la vente.');
            }
            Limits::document($source->total_ttc, $source->multicurrency_code);
            Subtotals::inspect($source);
            $services = [];
            foreach ($source->lines as $line) {
                if (Subtotals::isNative($line)) {
                    continue;
                }
                if (!empty($line->special_code) || !empty($line->fk_remise_except) || !empty($line->fk_parent_line)
                    || (float) $line->qty <= 0 || (float) $line->subprice < 0 || (float) $line->total_ttc < 0) {
                    throw new ToolCallException('Ligne spéciale, option, remise fixe ou composition. Convertir dans Dolibarr.');
                }
                if ((int) $line->product_type === 0 && $expected_services_ttc !== null) {
                    continue;
                }
                if ((int) $line->product_type !== 1) {
                    throw new ToolCallException('Vente mixte. Confirmer le TTC des seuls services dans expected_services_ttc.');
                }
                $services[] = $line;
            }
            if (!$services || count($services) > 99 || (float) price2num(array_sum(array_column($services, 'total_ttc')), 'MT') !== $ttc) {
                throw new ToolCallException('Confirmer le total TTC de 1 à 99 prestations.');
            }
            $c = new \Contrat($db);
            $c->socid = Access::id((int) $source->socid);
            $c->date_contrat = dol_now();
            $c->commercial_signature_id = $c->commercial_suivi_id = (int) $user->id;
            $c->origin = $source->element;
            $c->origin_id = $id;
            $c->linked_objects = [$c->origin => $id];
            if ($c->fetch_thirdparty() <= 0 || $c->create($user) <= 0 || !$c->thirdparty) {
                throw new ToolCallException('Création du contrat impossible.');
            }
            $c->societe = $c->thirdparty;
            foreach ($services as $i => $line) {
                $first = $line->date_start ?: $from;
                $last = $line->date_end ?: $until;
                $vat = $line->tva_tx.($line->vat_src_code ? ' ('.$line->vat_src_code.')' : '');
                if (($last && dol_print_date($last, '%Y-%m-%d') < dol_print_date($first, '%Y-%m-%d'))
                    || $c->addline((string) $line->desc, $line->subprice, $line->qty, $vat, (float) $line->localtax1_tx, (float) $line->localtax2_tx,
                        (int) $line->fk_product, (float) $line->remise_percent, $first, $last, 'HT', 0, (int) $line->info_bits,
                        $line->fk_fournprice, (float) $line->pa_ht, [], $line->fk_unit, $i + 1) <= 0) {
                    throw new ToolCallException('Vérifier les dates et les prestations du contrat.');
                }
            }
            $cid = (int) $c->id;
            if ($c->fetch($cid) <= 0 || (int) $c->status !== \Contrat::STATUS_DRAFT || (int) $c->socid !== (int) $source->socid
                || count($c->lines) !== count($services) || (float) price2num(array_sum(array_column($c->lines, 'total_ttc')), 'MT') !== $ttc) {
                throw new ToolCallException('Conversion incohérente. Vérifier les lignes et les montants.');
            }
            Limits::contract($c->lines);
            $type = $kind === 'proposal' ? 'propal' : 'commande';
            Access::one('SELECT rowid FROM '.MAIN_DB_PREFIX."element_element WHERE sourcetype = '$type' AND fk_source = $id AND targettype = 'contrat' AND fk_target = $cid");
            return $cid;
        });
        return ['id' => $contractId, 'status' => 0, 'total_ttc' => $ttc, 'source_kind' => $kind, 'source_id' => $id];
    }

    private function source(string $kind, int $id): \Propal|\Commande
    {
        global $db, $conf;
        $type = match ($kind) {
            'proposal' => 'propal', 'order' => 'commande',
            default => throw new ToolCallException('Vente attendue : proposal ou order.'),
        };
        Access::check($type, 'lire');
        $row = Access::one("SELECT fk_soc FROM ".MAIN_DB_PREFIX.$type.' WHERE rowid = '.Access::id($id)
            .' AND entity = '.((int) $conf->entity).Access::scope('fk_soc'), true);
        if (!is_numeric($row['fk_soc'])) {
            throw new ToolCallException('Tiers introuvable.');
        }
        Access::party((int) $row['fk_soc'], true);
        $count = Access::rows('SELECT rowid FROM '.MAIN_DB_PREFIX.$type.'det WHERE fk_'.$type.' = '.$id.' ORDER BY rowid', 100, 0, true)['count'];
        require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
        require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
        $sale = $type === 'propal' ? new \Propal($db) : new \Commande($db);
        if (!$count || $count === 100 || $sale->fetch($id) <= 0 || count($sale->lines) !== $count
            || (int) $sale->status !== ($type === 'propal' ? \Propal::STATUS_SIGNED : \Commande::STATUS_VALIDATED)) {
            throw new ToolCallException('Devis signé ou commande validée avec au plus 99 lignes attendu.');
        }
        if ($sale instanceof \Commande && ($sale->billed || (isModEnabled('workflow') && getDolGlobalString('WORKFLOW_ORDER_AUTOCREATE_INVOICE')))) {
            throw new ToolCallException('Commande déjà facturée ou facturation automatique active à la clôture. Vérifier dans Dolibarr.');
        }
        $this->unlinked($type, $id);
        // Une seule voie de conversion pour le couple devis-commande.
        if ($type === 'propal') {
            if ($this->links('propal', $id, 'commande')) {
                throw new ToolCallException('Une commande est déjà liée. Relire cette commande avant conversion.');
            }
        } else {
            foreach ($this->links('commande', $id, 'propal') as $link) {
                if (!is_numeric($link['other'])) {
                    throw new ToolCallException('Lien de commande invalide.');
                }
                $this->unlinked('propal', (int) $link['other']);
            }
        }
        return $sale;
    }

    private function unlinked(string $type, int $id): void
    {
        if ($this->links($type, $id, 'contrat') || $this->links($type, $id, 'facture')) {
            throw new ToolCallException('Un contrat ou une facture est déjà lié à la vente. Vérifier les liens dans Dolibarr.');
        }
    }

    /** @return list<array<string,mixed>> */
    private function links(string $type, int $id, string $target): array
    {
        $r = Access::rows("SELECT CASE WHEN sourcetype = '$type' THEN fk_target ELSE fk_source END AS other"
            .' FROM '.MAIN_DB_PREFIX."element_element WHERE (sourcetype = '$type' AND fk_source = $id AND targettype = '$target')"
            ." OR (targettype = '$type' AND fk_target = $id AND sourcetype = '$target')", 100, 0, true);
        if ($r['count'] === 100) {
            throw new ToolCallException('Trop de liens. Vérifier les pièces dans Dolibarr.');
        }
        return $r['rows'];
    }
}
