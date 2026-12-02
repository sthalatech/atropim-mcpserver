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
    path: '/mcp/.well-known/oauth-authorization-server',
    methods: ['GET'],
    summary: 'MCP authorization server metadata',
    description: 'RFC 8414 metadata. The issuer is {site}/api/mcp.',
    tag: 'MCP',
    auth: false,
    responses: [200 => ['description' => 'OK'], 'default' => ['description' => 'Other outcomes: redirects, OAuth and JSON-RPC errors']],
    hidden: true,
    skipActionHistory: true,
)]
class AuthServerMetadataHandler extends BaseHandler
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $issuer = $this->connections()->issuer($request);
        $data = [
            'issuer'                                => $issuer,
            'authorization_endpoint'                => $issuer . '/authorize',
            'token_endpoint'                        => $issuer . '/token',
            'revocation_endpoint'                   => $issuer . '/revoke',
            'response_types_supported'              => ['code'],
            'grant_types_supported'                 => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported'      => ['S256'],
            'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post', 'none'],
            'revocation_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post', 'none'],
            'scopes_supported'                      => Scopes::ALL,
        ];
        if ($this->getConfig()->get('mcpDynamicClients')) {
            $data['registration_endpoint'] = $issuer . '/register';
        }

        return self::json($data);
    }
}
