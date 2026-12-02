<?php

declare(strict_types=1);

namespace Mcp\Services;

use Atro\Core\Exceptions\Forbidden;
use Atro\Core\Templates\Services\Base;

class McpConnection extends Base
{
    protected $internalAttributeList = ['authTokenId', 'accessHash', 'accessExpiresAt', 'refreshHash', 'codeHash', 'codeData'];

    /** Connections come from app sign-ins and personal tokens only (see Mcp\Core\Connections). */
    public function createEntity(\stdClass $attachment): string
    {
        throw new Forbidden('MCP connections are created by signing in from an app or by creating a personal token.');
    }
}
