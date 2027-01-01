<?php

namespace Dolibarr\McpServer;

use Mcp\Server\Exception\ToolCallException;

/** Relecture et validation emploient les mêmes données métier, sans requête par ligne. */
final class SalesReview
{
    public static function normalizeDiscount(string $value): string
    {
        $value = str_replace(',', '.', trim($value));
        if ($value !== '' && (!preg_match('/^[0-9]{1,3}(?:\.[0-9]{1,8})?$/D', $value) || (float) $value > 100)) {
            throw new ToolCallException('Plafond de remise invalide. Saisir un pourcentage de 0 à 100 ou laisser vide.');
        }
        return $value;
    }

    /** @return array{revision:string,warnings:list<string>,blocking:list<string>} */
    public static function inspect(\Propal|\Commande|\Facture $doc, bool $canSeeMargins): array
    {
        $warnings = $blocking = [];
        $standard = !($doc instanceof \Facture) || (int) $doc->type === \Facture::TYPE_STANDARD;
        $blockLoss = getDolGlobalString('MCPSERVER_BLOCK_LOSS') === '1';
        if ($standard && $blockLoss && !$canSeeMargins) {
            // Même réponse quels que soient les coûts, y compris si aucun n'est renseigné.
            $blocking[] = 'Contrôle des marges indisponible pour ce compte. Faire vérifier la pièce dans Dolibarr.';
        }
        $maximum = '';
        try {
            $maximum = self::normalizeDiscount(getDolGlobalString('MCPSERVER_MAX_DISCOUNT'));
        } catch (ToolCallException $e) {
            // Autoriser la lecture pour permettre la correction du paramétrage.
            $blocking[] = $e->getMessage();
        }
        $hash = hash_init('sha256');
        hash_update($hash, serialize([
            $doc::class, $doc->id, $doc->socid, $doc->ref, $doc->ref_client, $doc->status, $doc->date,
            $doc->cond_reglement_id, $doc->mode_reglement_id, $doc->multicurrency_code ?? null,
            $doc instanceof \Facture ? [$doc->type, $doc->date_lim_reglement] : $doc->delivery_date,
            $doc instanceof \Propal ? $doc->fin_validite : null,
            $doc->total_ht, $doc->total_tva, $doc->total_ttc,
        ]));
        $number = 0;
        foreach ($doc->lines as $line) {
            $number++;
            // L'ordre, les titres et les sous-totaux comptent, même à TTC inchangé.
            hash_update($hash, serialize([
                $line->id, $line->rang ?? null, $line->fk_parent_line ?? null, $line->product_type,
                $line->special_code ?? null, $line->fk_remise_except ?? null, $line->fk_product,
                $line->label ?? null, $line->desc, $line->qty, $line->fk_unit ?? null,
                $line->date_start ?? null, $line->date_end ?? null, $line->subprice, $line->remise_percent,
                $line->tva_tx, $line->vat_src_code ?? null, $line->localtax1_tx ?? null, $line->localtax2_tx ?? null,
                $line->total_ht, $line->total_tva, $line->total_ttc, $canSeeMargins ? ($line->pa_ht ?? null) : null,
            ]));
            if (!$standard || !in_array((int) $line->product_type, [0, 1], true) || !empty($line->fk_remise_except)) {
                continue;
            }
            $prefix = 'Ligne n°'.$number.' — ';
            $discount = (float) $line->remise_percent;
            if ($maximum !== '' && $discount > (float) $maximum) {
                $blocking[] = $prefix.'remise supérieure au plafond de '.$maximum.' %.';
            }
            // Prix unitaire HT net à la précision maximale des champs Dolibarr.
            $net = round((float) $line->subprice * (100 - $discount) / 100, 8);
            if ($discount === 100.0) {
                $warnings[] = $prefix.'remise de 100 %. Confirmer la gratuité.';
            } elseif ($net === 0.0) {
                $warnings[] = $prefix.'prix HT nul. Vérifier la gratuité.';
            } elseif ($net < 0) {
                $warnings[] = $prefix.'prix net HT négatif. Vérifier la déduction.';
            }
            $cost = $canSeeMargins ? ($line->pa_ht ?? null) : null;
            if (is_numeric($cost) && (float) $cost > 0 && $net < (float) $cost) {
                $message = $prefix.'prix net inférieur au coût connu.';
                if ($blockLoss) {
                    $blocking[] = $message;
                } else {
                    $warnings[] = $message;
                }
            }
        }
        return ['revision' => hash_final($hash), 'warnings' => $warnings, 'blocking' => $blocking];
    }

    /** @return array{revision:string,warnings:list<string>,blocking:list<string>} */
    public static function check(\Propal|\Commande|\Facture $doc, bool $canSeeMargins, ?string $expectedRevision): array
    {
        if ($expectedRevision === null && getDolGlobalString('MCPSERVER_STRICT_SALES') === '1') {
            throw new ToolCallException('Révision du brouillon requise. Relire la pièce avant de la valider.');
        }
        $review = self::inspect($doc, $canSeeMargins);
        if ($expectedRevision !== null && $review['revision'] !== $expectedRevision) {
            throw new ToolCallException('Brouillon modifié. Relire la pièce et faire confirmer les changements.');
        }
        if ($review['blocking']) {
            throw new ToolCallException($review['blocking'][0]);
        }
        return $review;
    }
}
