<?php

namespace Dolibarr\McpServer\Tools;

use Mcp\Server\Exception\ToolCallException;
use Dolibarr\McpServer\Access;
use Mcp\Server\Capability\Attribute\McpTool;

final class ContactTools
{
    private function query(): string
    {
        global $user;
        Access::check('societe', 'contact', 'lire');
        return "SELECT c.rowid AS id, c.fk_soc AS thirdparty_id, c.firstname, c.lastname, c.email, c.phone, c.phone_mobile, c.address, c.zip, c.town, c.poste, c.statut"
            ." FROM ".MAIN_DB_PREFIX."socpeople c WHERE c.entity IN (".getEntity('contact').")"
            ." AND (c.priv = 0 OR c.fk_user_creat = ".((int) $user->id).")".Access::scope('c.fk_soc');
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'contact_list', description: 'Rechercher des contacts accessibles par tiers, nom ou e-mail.')]
    public function contacts(?int $thirdparty_id = null, ?string $query = null, int $limit = 25, int $offset = 0): array
    {
        $sql = $this->query();
        if ($thirdparty_id !== null) {
            Access::party($thirdparty_id);
            $sql .= " AND c.fk_soc = ".$thirdparty_id;
        }
        if ($query !== null) {
            $like = Access::like($query);
            $sql .= " AND (c.firstname LIKE $like OR c.lastname LIKE $like OR c.email LIKE $like)";
        }
        return Access::rows($sql." ORDER BY c.lastname, c.rowid", $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'contact_get', description: 'Consulter la fiche professionnelle d’un contact.')]
    public function get(int $id): array
    {
        return Access::one($this->query()." AND c.rowid = ".Access::id($id));
    }

    private function load(int $id): \Contact
    {
        global $db;
        $this->get($id);
        require_once DOL_DOCUMENT_ROOT.'/contact/class/contact.class.php';
        $contact = new \Contact($db);
        if ($contact->fetch($id) <= 0) {
            throw new ToolCallException('Contact inaccessible.');
        }
        return $contact;
    }

    /** @return array<string,int> */
    #[McpTool(name: 'contact_create', description: 'Créer un contact professionnel rattaché à un tiers.')]
    public function create(int $thirdparty_id, string $lastname, ?string $firstname = null, ?string $email = null, ?string $phone = null, ?string $mobile = null): array
    {
        global $db, $user;
        Access::check('societe', 'contact', 'creer');
        Access::party($thirdparty_id);
        require_once DOL_DOCUMENT_ROOT.'/contact/class/contact.class.php';
        $c = new \Contact($db);
        $c->socid = $thirdparty_id;
        $c->lastname = Access::text($lastname, 50);
        $c->firstname = $firstname === null ? '' : Access::text($firstname, 50);
        $c->email = $email === null ? '' : Access::email($email);
        $c->phone_pro = $phone === null ? '' : Access::text($phone, 30);
        $c->phone_mobile = $mobile === null ? '' : Access::text($mobile, 30);
        return ['id' => Access::transaction(fn (): int => $c->create($user))];
    }

    /** @return array<string,int> */
    #[McpTool(name: 'contact_update', description: 'Modifier nom, prénom, fonction, adresse et coordonnées professionnelles d’un contact.')]
    public function update(int $id, ?string $email = null, ?string $phone = null, ?string $mobile = null,
        ?string $lastname = null, ?string $firstname = null, ?string $job = null, ?string $address = null, ?string $zip = null, ?string $town = null): array
    {
        global $user;
        Access::check('societe', 'contact', 'creer');
        $c = $this->load($id);
        if ($email === null && $phone === null && $mobile === null && $lastname === null && $firstname === null && $job === null
            && $address === null && $zip === null && $town === null) {
            throw new ToolCallException('Aucune modification.');
        }
        if ($email !== null) {
            $c->email = Access::email($email);
        }
        if ($phone !== null) {
            $c->phone_pro = Access::text($phone, 30);
        }
        if ($mobile !== null) {
            $c->phone_mobile = Access::text($mobile, 30);
        }
        if ($lastname !== null) {
            $c->lastname = Access::text($lastname, 50);
        }
        if ($firstname !== null) {
            $c->firstname = Access::text($firstname, 50);
        }
        if ($job !== null) {
            $c->poste = Access::text($job, 80);
        }
        if ($address !== null) {
            $c->address = Access::text($address);
        }
        if ($zip !== null) {
            $c->zip = Access::text($zip, 25);
        }
        if ($town !== null) {
            $c->town = Access::text($town, 50);
        }
        if ($c->update($id, $user) <= 0) {
            throw new ToolCallException('Modification impossible.');
        }
        return ['id' => $id];
    }

    /** @return array<string,int> */
    #[McpTool(name: 'contact_delete', description: 'Supprimer un contact après confirmation de son nom de famille exact.')]
    public function delete(int $id, string $confirm_lastname): array
    {
        global $user;
        Access::check('societe', 'contact', 'supprimer');
        $c = $this->load($id);
        if ($c->lastname !== $confirm_lastname || $c->delete($user) <= 0) {
            throw new ToolCallException('Suppression refusée.');
        }
        return ['deleted_id' => $id];
    }
}
