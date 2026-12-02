<?php

declare(strict_types=1);

namespace Mcp\Core;

/**
 * MCP over Streamable HTTP, stateless: every POST carries one JSON-RPC message and gets a JSON response.
 * The server never pushes messages, so no SSE stream or session is needed.
 */
class Server
{
    public const VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    private const INSTRUCTIONS = "Tools for an AtroPIM / AtroCore product information system.\n"
        . "Typical flow: list_entities -> describe_entity -> search_records -> get_record / get_attribute_values.\n"
        . "Every call runs with the permissions of the signed-in AtroPIM user, limited by the scopes granted to this connection.\n"
        . "Results carry deepLink URLs; give them to the user so they can open the record in AtroPIM.\n"
        . "Granted scopes: ";

    public function __construct(private readonly \Closure $tools, private readonly Scopes $scopes, private readonly string $version)
    {
    }

    /** @return array|null the response, or null for a notification */
    public function handle(mixed $message): ?array
    {
        if (!is_array($message) || array_is_list($message)) {
            return self::error(null, -32600, 'Expected a single JSON-RPC request object');
        }
        $id = $message['id'] ?? null;
        $method = $message['method'] ?? null;
        if (($message['jsonrpc'] ?? null) !== '2.0' || !is_string($method)) {
            // Responses from the client (to requests we never send) need no answer.
            return array_key_exists('id', $message) && !array_key_exists('result', $message) && !array_key_exists('error', $message)
                ? self::error($id, -32600, 'Invalid request') : null;
        }
        if (!array_key_exists('id', $message)) {
            return null;
        }
        $params = $message['params'] ?? [];
        if (!is_array($params)) {
            return self::error($id, -32602, 'params must be an object');
        }

        return match ($method) {
            'initialize' => self::result($id, $this->initialize($params)),
            'ping'       => self::result($id, new \stdClass()),
            'tools/list' => self::result($id, ['tools' => ($this->tools)()->listed()]),
            'tools/call' => $this->callTool($id, $params),
            default      => self::error($id, -32601, "Method not found: $method"),
        };
    }

    private function initialize(array $params): array
    {
        $requested = $params['protocolVersion'] ?? null;

        return [
            'protocolVersion' => in_array($requested, self::VERSIONS, true) ? $requested : self::VERSIONS[1],
            'capabilities'    => ['tools' => ['listChanged' => false]],
            'serverInfo'      => ['name' => 'atropim', 'title' => 'AtroPIM', 'version' => $this->version],
            'instructions'    => self::INSTRUCTIONS . implode(', ', $this->scopes->scopes),
        ];
    }

    private function callTool(mixed $id, array $params): array
    {
        $name = $params['name'] ?? null;
        $args = $params['arguments'] ?? [];
        if (!is_string($name) || !is_array($args)) {
            return self::error($id, -32602, 'tools/call needs name and arguments');
        }
        $def = Tools::definition($name);
        if ($def === null) {
            return self::error($id, -32602, "Unknown tool: $name");
        }
        try {
            $value = ($this->tools)()->call($name, $args);
            $text = is_string($value) ? $value : json_encode($value ?? new \stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            $isError = false;
        } catch (McpError $e) {
            [$text, $isError] = [(string)$e, true];
        } catch (\Throwable $e) {
            // Internal details (SQL, paths) go to the log, not to the agent.
            $GLOBALS['log']?->error('MCP tool ' . $name . ' failed: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
            [$text, $isError] = [McpError::UNAVAILABLE . ': AtroPIM could not complete the call. Details are in the AtroPIM log.', true];
        }

        return self::result($id, ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $isError]);
    }

    private static function result(mixed $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    public static function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
