<?php

declare(strict_types=1);

namespace Mcp\Handlers\Mcp;

use Atro\Core\Routing\Route;
use Mcp\Core\BaseHandler;
use Mcp\Core\Connections;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** OAuth token endpoint: exchanges a code (with PKCE) or rotates a refresh token. */
#[Route(
    path: '/mcp/token',
    methods: ['POST'],
    summary: 'MCP OAuth token endpoint',
    description: 'authorization_code and refresh_token grants.',
    tag: 'MCP',
    auth: false,
    responses: [200 => ['description' => 'OK'], 'default' => ['description' => 'Other outcomes: redirects, OAuth and JSON-RPC errors']],
    hidden: true,
    skipActionHistory: true,
)]
class TokenHandler extends BaseHandler
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $form = self::form($request);
        $connections = $this->connections();
        $client = $connections->authenticateClient($request, $form);
        if (!$client) {
            $headers = stripos($request->getHeaderLine('Authorization'), 'basic ') === 0 ? ['WWW-Authenticate' => 'Basic realm="mcp"'] : [];

            return self::oauthError('invalid_client', 'Unknown client or wrong client secret.', 401, $headers);
        }

        switch ($form['grant_type'] ?? '') {
            case 'authorization_code':
                $connection = $connections->findBy('codeHash', (string)($form['code'] ?? ''), $client);
                $data = $connection ? json_decode((string)$connection->get('codeData'), true) : null;
                if (!$data || ($data['exp'] ?? 0) < time()) {
                    return self::oauthError('invalid_grant', 'The authorization code is invalid or expired.');
                }
                if (($form['redirect_uri'] ?? $data['r']) !== $data['r']) {
                    return self::oauthError('invalid_grant', 'redirect_uri does not match the authorization request.');
                }
                $verifier = (string)($form['code_verifier'] ?? '');
                $expected = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
                if ($verifier === '' || !hash_equals($data['ch'], $expected)) {
                    return self::oauthError('invalid_grant', 'PKCE verification failed.');
                }

                return self::json($connections->issueTokens($connection));

            case 'refresh_token':
                $connection = $connections->findBy('refreshHash', (string)($form['refresh_token'] ?? ''), $client);
                if (!$connection || !$connections->authenticateSession($connection)) {
                    return self::oauthError('invalid_grant', 'The refresh token is invalid, expired or revoked. Sign in again.');
                }

                return self::json($connections->issueTokens($connection));

            default:
                return self::oauthError('unsupported_grant_type', 'Use authorization_code or refresh_token.');
        }
    }
}
