<?php

declare(strict_types=1);

namespace Mcp\Handlers\Mcp;

use Atro\Core\Routing\Route;
use GuzzleHttp\Psr7\Response;
use Mcp\Core\BaseHandler;
use Mcp\Core\Scopes;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * OAuth authorization endpoint. Checks the request, then sends the browser to the consent page inside
 * AtroPIM, where the person signs in the usual way and approves the app.
 */
#[Route(
    path: '/mcp/authorize',
    methods: ['GET'],
    summary: 'MCP OAuth authorization endpoint',
    description: 'Starts an OAuth 2.1 authorization code flow with PKCE.',
    tag: 'MCP',
    auth: false,
    responses: [200 => ['description' => 'OK'], 'default' => ['description' => 'Other outcomes: redirects, OAuth and JSON-RPC errors']],
    hidden: true,
    skipActionHistory: true,
)]
class AuthorizeHandler extends BaseHandler
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $q = $request->getQueryParams();
        $connections = $this->connections();
        $client = $connections->findClient((string)($q['client_id'] ?? ''));
        if (!$client) {
            return self::page(400, 'This app is not registered with AtroPIM, or has been disabled. Ask your administrator to add it under Administration → MCP Clients.');
        }
        $redirect = (string)($q['redirect_uri'] ?? '');
        if (!$connections->redirectAllowed($client, $redirect)) {
            return self::page(400, 'The app sent a redirect address that is not registered for it.');
        }
        $state = isset($q['state']) ? (string)$q['state'] : null;
        $fail = fn (string $error, string $description) => self::redirect($redirect, array_filter([
            'error' => $error, 'error_description' => $description, 'state' => $state, 'iss' => $connections->issuer($request),
        ], fn ($v) => $v !== null));

        if (($q['response_type'] ?? '') !== 'code') {
            return $fail('unsupported_response_type', 'Only response_type=code is supported.');
        }
        $challenge = (string)($q['code_challenge'] ?? '');
        if (($q['code_challenge_method'] ?? '') !== 'S256' || !preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $challenge)) {
            return $fail('invalid_request', 'PKCE with code_challenge_method=S256 is required.');
        }
        $requested = Scopes::parse($q['scope'] ?? null);
        $unknown = array_diff($requested, Scopes::ALL);
        if ($unknown) {
            return $fail('invalid_scope', 'Unknown scope: ' . implode(' ', $unknown));
        }
        $resource = isset($q['resource']) ? rtrim((string)$q['resource'], '/') : null;
        if ($resource !== null && $resource !== $connections->issuer($request)) {
            return $fail('invalid_target', 'This server is ' . $connections->issuer($request));
        }

        $blob = $connections->sign([
            'c'  => $client->id,
            'r'  => $redirect,
            's'  => $state,
            'ch' => $challenge,
            'sc' => Scopes::normalize($requested),
            'iss' => $connections->issuer($request),
        ]);

        return new Response(302, ['Location' => $connections->baseUrl($request) . '/#Mcp/consent/r=' . $blob, 'Cache-Control' => 'no-store']);
    }

    public static function redirect(string $uri, array $params): ResponseInterface
    {
        $sep = str_contains($uri, '?') ? '&' : '?';

        return new Response(302, ['Location' => $uri . $sep . http_build_query($params), 'Cache-Control' => 'no-store']);
    }

    private static function page(int $status, string $message): ResponseInterface
    {
        $html = '<!doctype html><meta charset="utf-8"><title>Cannot connect</title>'
            . '<body style="font-family:sans-serif;max-width:40em;margin:4em auto"><h1>Cannot connect this app</h1><p>'
            . htmlspecialchars($message) . '</p></body>';

        return new Response($status, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store'], $html);
    }
}
