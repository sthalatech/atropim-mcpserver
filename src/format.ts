// Unit-conversion tables AtroCore inlines into every measured field.
// They are derivable from the base value and only cost context window.
const NOISE = /(AllUnits|UnitData)$/;

/** Drops nulls, empty strings and collections, `deleted: false` and unit tables. */
export function compact(value: unknown): unknown {
  if (Array.isArray(value)) {
    const items = value.map(compact).filter((v) => v !== undefined);
    return items.length ? items : undefined;
  }
  if (value && typeof value === 'object') {
    const out: Record<string, unknown> = {};
    for (const [k, v] of Object.entries(value)) {
      if (NOISE.test(k) || (k === 'deleted' && v === false)) continue;
      const c = compact(v);
      if (c === undefined) continue;
      out[k] = c;
    }
    return Object.keys(out).length ? out : undefined;
  }
  if (value === null || value === '') return undefined;
  return value;
}

export function recordLink(publicUrl: string, entity: string, id: string): string {
  return `${publicUrl}/#${entity}/view/${encodeURIComponent(id)}`;
}

export function listLink(publicUrl: string, entity: string): string {
  return `${publicUrl}/#${entity}`;
}

export interface Page {
  total_count: number;
  count: number;
  offset: number;
  has_more: boolean;
  next_offset?: number;
}

export function page(total: number, count: number, offset: number): Page {
  const hasMore = offset + count < total;
  return { total_count: total, count, offset, has_more: hasMore, ...(hasMore && { next_offset: offset + count }) };
}
