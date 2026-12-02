<?php

declare(strict_types=1);

namespace Mcp\Handlers\Mcp;

use Atro\Core\Routing\Route;
use Mcp\Core\BaseHandler;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** The current user's connected apps and personal tokens, with what they may create. */
#[Route(
    path: '/mcp/connections',
    methods: ['GET'],
    summary: 'My MCP connections',
    description: 'Apps the current user connected and their personal MCP tokens.',
    tag: 'MCP',
    responses: [200 => ['description' => 'OK'], 'default' => ['description' => 'Other outcomes: redirects, OAuth and JSON-RPC errors']],
    hidden: true,
    skipActionHistory: true,
)]
class ConnectionListHandler extends BaseHandler
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $connections = $this->connections();
        $user = $this->getUser();
        $list = [];
        $records = $this->getEntityManager()->getRepository('McpConnection')
            ->where(['userId' => $user->id, 'codeHash' => null])
            ->order('createdAt', 'DESC')->limit(0, 200)->find();
        foreach ($records as $c) {
            $list[] = [
                'id'         => $c->id,
                'name'       => $c->get('name'),
                'type'       => $c->get('type'),
                'clientName' => $c->get('mcpClientName'),
                'scopes'     => (array)$c->get('scopes'),
                'expiresAt'  => $c->get('expiresAt'),
                'expired'    => $connections->expired($c),
                'lastUsedAt' => $c->get('lastUsedAt'),
                'createdAt'  => $c->get('createdAt'),
                'tokenHint'  => $c->get('tokenHint'),
            ];
        }

        return self::json([
            'list'      => $list,
            'maxDays'   => $connections->maxDays($user),
            'grantable' => $connections->grantableScopes($user, null),
            'endpoint'  => $connections->issuer($request),
        ]);
    }
}
