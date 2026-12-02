<?php

declare(strict_types=1);

namespace Mcp\Handlers\Mcp;

use Atro\Core\Routing\Route;

/**
 * Same document at {issuer}/.well-known/openid-configuration. Only /api/* reaches AtroPIM, so the
 * root-level RFC 8414 location is unavailable; MCP clients also try this one.
 */
#[Route(
    path: '/mcp/.well-known/openid-configuration',
    methods: ['GET'],
    summary: 'MCP authorization server metadata',
    description: 'Authorization server metadata at the issuer-relative location.',
    tag: 'MCP',
    auth: false,
    responses: [200 => ['description' => 'OK'], 'default' => ['description' => 'Other outcomes: redirects, OAuth and JSON-RPC errors']],
    hidden: true,
    skipActionHistory: true,
)]
class OpenIdConfigurationHandler extends AuthServerMetadataHandler
{
}
