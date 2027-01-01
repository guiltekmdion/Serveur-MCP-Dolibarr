<?php

namespace Dolibarr\McpServer;

use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\Tool;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Builder;
use Mcp\Server\Capability\Discovery\{DocBlockParser, SchemaGenerator};
use Mcp\Server\Capability\Registry;
use Mcp\Server\Exception\{RegistryException, ToolCallException};
use Mcp\Server\Handler\Request\CallToolHandler;
use Mcp\Server\RequestContext;

/** Index privé reconstruit avec les droits de la requête. Seule l’opération choisie produit son schéma. */
final class CompactCatalog
{
    /** @var array<string,Tool> */
    private array $index = [];
    /** @var array<string,\ReflectionMethod> */
    private array $methods = [];
    private bool $canWrite = false;

    public function __construct(private readonly ToolRegistry $delegate) {}

    public function add(\ReflectionMethod $method, string $name, ?string $description, ToolAnnotations $annotations): void
    {
        if (isset($this->index[$name])) {
            throw new \LogicException('Nom d’opération MCP en double.');
        }
        $this->index[$name] = new Tool($name, null, ['type' => 'object'], $description, $annotations);
        $this->methods[$name] = $method;
        $this->canWrite = $this->canWrite || $annotations->readOnlyHint === false;
    }

    public function register(Builder $builder): void
    {
        $read = new ToolAnnotations(readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false);
        $name = ['type' => 'string', 'minLength' => 1, 'maxLength' => 128];
        $selection = ['type' => 'object', 'properties' => ['name' => $name], 'required' => ['name'], 'additionalProperties' => false];
        $call = $selection;
        $call['properties']['arguments'] = ['type' => 'object'];
        $builder->addTool([$this, 'search'], name: 'dolibarr_search',
            description: 'Chercher uniquement des opérations par besoin ou nom. Aucune fiche client ou produit n’est interrogée. Sans query, parcourir avec next_offset. Lire ensuite dolibarr_describe.',
            annotations: $read, inputSchema: ['type' => 'object', 'properties' => [
                'query' => ['type' => 'string', 'maxLength' => 512],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20, 'default' => 10],
                'offset' => ['type' => 'integer', 'minimum' => 0, 'default' => 0],
            ], 'additionalProperties' => false]);
        $builder->addTool([$this, 'describe'], name: 'dolibarr_describe',
            description: 'Obtenir le schéma exact et les précautions d’une opération Dolibarr avant son appel.',
            annotations: $read, inputSchema: $selection);
        $builder->addTool([$this, 'read'], name: 'dolibarr_read',
            description: 'Consulter des données (readOnlyHint=true). Fournir name et placer tous les paramètres dans arguments, par exemple {"name":"server_info","arguments":{}}.',
            annotations: $read, inputSchema: $call);
        if ($this->canWrite) {
            $builder->addTool([$this, 'write'], name: 'dolibarr_write',
                description: 'Exécuter une écriture Dolibarr après accord humain sur l’opération et ses arguments. Vérifier dolibarr_describe. Ne jamais répéter une écriture incertaine.',
                annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: false, openWorldHint: true),
                inputSchema: $call);
        }
    }

    /** @return array<string,mixed> */
    public function search(string $query = '', int $limit = 10, int $offset = 0): array
    {
        $page = CompactSearch::search($this->index, $query, $limit, $offset);
        if ($page['total'] === 0 && trim($query) !== '') {
            $page['hint'] = 'Aucune opération trouvée. Aucune donnée métier recherchée. Ne pas conclure qu’une fiche est absente.';
            foreach (['thirdparty_list' => 'client', 'product_list' => 'article'] as $name => $label) {
                if (isset($this->index[$name])) {
                    $page['hint'] .= ' Pour un '.$label.', appeler dolibarr_read avec {"name":"'.$name.'","arguments":{"query":"…"}}.';
                }
            }
        }
        return $page;
    }

    public function describe(string $name): Tool
    {
        $entry = $this->index[$name] ?? null;
        if (!$entry || !ToolRegistry::available($name)) {
            throw new ToolCallException('Opération indisponible. Consulter dolibarr_search.');
        }
        $schema = (new SchemaGenerator(new DocBlockParser()))->generate($this->methods[$name]);
        return new Tool($name, null, $schema, $entry->description, $entry->annotations);
    }

    public function read(RequestContext $context, string $name, \stdClass $arguments = new \stdClass()): CallToolResult
    {
        return $this->invoke($context, $name, $arguments, true);
    }

    public function write(RequestContext $context, string $name, \stdClass $arguments = new \stdClass()): CallToolResult
    {
        Access::write();
        return $this->invoke($context, $name, $arguments, false);
    }

    private function invoke(RequestContext $context, string $name, \stdClass $arguments, bool $read): CallToolResult
    {
        $tool = $this->describe($name);
        if ($tool->annotations?->readOnlyHint !== $read) {
            throw new ToolCallException('Type d’opération incompatible. Vérifier readOnlyHint avec dolibarr_describe.');
        }
        $input = get_object_vars($arguments);
        if (array_intersect_key($input, ['_request' => true, '_session' => true])) {
            throw new ToolCallException('Paramètre interne interdit.');
        }

        // Réutiliser la validation JSON Schema, la conversion des types, le contrôle des droits
        // et le formatage MCP, y compris les ressources intégrées. Aucun appel de méthode fourni par le client.
        $method = $this->methods[$name];
        $registry = new Registry();
        $registry->registerTool($tool, [$method->getDeclaringClass()->getName(), $method->getName()]);
        $outer = $context->getRequest();
        $request = (new CallToolRequest($name, $input))->withId($outer->getId())->withMeta($outer->getMeta());
        $response = (new CallToolHandler($registry, $this->delegate))->handle($request, $context->getSession());
        if ($response instanceof Error) {
            if ($response->code === Error::INVALID_PARAMS) {
                throw RegistryException::invalidParams($response->message);
            }
            throw new ToolCallException('Échec de l’opération. Vérifier son résultat dans Dolibarr avant tout nouvel essai.');
        }
        if (!$response->result instanceof CallToolResult) {
            throw new ToolCallException('Réponse MCP inattendue.');
        }
        return $response->result;
    }
}
