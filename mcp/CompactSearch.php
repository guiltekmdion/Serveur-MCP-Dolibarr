<?php

namespace Dolibarr\McpServer;

use Mcp\Schema\Tool;
use Mcp\Server\Exception\ToolCallException;

/** Recherche locale dans le catalogue déjà filtré pour cet appel, sans index partagé entre utilisateurs. */
final class CompactSearch
{
    /** Vocabulaire commun aux noms anglais des opérations et aux descriptions en français. */
    private const SYNONYMS = [
        'thirdparty' => 'tiers client customer prospect societe company companies', 'info' => 'droit configuration permission',
        'proposal' => 'devis propal proposition offre quote quotation estimate',
        'invoice' => 'facture facturer facturation billing invoicing bill',
        'shipment' => 'expedition expedier expedie livraison livrer livre shipping delivery deliveries bl',
        'order' => 'commande commander ordre', 'supplier' => 'fournisseur achat purchase vendor',
        'sale' => 'vente', 'title' => 'titre section', 'line' => 'ligne',
        'reminder' => 'relance relancer rappel', 'validity' => 'validite expiration prolonger expiry',
        'refuse' => 'refus refuser refusee refused reject rejection decline', 'accept' => 'accepter accepte accepted signer',
        'close' => 'clore cloture cloturer decision', 'validate' => 'valider', 'approve' => 'approuver approbation approval',
        'transfer' => 'virement virer paiement payer reglement encaisser payment',
        'due' => 'echeance impaye impayee retard unpaid overdue', 'bank' => 'banque bancaire',
        'total' => 'chiffre ca turnover revenue', 'accounting' => 'comptabilite compta',
        'expense' => 'depense frais', 'currency' => 'devise currencies',
        'product' => 'produit article', 'price' => 'prix tarif', 'warehouse' => 'entrepot',
        'stock' => 'inventory inventaire', 'movement' => 'mouvement correction ajustement move',
        'agenda' => 'rdv rendez evenement calendrier appointment calendar', 'contract' => 'contrat',
        'project' => 'projet', 'task' => 'tache', 'time' => 'temps duree', 'status' => 'statut etat',
        'user' => 'utilisateur', 'member' => 'adherent membre', 'subscription' => 'cotisation',
        'holiday' => 'conge absence leave', 'category' => 'categorie categories',
        'merge' => 'fusion fusionner', 'opportunity' => 'opportunite opportunities', 'assign' => 'affecter affectation',
        'knowledge' => 'connaissance', 'dictionary' => 'dictionnaire dictionaries', 'variant' => 'variante declinaison',
        'document' => 'fichier file pdf jointe attachment', 'build' => 'generer produire generate',
        'attach' => 'joindre deposer upload', 'download' => 'telecharger',
        'create' => 'creer creation nouveau nouvelle', 'add' => 'ajouter ajout', 'send' => 'envoyer envoi',
        'update' => 'modifier modification changer edit', 'delete' => 'supprimer suppression remove',
        'get' => 'lire consulter afficher detail read show',
        'list' => 'lister liste chercher recherche rechercher trouver retrouver search find',
        'preview' => 'apercu previsualiser previsualisation simuler simulation', 'partial' => 'partiel partielle',
    ];

    /** @return array<string,true> */
    private static function terms(string $text): array
    {
        static $aliases = [];
        if ($aliases === []) {
            foreach (self::SYNONYMS as $term => $words) {
                foreach (explode(' ', $words) as $word) {
                    $aliases[$word] = $term;
                }
            }
        }
        $text = strtolower(dol_string_unaccent($text));
        $text = str_replace(['grand livre', 'champs supplementaires', 'champ supplementaire'], ['accounting', 'extrafield', 'extrafield'], $text);
        $text = preg_replace('/\bsous[\s_-]*tot(?:al|aux)\b/', 'subtotal', $text) ?? '';
        $terms = [];
        foreach (preg_split('/[^a-z]+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (strlen($word) < 2 || in_array($word, ['de', 'du', 'des', 'le', 'la', 'les', 'un', 'une', 'et', 'ou',
                'par', 'pour', 'sur', 'avec', 'dans', 'mon', 'mes', 'nos', 'en', 'au', 'aux', 'bon', 'avant', 'apres',
                'qui', 'que', 'ce', 'me', 'ma', 'se', 'the', 'for', 'and', 'from', 'of', 'to', 'on', 'my'], true)) {
                continue;
            }
            if (strlen($word) > 3 && str_ends_with($word, 's') && !isset($aliases[$word]) && $word !== 'status') {
                $word = substr($word, 0, -1);
            }
            $terms[$aliases[$word] ?? $word] = true;
        }
        return $terms;
    }

    /**
     * @param array<string,Tool> $tools
     * @return array{total:int, tools:list<array{name:string,description:string,readOnlyHint:bool}>, next_offset:?int}
     */
    public static function search(array $tools, string $query = '', int $limit = 10, int $offset = 0): array
    {
        if ($limit < 1 || $limit > 20 || $offset < 0) {
            throw new ToolCallException('Limite de 1 à 20 et décalage positif ou nul requis.');
        }
        if (!preg_match('/^[^\x00]{0,512}$/uD', $query)) {
            throw new ToolCallException('Recherche limitée à 512 caractères, sans caractère nul.');
        }
        $query = strtolower(trim($query));
        // Une demande par identifiant exact ne doit jamais être redirigée vers une autre opération.
        ksort($tools, SORT_STRING);
        $names = match (true) {
            $query === '' => array_keys($tools),
            isset($tools[$query]) => [$query],
            (bool) preg_match('/^[a-z][a-z0-9]*(?:_[a-z0-9]+)+$/D', $query) => [],
            default => self::rank($tools, $query),
        };

        $matches = [];
        foreach (array_slice($names, $offset, $limit) as $name) {
            $tool = $tools[$name];
            $matches[] = ['name' => $name, 'description' => $tool->description ?? '',
                'readOnlyHint' => $tool->annotations->readOnlyHint ?? false];
        }
        $total = count($names);
        $end = $offset + count($matches);
        return ['total' => $total, 'tools' => $matches, 'next_offset' => $end < $total ? $end : null];
    }

    /**
     * @param array<string,Tool> $tools
     * @return list<string>
     */
    private static function rank(array $tools, string $query): array
    {
        $terms = self::terms($query);
        if (isset($terms['subtotal'])) {
            $terms['title'] = true;
        }
        if (isset($terms['project'], $terms['close'])) {
            $terms['status'] = true;
        }
        if (isset($terms['validation'])) {
            $terms['validate'] = true;
        }
        if (isset($terms['add']) && !isset($terms['line'])) {
            $terms['create'] = true;
        }
        if (isset($terms['due'], $terms['thirdparty'])) {
            $terms['invoice'] = true;
        }
        if (isset($terms['proposal']) && (isset($terms['refuse']) || isset($terms['accept']))) {
            $terms['close'] = true;
        }
        if (isset($terms['invoice'], $terms['partial']) && !isset($terms['transfer'])) {
            $terms['shipment'] = true;
        }

        $scores = $multi = [];
        foreach ($tools as $name => $tool) {
            $keywords = self::terms($name);
            $description = self::terms($tool->description ?? '');
            $hits = count(array_intersect_key($terms, $keywords + $description));
            if (!$hits) {
                continue;
            }

            // Un mot du nom est plus précis, sauf les verbes communs de lecture.
            $inName = array_intersect_key($terms, $keywords);
            $specific = array_diff_key($inName, ['get' => true, 'list' => true]);
            $score = $hits + count($inName) + 2 * count($specific);
            $scores[$name] = 2 * $score + (int) $tool->annotations?->readOnlyHint;
            if ($hits >= 2 && $inName) {
                $multi[$name] = $scores[$name];
            }
        }

        // Si possible, garder les résultats couvrant plusieurs mots. À égalité,
        // les lectures passent en premier, puis le tri stable conserve l’ordre alphabétique.
        $scores = $multi ?: $scores;
        arsort($scores, SORT_NUMERIC);
        return array_keys($scores);
    }
}
