<?php

namespace Dolibarr\McpServer;

use Mcp\Server\Exception\ToolCallException;

/**
 * Une décision web autorise un seul nouvel appel. Le serveur ne rejoue jamais
 * d'arguments enregistrés. La vérification métier reste celle de l'outil.
 *
 * @phpstan-type Intent array{fingerprint:string, expires:int, state:string, preview:string}
 */
final class Approval
{
    private const FAILURE = 'Approbations indisponibles. Aucune opération effectuée.';
    private const EXPIRED = 'Demande absente, expirée ou déjà traitée.';

    /** @param array<string,mixed> $arguments */
    public static function check(string $name, array $arguments): void
    {
        global $conf, $user;
        ksort($arguments);
        if (defined('MCPSERVER_OAUTH_FAMILY') !== defined('MCPSERVER_OAUTH_CLIENT')) {
            throw new ToolCallException(self::FAILURE);
        }
        if (defined('MCPSERVER_OAUTH_FAMILY') && defined('MCPSERVER_OAUTH_CLIENT')) {
            $source = 'OAuth · '.MCPSERVER_OAUTH_CLIENT;
            $context = MCPSERVER_OAUTH_FAMILY;
        } else {
            $source = 'Clé API Dolibarr';
            $headers = function_exists('getallheaders') ? array_change_key_case(getallheaders(), CASE_UPPER) : [];
            $context = $_SERVER['HTTP_DOLAPIKEY'] ?? $headers['DOLAPIKEY'] ?? '';
        }
        if (!is_string($context) || $context === '') {
            throw new ToolCallException(self::FAILURE);
        }
        $fingerprint = hash('sha256', json_encode([Access::VERSION, (int) $conf->entity, (int) $user->id,
            $source, $context, $name, $arguments], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $id = self::locked(function (string $dir, array $intents) use ($name, $arguments, $source, $fingerprint): ?string {
            foreach ($intents as $id => $intent) {
                if ($intent['fingerprint'] !== $fingerprint) {
                    continue;
                }
                if ($intent['state'] === 'approved') {
                    if (!unlink($dir.'/'.$id.'.json')) {
                        throw new ToolCallException(self::FAILURE);
                    }
                    return null;
                }
                if ($intent['state'] === 'denied') {
                    throw new ToolCallException('MCP_APPROVAL_DENIED — Demande refusée dans Dolibarr. Ne pas réessayer.');
                }
                return $id;
            }
            if (count($intents) >= 20) {
                throw new ToolCallException('Trop de demandes récentes. Attendre leur expiration.');
            }
            $id = bin2hex(random_bytes(16));
            $preview = self::preview($source, $name, $arguments);
            self::save($dir, $id, ['fingerprint' => $fingerprint, 'expires' => time() + 300,
                'state' => 'pending', 'preview' => $preview]);
            return $id;
        });
        if ($id !== null) {
            $url = rtrim($conf->file->dol_main_url_root, '/').'/custom/mcpserver/admin/approvals.php?request='.$id;
            throw new ToolCallException('MCP_APPROVAL_REQUIRED — Aucune écriture. Présenter ce lien à l’utilisateur pour décision sous cinq minutes. '
                .'Après son accord uniquement, répéter une seule fois le même appel avec les mêmes arguments. '.$url);
        }
    }

    /** @param array<string,mixed> $arguments */
    private static function preview(string $source, string $name, array $arguments): string
    {
        $summary = ['Connexion · '.$source, 'Opération · '.$name];
        foreach (ToolRegistry::definitions() as $key => [, $description]) {
            if ($key === $name) {
                $summary[] = $description;
                break;
            }
        }
        $limits = Limits::preview($name, $arguments);
        if ($limits !== null) {
            $summary[] = 'Montant demandé · '.($limits['amount'] === null ? 'vérifier le contrat dans Dolibarr'
                : $limits['amount'].' '.$limits['currency']);
            if ($limits['limit'] !== null) {
                $summary[] = 'Plafond par opération · '.$limits['limit'].' '.$limits['currency'];
            }
        }
        // L'empreinte doit correspondre au PDF de l'utilisateur et au futur nom de la pièce jointe.
        if (isset($arguments['pdf_base64']) && is_string($arguments['pdf_base64'])) {
            $pdf = strlen($arguments['pdf_base64']) <= 1398104 ? base64_decode($arguments['pdf_base64'], true) : false;
            if ($pdf === false || strlen($pdf) > 1048576) {
                throw new ToolCallException('PDF en base64 requis, 1 Mio maximum.');
            }
            $arguments['pdf_base64'] = 'PDF de '.strlen($pdf).' octets · SHA-256 '.hash('sha256', $pdf);
        }
        $summary[] = json_encode($arguments, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        $text = implode("\n\n", $summary);
        if (preg_match('/[\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $text) !== 0) {
            throw new ToolCallException('Caractères de contrôle bidirectionnels incompatibles avec la vérification visuelle.');
        }
        if (strlen($text) > 32768) {
            throw new ToolCallException('Demande trop volumineuse pour un contrôle humain. Effectuer l’opération dans Dolibarr.');
        }
        $sealed = dolEncrypt($text);
        if (!$sealed || $sealed === $text || dolDecrypt($sealed) !== $text) {
            throw new ToolCallException(self::FAILURE);
        }
        return $sealed;
    }

    /** @return array{expires:int,preview:string} */
    public static function review(string $id, ?string $decision): array
    {
        return self::locked(function (string $dir, array $intents) use ($id, $decision): array {
            $intent = $intents[$id] ?? null;
            if (!$intent || $intent['state'] !== 'pending') {
                throw new ToolCallException(self::EXPIRED);
            }
            $text = dolDecrypt($intent['preview']);
            if (!$text || $text === $intent['preview']) {
                throw new ToolCallException(self::FAILURE);
            }
            if ($decision !== null) {
                $intent['state'] = match ($decision) {
                    'approve' => 'approved',
                    'deny' => 'denied',
                    default => throw new ToolCallException('Décision inconnue.'),
                };
                $intent['preview'] = '';
                self::save($dir, $id, $intent);
            }
            return ['expires' => $intent['expires'], 'preview' => $text];
        });
    }

    /** @param Intent $intent */
    private static function save(string $dir, string $id, array $intent): void
    {
        $json = json_encode($intent, JSON_THROW_ON_ERROR);
        // Écrire dans le même répertoire privé avant remplacement atomique de l'état.
        $tmp = tempnam($dir, 'decision-');
        if (!$tmp || file_put_contents($tmp, $json) !== strlen($json) || !rename($tmp, $dir.'/'.$id.'.json')) {
            if ($tmp) {
                @unlink($tmp);
            }
            throw new ToolCallException(self::FAILURE);
        }
    }

    /**
     * Les processus PHP et la session web partagent le même verrou par utilisateur et entité.
     * @template T
     * @param callable(string,array<string,Intent>):T $operation
     * @return T
     */
    private static function locked(callable $operation): mixed
    {
        global $conf, $user;
        $dir = DOL_DATA_ROOT.'/mcpserver/approvals/'.((int) $conf->entity).'/'.((int) $user->id);
        if (!is_dir(DOL_DATA_ROOT) || (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir))) {
            throw new ToolCallException(self::FAILURE);
        }
        $lock = @fopen($dir.'/.lock', 'c');
        if (!$lock) {
            throw new ToolCallException(self::FAILURE);
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new ToolCallException(self::FAILURE);
            }
            $files = glob($dir.'/*.json');
            if ($files === false) {
                throw new ToolCallException(self::FAILURE);
            }
            $intents = [];
            foreach ($files as $file) {
                $row = json_decode((string) file_get_contents($file), true);
                if (!is_array($row) || !is_int($row['expires'] ?? null) || $row['expires'] <= time()) {
                    unlink($file);
                    continue;
                }
                if (!is_string($row['fingerprint'] ?? null) || !is_string($row['preview'] ?? null)
                    || !is_string($row['state'] ?? null)) {
                    throw new ToolCallException(self::FAILURE);
                }
                $intents[basename($file, '.json')] = ['fingerprint' => $row['fingerprint'], 'preview' => $row['preview'],
                    'state' => $row['state'], 'expires' => $row['expires']];
            }
            return $operation($dir, $intents);
        } finally {
            fclose($lock);
        }
    }
}
