<?php

declare(strict_types=1);

namespace Mcp\Handlers\Mcp;

use Atro\Core\Exceptions\Forbidden;
use Atro\Core\Exceptions\NotFound;
use Atro\Core\Routing\Route;
use Mcp\Core\BaseHandler;
use Mcp\Core\Connections;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Issues a new client secret (admins). The secret is returned once and stored hashed. */
#[Route(
    path: '/mcp/clients/{id}/secret',
    methods: ['POST'],
    summary: 'New MCP client secret',
    description: 'Replaces the client secret of an MCP client.',
    tag: 'MCP',
    responses: [200 => ['description' => 'OK'], 'default' => ['description' => 'Other outcomes: redirects, OAuth and JSON-RPC errors']],
    hidden: true,
)]
class ClientSecretHandler extends BaseHandler
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!$this->getUser()->isAdmin()) {
            throw new Forbidden();
        }
        $em = $this->getEntityManager();
        $client = $em->getEntity('McpClient', (string)$request->getAttribute('id'));
        if (!$client) {
            throw new NotFound();
        }
        $secret = Connections::newToken('mcps_');
        $client->set(['secretHash' => Connections::hash($secret), 'hasSecret' => true]);
        $em->saveEntity($client);

        return self::json(['clientId' => $client->get('clientId'), 'clientSecret' => $secret]);
    }
}
