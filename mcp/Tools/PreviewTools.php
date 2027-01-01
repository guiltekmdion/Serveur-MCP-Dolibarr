<?php

namespace Dolibarr\McpServer\Tools;

use Dolibarr\McpServer\ConfirmationRules;
use Dolibarr\McpServer\Limits;
use Dolibarr\McpServer\ToolRegistry;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Capability\Discovery\{DocBlockParser, SchemaGenerator, SchemaValidator};
use Mcp\Server\Exception\ToolCallException;

final class PreviewTools
{
    /** @return array<string,mixed> */
    #[McpTool(name: 'dolibarr_preview', description: 'Simuler une écriture sans l’exécuter ni demander d’accord. Fournir le nom exact de l’opération et ses paramètres dans parameters. Vérifie le schéma, les droits du catalogue, les plafonds et la règle de confirmation. Les contrôles métier finaux restent obligatoires à l’exécution.')]
    public function preview(string $operation, \stdClass $parameters): array
    {
        $effect = $this->validateInput($operation, $parameters);
        $arguments = get_object_vars($parameters);
        $plan = ConfirmationRules::plan($operation, $arguments);
        $web = $plan['requires_web_approval'];
        $result = [
            'executed' => false, 'operation' => $operation, 'effect' => $effect,
            'requires_web_approval' => $web,
            'next' => $web
                ? 'Après confirmation humaine, appeler l’écriture pour demander l’accord dans Dolibarr. Attendre la décision avant de poursuivre.'
                : 'Après confirmation humaine, appeler l’écriture avec les paramètres vérifiés. Les contrôles métier seront effectués à cet appel.',
        ];
        if ($operation === 'sales_validate') {
            /** @var array{kind:string,id:int,expected_ref:string,expected_total_ttc:float,expected_revision?:?string} $arguments */
            if (ToolRegistry::available($arguments['kind'].'_get')) {
                $result['document'] = Limits::withDirectLimit($plan['direct_limit'], static fn () =>
                    (new SalesTools())->previewValidation($arguments['kind'], $arguments['id'], $arguments['expected_ref'],
                        $arguments['expected_total_ttc'], $arguments['expected_revision'] ?? null));
                $result['next'] = 'Présenter le tiers, la référence, le TTC et les avertissements. '.$result['next'];
            } else {
                $result['next'] = 'Lecture indisponible. Faire vérifier le brouillon dans Dolibarr avant toute validation.';
            }
        }
        return $result;
    }

    /** Ne jamais appeler la méthode cible ou renvoyer les valeurs fournies, même en cas d'erreur. */
    private function validateInput(string $operation, \stdClass $parameters): string
    {
        foreach (ToolRegistry::definitions() as $name => [$method, $description]) {
            if ($name !== $operation) {
                continue;
            }
            if (ToolRegistry::isRead($name) || !ToolRegistry::available($name)) {
                break;
            }
            $schema = (new SchemaGenerator(new DocBlockParser()))->generate($method);
            $schema['additionalProperties'] = false;
            if ((new SchemaValidator())->validateAgainstJsonSchema($parameters, $schema)) {
                $guide = ToolRegistry::compact() ? 'dolibarr_describe' : 'tools/list';
                throw new ToolCallException('Paramètres manquants, inconnus ou invalides. Vérifier le schéma avec '.$guide.'.');
            }
            return $description;
        }
        throw new ToolCallException('Écriture indisponible pour cette entité ou cet utilisateur.');
    }
}
