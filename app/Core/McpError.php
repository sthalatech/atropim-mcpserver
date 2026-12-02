<?php

declare(strict_types=1);

namespace Mcp\Core;

/** A tool failure reported to the agent as "CODE: message". */
class McpError extends \RuntimeException
{
    public const AUTH_FAILED = 'AUTH_FAILED';
    public const FORBIDDEN = 'FORBIDDEN';
    public const NOT_FOUND = 'NOT_FOUND';
    public const INVALID_REQUEST = 'INVALID_REQUEST';
    public const UNAVAILABLE = 'UNAVAILABLE';
    public const TOOL_NOT_ALLOWED = 'TOOL_NOT_ALLOWED';

    public function __construct(public readonly string $errorCode, string $message, public readonly ?int $status = null)
    {
        parent::__construct($message);
    }

    public function __toString(): string
    {
        return $this->errorCode . ': ' . $this->getMessage();
    }

    public static function fromStatus(int $status, string $message): self
    {
        $code = match (true) {
            $status === 401 => self::AUTH_FAILED,
            $status === 403 => self::FORBIDDEN,
            $status === 404 => self::NOT_FOUND,
            $status >= 500  => self::UNAVAILABLE,
            default         => self::INVALID_REQUEST,
        };

        return new self($code, $message, $status);
    }
}
