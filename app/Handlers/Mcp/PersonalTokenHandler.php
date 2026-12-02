<?php

declare(strict_types=1);

namespace Mcp\Handlers\Mcp;

use Atro\Core\Exceptions\BadRequest;
use Atro\Core\Routing\Route;
use Mcp\Core\BaseHandler;
use Mcp\Core\Connections;
use Mcp\Core\Scopes;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Creates a personal MCP token for clients that cannot sign in with OAuth. The token is shown once;
 * only its hash is kept.
 */
#[Route(
    path: '/mcp/connections',
    methods: ['POST'],
    summary: 'Create a personal MCP token',
    description: 'Body: name, scopes, days (0 for no expiry where allowed).',
    tag: 'MCP',
    responses: [200 => ['description' => 'OK'], 'default' => ['description' => 'Other outcomes: redirects, OAuth and JSON-RPC errors']],
    hidden: true,
    skipActionHistory: true,
)]
class PersonalTokenHandler extends BaseHandler
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $body = self::form($request);
        $name = trim((string)($body['name'] ?? ''));
        if ($name === '') {
            throw new BadRequest('Give the token a name, such as the app you will use it in.');
        }
        $connections = $this->connections();
        $user = $this->getUser();
        $grantable = $connections->grantableScopes($user, null);
        $scopes = Scopes::normalize(array_values(array_intersect((array)($body['scopes'] ?? []), $grantable)));
        $days = ApproveHandler::days($body['days'] ?? null, $connections->maxDays($user));

        $token = Connections::newToken('mcpp_');
        $connection = $connections->create($user, null, 'personal', $name, $scopes, $days, [
            'accessHash' => Connections::hash($token),
            'tokenHint'  => substr($token, -4),
        ]);

        return self::json([
            'id'        => $connection->id,
            'token'     => $token,
            'scopes'    => $scopes,
            'expiresAt' => $connection->get('expiresAt'),
            'endpoint'  => $connections->issuer($request),
        ]);
    }
}
