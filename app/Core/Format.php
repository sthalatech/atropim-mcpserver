<?php

declare(strict_types=1);

namespace Mcp\Core;

/** Shaping AtroPIM responses for an LLM's context window. */
class Format
{
    /** Drop nulls, empty strings and collections, `deleted: false` and unit-conversion tables. */
    public static function compact(mixed $value): mixed
    {
        if (is_array($value)) {
            $list = array_is_list($value);
            $out = [];
            foreach ($value as $k => $v) {
                // Unit tables AtroCore inlines into every measured field are derivable from the base value.
                if (!$list && (preg_match('/(AllUnits|UnitData)$/', (string)$k) || ($k === 'deleted' && $v === false))) {
                    continue;
                }
                $c = self::compact($v);
                if ($c !== null) {
                    $out[$k] = $c;
                }
            }
            if (!$out) {
                return null;
            }

            return $list ? array_values($out) : $out;
        }

        return $value === '' ? null : $value;
    }

    public static function page(int $total, int $count, int $offset): array
    {
        $hasMore = $offset + $count < $total;
        $out = ['total_count' => $total, 'count' => $count, 'offset' => $offset, 'has_more' => $hasMore];
        if ($hasMore) {
            $out['next_offset'] = $offset + $count;
        }

        return $out;
    }
}
