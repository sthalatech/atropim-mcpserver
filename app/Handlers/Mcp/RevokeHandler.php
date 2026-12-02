<?php

declare(strict_types=1);

namespace Mcp\Handlers\Mcp;

use Atro\Core\Routing\Route;
use Mcp\Core\BaseHandler;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** RFC 7009 revocation: revoking either token ends the whole connection and its AtroPIM session. */
#[Route(
    path: '/mcp/revoke',
    methods: ['POST'],
    summary: 'MCP OAuth revocation endpoint',
    description: 'Revokes an access or refresh token.',
    tag: 'MCP',
    auth: false,
    responses: [200 => ['description' => 'OK'], 'default' => ['description' => 'Other outcomes: redirects, OAuth and JSON-RPC errors']],
    hidden: true,
    skipActionHistory: true,
)]
class RevokeHandler extends BaseHandler
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $form = self::form($request);
        $connections = $this->connections();
        $client = $connections->authenticateClient($request, $form);
        if (!$client) {
            return self::oauthError('invalid_client', 'Unknown client or wrong client secret.', 401);
        }
        $token = (string)($form['token'] ?? '');
        $connection = $connections->findBy('refreshHash', $token, $client) ?? $connections->findBy('accessHash', $token, $client);
        if ($connection) {
            $connections->revoke($connection);
        }

        return self::json(new \stdClass());
    }
}
