<?php

declare(strict_types=1);

namespace Mcp\Core;

use GuzzleHttp\Psr7\ServerRequest;
use Laminas\Stratigility\MiddlewarePipe;
use Psr\Container\ContainerInterface;

/**
 * Calls the AtroPIM REST API in-process, through the same middleware pipeline as an HTTP request, as the
 * connection's AtroPIM session. ACL, validation, hooks and action history apply exactly as for any API call.
 */
class Api
{
    public function __construct(
        private readonly ContainerInterface $container,
        private readonly string $authorization,
    ) {
    }

    public function get(string $path, array $query = [], array $headers = []): mixed
    {
        return $this->request('GET', $path, $query, null, $headers);
    }

    public function request(string $method, string $path, array $query = [], mixed $body = null, array $headers = []): mixed
    {
        $query = array_filter($query, fn ($v) => $v !== null);
        $qs = http_build_query(self::stringify($query));
        $headers = ['Accept' => 'application/json', 'Authorization-Token' => $this->authorization] + $headers;
        $content = null;
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $content = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $request = (new ServerRequest($method, 'http://localhost/api' . $path . ($qs !== '' ? '?' . $qs : ''), $headers, $content, '1.1', $_SERVER))
            ->withQueryParams(self::parse($qs));
        if ($body !== null) {
            $request = $request->withParsedBody(json_decode($content));
        }

        try {
            $response = $this->container->get(MiddlewarePipe::class)->handle($request);
        } catch (\Throwable $e) {
            $status = (int)$e->getCode();
            throw McpError::fromStatus($status >= 400 && $status < 600 ? $status : 500, "$method $path: " . $e->getMessage());
        }

        $status = $response->getStatusCode();
        if ($status === 304) {
            // AtroCore: PATCH without changes.
            return null;
        }
        $text = (string)$response->getBody();
        if ($status >= 400) {
            $reason = $response->getHeaderLine('X-Status-Reason') ?: mb_substr(strip_tags($text), 0, 500) ?: $response->getReasonPhrase();
            throw McpError::fromStatus($status, "$method $path: $reason");
        }
        if ($text === '') {
            return null;
        }
        $data = json_decode($text, true);
        if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
            throw new McpError(McpError::UNAVAILABLE, "$method $path: non-JSON response", $status);
        }

        return $data;
    }

    /** Booleans as true/false, the way the AtroCore client sends them. */
    private static function stringify(array $query): array
    {
        array_walk_recursive($query, function (&$v) {
            if (is_bool($v)) {
                $v = $v ? 'true' : 'false';
            }
        });

        return $query;
    }

    private static function parse(string $qs): array
    {
        parse_str($qs, $out);

        return $out;
    }
}
