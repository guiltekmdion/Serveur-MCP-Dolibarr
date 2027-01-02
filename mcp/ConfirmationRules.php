<?php

namespace Dolibarr\McpServer;

use Mcp\Server\Exception\ToolCallException;

/** Les règles de confirmation s’appliquent uniquement après le contrôle des droits. */
final class ConfirmationRules
{
    /** La validation est partagée entre des documents de risques différents. */
    public const KINDS = [
        'sales_validate' => ['proposal' => 'Devis', 'order' => 'Commande client', 'invoice' => 'Facture client'],
        'supplier_validate' => ['order' => 'Commande fournisseur', 'invoice' => 'Facture fournisseur'],
    ];

    public static function key(string $scope, string $operation): string
    {
        return 'MCPSERVER_CONFIRM_'.strtoupper($scope.'_'.str_replace('.', '__', $operation));
    }

    /** Une valeur invalide ne doit jamais lever un contrôle. */
    public static function read(string $scope, string $operation): string
    {
        $rule = getDolGlobalString(self::key($scope, $operation), 'inherit');
        if (in_array($rule, ['inherit', 'block', 'web', 'direct'], true)) {
            return $rule;
        }
        if (str_starts_with($rule, 'limit:') && Limits::supportsApprovalThreshold(explode('.', $operation)[0])) {
            try {
                $amount = Limits::normalize(substr($rule, 6));
                if ($amount !== '') {
                    return 'limit:'.$amount;
                }
            } catch (ToolCallException) {
                return 'block';
            }
        }
        return 'block';
    }

    public static function resolve(string $operation): string
    {
        return self::effectiveRule($operation)[0];
    }

    /**
     * Priorité à l'interdiction, à l'accord, puis au seuil le plus bas.
     * @return array{string,bool} Règle effective et indication d'utilisation de la valeur par défaut.
     */
    private static function effectiveRule(string $operation): array
    {
        global $user;
        $scopes = ['entity', 'U'.((int) $user->id), Policy::client()];
        foreach (Policy::profiles() as $profile) {
            if ($profile !== 'inherit') {
                $scopes[] = 'profile_'.Policy::label($profile);
            }
        }
        $choice = 'inherit';
        foreach (array_unique($scopes) as $scope) {
            $rule = self::read($scope, $operation);
            if ($rule === 'block') {
                return ['block', false];
            }
            if ($rule === 'inherit' || $choice === 'web') {
                continue;
            }
            if ($rule === 'web' || $choice === 'inherit' || $choice === 'direct') {
                $choice = $rule;
                continue;
            }
            if (str_starts_with($rule, 'limit:') && (float) substr($rule, 6) < (float) substr($choice, 6)) {
                $choice = $rule;
            }
        }
        if ($choice !== 'inherit') {
            return [$choice, false];
        }
        return [Policy::needsApproval(explode('.', $operation)[0]) ? 'web' : 'direct', true];
    }

    /**
     * Le montant déclaré permet de demander l’accord avant tout effet. Si l’appel
     * passe en direct sous un seuil, la pièce sera aussi contrôlée sous verrou.
     * Ne pas consulter, créer ni consommer de demande d'accord à cette étape.
     * @param array<string,mixed> $arguments
     * @return array{requires_web_approval:bool,direct_limit:?float,approval_basis:string,selection?:array<string,string>}
     */
    public static function plan(string $name, array $arguments): array
    {
        $operation = $name;
        if (isset(self::KINDS[$name]) || isset($arguments['kind'])) {
            $kind = $arguments['kind'] ?? null;
            if (!is_string($kind) || !ToolRegistry::allowsKind($name, $kind)) {
                throw new ToolCallException('Type de pièce invalide ou non autorisé par le profil MCP.');
            }
            if (isset(self::KINDS[$name])) {
                $operation .= '.'.$kind;
            }
        }
        [$rule, $default] = self::effectiveRule($operation);
        if ($rule === 'block') {
            throw new ToolCallException('Opération interdite par les règles MCP de cette entité.');
        }
        Limits::preflight($name, $arguments);
        $selection = Selection::review($name, $arguments);
        $basis = ($default ? 'default_' : 'configured_').$rule;
        $web = $rule !== 'direct';
        $limit = null;
        if (str_starts_with($rule, 'limit:')) {
            $threshold = (float) substr($rule, 6);
            $basis = Limits::thresholdBasis($name, $arguments, $threshold);
            if ($basis === 'within_threshold') {
                $web = false;
                $limit = $threshold;
            }
        }
        if ($selection !== null) {
            return ['requires_web_approval' => true, 'direct_limit' => null, 'selection' => $selection,
                'approval_basis' => $web ? $basis : 'strict_selection'];
        }
        return ['requires_web_approval' => $web, 'direct_limit' => $limit, 'approval_basis' => $basis];
    }

    /**
     * @param array<string,mixed> $arguments
     * @return array{requires_web_approval:bool,direct_limit:?float,selection?:array<string,string>}
     */
    public static function check(string $name, array $arguments): array
    {
        $plan = self::plan($name, $arguments);
        if ($plan['requires_web_approval']) {
            if (isset($plan['selection'])) {
                $arguments['selection_a_confirmer'] = $plan['selection'];
            }
            Approval::check($name, $arguments);
        }
        return $plan;
    }
}
