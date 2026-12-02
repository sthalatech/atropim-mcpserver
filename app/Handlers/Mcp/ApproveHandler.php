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

/** The current user approves or denies an app sign-in. Returns where to send the browser. */
#[Route(
    path: '/mcp/consent',
    methods: ['POST'],
    summary: 'Approve or deny an MCP sign-in',
    description: 'Approving creates a connection limited to the chosen scopes and lifetime.',
    tag: 'MCP',
    responses: [200 => ['description' => 'OK'], 'default' => ['description' => 'Other outcomes: redirects, OAuth and JSON-RPC errors']],
    hidden: true,
    skipActionHistory: true,
)]
class ApproveHandler extends BaseHandler
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $body = self::form($request);
        $connections = $this->connections();
        $data = $connections->unsign((string)($body['r'] ?? ''));
        $client = $data ? $connections->em()->getEntity('McpClient', $data['c']) : null;
        if (!$client || !$client->get('isActive')) {
            throw new BadRequest('This sign-in link has expired or is invalid. Start connecting from the app again.');
        }
        $base = array_filter(['state' => $data['s'], 'iss' => $data['iss']], fn ($v) => $v !== null);
        if (empty($body['approve'])) {
            return self::json(['redirect' => self::location($data['r'], ['error' => 'access_denied', 'error_description' => 'The user denied access.'] + $base)]);
        }

        $user = $this->getUser();
        $grantable = $connections->grantableScopes($user, $client);
        $scopes = Scopes::normalize(array_values(array_intersect((array)($body['scopes'] ?? []), $grantable)));
        $days = self::days($body['days'] ?? null, $connections->maxDays($user));

        $code = Connections::newToken('mcpc_');
        $connections->cleanup();
        $connections->create($user, $client, 'oauth', (string)$client->get('name'), $scopes, $days, [
            'codeHash' => Connections::hash($code),
            'codeData' => json_encode(['ch' => $data['ch'], 'r' => $data['r'], 'exp' => time() + Connections::CODE_TTL]),
        ]);

        return self::json(['redirect' => self::location($data['r'], ['code' => $code] + $base)]);
    }

    /** Validates a requested lifetime against the user's maximum; 0 means no expiry. */
    public static function days(mixed $value, int $max): int
    {
        if (!is_numeric($value) || (int)$value < 0) {
            throw new BadRequest('Choose how long the connection stays valid.');
        }
        $days = (int)$value;
        if ($max > 0 && ($days === 0 || $days > $max)) {
            throw new BadRequest("Connections can last at most $max days for you.");
        }

        return $days;
    }

    private static function location(string $uri, array $params): string
    {
        return $uri . (str_contains($uri, '?') ? '&' : '?') . http_build_query($params);
    }
}
