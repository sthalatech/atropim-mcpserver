<?php

declare(strict_types=1);

namespace Mcp;

use Atro\Core\ModuleManager\AbstractModule;

class Module extends AbstractModule
{
    /** Endpoints MCP clients call from browsers (e.g. MCP Inspector). Consent and connection management stay same-origin. */
    private const CORS_PATHS = '#^api/mcp(/\.well-known/[a-z-]+|/token|/revoke|/register)?/?$#';

    public static function getLoadOrder(): int
    {
        return 9300;
    }

    /**
     * Core answers every OPTIONS request with a bare 200 before any handler runs, so CORS headers are set here,
     * during module loading. These endpoints authenticate with bearer tokens or client credentials, never cookies,
     * so any origin may call them.
     */
    public function onLoad()
    {
        $query = (string)($_GET['atroq'] ?? $_GET['treoq'] ?? '');
        if (PHP_SAPI === 'cli' || headers_sent() || !preg_match(self::CORS_PATHS, $query)) {
            return;
        }
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Authorization, Content-Type, Accept, Mcp-Protocol-Version, Mcp-Session-Id, Last-Event-ID');
        header('Access-Control-Expose-Headers: WWW-Authenticate, Mcp-Session-Id');
        header('Access-Control-Max-Age: 86400');
    }
}
