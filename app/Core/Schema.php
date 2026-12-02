<?php

declare(strict_types=1);

namespace Mcp\Core;

/** Validates tool arguments against the subset of JSON Schema used in tools.json. */
class Schema
{
    /** @return array<string, mixed> arguments keyed by parameter name, defaults applied */
    public static function apply(array $schema, array $args): array
    {
        $props = $schema['properties'] ?? [];
        foreach (array_keys($args) as $key) {
            if (!isset($props[$key])) {
                throw new McpError(McpError::INVALID_REQUEST, "Unknown argument \"$key\"");
            }
        }
        foreach ($schema['required'] ?? [] as $key) {
            if (!array_key_exists($key, $args) || $args[$key] === null) {
                throw new McpError(McpError::INVALID_REQUEST, "Missing argument \"$key\"");
            }
        }
        $out = [];
        foreach ($props as $key => $prop) {
            if (!array_key_exists($key, $args) || $args[$key] === null) {
                continue;
            }
            $out[$key] = self::check($prop, $args[$key], $key);
        }

        return $out;
    }

    private static function check(array $s, mixed $v, string $path): mixed
    {
        $fail = fn (string $why) => new McpError(McpError::INVALID_REQUEST, "Argument \"$path\" $why");
        switch ($s['type'] ?? null) {
            case 'string':
                if (!is_string($v)) {
                    throw $fail('must be a string');
                }
                $len = mb_strlen($v);
                if (isset($s['minLength']) && $len < $s['minLength']) {
                    throw $fail("must be at least {$s['minLength']} characters");
                }
                if (isset($s['maxLength']) && $len > $s['maxLength']) {
                    throw $fail("must be at most {$s['maxLength']} characters");
                }
                if (isset($s['pattern']) && !preg_match('/' . str_replace('/', '\/', $s['pattern']) . '/u', $v)) {
                    throw $fail("must match {$s['pattern']}");
                }
                break;
            case 'integer':
                if (is_float($v) && floor($v) === $v) {
                    $v = (int)$v;
                }
                if (!is_int($v)) {
                    throw $fail('must be an integer');
                }
                if (isset($s['minimum']) && $v < $s['minimum']) {
                    throw $fail("must be at least {$s['minimum']}");
                }
                if (isset($s['maximum']) && $v > $s['maximum']) {
                    throw $fail("must be at most {$s['maximum']}");
                }
                break;
            case 'boolean':
                if (!is_bool($v)) {
                    throw $fail('must be true or false');
                }
                break;
            case 'object':
                if (!is_array($v) || ($v !== [] && array_is_list($v))) {
                    throw $fail('must be an object');
                }
                break;
            case 'array':
                if (!is_array($v) || !array_is_list($v)) {
                    throw $fail('must be an array');
                }
                if (isset($s['minItems']) && count($v) < $s['minItems']) {
                    throw $fail("needs at least {$s['minItems']} items");
                }
                if (isset($s['maxItems']) && count($v) > $s['maxItems']) {
                    throw $fail("takes at most {$s['maxItems']} items");
                }
                if (isset($s['items'])) {
                    foreach ($v as $i => $item) {
                        $v[$i] = self::check($s['items'], $item, "$path[$i]");
                    }
                }
                break;
        }

        return $v;
    }
}
