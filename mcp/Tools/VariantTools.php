<?php

namespace Dolibarr\McpServer\Tools;

use Dolibarr\McpServer\Access;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Capability\Attribute\Schema;
use Mcp\Server\Exception\ToolCallException;

final class VariantTools
{
    private function check(bool $write = false): void
    {
        Access::check('product', 'lire');
        if (!isModEnabled('variants')) {
            throw new ToolCallException('Variantes désactivées.');
        }
        if ($write) {
            Access::check('product', 'creer');
        }
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'product_attributes', description: 'Lister les attributs de variante et leurs valeurs. Une ligne par valeur, y compris les attributs sans valeur.')]
    public function attributes(?int $attribute_id = null, ?string $query = null, int $limit = 25, int $offset = 0): array
    {
        $this->check();
        $sql = 'SELECT a.rowid AS attribute_id, a.ref, a.label, v.rowid AS value_id, v.ref AS value_ref, v.value'
            .' FROM '.MAIN_DB_PREFIX.'product_attribute a LEFT JOIN '.MAIN_DB_PREFIX.'product_attribute_value v'
            .' ON v.fk_product_attribute = a.rowid AND v.entity = a.entity WHERE a.entity IN ('.getEntity('product').')';
        if ($attribute_id !== null) {
            $sql .= ' AND a.rowid = '.Access::id($attribute_id);
        }
        if ($query !== null) {
            $like = Access::like($query);
            $sql .= " AND (a.ref LIKE $like OR a.label LIKE $like OR v.ref LIKE $like OR v.value LIKE $like)";
        }
        return Access::rows($sql.' ORDER BY a.position, a.rowid, v.position, v.rowid', $limit, $offset);
    }

    /** @return array<string,int> */
    #[McpTool(name: 'product_attribute_create', description: 'Créer un attribut (par exemple Couleur), ou ajouter une valeur (Bleu) à un attribut existant en précisant attribute_id.')]
    public function attribute(string $ref, string $label, ?int $attribute_id = null): array
    {
        $this->check(true);
        require_once DOL_DOCUMENT_ROOT.'/variants/class/ProductAttribute.class.php';
        require_once DOL_DOCUMENT_ROOT.'/variants/class/ProductAttributeValue.class.php';
        $ref = Access::text($ref, 128);
        $label = Access::text($label);
        $id = Access::transaction(function () use ($attribute_id, $ref, $label): int {
            global $db, $user, $conf;
            $sql = ' WHERE entity = '.(int) $conf->entity;
            $reference = " AND ref = '".$db->escape($ref)."'";
            $table = MAIN_DB_PREFIX.'product_attribute';
            if ($attribute_id !== null) {
                if (!Access::rows('SELECT rowid FROM '.$table.$sql.' AND rowid = '.Access::id($attribute_id), 1, 0, true)['count']
                    || Access::rows('SELECT rowid FROM '.$table.'_value'.$sql.' AND fk_product_attribute = '.$attribute_id.$reference, 1, 0, true)['count']) {
                    throw new ToolCallException('Vérifier attribut et référence de valeur.');
                }
                $item = new \ProductAttributeValue($db);
                $item->fk_product_attribute = $attribute_id;
                $item->value = $label;
            } else {
                if (Access::rows('SELECT rowid FROM '.$table.$sql.$reference, 1, 0, true)['count']) {
                    throw new ToolCallException('Attribut existant.');
                }
                $item = new \ProductAttribute($db);
                $item->label = $label;
            }
            $item->ref = $ref;
            return $item->create($user);
        });
        return $attribute_id === null ? ['attribute_id' => $id] : ['attribute_id' => $attribute_id, 'value_id' => $id];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'product_variants', description: 'Lister les déclinaisons d’un produit et leurs attributs, une ligne par paire variante/valeur. Avec le produit enfant, retrouver aussi le parent.')]
    public function variants(int $product_id, int $limit = 25, int $offset = 0): array
    {
        $this->check();
        ProductLinksTools::product($product_id);
        $sql = 'SELECT c.rowid AS combination_id, p.rowid AS parent_id, p.ref AS parent_ref, k.rowid AS variant_id, k.ref, k.label,'
            .' a.rowid AS attribute_id, a.label AS attribute_label, v.rowid AS value_id, v.value'
            .' FROM '.MAIN_DB_PREFIX.'product_attribute_combination c JOIN '.MAIN_DB_PREFIX.'product p ON p.rowid = c.fk_product_parent'
            .' JOIN '.MAIN_DB_PREFIX.'product k ON k.rowid = c.fk_product_child JOIN '.MAIN_DB_PREFIX.'product_attribute_combination2val f ON f.fk_prod_combination = c.rowid'
            .' JOIN '.MAIN_DB_PREFIX.'product_attribute a ON a.rowid = f.fk_prod_attr AND a.entity = c.entity'
            .' JOIN '.MAIN_DB_PREFIX.'product_attribute_value v ON v.rowid = f.fk_prod_attr_val AND v.fk_product_attribute = a.rowid AND v.entity = a.entity'
            .' WHERE c.entity IN ('.getEntity('product').') AND p.entity = c.entity AND k.entity = c.entity AND k.fk_product_type = 0'
            .' AND p.fk_product_type = 0 AND (p.rowid = '.$product_id.' OR k.rowid = '.$product_id.')';
        return Access::rows($sql.' ORDER BY c.rowid, a.position, a.rowid', $limit, $offset);
    }

    /**
     * @param array<mixed> $values Identifiants de valeurs de product_attributes, un par attribut.
     * @return array<string,mixed>
     */
    #[McpTool(name: 'product_variant_create', description: 'Créer après accord une déclinaison de produit à tarif HT simple, avec référence neuve, valeurs d’attributs et écart de prix HT. Confirmer référence et prix HT du parent.')]
    public function variant(int $product_id, string $expected_ref, float $expected_price_ht, string $new_ref,
        #[Schema(type: 'array', minItems: 1, maxItems: 20, items: ['type' => 'integer', 'minimum' => 1])] array $values,
        float $price_delta_ht = 0): array
    {
        $this->check(true);
        require_once DOL_DOCUMENT_ROOT.'/variants/class/ProductCombination.class.php';
        $ref = Access::text($new_ref, 128);
        if (!array_is_list($values) || !$values || count($values) > 20 || !$ref || dol_string_nospecial($ref) !== $ref
            || !is_finite($expected_price_ht) || !is_finite($price_delta_ht)
            || (getDolGlobalInt('MAIN_USE_ADVANCED_PERMS') && !Access::can('product', 'product_advance', 'read_prices'))) {
            throw new ToolCallException('Vérifier référence, valeurs et prix.');
        }
        $id = Access::transaction(function () use ($product_id, $expected_ref, $expected_price_ht, $ref, $values, $price_delta_ht): int {
            global $db, $conf, $user;
            $parent = ProductLinksTools::product($product_id, $expected_ref);
            $price = (float) price2num($expected_price_ht + $price_delta_ht, 'MU');
            if ($parent->price_base_type !== 'HT' || (float) $parent->price !== $expected_price_ht || $price < max(0, (float) $parent->price_min)
                || $parent->price_by_qty || $parent->fk_price_expression || getDolGlobalInt('PRODUIT_MULTIPRICES')
                || getDolGlobalInt('PRODUIT_CUSTOMER_PRICES_AND_MULTIPRICES') || getDolGlobalInt('PRODUIT_CUSTOMER_PRICES_BY_QTY_MULTIPRICES')
                || Access::rows('SELECT rowid FROM '.MAIN_DB_PREFIX.'product_attribute_combination WHERE fk_product_child = '.$product_id, 1)['count']) {
                throw new ToolCallException('Vérifier le parent et son tarif simple.');
            }
            // La classe native réutiliserait une fiche ou une combinaison préexistante.
            $sql = 'SELECT rowid FROM '.MAIN_DB_PREFIX.'product WHERE entity IN ('.getEntity('product').") AND ref = '".$db->escape($ref)."'";
            if (Access::rows($sql, 1, 0, true)['count']) {
                throw new ToolCallException('Référence indisponible.');
            }
            $features = [];
            foreach ($values as $value) {
                if (!is_int($value)) {
                    throw new ToolCallException('Identifiant de valeur invalide.');
                }
                $sql = 'SELECT a.rowid FROM '.MAIN_DB_PREFIX.'product_attribute_value v JOIN '.MAIN_DB_PREFIX.'product_attribute a'
                    .' ON a.rowid = v.fk_product_attribute AND a.entity = v.entity WHERE a.entity = '.(int) $conf->entity.' AND v.rowid = '.Access::id($value);
                $attribute = Access::rows($sql, 1, 0, true)['rows'][0]['rowid'] ?? null;
                if (!is_numeric($attribute) || isset($features[(int) $attribute])) {
                    throw new ToolCallException('Choisir une valeur accessible par attribut.');
                }
                $features[(int) $attribute] = $value;
            }
            $combination = new \ProductCombination($db);
            if ($combination->fetchByProductCombination2ValuePairs($product_id, $features)) {
                throw new ToolCallException('Combinaison existante.');
            }
            $id = $combination->createProductCombination($user, $parent, $features, [], false, $price_delta_ht, 0.0, $ref);
            if ($id <= 0 || (float) ProductLinksTools::product($id, $ref)->price !== $price) {
                throw new ToolCallException('Déclinaison ou prix non confirmé.');
            }
            return $id;
        });
        return ['id' => $id, 'ref' => $ref, 'parent_id' => $product_id];
    }
}
