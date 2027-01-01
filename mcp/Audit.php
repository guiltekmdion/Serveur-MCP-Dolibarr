<?php

namespace Dolibarr\McpServer;

/** Journal opérationnel par entité. Aucun paramètre libre, contenu métier, jeton ou en-tête. */
final class Audit
{
    public const RETENTION = [1, 7, 14, 30];
    public const STATES = ['ok' => 'Succès', 'blocked' => 'Refus', 'pending' => 'À confirmer', 'error' => 'Erreur'];
    private const SIZE = 1048576;

    public static function days(): int
    {
        $days = getDolGlobalInt('MCPSERVER_AUDIT_DAYS', 7);
        return in_array($days, self::RETENTION, true) ? $days : 7;
    }

    /** @param array<string,mixed> $arguments */
    public static function record(string $name, array $arguments, mixed $result, string $status): void
    {
        global $user, $conf;
        try {
            if (!preg_match('/^[a-z][a-z0-9_]{0,80}$/D', $name) || !isset(self::STATES[$status])) {
                throw new \RuntimeException();
            }
            $client = defined('MCPSERVER_OAUTH_CLIENT') ? MCPSERVER_OAUTH_CLIENT : 'api';
            if (!is_string($client) || !preg_match('/^(api|[a-f0-9]{32})$/D', $client)) {
                $client = 'oauth';
            }
            // Horodatage et rotation sous le même verrou, y compris au changement de jour.
            [$dir, $lock] = self::open();
            try {
                $now = time();
                $file = $dir.'/'.gmdate('Y-m-d', $now).'.log';
                $line = implode("\t", [gmdate('H:i:s', $now), (int) $user->id, $client, $name,
                    self::target($arguments, $result), $status])."\n";
                clearstatcache(true, $file);
                if (is_file($file) && filesize($file) + strlen($line) > self::SIZE && !@rename($file, $file.'.1')) {
                    throw new \RuntimeException();
                }
                if (@file_put_contents($file, $line, FILE_APPEND) !== strlen($line)) {
                    throw new \RuntimeException();
                }
            } finally {
                fclose($lock);
            }
        } catch (\Throwable) {
            // Le résultat réel doit rester visible même après une écriture validée que le journal ne peut tracer.
            dol_syslog('MCP audit indisponible, entité '.((int) $conf->entity), LOG_ERR);
        }
    }

    /** @param array<string,mixed> $arguments */
    private static function target(array $arguments, mixed $result): string
    {
        $ids = is_array($result) ? $result : [];
        $kind = $arguments['kind'] ?? '';
        $prefix = is_string($kind) && in_array($kind, ['proposal', 'order', 'invoice'], true) ? $kind.' ' : '';
        foreach (['id', 'deleted_id', 'payment_id', 'invoice_id', 'order_id', 'shipment_id', 'product_id', 'thirdparty_id', 'task_id', 'project_id', 'contact_id', 'keep_id'] as $field) {
            $id = $ids[$field] ?? $arguments[$field] ?? null;
            if (is_int($id) && $id > 0) {
                return $prefix.$field.'='.$id;
            }
        }
        return '';
    }

    private static function firstDay(): string
    {
        return gmdate('Y-m-d', time() - (self::days() - 1) * 86400);
    }

    /** @return array{string,resource} */
    private static function open(): array
    {
        global $conf;
        $entity = (int) $conf->entity;
        $dir = DOL_DATA_ROOT.'/mcpserver/audit/'.$entity;
        if ($entity <= 0 || !is_dir(DOL_DATA_ROOT) || (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir))) {
            throw new \RuntimeException();
        }
        $lock = @fopen($dir.'/.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException();
        }
        $first = self::firstDay();
        foreach (glob($dir.'/*.log*') ?: [] as $file) {
            if (preg_match('/^(\d{4}-\d{2}-\d{2})\.log(?:\.1)?$/D', basename($file), $match) && $match[1] < $first) {
                if (!@unlink($file)) {
                    dol_syslog('MCP purge du journal impossible, entité '.$entity, LOG_ERR);
                }
            }
        }
        return [$dir, $lock];
    }

    /** @return \Generator<int, array{string,string,string,string,string,string}> */
    public static function entries(string $day): \Generator
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day) || $day < self::firstDay() || $day > gmdate('Y-m-d')) {
            return;
        }
        // Libérer le verrou avant le filtrage ou l’affichage du résultat.
        [$dir, $lock] = self::open();
        try {
            $chunks = [];
            foreach (['.log', '.log.1'] as $suffix) {
                $file = $dir.'/'.$day.$suffix;
                if (is_file($file)) {
                    $data = @file_get_contents($file, false, null, 0, self::SIZE);
                    if ($data === false) {
                        throw new \RuntimeException();
                    }
                    $chunks[] = $data;
                }
            }
        } finally {
            fclose($lock);
        }
        foreach ($chunks as $data) {
            foreach (array_reverse(explode("\n", $data)) as $line) {
                $fields = explode("\t", $line);
                if (count($fields) === 6 && isset(self::STATES[$fields[5]])) {
                    yield [$fields[0], $fields[1], $fields[2], $fields[3], $fields[4], $fields[5]];
                }
            }
        }
    }
}
