<?php

namespace Dolibarr\McpServer;

use Mcp\Server\Exception\ToolCallException;

/** Les niveaux signés de CommonSubtotal ne sont jamais des quantités commerciales. */
final class Subtotals
{
    public static function isNative(\CommonObjectLine $line): bool
    {
        return defined('SUBTOTALS_SPECIAL_CODE') && (int) $line->product_type === 9
            && (int) $line->special_code === SUBTOTALS_SPECIAL_CODE;
    }

    public static function available(bool $title, ?string $element = null): bool
    {
        if (!defined('SUBTOTALS_SPECIAL_CODE') || !isModEnabled('subtotals') || !Access::can('societe', 'lire')) {
            return false;
        }
        foreach ($element === null ? ['propal', 'commande', 'facture'] : [$element] as $module) {
            if (getDolGlobalInt(($title ? 'SUBTOTAL_TITLE_' : 'SUBTOTAL_').strtoupper($module))
                && Access::can($module, 'lire') && Access::can($module, 'creer')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Un titre peut rester seul. Un nouveau titre de même niveau termine le groupe précédent.
     * On cumule les HT déjà remisés et arrondis par Dolibarr, indépendamment des trous de rang.
     * @return array{open:array<int,\CommonObjectLine>,markers:array<int,array<string,mixed>>}
     */
    public static function inspect(\Propal|\Commande|\Facture|\CommandeFournisseur|\FactureFournisseur $doc): array
    {
        $open = $markers = $starts = [];
        $ht = 0.0;
        foreach ($doc->lines as $line) {
            if (!self::isNative($line)) {
                if ((int) $line->product_type === 9) {
                    throw new ToolCallException('Ligne spéciale non native. Vérifier la structure dans Dolibarr.');
                }
                $ht += (float) $line->total_ht;
                continue;
            }
            if ($doc instanceof \FactureFournisseur && (int) $doc->type === \FactureFournisseur::TYPE_CREDIT_NOTE) {
                throw new ToolCallException('Vérifier les niveaux des sous-totaux de cet avoir dans Dolibarr.');
            }
            $level = abs((int) $line->qty);
            if (!$level || (float) $level !== abs((float) $line->qty)
                || trim((string) $line->desc) === '' || $line->fk_product || (float) $line->subprice
                || (float) $line->total_ht || (float) $line->total_tva || (float) $line->total_ttc) {
                throw new ToolCallException('Titre ou sous-total incohérent. Vérifier la pièce dans Dolibarr.');
            }
            $id = (int) $line->id;
            while (count($open) > $level) {
                array_pop($open);
            }
            if ($line->qty > 0) {
                if ($level > count($open) + 1) {
                    throw new ToolCallException('Titre sans niveau parent. Vérifier la hiérarchie dans Dolibarr.');
                }
                $open[$level] = $line;
                $starts[$level] = $ht;
                $markers[$id] = ['line_type' => 'title', 'level' => $level];
            } else {
                if (!isset($open[$level]) || $open[$level]->desc !== $line->desc) {
                    throw new ToolCallException('Sous-total sans titre correspondant. Vérifier la pièce dans Dolibarr.');
                }
                $titleId = (int) $open[$level]->id;
                $markers[$id] = ['line_type' => 'subtotal', 'level' => $level, 'title_id' => $titleId,
                    'subtotal_ht' => (float) price2num($ht - $starts[$level], 'MT')];
                $markers[$titleId]['subtotal_id'] = $id;
                unset($open[$level]);
            }
        }
        return ['open' => $open, 'markers' => $markers];
    }

    /**
     * Laisser la pièce consultable même si une extension utilise un autre format.
     * @return array{array<int,array<string,mixed>>,array<string,mixed>}
     */
    public static function read(\Propal|\Commande|\Facture|\CommandeFournisseur|\FactureFournisseur $doc): array
    {
        $data = [];
        try {
            $structure = self::inspect($doc);
            $markers = $structure['markers'];
            if ($markers) {
                $data['open_title_ids'] = array_values(array_map(static fn ($line): int => (int) $line->id, $structure['open']));
            }
        } catch (ToolCallException $e) {
            $markers = [];
            $data['structure_warning'] = $e->getMessage();
        }
        return [$markers, $data];
    }

    /**
     * @param array<int,array<string,mixed>> $markers
     * @return array<string,mixed>
     */
    public static function presentation(\CommonObjectLine $line, array $markers): array
    {
        return ($markers[$line->id] ?? ['line_type' => 'special']) + [
            'id' => (int) $line->id, 'rank' => (int) ($line->rang ?? 0), 'description' => $line->desc,
            'quantity' => null, 'total_ht' => $line->total_ht, 'total_ttc' => $line->total_ttc,
        ];
    }

    /** Vérifier avant toute transition et signaler la présence de sections à conserver. */
    public static function check(\Propal|\Commande|\Facture $doc): bool
    {
        $markers = self::inspect($doc)['markers'];
        if ($markers && (!isModEnabled('subtotals') || count($markers) === count($doc->lines))) {
            throw new ToolCallException('Vérifier le module Sous-totaux et la présence de lignes commerciales.');
        }
        return (bool) $markers;
    }

    public static function append(\Propal|\Commande|\Facture $doc, string $title, int $level, ?int $titleId): int
    {
        global $langs;
        if (!self::available($titleId === null, $doc->element)) {
            throw new ToolCallException('Activer les titres ou les sous-totaux pour ce type de pièce dans Dolibarr.');
        }
        $open = self::inspect($doc)['open'];
        if ($titleId === null) {
            $title = Access::text(dol_html_entity_decode($title, ENT_QUOTES));
            if (!isset($doc->getPossibleLevels($langs)[$level]) || $level > count($open) + 1
                || isset($doc->getPossibleTitles()[$title])) {
                throw new ToolCallException('Vérifier le niveau autorisé, le titre parent et les titres déjà ouverts.');
            }
            $options = ['titleshowuponpdf' => '1', 'titleshowtotalexludingvatonpdf' => '1'];
        } else {
            $level = count($open);
            if (!$level || (int) $open[$level]->id !== Access::id($titleId)) {
                throw new ToolCallException('Indiquer l’identifiant du dernier titre ouvert de ce brouillon.');
            }
            $title = (string) $open[$level]->desc;
            $level = -$level;
            $options = ['subtotalshowtotalexludingvatonpdf' => '1'];
        }
        $count = count($doc->lines);
        $total = (float) $doc->total_ttc;
        $id = $doc->addSubtotalLine($langs, $title, $level, $options);
        if ($id <= 0 || $doc->fetch((int) $doc->id) <= 0 || count($doc->lines) !== $count + 1
            || (float) $doc->total_ttc !== $total) {
            throw new ToolCallException('Insertion du titre ou du sous-total non confirmée. Modification annulée.');
        }
        $marker = self::inspect($doc)['markers'][$id] ?? [];
        $last = $doc->lines[$count];
        if ((int) $last->id !== $id || (int) $last->qty !== $level || $last->desc !== $title
            || !$marker || ($marker['title_id'] ?? null) !== $titleId) {
            throw new ToolCallException('Position ou niveau inattendu. Modification annulée.');
        }
        return $id;
    }

    /** Les conversions natives peuvent omettre les options d’impression des lignes spéciales. */
    public static function preserve(\Propal|\Commande $source, \Commande|\Facture $target): void
    {
        if ($target->fetch((int) $target->id) <= 0 || count($source->lines) !== count($target->lines)
            || (float) $source->total_ht !== (float) $target->total_ht || (float) $source->total_ttc !== (float) $target->total_ttc) {
            throw new ToolCallException('Les totaux ou le nombre de lignes ont changé pendant la conversion.');
        }
        self::check($target);
        foreach ($source->lines as $i => $line) {
            $copy = $target->lines[$i];
            if (self::isNative($line) !== self::isNative($copy) || (float) $line->qty !== (float) $copy->qty
                || (float) $line->total_ht !== (float) $copy->total_ht || (self::isNative($line) && $line->desc !== $copy->desc)) {
                throw new ToolCallException('La conversion ne conserve pas les lignes des sections.');
            }
            $options = $line->extraparams['subtotal'] ?? null;
            if (self::isNative($line) && $options !== null && ($copy->extraparams['subtotal'] ?? null) !== $options) {
                if (!empty($copy->extraparams) && !is_array($copy->extraparams)) {
                    throw new ToolCallException('Options de la ligne cible illisibles.');
                }
                $copy->extraparams = ['subtotal' => $options] + ($copy->extraparams ?: []);
                if (strlen((string) json_encode($copy->extraparams)) > 250 || $copy->setExtraParameters() <= 0) {
                    throw new ToolCallException('Les options d’impression du sous-total ne peuvent pas être conservées.');
                }
            }
        }
    }
}
