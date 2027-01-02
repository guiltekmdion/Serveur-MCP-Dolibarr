<?php

namespace Dolibarr\McpServer\Tools;

use Mcp\Server\Exception\ToolCallException;
use Dolibarr\McpServer\Access;
use Dolibarr\McpServer\Limits;
use Dolibarr\McpServer\SalesReview;
use Dolibarr\McpServer\Selection;
use Dolibarr\McpServer\Subtotals;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Capability\Attribute\Schema;

/**
 * Documents de vente. Les lectures ne renvoient ni notes privées, ni marges par défaut,
 * ni objets Dolibarr bruts. Les écritures passent par les méthodes métier.
 */
final class SalesTools
{
    use \Dolibarr\McpServer\SalesEditing;

    private const KINDS = ['proposal', 'order', 'invoice'];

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

    /** @return array<string,string>|null */
    public function draftChoice(string $kind, int $id, bool $lock): ?array
    {
        global $conf;
        $from = $this->visibility($kind).' AND d.entity = '.((int) $conf->entity).' AND d.fk_statut = 0'
            .($kind === 'invoice' ? ' AND d.type = 0' : '');
        $draft = Access::one('SELECT d.fk_soc, d.ref, d.total_ttc, s.nom'.$from.' AND d.rowid = '.Access::id($id), $lock);
        if (!is_numeric($draft['fk_soc']) || !is_numeric($draft['total_ttc']) || !is_string($draft['ref']) || !is_string($draft['nom'])) {
            throw new ToolCallException('Brouillon incomplet. Vérifier la référence, le tiers et le total.');
        }
        $others = $from.' AND d.fk_soc = '.((int) $draft['fk_soc']).' AND d.rowid <> '.$id;
        if (!Access::rows('SELECT 1'.$others, 1)['count']) {
            return null;
        }
        return [
            'reason' => 'Plusieurs brouillons du même type pour ce client. Vérifier la référence avant ajout.',
            'document_ref' => $draft['ref'], 'customer' => $draft['nom'],
            'thirdparty_id' => (string) $draft['fk_soc'], 'total_ttc' => (string) $draft['total_ttc'],
        ];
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
            .($kind === 'proposal' ? ', CAST(d.fin_validite AS DATE) AS valid_until, CAST(d.date_valid AS DATE) AS validated_on' : '')
            .($kind === 'invoice' ? ', d.type, d.date_lim_reglement AS due_date' : '')
            .$this->visibility($kind);
        if ($thirdparty_id !== null) {
            $sql .= ' AND d.fk_soc = '.Access::id($thirdparty_id);
        }
        if ($status !== null) {
            $sql .= ' AND d.fk_statut = '.$status;
        }
        $sql .= $this->period('d.'.$date, $from, $to)." ORDER BY d.$date DESC, d.rowid DESC";
        $page = Access::rows($sql, $limit, $offset);
        if ($kind === 'proposal') {
            foreach ($page['rows'] as $i => $row) {
                if (is_numeric($row['status'])) {
                    $page['rows'][$i] += $this->proposalState((int) $row['status'], is_string($row['valid_until']) ? $row['valid_until'] : null);
                }
            }
        }
        return $page;
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'proposal_list', description: 'Lister les devis et leurs fins de validité par tiers, dates de devis incluses AAAA-MM-JJ et statut (-1 annulé, 0 brouillon, 1 validé, 2 accepté, 3 refusé, 4 facturé).')]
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

    private function load(string $kind, ?int $id, ?string $ref = null, ?string $ref_ext = null): \Propal|\Commande|\Facture
    {
        global $db;
        if ((int) ($id !== null) + (int) ($ref !== null) + (int) ($ref_ext !== null) !== 1 || ($id === null && trim((string) ($ref ?? $ref_ext)) === '')) {
            throw new ToolCallException('Fournir une seule valeur parmi id, ref et ref_ext.');
        }
        $where = $id !== null ? 'd.rowid = '.Access::id($id)
            : ($ref_ext !== null ? 'd.ref_ext' : 'd.ref')." = '".$db->escape((string) ($ref ?? $ref_ext))."'";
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

    /** @return array{status_label:string,valid_until:?string,expired:?bool} */
    private function proposalState(int $status, ?string $until): array
    {
        return [
            'status_label' => match ($status) {
                -1 => 'Annulé', 0 => 'Brouillon', 1 => 'Validé', 2 => 'Accepté', 3 => 'Refusé', 4 => 'Facturé',
                default => 'Inconnu',
            },
            'valid_until' => $until,
            // La date affichée sur le devis reste valable jusqu’à la fin de la journée.
            'expired' => $until === null ? null : $until < dol_print_date(dol_now(), '%Y-%m-%d'),
        ];
    }

    /** @return array<string,mixed> */
    private function state(\Propal|\Commande|\Facture $doc): array
    {
        $state = [
            'id' => (int) $doc->id, 'ref' => $doc->ref, 'status' => (int) $doc->status,
            'date' => dol_print_date($doc->date, '%Y-%m-%d'), 'total_ttc' => $doc->total_ttc,
            'validated_on' => $doc->date_validation ? dol_print_date($doc->date_validation, '%Y-%m-%d') : null,
        ];
        if ($doc instanceof \Propal) {
            $state += $this->proposalState((int) $doc->status, $doc->fin_validite ? dol_print_date($doc->fin_validite, '%Y-%m-%d') : null);
            $state['accepted_on'] = in_array((int) $doc->status, [\Propal::STATUS_SIGNED, \Propal::STATUS_BILLED], true) && $doc->date_signature
                ? dol_print_date($doc->date_signature, '%Y-%m-%d') : null;
        }
        return $state;
    }

    /** @return array<string,mixed> */
    private function details(string $kind, ?int $id, ?string $ref, bool $with_margins, ?string $ref_ext): array
    {
        global $user;
        $doc = $this->load($kind, $id, $ref, $ref_ext);
        $canViewMargins = $this->marginAccess($doc, $with_margins);
        $data = [
            'customer_ref' => $doc->ref_client, 'payment_term_id' => $doc->cond_reglement_id,
            'payment_method_id' => $doc->mode_reglement_id,
            'thirdparty_id' => (int) $doc->socid,
            'total_ht' => $doc->total_ht, 'total_tva' => $doc->total_tva,
            'currency' => getDolCurrency(), 'lines' => [],
        ] + $this->state($doc);
        if ($doc instanceof \Facture) {
            $data['type'] = (int) $doc->type;
            $data['remaining_balance'] = $doc->getRemainToPay();
            $data['due_date'] = dol_print_date($doc->date_lim_reglement, '%Y-%m-%d');
        }
        $remaining = $doc instanceof \Commande && isModEnabled('expedition') && $user->hasRight('expedition', 'lire')
            ? FulfillmentTools::remaining($doc) : [];
        [$markers, $summary] = Subtotals::read($doc);
        foreach ($doc->lines as $line) {
            if ((int) $line->product_type === 9) {
                $data['lines'][] = Subtotals::presentation($line, $markers);
                continue;
            }
            $data['price_context'] ??= 'unit_price_ht est le prix HT de la pièce avant remise. Avec product_id = 0, aucun article du catalogue n’est lié. Même avec un article lié, le tarif catalogue actuel doit être vérifié séparément.';
            $record = [
                'line_type' => (int) $line->product_type === 1 ? 'service' : 'product', 'rank' => (int) ($line->rang ?? 0),
                'id' => (int) $line->id, 'product_id' => (int) $line->fk_product,
                'description' => $line->desc, 'quantity' => $line->qty, 'unit_price_ht' => $line->subprice,
                'vat_rate' => $line->tva_tx, 'discount_percent' => $line->remise_percent,
                'total_ht' => $line->total_ht, 'total_ttc' => $line->total_ttc,
            ];
            if ((int) $doc->status === 0 && $this->simpleLine($line)) {
                $record['revision'] = $this->lineRevision($line, $canViewMargins);
            }
            if ($with_margins) {
                $record['cost_price_ht'] = $line->pa_ht;
                $record['margin_percent'] = $line->marge_tx;
                $record['markup_on_sales_percent'] = $line->marque_tx;
            }
            if (isset($remaining[$line->id])) {
                $record['remaining_to_ship'] = $remaining[$line->id];
            }
            $data['lines'][] = $record;
        }
        if ((int) $doc->status === 0) {
            $data['review'] = SalesReview::inspect($doc, $canViewMargins);
            $data['review']['next'] = $data['review']['blocking'] ? 'Corriger les points bloquants puis relire la pièce.'
                : 'Vérifier tiers, lignes, dates et totaux. Présenter les avertissements avant accord. Pour valider, transmettre review.revision dans expected_revision.';
        }
        return $data + $summary;
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'proposal_get', description: 'Lire un devis par id ou référence exacte, avec lignes, statut, validation et fin de validité incluse. Une date dépassée ne classe pas le devis comme refusé. ref_ext permet une recherche par référence externe. with_margins exige les droits de marge. Sur brouillon, relire review avant validation.')]
    public function proposal(?int $id = null, ?string $ref = null, bool $with_margins = false, ?string $ref_ext = null): array
    {
        return $this->details('proposal', $id, $ref, $with_margins, $ref_ext);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'order_get', description: 'Lire une commande client et ses lignes par id ou référence. remaining_to_ship exclut les quantités en brouillon d’expédition. ref_ext permet une recherche par référence externe. with_margins exige les droits de marge. Sur brouillon, relire review avant validation.')]
    public function order(?int $id = null, ?string $ref = null, bool $with_margins = false, ?string $ref_ext = null): array
    {
        return $this->details('order', $id, $ref, $with_margins, $ref_ext);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'invoice_get', description: 'Lire une facture client et ses lignes par id ou référence exacte. ref_ext permet une recherche par référence externe. with_margins exige les droits de marge. Sur brouillon, relire review avant validation.')]
    public function invoice(?int $id = null, ?string $ref = null, bool $with_margins = false, ?string $ref_ext = null): array
    {
        return $this->details('invoice', $id, $ref, $with_margins, $ref_ext);
    }

    /** @return array<string,mixed> */
    private function create(string $kind, int $thirdparty_id, ?string $date, ?string $expected_customer, ?int $valid_days = null, ?string $valid_until = null): array
    {
        global $user;
        [$module] = $this->type($kind);
        Access::check($module, 'creer');
        Access::party($thirdparty_id);
        $doc = $this->blank($kind);
        $doc->socid = $thirdparty_id;
        $doc->date = $date === null ? dol_now() : Access::date($date);
        if ($doc instanceof \Propal) {
            if ($valid_days !== null && $valid_until !== null) {
                throw new ToolCallException('Choisir une durée valid_days ou une date valid_until.');
            }
            // Comme la fiche, partir de midi, y compris au changement d’heure.
            $date ??= dol_print_date($doc->date, '%Y-%m-%d');
            $doc->date = Access::date($date);
            if ($valid_until !== null) {
                $valid_days = $this->validityDays($date, $valid_until);
            }
            $valid_days ??= getDolGlobalInt('PROPALE_VALIDITY_DURATION', 15);
            if ($valid_days < 1 || $valid_days > 3650) {
                throw new ToolCallException('La validité du devis doit être comprise entre 1 et 3650 jours.');
            }
            $doc->duree_validite = $valid_days;
        }
        if ($doc->fetch_thirdparty() <= 0 || empty($doc->thirdparty->client)) {
            throw new ToolCallException('Client ou prospect requis.');
        }
        $doc->cond_reglement_id = (int) $doc->thirdparty->cond_reglement_id;
        $doc->mode_reglement_id = (int) $doc->thirdparty->mode_reglement_id;
        Access::transaction(function () use ($doc, $user, $valid_until, $thirdparty_id, $expected_customer): int {
            Selection::customer($thirdparty_id, $expected_customer);
            if ($doc->create($user) <= 0) {
                throw new ToolCallException('Création du brouillon refusée par Dolibarr.');
            }
            $this->verifyState($doc, 0, $valid_until);
            return (int) $doc->id;
        });
        return $this->state($doc);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'proposal_create', description: 'Créer un devis brouillon vide. Date du devis et valid_until au format AAAA-MM-JJ. Indiquer soit la fin de validité incluse, soit valid_days (1 à 3650 jours), sinon utiliser la durée configurée dans Dolibarr. Vérifier expected_customer (nom unique ou code client exact), obligatoire en mode strict.')]
    public function createProposal(int $thirdparty_id, ?string $date = null, ?int $valid_days = null, ?string $valid_until = null, ?string $expected_customer = null): array
    {
        return $this->create('proposal', $thirdparty_id, $date, $expected_customer, $valid_days, $valid_until);
    }

    private function validityDays(string $date, string $until): int
    {
        Access::date($until);
        $days = (int) (new \DateTimeImmutable($date))->diff(new \DateTimeImmutable($until))->format('%r%a');
        if ($days < 1 || $days > 3650) {
            throw new ToolCallException('Choisir une date de fin entre 1 et 3650 jours après la date du devis.');
        }
        return $days;
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'proposal_set_validity', description: 'Modifier la fin de validité incluse (valid_until, AAAA-MM-JJ) d’un devis brouillon uniquement. Confirmer sa référence actuelle.')]
    public function setValidity(int $id, string $valid_until, string $expected_ref): array
    {
        $state = [];
        Access::transaction(function () use ($id, $valid_until, $expected_ref, &$state): int {
            global $user;
            $doc = $this->draft('proposal', $id);
            if (!$doc instanceof \Propal || $doc->ref !== $expected_ref || !$doc->date) {
                throw new ToolCallException('Vérifier la référence et la date du devis brouillon.');
            }
            $this->validityDays(dol_print_date($doc->date, '%Y-%m-%d'), $valid_until);
            if ($doc->set_echeance($user, Access::date($valid_until)) <= 0) {
                throw new ToolCallException('Modification de la validité refusée par Dolibarr.');
            }
            $this->verifyState($doc, \Propal::STATUS_DRAFT, $valid_until);
            $state = $this->state($doc);
            return $id;
        });
        return $state;
    }

    /** Relire dans la transaction pour tenir compte de la numérotation et des déclencheurs. */
    private function verifyState(\Propal|\Commande|\Facture $doc, int $status, ?string $until = null): void
    {
        if ($doc->fetch((int) $doc->id) <= 0 || (int) $doc->status !== $status || empty($doc->ref)
            || ($until !== null && (!$doc instanceof \Propal || dol_print_date($doc->fin_validite, '%Y-%m-%d') !== $until))) {
            throw new ToolCallException('État attendu non confirmé par Dolibarr.');
        }
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'order_create', description: 'Créer une commande client en brouillon vide. Date facultative AAAA-MM-JJ. Vérifier expected_customer (nom unique ou code client exact), obligatoire en mode strict.')]
    public function createOrder(int $thirdparty_id, ?string $date = null, ?string $expected_customer = null): array
    {
        return $this->create('order', $thirdparty_id, $date, $expected_customer);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'invoice_create', description: 'Créer une facture client standard en brouillon vide. Date facultative AAAA-MM-JJ. Vérifier expected_customer (nom unique ou code client exact), obligatoire en mode strict.')]
    public function createInvoice(int $thirdparty_id, ?string $date = null, ?string $expected_customer = null): array
    {
        return $this->create('invoice', $thirdparty_id, $date, $expected_customer);
    }

    /** Les écritures sont sérialisées sur la pièce source dans Access::transaction. */
    private function lock(string $kind, int $id, bool $lockLines = false): \Propal|\Commande|\Facture
    {
        global $db, $conf;
        $sql = 'SELECT d.rowid'.$this->visibility($kind).' AND d.rowid = '.Access::id($id)
            .' AND d.entity = '.((int) $conf->entity).' FOR UPDATE';
        $res = $db->query($sql);
        if (!$res || $res === true || !$db->fetch_object($res)) {
            throw new ToolCallException('Document inaccessible dans cette entité.');
        }
        $db->free($res);
        if ($lockLines) {
            // Le détail et le TTC doivent correspondre à la même version au moment de la validation.
            [$table] = $this->type($kind);
            $lines = $db->query('SELECT rowid FROM '.MAIN_DB_PREFIX.$table.'det WHERE fk_'.$table.' = '.Access::id($id).' ORDER BY rowid FOR UPDATE');
            if (!$lines || $lines === true) {
                throw new ToolCallException('Impossible de verrouiller les lignes de vente.');
            }
            $db->free($lines);
        }
        return $this->load($kind, $id);
    }

    private function draft(string $kind, int $id, bool $validating = false): \Propal|\Commande|\Facture
    {
        [$module, , , $advanced] = $this->type($kind);
        if ($validating && getDolGlobalString('MAIN_USE_ADVANCED_PERMS')) {
            Access::check($module, $advanced, 'validate');
        } else {
            Access::check($module, 'creer');
        }
        $doc = $this->lock($kind, $id, $validating);
        $this->checkDraft($doc);
        if (!$validating && $doc instanceof \Facture) {
            // Le bon ou le contrat détermine les lignes, les périodes et les montants.
            $this->ensureUnlinked('facture', $id, 'shipping');
            $this->ensureNotContractInvoice($id);
        }
        return $doc;
    }

    private function checkDraft(\Propal|\Commande|\Facture $doc): void
    {
        global $conf;
        if ((int) $doc->entity !== (int) $conf->entity) {
            throw new ToolCallException('Document inaccessible dans cette entité.');
        }
        if ((int) $doc->status !== 0 || ($doc instanceof \Facture && (int) $doc->type !== \Facture::TYPE_STANDARD)) {
            throw new ToolCallException('Brouillon standard requis.');
        }
        if (!empty($doc->multicurrency_code) && $doc->multicurrency_code !== getDolCurrency()) {
            throw new ToolCallException('Modifier les pièces en devise étrangère dans Dolibarr.');
        }
    }

    /** @return array<string,int> */
    private function add(string $kind, int $id, string $description, float $quantity, ?float $unit_price_ht, ?float $vat_rate, ?int $product_id, bool $service, ?string $expected_product_ref): array
    {
        if ($product_id === null && $expected_product_ref !== null) {
            throw new ToolCallException('Fournir product_id avec expected_product_ref. Aucune ligne libre créée.');
        }
        $description = Access::text($description, 4000);
        if (!is_finite($quantity) || $quantity <= 0) {
            throw new ToolCallException('Quantité, prix HT ou taux de TVA invalide.');
        }
        $line_id = Access::transaction(function () use ($kind, $id, $description, $quantity, $unit_price_ht, $vat_rate, $product_id, $service, $expected_product_ref): int {
            global $db, $mysoc;
            $doc = $this->draft($kind, $id);
            if ($doc->fetch_thirdparty() <= 0 || !$doc->thirdparty) {
                throw new ToolCallException('Tiers indisponible.');
            }
            $type = Selection::line($kind, $id, $product_id, $expected_product_ref) ?? (int) $service;
            $discount = 0.0;
            if ($product_id !== null) {
                require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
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
    #[McpTool(name: 'proposal_add_line', description: 'Ajouter une ligne de devis brouillon, prix unitaire HT et TVA en pourcentage. Sur produit, prix HT omis avec remise client selon product_sell_price, TVA omise selon le tiers. Sinon service libre par défaut. Avec product_id, préciser expected_product_ref en cas de doublon ou en mode strict.')]
    public function addProposalLine(int $id, string $description, float $quantity, ?float $unit_price_ht = null, ?float $vat_rate = null, ?int $product_id = null, bool $service = true, ?string $expected_product_ref = null): array
    {
        return $this->add('proposal', $id, $description, $quantity, $unit_price_ht, $vat_rate, $product_id, $service, $expected_product_ref);
    }

    /** @return array<string,int> */
    #[McpTool(name: 'order_add_line', description: 'Ajouter une ligne à une commande client brouillon, prix unitaire HT et TVA en pourcentage. Sur produit, prix HT omis avec remise client selon product_sell_price, TVA omise selon le tiers. Sinon service libre par défaut. Avec product_id, préciser expected_product_ref en cas de doublon ou en mode strict.')]
    public function addOrderLine(int $id, string $description, float $quantity, ?float $unit_price_ht = null, ?float $vat_rate = null, ?int $product_id = null, bool $service = true, ?string $expected_product_ref = null): array
    {
        return $this->add('order', $id, $description, $quantity, $unit_price_ht, $vat_rate, $product_id, $service, $expected_product_ref);
    }

    /** @return array<string,int> */
    #[McpTool(name: 'invoice_add_line', description: 'Ajouter une ligne à une facture client brouillon, prix unitaire HT et TVA en pourcentage. Sur produit, prix HT omis avec remise client selon product_sell_price, TVA omise selon le tiers. Sinon service libre par défaut. Avec product_id, préciser expected_product_ref en cas de doublon ou en mode strict.')]
    public function addInvoiceLine(int $id, string $description, float $quantity, ?float $unit_price_ht = null, ?float $vat_rate = null, ?int $product_id = null, bool $service = true, ?string $expected_product_ref = null): array
    {
        return $this->add('invoice', $id, $description, $quantity, $unit_price_ht, $vat_rate, $product_id, $service, $expected_product_ref);
    }

    /** @return array<string,int> */
    #[McpTool(name: 'sales_add_title', description: 'Ouvrir une section native en fin de brouillon client (kind proposal, order ou invoice). Niveau 1 par défaut, 2 pour un sous-groupe. Conserver line_id pour sales_add_subtotal.')]
    public function addTitle(#[Schema(enum: self::KINDS)] string $kind, int $id, string $title, int $level = 1): array
    {
        $lineId = Access::transaction(fn (): int => Subtotals::append($this->draft($kind, $id), $title, $level, null));
        return ['id' => $id, 'line_id' => $lineId];
    }

    /** @return array<string,int> */
    #[McpTool(name: 'sales_add_subtotal', description: 'Clore le dernier titre ouvert avec son vrai sous-total Dolibarr sur brouillon proposal, order ou invoice. title_id est le line_id du titre. Relire subtotal_ht sans le rajouter au total.')]
    public function addSubtotal(#[Schema(enum: self::KINDS)] string $kind, int $id, int $title_id): array
    {
        $lineId = Access::transaction(fn (): int => Subtotals::append($this->draft($kind, $id), '', 0, $title_id));
        return ['id' => $id, 'line_id' => $lineId, 'title_id' => $title_id];
    }

    /** @return array<string,int> */
    #[McpTool(name: 'sales_remove_line', description: 'Supprimer une ligne simple d’un brouillon client. Indiquer kind (proposal, order ou invoice), id du document et line_id à supprimer.')]
    public function removeLine(#[Schema(enum: self::KINDS)] string $kind, int $id, int $line_id): array
    {
        Access::transaction(function () use ($kind, $id, $line_id): int {
            global $user;
            $doc = $this->draft($kind, $id);
            Access::id($line_id);
            foreach ($doc->lines as $line) {
                if ((int) $line->id === $line_id && (int) $line->product_type !== 9 && empty($line->special_code) && empty($line->fk_remise_except)) {
                    return $doc instanceof \Commande ? $doc->deleteLine($user, $line_id) : $doc->deleteLine($line_id);
                }
            }
            throw new ToolCallException('Ligne simple de ce brouillon requise.');
        });
        return ['id' => $id, 'deleted_line_id' => $line_id];
    }

    private function confirm(\Propal|\Commande|\Facture $doc, string $ref, float $total): void
    {
        if (!$doc->lines || $ref === '' || $doc->ref !== $ref || !is_finite($total) || (float) $doc->total_ttc !== $total) {
            throw new ToolCallException('Relire les lignes, la référence et le montant TTC exact de la pièce.');
        }
    }

    private function checkValidity(\Propal $doc, bool $accepting): void
    {
        $today = dol_print_date(dol_now(), '%Y-%m-%d');
        $date = dol_print_date($doc->date, '%Y-%m-%d');
        $until = dol_print_date($doc->fin_validite, '%Y-%m-%d');
        if (!$date || !$until || $until < $date || $until < $today || ($accepting && $date > $today)) {
            throw new ToolCallException('Devis hors validité. Vérifier la date et la fin de validité incluse.');
        }
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'proposal_close', description: 'Enregistrer une décision déjà reçue du client sur un devis validé. accepted exige un devis en cours de validité. refused reste possible après expiration. Confirmer référence et TTC. Le motif facultatif reason est ajouté à la note privée. Aucune signature électronique.')]
    public function closeProposal(int $id, #[Schema(enum: ['accepted', 'refused'])] string $decision, string $expected_ref, float $expected_total_ttc, ?string $reason = null): array
    {
        if (getDolGlobalString('MAIN_USE_ADVANCED_PERMS')) {
            Access::check('propal', 'propal_advance', 'close');
        } else {
            Access::check('propal', 'creer');
        }
        $note = $reason === null ? '' : Access::text($reason, 1000);
        $state = [];
        Access::transaction(function () use ($id, $decision, $expected_ref, $expected_total_ttc, $note, &$state): int {
            global $user;
            $doc = $this->lock('proposal', $id);
            if (!$doc instanceof \Propal || (int) $doc->status !== \Propal::STATUS_VALIDATED) {
                throw new ToolCallException('Un devis validé en attente de réponse est requis.');
            }
            $this->confirm($doc, $expected_ref, $expected_total_ttc);
            $status = match ($decision) {
                'accepted' => \Propal::STATUS_SIGNED,
                'refused' => \Propal::STATUS_NOTSIGNED,
                default => throw new ToolCallException('Décision attendue : accepted ou refused.'),
            };
            if (!empty($doc->multicurrency_code) && $doc->multicurrency_code !== getDolCurrency()) {
                throw new ToolCallException('Classer le devis en devise étrangère dans Dolibarr.');
            }
            if ($status === \Propal::STATUS_SIGNED) {
                Limits::document($doc->total_ttc, $doc->multicurrency_code);
                $this->checkValidity($doc, true);
                Subtotals::check($doc);
                if (isModEnabled('workflow') && isModEnabled('order') && getDolGlobalString('WORKFLOW_PROPAL_AUTOCREATE_ORDER')) {
                    throw new ToolCallException('Création automatique de commande active. Accepter le devis dans Dolibarr.');
                }
            }
            $this->ensureUnlinked('propal', $id, 'commande');
            $this->ensureUnlinked('propal', $id, 'facture');
            if ($doc->closeProposal($user, $status, $note) <= 0) {
                throw new ToolCallException('Classement refusé par Dolibarr.');
            }
            $this->verifyState($doc, $status);
            $state = $this->state($doc);
            return $id;
        });
        return $state + ['decision' => $decision];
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
            $this->ensureUnlinked('propal', $proposal_id, 'contrat');
            $structured = Subtotals::check($source);
            $order = new \Commande($db);
            $result = $order->createFromProposal($source, $user);
            if ($result > 0 && $structured) {
                Subtotals::preserve($source, $order);
            }
            return $result;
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
            $this->checkOrderBilling($source, $confirm_full_order);
            $structured = Subtotals::check($source);
            $invoice = new \Facture($db);
            // createFromOrder renvoie un code de succès, pas l'identifiant.
            if ($invoice->createFromOrder($source, $user) <= 0) {
                throw new ToolCallException('Facturation refusée par Dolibarr.');
            }
            if ($structured) {
                Subtotals::preserve($source, $invoice);
            }
            return (int) $invoice->id;
        });
        return ['id' => $invoiceId, 'status' => 0];
    }

    /** Refaire les contrôles si un bon ou une autre facture est apparu depuis la création. */
    private function checkOrderBilling(\Commande $source, bool $confirm_full_order, ?\Facture $draft = null): void
    {
        $order_id = (int) $source->id;
        if ((int) $source->status !== \Commande::STATUS_CLOSED && isModEnabled('workflow')
            && getDolGlobalString('WORKFLOW_ORDER_AUTOCREATE_INVOICE')) {
            throw new ToolCallException('La clôture de la commande créera automatiquement une facture. Vérifier les pièces dans Dolibarr.');
        }
        // Ce contrôle concerne la commande entière. Un BL de biens distincts a son propre parcours.
        $this->ensureUnlinked('commande', $order_id, 'contrat');
        $this->ensureUnlinked('commande', $order_id, 'facture', (int) $draft?->id);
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
        if (is_numeric($shipment['status']) && $shipment['status'] > 0) {
            if (!$confirm_full_order) {
                throw new ToolCallException('Expédition existante. Utiliser shipment_billing_preview ou confirmer explicitement la facturation intégrale.');
            }
            if ($draft && (price2num($source->total_ht, 'MT') != price2num($draft->total_ht, 'MT')
                || price2num($source->total_ttc, 'MT') != price2num($draft->total_ttc, 'MT'))) {
                throw new ToolCallException('Les montants HT ou TTC ne correspondent plus à la commande intégrale.');
            }
        }
    }

    private function checkLinkedOrder(\Facture $invoice, bool $confirmFullOrder): void
    {
        $id = (int) $invoice->id;
        $links = Access::rows("SELECT CASE WHEN sourcetype = 'commande' THEN fk_source ELSE fk_target END AS order_id"
            .' FROM '.MAIN_DB_PREFIX.'element_element'
            ." WHERE (sourcetype = 'commande' AND targettype = 'facture' AND fk_target = $id)"
            ." OR (targettype = 'commande' AND sourcetype = 'facture' AND fk_source = $id)", 2, forUpdate: true);
        if (!$links['count']) {
            return;
        }
        if ($links['count'] !== 1 || !is_numeric($links['rows'][0]['order_id'])) {
            throw new ToolCallException('Plusieurs commandes liées. Vérifier la répartition dans Dolibarr.');
        }
        $order = $this->lock('order', (int) $links['rows'][0]['order_id']);
        if (!$order instanceof \Commande || (int) $order->socid !== (int) $invoice->socid
            || !in_array((int) $order->status, [1, 2, 3], true) || $order->billed) {
            throw new ToolCallException('Vérifier le client, le statut et les factures de la commande liée.');
        }
        if (isModEnabled('workflow') && getDolGlobalString('WORKFLOW_INVOICE_AMOUNT_CLASSIFY_BILLED_ORDER')
            && getDolGlobalString('WORKFLOW_CLASSIFY_IF_AMOUNTS_ARE_DIFFERENTS')
            && price2num($order->total_ht, 'MT') != price2num($invoice->total_ht, 'MT')) {
            throw new ToolCallException('Le workflow classerait la commande facturée malgré un écart HT. Vérifier dans Dolibarr.');
        }
        $this->checkOrderBilling($order, $confirmFullOrder, $invoice);
    }

    private function ensureNotContractInvoice(int $id): void
    {
        $this->ensureUnlinked('facture', $id, 'contrat');
        if (Access::rows('SELECT rowid FROM '.MAIN_DB_PREFIX.'facturedet WHERE fk_facture = '.Access::id($id)
            .' AND fk_contract_line > 0', 1, forUpdate: true)['count']) {
            throw new ToolCallException('Cette facture contient des prestations liées à un contrat.');
        }
    }

    private function ensureUnlinked(string $source, int $id, string $target, int $exceptId = 0): void
    {
        global $db;
        // Les liaisons manuelles de Dolibarr peuvent aussi être inversées.
        $result = $db->query('SELECT rowid FROM '.MAIN_DB_PREFIX.'element_element'
            ." WHERE (sourcetype = '$source' AND fk_source = $id AND targettype = '$target' AND fk_target <> $exceptId)"
            ." OR (targettype = '$source' AND fk_target = $id AND sourcetype = '$target' AND fk_source <> $exceptId) FOR UPDATE");
        if (!$result || $result === true) {
            throw new ToolCallException('Vérification des pièces liées impossible.');
        }
        $linked = $db->num_rows($result) > 0;
        $db->free($result);
        if ($linked) {
            if ($target === 'contrat') {
                throw new ToolCallException('Contrat déjà lié. Vérifier ses prestations avant toute autre facturation ou modification dans Dolibarr.');
            }
            throw new ToolCallException($target === 'shipping'
                ? 'Les lignes de cette facture sont déterminées par le bon de livraison lié.'
                : 'Un document cible est déjà lié à cette pièce.');
        }
    }

    /** Lecture sans verrou. Seule la validation peut modifier la pièce ou ses pièces liées.
     * @return array<string,mixed>
     */
    public function previewValidation(string $kind, int $id, string $ref, float $total, ?string $revision): array
    {
        $doc = $this->load($kind, $id);
        $this->checkDraft($doc);
        $review = $this->checkValidation($doc, $ref, $total, $revision);
        return [
            'id' => $id, 'ref' => $doc->ref, 'thirdparty_id' => (int) $doc->socid,
            'total_ttc' => $doc->total_ttc, 'currency' => getDolCurrency(),
            'line_count' => count($doc->lines), 'review' => $review,
        ];
    }

    /** @return array{revision:string,warnings:list<string>,blocking:list<string>} */
    private function checkValidation(
        \Propal|\Commande|\Facture $doc, string $expected_ref, float $expected_total_ttc, ?string $expected_revision
    ): array {
        Subtotals::check($doc);
        $this->confirm($doc, $expected_ref, $expected_total_ttc);
        $review = SalesReview::check($doc, $this->marginAccess($doc, false), $expected_revision);
        if ($doc instanceof \Propal) {
            if (getDolGlobalString('PROPAL_SKIP_ACCEPT_REFUSE')) {
                throw new ToolCallException('Validation et signature combinées. Effectuer cette opération dans Dolibarr.');
            }
            $this->checkValidity($doc, false);
        }
        Limits::document($doc->total_ttc, $doc->multicurrency_code ?? null);
        if ($doc->total_ttc < 0 && !getDolGlobalString(match (true) {
            $doc instanceof \Propal => 'PROPAL_ENABLE_NEGATIVE',
            $doc instanceof \Commande => 'ORDER_ENABLE_NEGATIVE',
            default => 'FACTURE_ENABLE_NEGATIVE',
        })) {
            throw new ToolCallException('Montant TTC négatif interdit par la configuration Dolibarr.');
        }
        if (isModEnabled('stock') && $doc->hasProductsOrServices(getDolGlobalString('STOCK_SUPPORTS_SERVICES') ? 1 : 2)
            && (($doc instanceof \Commande && getDolGlobalString('STOCK_CALCULATE_ON_VALIDATE_ORDER'))
            || ($doc instanceof \Facture && getDolGlobalString('STOCK_CALCULATE_ON_BILL')))) {
            throw new ToolCallException('Mouvement de stock automatique, valider dans Dolibarr.');
        }
        return $review;
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'sales_validate', description: 'Valider un brouillon client après accord explicite sur sa référence et son TTC. Pour dire si une pièce est validable, lire proposal_get, order_get ou invoice_get et vérifier review.blocking. Un outil visible ne garantit pas la validation. Renvoie la référence définitive. Pour un devis, la validation précède la décision du client. Commande déjà expédiée : reconfirmer la facturation intégrale avec confirm_full_order. Facture de livraison : uniquement en cas d’écart TTC, faire approuver la différence signée (cumul moins commande) puis la passer dans expected_difference_ttc. Relire review et copier review.revision dans expected_revision, obligatoire en mode strict.')]
    public function validate(
        #[Schema(enum: self::KINDS)] string $kind, int $id, string $expected_ref, float $expected_total_ttc,
        bool $confirm_full_order = false, ?float $expected_difference_ttc = null, ?string $expected_revision = null
    ): array
    {
        $state = [];
        Access::transaction(function () use ($kind, $id, $expected_ref, $expected_total_ttc, $confirm_full_order, $expected_difference_ttc, $expected_revision, &$state): int {
            global $user;
            $doc = $this->draft($kind, $id, validating: true);
            $this->checkValidation($doc, $expected_ref, $expected_total_ttc, $expected_revision);
            $review = $doc instanceof \Facture ? (new ShipmentBillingTools())->checkBeforeValidation($doc, $expected_difference_ttc) : null;
            if ($review === null && $expected_difference_ttc !== null) {
                throw new ToolCallException('La confirmation d’écart TTC est réservée aux factures issues d’une expédition.');
            }
            if ($doc instanceof \Facture) {
                if ($review === null) {
                    $this->checkLinkedOrder($doc, $confirm_full_order);
                }
                $result = $doc->validate($user);
            } else {
                $result = $doc->valid($user);
            }
            if ($result <= 0) {
                throw new ToolCallException('Validation refusée par Dolibarr. Vérifier la fiche et sa numérotation.');
            }
            $this->verifyState($doc, $doc::STATUS_VALIDATED);
            $state = $this->state($doc) + ($review ?? []);
            return $id;
        });
        return $state + ['validated' => true];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'sales_links', description: 'Lister les pièces liées dans les deux sens entre deux types de vente. kind et target_kind = proposal, order ou invoice. Vérifier chaque lien avant conversion.')]
    public function links(#[Schema(enum: self::KINDS)] string $kind, int $id, #[Schema(enum: self::KINDS)] string $target_kind, int $limit = 25, int $offset = 0): array
    {
        $source = $this->load($kind, $id);
        [$target] = $this->type($target_kind);
        $from = $source->element;
        $links = MAIN_DB_PREFIX.'element_element';
        $sql = 'SELECT d.rowid AS id, d.ref, d.fk_statut AS status'.$this->visibility($target_kind)
            ." AND EXISTS (SELECT 1 FROM $links l WHERE"
            ." (l.sourcetype = '$from' AND l.fk_source = $id AND l.targettype = '$target' AND l.fk_target = d.rowid)"
            ." OR (l.targettype = '$from' AND l.fk_target = $id AND l.sourcetype = '$target' AND l.fk_source = d.rowid))";
        return Access::rows($sql.' ORDER BY d.rowid', $limit, $offset);
    }

    /** @return array<string,array{label:string,type:string,size:int,value:string}> */
    private function fields(\Propal|\Commande|\Facture $doc): array
    {
        global $db, $conf;
        if (getDolGlobalInt('MAIN_EXTRAFIELDS_DISABLED') || (int) $doc->entity !== (int) $conf->entity) {
            throw new ToolCallException('Champs supplémentaires indisponibles pour cette pièce.');
        }
        require_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
        $definitions = new \ExtraFields($db);
        $definitions->fetch_name_optionals_label($doc->table_element);
        $attributes = $definitions->attributes[$doc->table_element] ?? [];
        $out = [];
        foreach ($attributes['type'] ?? [] as $key => $type) {
            $value = $doc->array_options['options_'.$key] ?? '';
            if (!is_scalar($value) || !preg_match('/^[a-zA-Z][a-zA-Z0-9_]*$/D', $key)
                || !in_array($type, ['varchar', 'int', 'boolean'], true)
                || !in_array((string) ($attributes['list'][$key] ?? ''), ['1', '-1', '3', '-3'], true)
                || !empty($attributes['computed'][$key]) || !empty($attributes['personal_data'][$key])
                || ($attributes['perms'][$key] ?? '') !== ''
                || (string) ($attributes['enabled'][$key] ?? '') !== '1'
                || !in_array((int) ($attributes['entityid'][$key] ?? -1), [0, (int) $conf->entity], true)) {
                continue;
            }
            $out[$key] = [
                'label' => (string) $attributes['label'][$key], 'type' => $type,
                'size' => (int) $attributes['size'][$key], 'value' => (string) $value,
            ];
        }
        return $out;
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'sales_extrafields', description: 'Lire les champs supplémentaires simples visibles sur une vente (kind = proposal, order ou invoice). Valeurs textuelles, chaîne vide si non renseigné.')]
    public function extraFields(#[Schema(enum: self::KINDS)] string $kind, int $id): array
    {
        $doc = $this->load($kind, $id);
        return ['ref' => $doc->ref, 'fields' => $this->fields($doc)];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'sales_set_extrafield', description: 'Modifier un seul champ supplémentaire sur un brouillon standard après lecture de sales_extrafields. Reprendre la référence et la valeur exacte, saisir un texte court, un entier ou 0/1 sous forme de chaîne.')]
    public function setExtraField(#[Schema(enum: self::KINDS)] string $kind, int $id, string $expected_ref, string $key, string $expected_value, string $value): array
    {
        Access::transaction(function () use ($kind, $id, $expected_ref, $key, $expected_value, $value): int {
            $doc = $this->draft($kind, $id);
            $field = $this->fields($doc)[$key] ?? null;
            if (!$field || $doc->ref !== $expected_ref || $field['value'] !== $expected_value || $value === $expected_value) {
                throw new ToolCallException('Champ inaccessible, inchangé ou obsolète. Relire la pièce.');
            }
            $valid = match ($field['type']) {
                'boolean' => in_array($value, ['0', '1'], true),
                'int' => preg_match('/^(0|-?[1-9][0-9]{0,8})$/D', $value) && strlen(ltrim($value, '-')) <= $field['size'],
                default => Access::text($value, min(255, $field['size'])) === $value,
            };
            if (!$valid) {
                throw new ToolCallException('Valeur incompatible avec la définition du champ.');
            }
            $doc->array_options['options_'.$key] = $value;
            $trigger = match ($kind) {
                'proposal' => 'PROPAL_MODIFY', 'order' => 'ORDER_MODIFY', default => 'BILL_MODIFY',
            };
            if ($doc->updateExtraField($key, $trigger) <= 0 || ($this->fields($this->load($kind, $id))[$key]['value'] ?? null) !== $value) {
                throw new ToolCallException('Modification non confirmée par Dolibarr.');
            }
            return $id;
        });
        return ['id' => $id, 'key' => $key, 'value' => $value];
    }
}
