<?php

namespace Dolibarr\McpServer;

use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Capability\Attribute\Schema;
use Mcp\Server\Exception\ToolCallException;
use Dolibarr\McpServer\Tools\ContactTools;

/** Édition ciblée des ventes. Les contrôles de pièce et de transaction sont ceux de SalesTools. */
trait SalesEditing
{
    private const CONTACT_ROLES = ['BILLING', 'SHIPPING', 'CUSTOMER'];
    private const CONTACT_ACTIONS = ['add', 'remove'];
    private const ORDER_ACTIONS = ['close', 'reopen'];

    private function marginAccess(\Propal|\Commande|\Facture $doc, bool $required): bool
    {
        global $user;
        $author = $doc instanceof \Facture ? $doc->fk_user_author : $doc->user_author_id;
        $allowed = isModEnabled('margin') && $user->hasRight('margins', 'liretous') && $user->hasRight('margins', 'creer')
            && ((int) $author === (int) $user->id || $user->hasRight('margins', 'read', 'all'));
        if ($required && !$allowed) {
            throw new ToolCallException('Accès au coût d’achat et aux marges refusé.');
        }
        return $allowed;
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'sales_update_line', description: 'Corriger une ligne simple en place sur brouillon proposal, order ou invoice. Relire ref, total_ttc et revision de la ligne. Les champs omis sont conservés. Prix unitaire brut HT avant remise. Coût HT manuel réservé aux droits de marge.')]
    public function updateSaleLine(
        #[Schema(enum: self::KINDS)] string $kind, int $id, int $line_id, string $expected_ref, float $expected_total_ttc, string $revision,
        ?float $quantity = null, ?float $unit_price_ht = null, ?float $discount_percent = null, ?string $description = null,
        ?float $cost_price_ht = null
    ): array {
        if ($quantity === null && $unit_price_ht === null && $discount_percent === null && $description === null && $cost_price_ht === null) {
            throw new ToolCallException('Au moins un changement est requis.');
        }
        $state = [];
        Access::transaction(function () use ($kind, $id, $line_id, $expected_ref, $expected_total_ttc, $revision,
            $quantity, $unit_price_ht, $discount_percent, $description, $cost_price_ht, &$state): int {
            global $db, $mysoc;
            $doc = $this->draft($kind, $id);
            $this->confirm($doc, $expected_ref, $expected_total_ttc);
            Subtotals::check($doc);
            // Dolibarr peut substituer un tarif fournisseur au coût stocké lors du fetch.
            // Verrouiller la valeur réellement enregistrée et refuser le mode de saisie TTC.
            $raw = $this->lineCost($doc, $line_id);
            $ids = array_map(static fn ($l): int => (int) $l->id, $doc->lines);
            $index = array_search($line_id, $ids, true);
            if ($index === false || $doc->fetch_thirdparty() <= 0 || !$doc->thirdparty) {
                throw new ToolCallException('Ligne ou client introuvable.');
            }
            $customer = $doc->thirdparty;
            $line = $doc->lines[$index];
            foreach ($doc->lines as $member) {
                if ((int) ($member->fk_parent_line ?? 0) === $line_id) {
                    throw new ToolCallException('Modifier le groupe de lignes dans Dolibarr.');
                }
            }
            $canViewMargins = $this->marginAccess($doc, $cost_price_ht !== null);
            if (!$this->simpleLine($line) || $revision !== $this->lineRevision($line, $canViewMargins)) {
                throw new ToolCallException('Ligne spéciale ou modifiée. Relire les lignes avant toute correction.');
            }
            $qty = $quantity ?? (float) $line->qty;
            $price = $unit_price_ht ?? (float) $line->subprice;
            $discount = $discount_percent ?? (float) $line->remise_percent;
            $desc = $description === null ? (string) $line->desc : Access::text($description, 4000);
            if ($cost_price_ht !== null) {
                if (!is_finite($cost_price_ht) || $cost_price_ht < 0 || !empty($line->fk_fournprice)) {
                    throw new ToolCallException('Coût HT positif ou nul sans tarif fournisseur lié requis.');
                }
            }
            $cost = $cost_price_ht ?? $raw;
            if (!is_finite($qty) || $qty <= 0 || !is_finite($price) || $price < 0
                || !is_finite($discount) || $discount < 0 || $discount > 100) {
                throw new ToolCallException('Quantité positive, prix HT positif ou nul et remise de 0 à 100 % requis.');
            }
            if ($line->fk_product) {
                $module = (int) $line->product_type === 1 ? 'service' : 'product';
                Access::check($module, 'lire');
                if (getDolGlobalString('MAIN_USE_ADVANCED_PERMS')) {
                    Access::check($module, $module.'_advance', 'read_prices');
                }
                require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
                Access::one('SELECT rowid FROM '.MAIN_DB_PREFIX.'product WHERE rowid = '.Access::id((int) $line->fk_product)
                    .' AND tosell = 1 AND entity IN ('.getEntity('product').')');
                $item = new \Product($db);
                if ($item->fetch((int) $line->fk_product) <= 0 || !$item->status || (int) $item->type !== (int) $line->product_type) {
                    throw new ToolCallException('Article indisponible à la vente.');
                }
                $tariff = $item->getSellPrice($mysoc, $customer);
                if ($item->fk_price_expression || $tariff['price_base_type'] !== 'HT'
                    || $price * (1 - $discount / 100) < (float) $tariff['price_min']) {
                    throw new ToolCallException('Tarif complexe ou prix net inférieur au minimum autorisé.');
                }
            }
            $vat = (string) $line->tva_tx.($line->vat_src_code ? '('.$line->vat_src_code.')' : '');
            // Les arguments nommés suivent les trois signatures natives, dont les positions diffèrent.
            $fields = [
                'rowid' => $line_id, 'pu' => $price, 'qty' => $qty, 'remise_percent' => $discount,
                'txtva' => $vat, 'txlocaltax1' => (float) $line->localtax1_tx, 'txlocaltax2' => (float) $line->localtax2_tx,
                'desc' => $desc, 'info_bits' => (int) $line->info_bits, 'type' => (int) $line->product_type,
                'date_start' => !empty($line->date_start) ? (int) $line->date_start : '',
                'date_end' => !empty($line->date_end) ? (int) $line->date_end : '',
                'fk_fournprice' => (int) ($line->fk_fournprice ?? 0), 'pa_ht' => $cost, 'label' => (string) $line->label,
                'fk_unit' => $line->fk_unit ? (int) $line->fk_unit : null, 'rang' => (int) ($line->rang ?? 0),
            ];
            $result = match (true) {
                $doc instanceof \Propal => $doc->updateline(...$fields),
                $doc instanceof \Commande => $doc->updateline(...$fields, ref_ext: (string) $line->ref_ext),
                default => $doc->updateline(...$fields, ref_ext: (string) $line->ref_ext),
            };
            if ($result < 0) {
                throw new ToolCallException('Correction refusée par Dolibarr.');
            }
            $this->verifyState($doc, 0);
            Subtotals::check($doc);
            $saved = $doc->lines[$index] ?? null;
            if (!$saved || $ids !== array_map(static fn ($l): int => (int) $l->id, $doc->lines)
                || (int) ($saved->rang ?? 0) !== (int) ($line->rang ?? 0) || (float) $saved->qty !== $qty
                || (float) $saved->subprice !== $price || (float) $saved->remise_percent !== $discount
                || (string) $saved->desc !== $desc || $this->lineCost($doc, $line_id) !== $cost) {
                throw new ToolCallException('Valeurs ou ordre des lignes non confirmés. Correction annulée.');
            }
            $state = $this->state($doc);
            return $id;
        });
        return $state + ['line_id' => $line_id];
    }

    private function lineCost(\Propal|\Commande|\Facture $doc, int $lineId): float|string
    {
        $row = Access::rows('SELECT buy_price_ht, subprice_ttc FROM '.MAIN_DB_PREFIX.$doc->table_element_line
            .' WHERE '.$doc->fk_element.' = '.(int) $doc->id.' AND rowid = '.Access::id($lineId), 1, forUpdate: true)['rows'][0] ?? null;
        if (!$row || $row['subprice_ttc'] != 0) {
            throw new ToolCallException('Ligne introuvable ou saisie en TTC. Vérifier la pièce dans Dolibarr.');
        }
        return is_numeric($row['buy_price_ht']) ? (float) $row['buy_price_ht'] : '';
    }

    private function simpleLine(\CommonObjectLine $line): bool
    {
        return in_array((int) $line->product_type, [0, 1], true)
            && empty($line->special_code) && empty($line->fk_remise_except) && empty($line->fk_parent_line);
    }

    private function lineRevision(\CommonObjectLine $line, bool $includeCost): string
    {
        $values = [$line->id, $line->rang ?? null, $line->fk_product, $line->desc, $line->qty,
            $line->subprice, $line->tva_tx, $line->remise_percent, $line->total_ttc];
        // Un utilisateur sans droits de marge ne reçoit aucune empreinte du coût.
        if ($includeCost) {
            $values[] = $line->pa_ht ?? null;
        }
        return hash('sha256', serialize($values));
    }

    /** @return array<string,int> */
    #[McpTool(name: 'sales_move_line', description: 'Déplacer une ligne simple à la position indiquée (1 = première ligne de la pièce), dans la même section du brouillon proposal, order ou invoice. Les titres et sous-totaux ne peuvent pas être franchis.')]
    public function moveSaleLine(#[Schema(enum: self::KINDS)] string $kind, int $id, int $line_id, int $position, string $expected_ref, float $expected_total_ttc): array
    {
        Access::transaction(function () use ($kind, $id, $line_id, $position, $expected_ref, $expected_total_ttc): int {
            $doc = $this->draft($kind, $id);
            $this->confirm($doc, $expected_ref, $expected_total_ttc);
            Subtotals::check($doc);
            $lines = $doc->lines;
            $from = array_search($line_id, array_map(static fn ($l): int => (int) $l->id, $lines), true);
            $to = $position - 1;
            if (!is_int($from) || $from === $to || !isset($lines[$to])) {
                throw new ToolCallException('Position ou ligne invalide.');
            }
            foreach ($lines as $line) {
                if (!empty($line->fk_parent_line)) {
                    throw new ToolCallException('Réorganiser les groupes liés dans Dolibarr.');
                }
            }
            $first = min($from, $to);
            $last = max($from, $to);
            $ranks = [];
            for ($i = $first; $i <= $last; ++$i) {
                $rank = (int) ($lines[$i]->rang ?? 0);
                if (!$this->simpleLine($lines[$i]) || $rank <= 0 || isset($ranks[$rank])) {
                    throw new ToolCallException('Déplacement limité aux lignes simples de même section et de rang distinct.');
                }
                $ranks[$rank] = $i;
            }
            $move = array_splice($lines, $from, 1);
            array_splice($lines, $to, 0, $move);
            foreach ($ranks as $rank => $index) {
                if ($doc->updateRangOfLine((int) $lines[$index]->id, (int) $rank) < 0) {
                    throw new ToolCallException('Déplacement impossible.');
                }
            }
            $this->verifyState($doc, 0);
            $this->confirm($doc, $expected_ref, $expected_total_ttc);
            Subtotals::check($doc);
            if (array_column($doc->lines, 'id') !== array_column($lines, 'id')) {
                throw new ToolCallException('Ordre non confirmé. Déplacement annulé.');
            }
            return $id;
        });
        return ['id' => $id, 'line_id' => $line_id, 'position' => $position];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'sales_update_header', description: 'Modifier référence client, condition ou mode de règlement sur brouillon proposal, order ou invoice. Utiliser uniquement des identifiants actifs. L’échéance de facture est recalculée si les conditions changent.')]
    public function updateSaleHeader(
        #[Schema(enum: self::KINDS)] string $kind, int $id, string $expected_ref, ?string $customer_ref = null, ?int $payment_term_id = null, ?int $payment_method_id = null
    ): array {
        if ($payment_term_id === null && $payment_method_id === null && $customer_ref === null) {
            throw new ToolCallException('Indiquer la référence client ou les modalités de règlement.');
        }
        Access::transaction(function () use ($kind, $id, $expected_ref, $customer_ref, $payment_term_id, $payment_method_id): int {
            global $user;
            $doc = $this->draft($kind, $id);
            if ($expected_ref === '' || $doc->ref !== $expected_ref) {
                throw new ToolCallException('Vérifier la référence du brouillon.');
            }
            if ($payment_term_id !== null) {
                Access::one('SELECT rowid FROM '.MAIN_DB_PREFIX.'c_payment_term WHERE active = 1 AND entity IN ('
                    .getEntity('c_payment_term').') AND rowid = '.Access::id($payment_term_id));
            }
            if ($payment_method_id !== null) {
                Access::one('SELECT id FROM '.MAIN_DB_PREFIX.'c_paiement WHERE active = 1 AND type IN (0,2) AND entity IN ('
                    .getEntity('c_paiement').') AND id = '.Access::id($payment_method_id));
            }
            if ($customer_ref !== null) {
                $customer_ref = Access::text($customer_ref, 128);
                $result = $doc instanceof \Facture ? $doc->set_ref_client($customer_ref) : $doc->set_ref_client($user, $customer_ref);
                if ($result < 0) {
                    throw new ToolCallException('Référence client refusée.');
                }
            }
            if ($payment_method_id !== null && $doc->setPaymentMethods($payment_method_id) < 0) {
                throw new ToolCallException('Mode de règlement refusé.');
            }
            if ($payment_term_id !== null) {
                if ($doc->setPaymentTerms($payment_term_id) < 0) {
                    throw new ToolCallException('Condition de règlement refusée.');
                }
                if ($doc instanceof \Facture) {
                    $this->verifyState($doc, 0);
                    $due = $doc->calculate_date_lim_reglement($payment_term_id);
                    if (!is_numeric($due) || (int) $due <= 0) {
                        throw new ToolCallException('Impossible de calculer la nouvelle échéance.');
                    }
                    $doc->date_lim_reglement = max((int) $doc->date, (int) $due);
                    if ($doc->update($user) < 0) {
                        throw new ToolCallException('Échéance refusée.');
                    }
                }
            }
            $this->verifyState($doc, 0);
            if (($customer_ref !== null && $doc->ref_client !== $customer_ref)
                || ($payment_term_id !== null && (int) $doc->cond_reglement_id !== $payment_term_id)
                || ($payment_method_id !== null && (int) $doc->mode_reglement_id !== $payment_method_id)) {
                throw new ToolCallException('Modification de l’en-tête non confirmée.');
            }
            return $id;
        });
        return $this->state($this->load($kind, $id));
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'sales_contacts', description: 'Lister les rôles externes des contacts accessibles du client rattachés au devis, à la commande ou à la facture (kind proposal, order ou invoice).')]
    public function saleContacts(#[Schema(enum: self::KINDS)] string $kind, int $id, int $limit = 25, int $offset = 0): array
    {
        global $user;
        Access::check('societe', 'contact', 'lire');
        $doc = $this->load($kind, $id);
        $sql = 'SELECT c.rowid AS contact_id, c.lastname, c.firstname, t.code AS role_code FROM '.MAIN_DB_PREFIX.'element_contact e'
            .' JOIN '.MAIN_DB_PREFIX.'c_type_contact t ON t.rowid = e.fk_c_type_contact'
            .' JOIN '.MAIN_DB_PREFIX.'socpeople c ON c.rowid = e.fk_socpeople'
            ." WHERE t.source = 'external' AND t.element = '".$doc->element."' AND t.active = 1 AND e.statut = 4"
            .' AND e.element_id = '.$id.' AND c.fk_soc = '.(int) $doc->socid.' AND c.entity IN ('.getEntity('contact').')'
            .' AND (c.priv = 0 OR c.fk_user_creat = '.(int) $user->id.') ORDER BY e.rowid';
        return Access::rows($sql, $limit, $offset);
    }

    /** @return array<string,int|string> */
    #[McpTool(name: 'sales_contact', description: 'Associer (add) ou retirer (remove) un rôle externe du client sur un brouillon proposal, order ou invoice. role_code vaut BILLING, SHIPPING ou CUSTOMER. Le contact lui-même est conservé.')]
    public function changeSaleContact(
        #[Schema(enum: self::KINDS)] string $kind, int $id, string $expected_ref, int $contact_id,
        #[Schema(enum: self::CONTACT_ROLES)] string $role_code, #[Schema(enum: self::CONTACT_ACTIONS)] string $action
    ): array {
        if (!in_array($action, self::CONTACT_ACTIONS, true) || !in_array($role_code, self::CONTACT_ROLES, true)) {
            throw new ToolCallException('Vérifier l’action et le code du rôle externe.');
        }
        Access::transaction(function () use ($kind, $id, $expected_ref, $contact_id, $role_code, $action): int {
            $doc = $this->draft($kind, $id);
            $contact = (new ContactTools())->get($contact_id);
            if (!is_numeric($contact['thirdparty_id']) || (int) $contact['thirdparty_id'] !== (int) $doc->socid || !$contact['statut']
                || $expected_ref === '' || $doc->ref !== $expected_ref) {
                throw new ToolCallException('Vérifier la référence et le contact du client.');
            }
            $sql = 'SELECT e.rowid FROM '.MAIN_DB_PREFIX.'element_contact e JOIN '.MAIN_DB_PREFIX.'c_type_contact t'
                ." ON t.rowid = e.fk_c_type_contact WHERE t.source = 'external' AND t.active = 1"
                ." AND t.element = '".$doc->element."' AND t.code = '".$role_code."' AND e.element_id = ".$id
                .' AND e.statut = 4 AND e.fk_socpeople = '.$contact_id;
            $links = Access::rows($sql, 2, forUpdate: true);
            $add = $action === 'add';
            if ($links['count'] !== ($add ? 0 : 1) || (!$add && !is_numeric($links['rows'][0]['rowid']))) {
                throw new ToolCallException('Le rôle a changé. Relire sales_contacts.');
            }
            $result = $add ? $doc->add_contact($contact_id, $role_code) : $doc->delete_contact((int) $links['rows'][0]['rowid']);
            if ($result < 0 || Access::rows($sql, 2)['count'] !== ($add ? 1 : 0)) {
                throw new ToolCallException('Association non confirmée.');
            }
            return $id;
        });
        return ['id' => $id, 'contact_id' => $contact_id, 'role_code' => $role_code, 'action' => $action];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'sales_to_draft', description: 'Après accord explicite, remettre en brouillon une pièce validée sans suite ni règlement (proposal, order, invoice). Vérifier que la pièce n’a pas déjà été transmise au client. Les PDF existants devront être renouvelés dans Dolibarr.')]
    public function unvalidateSale(#[Schema(enum: self::KINDS)] string $kind, int $id, string $expected_ref, float $expected_total_ttc): array
    {
        [$mod] = $this->type($kind);
        Access::check($mod, 'creer');
        if (getDolGlobalString('MAIN_USE_ADVANCED_PERMS') && $kind !== 'proposal') {
            if ($kind === 'invoice') {
                Access::check('facture', 'invoice_advance', 'unvalidate');
            } else {
                Access::check('commande', 'order_advance', 'validate');
            }
        }
        $state = [];
        Access::transaction(function () use ($kind, $id, $expected_ref, $expected_total_ttc, &$state): int {
            global $user;
            $doc = $this->lock($kind, $id);
            $this->confirm($doc, $expected_ref, $expected_total_ttc);
            if ((int) $doc->status !== $doc::STATUS_VALIDATED || ($doc->multicurrency_code && $doc->multicurrency_code !== getDolCurrency())) {
                throw new ToolCallException('Pièce validée en devise société requise.');
            }
            if ($doc instanceof \Propal) {
                $this->ensureUnlinked('propal', $id, 'contrat');
                $this->ensureUnlinked('propal', $id, 'commande');
                $this->ensureUnlinked('propal', $id, 'facture');
                Access::one('SELECT rowid FROM '.MAIN_DB_PREFIX.'propal WHERE rowid = '.$id
                    ." AND date_signature IS NULL AND COALESCE(online_sign_ip,'') = '' AND COALESCE(online_sign_name,'') = ''");
            } elseif ($doc instanceof \Commande) {
                $this->ensureUnlinked('commande', $id, 'contrat');
                $this->ensureUnlinked('commande', $id, 'facture');
                $this->ensureUnlinked('commande', $id, 'shipping');
                if ($doc->billed || getDolGlobalString('STOCK_CALCULATE_ON_VALIDATE_ORDER')) {
                    throw new ToolCallException('Vérifier la facturation et le stock de cette commande.');
                }
            } else {
                $this->ensureNotContractInvoice($id);
                $this->ensureUnlinked('facture', $id, 'shipping');
                $this->ensureUnlinked('facture', $id, 'commande');
                if (getDolGlobalString('INVOICE_CAN_NEVER_BE_EDITED') || getDolGlobalString('STOCK_CALCULATE_ON_BILL')
                    || (int) $doc->type !== \Facture::TYPE_STANDARD || $doc->paye || $doc->getVentilExportCompta() != 0
                    || $doc->getRemainToPay() != $doc->total_ttc
                    || Access::rows('SELECT rowid FROM '.MAIN_DB_PREFIX.'paiement_facture WHERE fk_facture = '.$id, 1, forUpdate: true)['count']
                    || Access::rows('SELECT rowid FROM '.MAIN_DB_PREFIX.'facture WHERE fk_facture_source = '.$id, 1, forUpdate: true)['count']) {
                    throw new ToolCallException('Facture liée, réglée, comptabilisée ou verrouillée. Vérifier la fiche dans Dolibarr.');
                }
            }
            if ($doc->setDraft($user) <= 0) {
                throw new ToolCallException('Retour au brouillon refusé.');
            }
            $this->verifyState($doc, 0);
            $state = $this->state($doc);
            return $id;
        });
        return $state;
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'order_status', description: 'Clôturer (close) ou rouvrir (reopen) une commande non facturée sans expédition après confirmation de la référence et du TTC. Les commandes liées à un bon suivent le circuit de livraison.')]
    public function changeOrderStatus(int $id, #[Schema(enum: self::ORDER_ACTIONS)] string $action, string $expected_ref, float $expected_total_ttc): array
    {
        if ($action === 'close' && getDolGlobalString('MAIN_USE_ADVANCED_PERMS')) {
            Access::check('commande', 'order_advance', 'close');
        } else {
            Access::check('commande', 'creer');
        }
        $state = [];
        Access::transaction(function () use ($id, $action, $expected_ref, $expected_total_ttc, &$state): int {
            global $user;
            $doc = $this->lock('order', $id);
            $this->confirm($doc, $expected_ref, $expected_total_ttc);
            $this->ensureUnlinked('commande', $id, 'shipping');
            $this->ensureUnlinked('commande', $id, 'facture');
            if (!$doc instanceof \Commande || $doc->billed || getDolGlobalString('ORDER_REOPEN_TO_DRAFT')
                || (isModEnabled('workflow') && getDolGlobalString('WORKFLOW_ORDER_AUTOCREATE_INVOICE'))) {
                throw new ToolCallException('Vérifier le workflow ou la facturation dans Dolibarr.');
            }
            $close = $action === 'close';
            if (!in_array($action, self::ORDER_ACTIONS, true) || (int) $doc->status !== ($close ? \Commande::STATUS_VALIDATED : \Commande::STATUS_CLOSED)) {
                throw new ToolCallException('Action incompatible avec la commande.');
            }
            if (($close ? $doc->cloture($user) : $doc->set_reopen($user)) <= 0) {
                throw new ToolCallException('Changement refusé par Dolibarr.');
            }
            $this->verifyState($doc, $close ? \Commande::STATUS_CLOSED : \Commande::STATUS_VALIDATED);
            $state = $this->state($doc);
            return $id;
        });
        return $state;
    }
}
