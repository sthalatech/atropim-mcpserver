<?php

declare(strict_types=1);

namespace Mcp\Handlers\Mcp;

use Atro\Core\Routing\Route;
use Mcp\Core\BaseHandler;
use Mcp\Core\Scopes;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(
    path: '/mcp/.well-known/oauth-protected-resource',
    methods: ['GET'],
    summary: 'MCP protected resource metadata',
    description: 'RFC 9728 metadata for the MCP endpoint.',
    tag: 'MCP',
    auth: false,
    responses: [200 => ['description' => 'OK'], 'default' => ['description' => 'Other outcomes: redirects, OAuth and JSON-RPC errors']],
    hidden: true,
    skipActionHistory: true,
)]
class ProtectedResourceHandler extends BaseHandler
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $issuer = $this->connections()->issuer($request);

        return self::json([
            'resource'                 => $issuer,
            'authorization_servers'    => [$issuer],
            'scopes_supported'         => Scopes::ALL,
            'bearer_methods_supported' => ['header'],
            'resource_name'            => (string)($this->getConfig()->get('applicationName') ?: 'AtroPIM'),
        ]);
    }
}
