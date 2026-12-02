<?php

declare(strict_types=1);

namespace Mcp\Handlers\Mcp;

use Atro\Core\Routing\Route;
use Espo\Core\Utils\Auth;
use Mcp\Core\Api;
use Mcp\Core\BaseHandler;
use Mcp\Core\Scopes;
use Mcp\Core\Server;
use Mcp\Core\Tools;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(
    path: '/mcp',
    methods: ['POST', 'GET', 'DELETE'],
    summary: 'MCP endpoint',
    description: 'Model Context Protocol, Streamable HTTP transport. Authenticate with an OAuth access token or a personal MCP token as Bearer.',
    tag: 'MCP',
    auth: false,
    responses: [200 => ['description' => 'OK'], 'default' => ['description' => 'Other outcomes: redirects, OAuth and JSON-RPC errors']],
    hidden: true,
    skipActionHistory: true,
)]
class McpHandler extends BaseHandler
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $connections = $this->connections();
        $bearer = self::bearer($request);
        $auth = $bearer !== null ? $connections->authenticate($bearer) : null;
        if ($auth === null) {
            $metadata = $connections->issuer($request) . '/.well-known/oauth-protected-resource';
            // MCP clients request the challenge's scope, else every scope in the metadata. Ask for read-only;
            // the consent page offers all scopes the client may have, so people opt in to more there.
            $challenge = 'Bearer resource_metadata="' . $metadata . '", scope="' . Scopes::DEFAULT . '"'
                . ($bearer !== null ? ', error="invalid_token"' : '');

            return self::json(['error' => 'invalid_token', 'error_description' => 'Sign in to AtroPIM to use this MCP server.'], 401, ['WWW-Authenticate' => $challenge]);
        }

        if ($request->getMethod() !== 'POST') {
            // Stateless server: no server-initiated stream and no session to end.
            return self::json(null, 405, ['Allow' => 'POST']);
        }

        // Act as the connection's user for the rest of this request, as AtroPIM's own auth would.
        (new Auth($this->container, false, $request))->login($auth['userName'], $auth['token']);

        $message = json_decode((string)$request->getBody(), true);
        if ($message === null && json_last_error() !== JSON_ERROR_NONE) {
            return self::json(Server::error(null, -32700, 'Parse error'), 400);
        }

        $scopes = new Scopes((array)$auth['connection']->get('scopes'));
        $tools = null;
        $makeTools = function () use (&$tools, $auth, $scopes, $connections, $request): Tools {
            $acl = $this->getAcl();

            return $tools ??= new Tools(
                new Api($this->container, $auth['authorization']),
                $scopes,
                $this->getMetadata(),
                $connections->baseUrl($request),
                fn (string $scope) => $acl->check($scope, 'read'),
            );
        };
        $response = (new Server($makeTools, $scopes, self::version()))->handle($message);

        return $response === null ? self::json(null, 202) : self::json($response);
    }

    private static function bearer(ServerRequestInterface $request): ?string
    {
        $header = $request->getHeaderLine('Authorization')
            ?: ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');

        return preg_match('/^Bearer\s+(\S+)$/i', trim($header), $m) ? $m[1] : null;
    }

    private static function version(): string
    {
        $composer = json_decode((string)@file_get_contents(dirname(__DIR__, 3) . '/composer.json'), true);

        return (string)($composer['version'] ?? '1.0.0');
    }
}
