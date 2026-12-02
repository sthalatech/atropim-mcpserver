<?php

declare(strict_types=1);

namespace Mcp\Services;

use Atro\Core\Templates\Services\Base;

class McpClient extends Base
{
    protected $internalAttributeList = ['secretHash'];
}
