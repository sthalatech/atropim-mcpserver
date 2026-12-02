<?php

declare(strict_types=1);

namespace Mcp\Handlers\Mcp;

use Atro\Core\Exceptions\NotFound;
use Atro\Core\Routing\Route;
use Mcp\Core\BaseHandler;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Disconnects an app or deletes a personal token of the current user (any user's, for admins). */
#[Route(
    path: '/mcp/connections/{id}',
    methods: ['DELETE'],
    summary: 'Revoke an MCP connection',
    description: 'Ends the connection and the AtroPIM session behind it at once.',
    tag: 'MCP',
    responses: [200 => ['description' => 'OK'], 'default' => ['description' => 'Other outcomes: redirects, OAuth and JSON-RPC errors']],
    hidden: true,
)]
class ConnectionRevokeHandler extends BaseHandler
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $connection = $this->getEntityManager()->getEntity('McpConnection', (string)$request->getAttribute('id'));
        $user = $this->getUser();
        if (!$connection || ($connection->get('userId') !== $user->id && !$user->isAdmin())) {
            throw new NotFound('Connection not found.');
        }
        $this->connections()->revoke($connection);

        return self::json(['revoked' => true]);
    }
}
