<?php

declare(strict_types=1);

namespace Mcp\Handlers\Mcp;

use Atro\Core\Routing\Route;
use Mcp\Core\BaseHandler;
use Mcp\Core\Connections;
use Mcp\Core\Scopes;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * RFC 7591 dynamic client registration, off unless an administrator enables it. Registering only names the
 * app; each person still signs in to AtroPIM and approves it, and the consent page marks it as self-registered.
 */
#[Route(
    path: '/mcp/register',
    methods: ['POST'],
    summary: 'MCP dynamic client registration',
    description: 'Registers an MCP client when enabled in MCP Server settings.',
    tag: 'MCP',
    auth: false,
    responses: [200 => ['description' => 'OK'], 'default' => ['description' => 'Other outcomes: redirects, OAuth and JSON-RPC errors']],
    hidden: true,
    skipActionHistory: true,
)]
class RegisterHandler extends BaseHandler
{
    private const MAX_DYNAMIC_CLIENTS = 1000;

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!$this->getConfig()->get('mcpDynamicClients')) {
            return self::oauthError('access_denied', 'Client registration is disabled. Ask your administrator to add the app under Administration → MCP Clients.', 403);
        }
        $body = self::form($request);
        $uris = $body['redirect_uris'] ?? null;
        if (!is_array($uris) || !$uris || count($uris) > 10) {
            return self::oauthError('invalid_redirect_uri', 'redirect_uris must list 1 to 10 URIs.');
        }
        foreach ($uris as $uri) {
            if (!is_string($uri) || !self::validRedirect($uri)) {
                return self::oauthError('invalid_redirect_uri', 'Redirect URIs must use https, a loopback address, or an app scheme, and have no fragment.');
            }
        }
        $method = (string)($body['token_endpoint_auth_method'] ?? 'none');
        if (!in_array($method, ['none', 'client_secret_basic', 'client_secret_post'], true)) {
            return self::oauthError('invalid_client_metadata', 'Unsupported token_endpoint_auth_method.');
        }
        $em = $this->getEntityManager();
        if ($em->getRepository('McpClient')->where(['isDynamic' => true])->count() >= self::MAX_DYNAMIC_CLIENTS) {
            return self::oauthError('access_denied', 'Too many registered apps. Ask your administrator.', 403);
        }

        $name = trim((string)($body['client_name'] ?? '')) ?: 'Unnamed MCP app';
        $secret = $method === 'none' ? null : Connections::newToken('mcps_');
        $client = $em->getEntity('McpClient');
        $client->set([
            'name'         => mb_substr($name, 0, 100),
            'redirectUris' => implode("\n", $uris),
            'isActive'     => true,
            'isDynamic'    => true,
            'hasSecret'    => $secret !== null,
            'secretHash'   => $secret !== null ? Connections::hash($secret) : null,
            'scopes'       => array_values(array_diff(Scopes::ALL, ['admin'])),
            'description'  => 'Registered itself' . (!empty($body['client_uri']) && is_string($body['client_uri']) ? ': ' . mb_substr($body['client_uri'], 0, 200) : '.'),
        ]);
        $em->saveEntity($client);

        return self::json(array_filter([
            'client_id'                  => $client->get('clientId'),
            'client_secret'              => $secret,
            'client_secret_expires_at'   => $secret !== null ? 0 : null,
            'client_id_issued_at'        => time(),
            'client_name'                => $client->get('name'),
            'redirect_uris'              => $uris,
            'token_endpoint_auth_method' => $method,
            'grant_types'                => ['authorization_code', 'refresh_token'],
            'response_types'             => ['code'],
            'scope'                      => implode(' ', $client->get('scopes')),
        ], fn ($v) => $v !== null), 201);
    }

    private static function validRedirect(string $uri): bool
    {
        $p = parse_url($uri);
        if (!$p || empty($p['scheme']) || isset($p['fragment'])) {
            return false;
        }
        $scheme = strtolower($p['scheme']);
        $host = strtolower($p['host'] ?? '');
        if ($scheme === 'https') {
            return $host !== '';
        }
        if ($scheme === 'http') {
            return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
        }

        // Private-use schemes of native apps, e.g. cursor://; never script-capable ones.
        return !in_array($scheme, ['javascript', 'data', 'file', 'vbscript'], true) && str_contains($scheme, '.') || in_array($scheme, ['cursor', 'vscode', 'claude'], true);
    }
}
