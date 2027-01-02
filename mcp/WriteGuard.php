<?php

namespace Dolibarr\McpServer;

use Mcp\Server\Exception\ToolCallException;

/** Réserver une intention avant l'effet métier, sans mémoriser les paramètres ni rejouer de données. */
final class WriteGuard
{
    /** @param array<string,mixed>|null $meta */
    public static function reserve(?array $meta): void
    {
        $header = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? null;
        $provided = array_key_exists('guiltek.fr/idempotencyKey', $meta ?? []);
        if (!$provided && $header === null) {
            return;
        }
        $key = $provided ? $meta['guiltek.fr/idempotencyKey'] : $header;
        if (!is_string($key) || !preg_match('/^[a-zA-Z0-9._:-]{16,128}$/D', $key) || ($header !== null && $header !== $key)) {
            throw new ToolCallException('Clé d’idempotence absente, invalide ou contradictoire. Utiliser un UUID par intention.');
        }
        global $user;
        self::claim((string) (int) $user->id, $key, 86400);
    }

    /** Même protection si le client ne sait pas transmettre une clé ou en change entre deux essais. */
    public static function reminder(int $proposalId): void
    {
        self::claim('reminders', (string) $proposalId, 300);
    }

    public static function contractMail(int $id): void
    {
        self::claim('contract-mails', (string) $id, 300);
    }

    private static function claim(string $scope, string $identity, int $ttl): void
    {
        global $conf;
        $dir = DOL_DATA_ROOT.'/mcpserver/requests/'.((int) $conf->entity).'/'.$scope;
        $failure = 'Registre anti-doublon indisponible. Écriture refusée.';
        if (!is_dir($dir)) {
            dol_mkdir($dir);
        }
        if (!is_dir($dir)) {
            throw new ToolCallException($failure);
        }
        // Le verrou couvre uniquement la réservation et la purge, jamais l'appel métier.
        $lock = @fopen($dir.'/.lock', 'c');
        if (!$lock) {
            throw new ToolCallException($failure);
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new ToolCallException($failure);
            }
            $now = time();
            $marker = $dir.'/'.hash('sha256', $identity);
            clearstatcache(true, $marker);
            if (is_file($marker)) {
                $mtime = filemtime($marker);
                if ($mtime === false || $mtime + $ttl > $now) {
                    throw new ToolCallException('Écriture déjà demandée ou en cours. Vérifier le résultat dans Dolibarr, ne pas réessayer automatiquement.');
                }
            }
            if (!@touch($marker, $now)) {
                throw new ToolCallException($failure);
            }
            if (random_int(1, 100) === 1) {
                foreach (glob($dir.'/*') ?: [] as $file) {
                    $mtime = @filemtime($file);
                    if ($mtime !== false && $mtime + $ttl <= $now && preg_match('/^[a-f0-9]{64}$/D', basename($file))) {
                        @unlink($file);
                    }
                }
            }
        } finally {
            fclose($lock);
        }
    }
}
