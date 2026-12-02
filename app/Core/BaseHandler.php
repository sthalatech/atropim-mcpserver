<?php

declare(strict_types=1);

namespace Mcp\Core;

use Atro\Handlers\AbstractHandler;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

abstract class BaseHandler extends AbstractHandler
{
    protected function connections(): Connections
    {
        return new Connections($this->container);
    }

    protected static function json(mixed $data, int $status = 200, array $headers = []): ResponseInterface
    {
        $body = $data === null ? '' : json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        return new Response($status, $headers + [
            'Content-Type'  => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
            'Pragma'        => 'no-cache',
        ], $body);
    }

    /** RFC 6749 error response. */
    protected static function oauthError(string $error, string $description, int $status = 400, array $headers = []): ResponseInterface
    {
        return self::json(['error' => $error, 'error_description' => $description], $status, $headers);
    }

    /** Form-encoded (OAuth endpoints) or JSON body as an array. */
    protected static function form(ServerRequestInterface $request): array
    {
        $body = (string)$request->getBody();
        if (str_contains(strtolower($request->getHeaderLine('Content-Type')), 'json')) {
            $data = json_decode($body, true);

            return is_array($data) ? $data : [];
        }
        parse_str($body, $data);

        return $data;
    }
}
