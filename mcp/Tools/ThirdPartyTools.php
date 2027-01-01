<?php

namespace Dolibarr\McpServer\Tools;

use Mcp\Server\Exception\ToolCallException;
use Dolibarr\McpServer\Access;
use Mcp\Server\Capability\Attribute\McpTool;

require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';

/**
 * Outils MCP pour les tiers (Societe). Patron de reference pour les autres domaines.
 * Chaque methode s'execute sous $user, verifie le droit Dolibarr natif et l'isolation
 * multi-entite, exactement comme l'API REST native.
 */
class ThirdPartyTools
{
    /**
     * Verifie un droit natif Dolibarr ou leve une exception (mappee en erreur MCP).
     *
     * @param string $module Module (ex: 'societe')
     * @param string $perm   Permission (ex: 'lire')
     * @return void
     */
    private function requireRight(string $module, string $perm): void
    {
        global $user;
        if ($perm !== 'lire') {
            Access::check($module, $perm);
            return;
        }
        if (!isModEnabled($module) || !$user->hasRight($module, $perm)) {
            throw new ToolCallException(sprintf('Permission refusee: %s->%s', $module, $perm));
        }
    }

    /**
     * Verifie que l'objet charge est accessible dans l'entite courante et,
     * pour un utilisateur externe, qu'il correspond bien a son tiers.
     *
     * @param \Societe $obj Tiers charge
     * @return void
     */
    private function assertAccess(\Societe $obj): void
    {
        Access::party((int) $obj->id);
    }

    /**
     * Liste les tiers (clients, prospects, fournisseurs).
     *
     * @param int $limit  Nombre maximum de resultats
     * @param int $offset Decalage de pagination
     * @return array<string, mixed> Liste des tiers
     */
    #[McpTool(name: 'thirdparty_list', description: 'Lister ou rechercher les tiers par nom, e-mail, code ou SIREN (query).')]
    public function list(int $limit = 25, int $offset = 0, ?string $query = null): array
    {
        global $db, $user;
        $this->requireRight('societe', 'lire');

        if ($limit < 1 || $limit > 100 || $offset < 0) {
            throw new ToolCallException('Pagination invalide.');
        }
        $sql = "SELECT rowid, nom, code_client, code_fournisseur, email, phone, town, status";
        $sql .= " FROM ".MAIN_DB_PREFIX."societe";
        $sql .= " WHERE entity IN (".getEntity('societe').")";
        $sql .= Access::scope('rowid');
        if ($query !== null) {
            $like = Access::like($query);
            $sql .= " AND (nom LIKE $like OR email LIKE $like OR code_client LIKE $like OR code_fournisseur LIKE $like OR siren LIKE $like)";
        }
        $sql .= " ORDER BY nom, rowid";
        $sql .= $db->plimit((int) $limit, (int) $offset);

        $resql = $db->query($sql);
        if (!$resql) {
            throw new ToolCallException('Lecture des tiers impossible.');
        }
        $rows = array();
        while ($obj = $db->fetch_object($resql)) {
            $rows[] = array(
                'id' => (int) $obj->rowid,
                'name' => $obj->nom,
                'customer_code' => $obj->code_client,
                'supplier_code' => $obj->code_fournisseur,
                'email' => $obj->email,
                'phone' => $obj->phone,
                'town' => $obj->town,
                'status' => (int) $obj->status,
            );
        }
        $db->free($resql);
        return array('count' => count($rows), 'rows' => $rows);
    }

    /**
     * Recupere un tiers par son identifiant.
     *
     * @param int $id Identifiant du tiers
     * @return array<string, mixed> Donnees du tiers
     */
    #[McpTool(name: 'thirdparty_get', description: 'Consulter un tiers par son identifiant.')]
    public function get(int $id): array
    {
        global $db, $user;
        $this->requireRight('societe', 'lire');

        $obj = new \Societe($db);
        if ($obj->fetch(Access::id($id)) <= 0) {
            throw new ToolCallException('Tiers introuvable: '.$id);
        }
        $this->assertAccess($obj);

        return array(
            'id' => (int) $obj->id,
            'name' => $obj->name,
            'customer_code' => $obj->code_client,
            'supplier_code' => $obj->code_fournisseur,
            'email' => $obj->email,
            'phone' => $obj->phone,
            'address' => $obj->address,
            'zip' => $obj->zip,
            'town' => $obj->town,
            'vat_number' => $obj->tva_intra,
            'payment_term_id' => (int) $obj->cond_reglement_id,
            'payment_type_id' => (int) $obj->mode_reglement_id,
            'status' => (int) $obj->status,
        );
    }

    /**
     * Cree un tiers.
     *
     * @param string      $name        Nom du tiers
     * @param string|null $email       Email
     * @param int         $client      1=client, 2=prospect, 3=client/prospect, 0=non
     * @param int         $fournisseur 1=fournisseur, 0=non
     * @return array<string, mixed> Identifiant cree
     */
    #[McpTool(name: 'thirdparty_create', description: 'Créer un tiers. client vaut 0 (aucun), 1 (client), 2 (prospect) ou 3 (les deux). fournisseur vaut 0 ou 1.')]
    public function create(string $name, ?string $email = null, int $client = 1, int $fournisseur = 0, ?string $address = null, ?string $zip = null, ?string $town = null, ?string $phone = null): array
    {
        global $db, $user;
        $this->requireRight('societe', 'creer');

        if ($client < 0 || $client > 3 || $fournisseur < 0 || $fournisseur > 1) {
            throw new ToolCallException("Valeurs attendues : client de 0 à 3, fournisseur de 0 à 1.");
        }
        $obj = new \Societe($db);
        $obj->name = Access::text($name, 128);
        $obj->email = $email === null ? '' : Access::email($email);
        $obj->address = $address === null ? '' : Access::text($address);
        $obj->zip = $zip === null ? '' : Access::text($zip, 25);
        $obj->town = $town === null ? '' : Access::text($town, 50);
        $obj->phone = $phone === null ? '' : Access::text($phone, 30);
        $obj->client = $client;
        $obj->fournisseur = $fournisseur;
        // Demande l'auto-generation des codes (sinon ErrorCustomerCodeRequired selon la config).
        if ($client > 0) {
            $obj->code_client = '-1';
        }
        if ($fournisseur > 0) {
            $obj->code_fournisseur = '-1';
        }

        $id = $obj->create($user);
        if ($id <= 0) {
            throw new ToolCallException('Echec creation.');
        }
        return array('id' => (int) $id);
    }

    /**
     * Met a jour un tiers existant.
     *
     * @param int         $id    Identifiant du tiers
     * @param string|null $name  Nouveau nom (optionnel)
     * @param string|null $email Nouvel email (optionnel)
     * @return array<string, mixed> Statut
     */
    #[McpTool(name: 'thirdparty_update', description: 'Modifier le nom, les coordonnées et les conditions de règlement du tiers.')]
    public function update(int $id, ?string $name = null, ?string $email = null, ?string $address = null,
        ?string $zip = null, ?string $town = null, ?string $phone = null, ?int $payment_term_id = null, ?int $payment_type_id = null): array
    {
        global $db, $user;
        $this->requireRight('societe', 'creer');

        $obj = new \Societe($db);
        if ($obj->fetch(Access::id($id)) <= 0) {
            throw new ToolCallException('Tiers introuvable: '.$id);
        }
        $this->assertAccess($obj);

        if ($name === null && $email === null && $address === null && $zip === null && $town === null && $phone === null
            && $payment_term_id === null && $payment_type_id === null) {
            throw new ToolCallException('Modification vide.');
        }
        if ($name !== null) {
            $obj->name = Access::text($name, 128);
        }
        if ($email !== null) {
            $obj->email = Access::email($email);
        }
        if ($address !== null) {
            $obj->address = Access::text($address);
        }
        if ($zip !== null) {
            $obj->zip = Access::text($zip, 25);
        }
        if ($town !== null) {
            $obj->town = Access::text($town, 50);
        }
        if ($phone !== null) {
            $obj->phone = Access::text($phone, 30);
        }
        if ($payment_term_id !== null) {
            Access::one('SELECT rowid FROM '.MAIN_DB_PREFIX.'c_payment_term WHERE entity IN (' .getEntity('c_payment_term').') AND active = 1 AND rowid = '.Access::id($payment_term_id));
            $obj->cond_reglement_id = $payment_term_id;
        }
        if ($payment_type_id !== null) {
            Access::one('SELECT id FROM '.MAIN_DB_PREFIX.'c_paiement WHERE entity IN (' .getEntity('c_paiement').') AND active = 1 AND id = '.Access::id($payment_type_id));
            $obj->mode_reglement_id = $payment_type_id;
        }
        if ($obj->update($id, $user) <= 0) {
            throw new ToolCallException('Echec mise a jour.');
        }
        return array('id' => (int) $id, 'updated' => true);
    }

    /**
     * Supprime un tiers.
     *
     * @param int $id Identifiant du tiers
     * @return array<string, mixed> Statut
     */
    #[McpTool(name: 'thirdparty_delete', description: 'Supprimer un tiers après accord explicite de l’utilisateur.')]
    public function delete(int $id): array
    {
        global $db, $user;
        $this->requireRight('societe', 'supprimer');

        $obj = new \Societe($db);
        if ($obj->fetch(Access::id($id)) <= 0) {
            throw new ToolCallException('Tiers introuvable: '.$id);
        }
        $this->assertAccess($obj);

        if ($obj->delete($id, $user) <= 0) {
            throw new ToolCallException('Echec suppression.');
        }
        return array('id' => (int) $id, 'deleted' => true);
    }
}
