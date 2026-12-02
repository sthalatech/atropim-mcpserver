<?php

declare(strict_types=1);

namespace Mcp\Handlers\Mcp;

use Atro\Core\Exceptions\BadRequest;
use Atro\Core\Routing\Route;
use Mcp\Core\BaseHandler;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** What the consent page shows: the app, the scopes it asks for, and the longest connection allowed. */
#[Route(
    path: '/mcp/consent',
    methods: ['GET'],
    summary: 'Pending MCP sign-in',
    description: 'Details of an app sign-in waiting for the current user to approve it.',
    tag: 'MCP',
    responses: [200 => ['description' => 'OK'], 'default' => ['description' => 'Other outcomes: redirects, OAuth and JSON-RPC errors']],
    hidden: true,
    skipActionHistory: true,
)]
class ConsentHandler extends BaseHandler
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $connections = $this->connections();
        $data = $connections->unsign((string)($request->getQueryParams()['r'] ?? ''));
        $client = $data ? $connections->em()->getEntity('McpClient', $data['c']) : null;
        if (!$client || !$client->get('isActive')) {
            throw new BadRequest('This sign-in link has expired or is invalid. Start connecting from the app again.');
        }
        $user = $this->getUser();
        $grantable = $connections->grantableScopes($user, $client);

        return self::json([
            'client'    => [
                'name'        => $client->get('name'),
                'description' => $client->get('description'),
                'isDynamic'   => (bool)$client->get('isDynamic'),
                'redirectHost' => parse_url($data['r'], PHP_URL_HOST),
            ],
            'requested' => array_values(array_intersect($data['sc'], $grantable)),
            'grantable' => $grantable,
            'maxDays'   => $connections->maxDays($user),
            'userName'  => $user->get('name'),
        ]);
    }
}
