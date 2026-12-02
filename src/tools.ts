import { z } from 'zod';
import type { McpServer } from '@modelcontextprotocol/sdk/server/mcp.js';
import type { CallToolResult, ToolAnnotations } from '@modelcontextprotocol/sdk/types.js';
import { AtroClient, AtroError, type EntityDefs, type ListResult } from './atropim.js';
import { classify, type EntityInfo, type Op, Policy } from './groups.js';
import { compact, listLink, page, recordLink } from './format.js';

export interface Context {
  client: AtroClient;
  publicUrl: string;
  policy: Policy;
}

type Rec = Record<string, unknown>;

interface Tool {
  name: string;
  /** Listed when the enabled groups offer this operation. */
  op: Op;
  title: string;
  description: string;
  input: z.ZodRawShape;
  annotations: ToolAnnotations;
  run: (ctx: Context, args: any) => Promise<unknown>;
}

function tool<S extends z.ZodRawShape>(
  def: Omit<Tool, 'input' | 'run'> & { input: S; run: (ctx: Context, args: z.infer<z.ZodObject<S>>) => Promise<unknown> },
): Tool {
  return def;
}

// ---- shared schemas --------------------------------------------------------

const entity = z
  .string()
  .regex(/^[A-Z][A-Za-z0-9]*$/, 'Entity names are PascalCase, e.g. Product')
  .describe('Entity type, e.g. Product, Category, Brand, File. Use list_entities to discover.');
const id = z.string().min(1).max(64).describe('Record ID');
const limit = z.number().int().min(1).max(100).default(20).describe('Page size (1-100)');
const offset = z.number().int().min(0).default(0).describe('Records to skip; use next_offset from the previous page');
const select = z.array(z.string()).optional().describe('Fields to return. Defaults to a compact set; see describe_entity.');
const sortBy = z.string().optional().describe('Field to sort by');
const asc = z.boolean().optional().describe('Ascending sort (default false when sortBy is set)');
const language = z.string().optional().describe('Locale for multilingual fields, e.g. de_DE');
const relation = z.string().describe('Relation name from describe_entity, e.g. categories');
const data = z.record(z.string(), z.unknown());
const where = z
  .array(z.record(z.string(), z.unknown()))
  .describe(
    'AtroCore filter conditions, ANDed. Each item: {type, attribute, value}. Types: equals, notEquals, like (use % wildcards), ' +
      'in, notIn, isNull, isNotNull, greaterThan, lessThan, between, linkedWith, isTrue, isFalse, or, and. ' +
      'Example: [{"type":"equals","attribute":"status","value":"ready"}]. Add "isAttribute":true to filter by attribute ID.',
  );

const READ: ToolAnnotations = { readOnlyHint: true, openWorldHint: false };
const WRITE: ToolAnnotations = { readOnlyHint: false, destructiveHint: false, openWorldHint: false };
const OVERWRITE: ToolAnnotations = { readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: false };

// ---- access ----------------------------------------------------------------

const TEXT_TYPES = new Set(['varchar', 'text', 'wysiwyg', 'email', 'url', 'markdown']);
const HIDDEN_TYPES = new Set(['jsonObject', 'jsonArray']);
// Record actions that need an interactive UI (dialogs, previews).
const UI_ACTIONS = new Set(['email', 'previewTemplate', 'suggestValue']);

interface Resolved {
  info: EntityInfo;
  defs: EntityDefs;
}

async function resolve(ctx: Context, name: string): Promise<Resolved> {
  const meta = await ctx.client.metadata();
  const scope = meta.scopes[name];
  const defs = meta.entityDefs[name];
  if (!scope?.entity || !defs) throw new AtroError('NOT_FOUND', `Unknown entity "${name}"`);
  return { info: { name, cls: classify(name, scope), hasAttributes: scope.hasAttribute === true }, defs };
}

function fieldType(defs: EntityDefs, key: string): string | undefined {
  const fields = defs.fields ?? {};
  const f = fields[key] ?? fields[key.replace(/(Id|Ids|Name|Names)$/, '')];
  return f ? String(f.type) : undefined;
}

/** Resolves an entity and checks the enabled tool groups allow `op` on it. */
async function guard(
  ctx: Context,
  op: Op,
  name: string,
  opts: { data?: Rec; target?: string } = {},
): Promise<Resolved> {
  const r = await resolve(ctx, name);
  const target = opts.target ? (await resolve(ctx, opts.target)).info : undefined;
  const fieldTypes = opts.data && Object.keys(opts.data).map((k) => fieldType(r.defs, k));
  const req = { op, entity: r.info, target, fieldTypes };
  if (!ctx.policy.allows(req)) {
    const groups = ctx.policy.groupsAllowing(req);
    const what = target ? `${op} ${name} -> ${target.name}` : `${op} on ${name}`;
    throw new AtroError(
      'TOOL_NOT_ALLOWED',
      `${what} is not enabled.${groups.length ? ` Tool groups that allow it: ${groups.join(', ')}.` : ''}`,
    );
  }
  return r;
}

async function relationTarget(ctx: Context, name: string, rel: string): Promise<string> {
  const target = (await resolve(ctx, name)).defs.links?.[rel]?.entity;
  if (typeof target !== 'string') throw new AtroError('NOT_FOUND', `${name} has no relation "${rel}"`);
  return target;
}

// ---- formatting ------------------------------------------------------------

function textFields(defs: EntityDefs): string[] {
  const fields = defs.fields ?? {};
  const wanted = defs.collection?.textFilterFields ?? ['name'];
  const usable = wanted.filter((f) => TEXT_TYPES.has(String(fields[f]?.type)));
  return usable.length ? usable : 'name' in fields ? ['name'] : [];
}

function defaultSelect(defs: EntityDefs): string[] {
  const fields = defs.fields ?? {};
  return [...new Set(['id', 'name', ...textFields(defs), 'modifiedAt'])].filter((f) => f === 'id' || f in fields);
}

function pick(rec: Rec, keys: string[]): Rec {
  const out: Rec = {};
  for (const k of keys) if (k in rec) out[k] = rec[k];
  return out;
}

/** Drops internal JSON blobs unless asked for; they duplicate typed fields. */
function visibleFields(defs: EntityDefs, rec: Rec): Rec {
  const fields = defs.fields ?? {};
  const out: Rec = {};
  for (const [k, v] of Object.entries(rec)) if (!HIDDEN_TYPES.has(String(fields[k]?.type))) out[k] = v;
  return out;
}

function withLink(ctx: Context, entityName: string, rec: Rec): Rec {
  const out = (compact(rec) ?? {}) as Rec;
  if (typeof rec.id === 'string') out.deepLink = recordLink(ctx.publicUrl, entityName, rec.id);
  return out;
}

function headers(lang?: string, extra: Record<string, string> = {}): Record<string, string> {
  return lang ? { language: lang, ...extra } : extra;
}

const path = (e: string, i?: string, suffix = '') => `/${e}${i === undefined ? '' : `/${encodeURIComponent(i)}`}${suffix}`;

interface RecordAction {
  action?: string;
  label?: string;
  type?: string;
  inBackground?: boolean;
  data?: { action_id?: string };
}

async function recordActions(ctx: Context, name: string, recordId: string): Promise<RecordAction[]> {
  const all = await ctx.client.get<RecordAction[]>('/dynamicActions', { entityName: name, id: recordId, type: 'record' });
  return all.filter((a) => a.action === 'dynamicAction' && a.data?.action_id && !UI_ACTIONS.has(String(a.type)));
}

// ---- tools -----------------------------------------------------------------

export const TOOLS: Tool[] = [
  // catalog-read
  tool({
    name: 'list_entities',
    op: 'read',
    title: 'List entities',
    description: 'List entity types the agent can read (Product, Category, Brand, File, ...).',
    input: {},
    annotations: READ,
    async run(ctx) {
      const { scopes } = await ctx.client.metadata();
      return Object.entries(scopes)
        .filter(([, s]) => s.entity && !s.disabled && s.type !== 'Relation' && (s.object || s.tab))
        .map(([name, s]) => ({ name, cls: classify(name, s), hasAttributes: s.hasAttribute === true, type: s.type }))
        .filter((e) => ctx.policy.allows({ op: 'read', entity: e }))
        .map(({ name, cls, hasAttributes, type }) => compact({ name, type, kind: cls, hasAttributes: hasAttributes || undefined }))
        .sort((a, b) => String((a as Rec).name).localeCompare(String((b as Rec).name)));
    },
  }),

  tool({
    name: 'describe_entity',
    op: 'read',
    title: 'Describe entity',
    description:
      'Return the fields of an entity (type, required, enum options, link target) and its relations. ' +
      'Call before filtering, creating or updating records of an unfamiliar entity.',
    input: { entity },
    annotations: READ,
    async run(ctx, { entity }) {
      const { defs } = await guard(ctx, 'read', entity);
      const links = defs.links ?? {};
      const fields: Rec = {};
      for (const [name, f] of Object.entries(defs.fields ?? {})) {
        const type = String(f.type);
        if (name.startsWith('_') || f.emHidden || f.openApiDisabled || HIDDEN_TYPES.has(type)) continue;
        if (f.notStorable && type !== 'linkMultiple') continue;
        fields[name] = compact({
          type,
          required: f.required || undefined,
          readOnly: f.readOnly || undefined,
          options: f.options,
          entity: links[name]?.entity,
          multilang: f.isMultilang || undefined,
          measure: f.measureId,
        });
      }
      const relations: Rec = {};
      for (const [name, l] of Object.entries(links)) {
        if (['hasMany', 'manyMany', 'hasChildren'].includes(String(l.type)) && l.entity) relations[name] = l.entity;
      }
      return { entity, textSearchFields: textFields(defs), fields, relations };
    },
  }),

  tool({
    name: 'search_records',
    op: 'read',
    title: 'Search records',
    description:
      'Search records of one entity by keyword and/or filters. Returns a page of compact records with deepLinks. ' +
      'Use get_record for full details.',
    input: {
      entity,
      query: z.string().optional().describe('Keywords matched (contains) against the entity text-search fields'),
      where: where.optional(),
      select,
      sortBy,
      asc,
      limit,
      offset,
      language,
    },
    annotations: READ,
    async run(ctx, a) {
      const { defs } = await guard(ctx, 'read', a.entity);
      const conditions: Rec[] = [...(a.where ?? [])];
      if (a.query) {
        const fields = textFields(defs);
        if (!fields.length) throw new AtroError('INVALID_REQUEST', `${a.entity} has no text-search fields; use where`);
        conditions.push({ type: 'or', value: fields.map((f) => ({ type: 'like', attribute: f, value: `%${a.query}%` })) });
      }
      const fields = a.select?.length ? [...new Set(['id', ...a.select])] : defaultSelect(defs);
      const res = await ctx.client.get<ListResult>(
        path(a.entity),
        {
          select: fields.join(','),
          where: conditions.length ? conditions : undefined,
          offset: a.offset,
          maxSize: a.limit,
          sortBy: a.sortBy,
          asc: a.sortBy ? Boolean(a.asc) : undefined,
        },
        headers(a.language),
      );
      return {
        ...page(res.total, res.list.length, a.offset),
        listLink: listLink(ctx.publicUrl, a.entity),
        items: res.list.map((r) => withLink(ctx, a.entity, pick(r, fields))),
      };
    },
  }),

  tool({
    name: 'global_search',
    op: 'read',
    title: 'Global search',
    description: 'Search across all entities with global search enabled. Returns up to 20 {entity, id, name} matches.',
    input: { query: z.string().min(2).describe('Search text (min 2 characters)') },
    annotations: READ,
    async run(ctx, { query }) {
      const [res, { scopes }] = await Promise.all([
        ctx.client.get<{ list: Rec[] }>('/globalSearch', { q: query }),
        ctx.client.metadata(),
      ]);
      return res.list
        .filter(({ _scope }) => {
          const name = String(_scope);
          const scope = scopes[name] ?? {};
          return ctx.policy.allows({ op: 'read', entity: { name, cls: classify(name, scope), hasAttributes: false } });
        })
        .map(({ _scope, ...r }) => ({ entity: _scope, ...withLink(ctx, String(_scope), r) }));
    },
  }),

  tool({
    name: 'get_record',
    op: 'read',
    title: 'Get record',
    description: 'Get one record with all fields. Set withAttributes to include attribute values as flat fields.',
    input: {
      entity,
      id,
      select,
      withAttributes: z.boolean().default(false).describe('Inline attribute values (entities with attributes only)'),
      language,
    },
    annotations: READ,
    async run(ctx, a) {
      const { defs } = await guard(ctx, 'read', a.entity);
      const extra: Record<string, string> = a.withAttributes ? { 'Flatten-Attributes': 'true' } : {};
      const rec = await ctx.client.get<Rec>(path(a.entity, a.id), undefined, headers(a.language, extra));
      return withLink(ctx, a.entity, a.select?.length ? pick(rec, ['id', ...a.select]) : visibleFields(defs, rec));
    },
  }),

  tool({
    name: 'list_related_records',
    op: 'read',
    title: 'List related records',
    description: "List records linked to a record through a relation, e.g. a Product's categories or files.",
    input: { entity, id, relation, where: where.optional(), select, sortBy, asc, limit, offset },
    annotations: READ,
    async run(ctx, a) {
      await guard(ctx, 'read', a.entity);
      const target = await relationTarget(ctx, a.entity, a.relation);
      const { defs } = await guard(ctx, 'read', target);
      const fields = a.select?.length ? [...new Set(['id', ...a.select])] : defaultSelect(defs);
      const res = await ctx.client.get<ListResult>('/entityRelation', {
        entityName: a.entity,
        id: a.id,
        link: a.relation,
        where: a.where,
        offset: a.offset,
        maxSize: a.limit,
        sortBy: a.sortBy,
        asc: a.sortBy ? Boolean(a.asc) : undefined,
      });
      return {
        entity: target,
        ...page(res.total, res.list.length, a.offset),
        items: res.list.map((r) => withLink(ctx, target, pick(r, fields))),
      };
    },
  }),

  tool({
    name: 'get_attribute_values',
    op: 'read',
    title: 'Get attribute values',
    description: 'Get the attribute values of a record (Product and other entities with attributes), with attribute names.',
    input: { entity, id, language },
    annotations: READ,
    async run(ctx, a) {
      await guard(ctx, 'read', a.entity);
      const values = await ctx.client.get<Rec[]>(path(a.entity, a.id, '/attributeValues'), undefined, headers(a.language));
      const ids = [...new Set(values.map((v) => String(v.attributeId)))];
      const names = new Map<string, Rec>();
      if (ids.length) {
        const attrs = await ctx.client.get<ListResult>('/Attribute', {
          select: 'id,name,code',
          where: [{ type: 'in', attribute: 'id', value: ids }],
          maxSize: ids.length,
        });
        for (const r of attrs.list) names.set(String(r.id), { name: r.name, code: r.code });
      }
      return values.map(({ required, readOnly, protected: locked, visible, ...v }) =>
        compact({
          ...names.get(String(v.attributeId)),
          ...v,
          // Only report flags that deviate from the default.
          required: required || undefined,
          readOnly: readOnly || undefined,
          protected: locked || undefined,
          hidden: visible === false || undefined,
        }),
      );
    },
  }),

  // product-enrichment, catalog-management, assets, admin
  tool({
    name: 'update_record',
    op: 'update',
    title: 'Update record',
    description:
      'Update fields of a record; only the given fields change. Multilingual values use suffixed fields, e.g. nameDeDe. ' +
      'Use set_attribute_values for attributes.',
    input: { entity, id, data: data.describe('Fields to change') },
    annotations: OVERWRITE,
    async run(ctx, a) {
      await guard(ctx, 'update', a.entity, { data: a.data });
      const rec = await ctx.client.request<Rec | undefined>('PATCH', path(a.entity, a.id), { body: a.data });
      return rec ? withLink(ctx, a.entity, rec) : { id: a.id, notModified: true, deepLink: recordLink(ctx.publicUrl, a.entity, a.id) };
    },
  }),

  tool({
    name: 'set_attribute_values',
    op: 'attributes',
    title: 'Set attribute values',
    description:
      'Create or update attribute values of a record. Unlisted attributes are untouched. ' +
      'Each item needs attributeId plus value (or valueId/valueIds for list attributes, valueUnitId for measures).',
    input: { entity, id, values: z.array(z.object({ attributeId: z.string() }).passthrough()).min(1) },
    annotations: OVERWRITE,
    async run(ctx, a) {
      await guard(ctx, 'attributes', a.entity);
      await ctx.client.request('POST', path(a.entity, a.id, '/upsertAttributeValues'), { body: a.values });
      return { updated: a.values.length, deepLink: recordLink(ctx.publicUrl, a.entity, a.id) };
    },
  }),

  tool({
    name: 'list_record_actions',
    op: 'action',
    title: 'List record actions',
    description:
      'List the actions available on a record in its current state, such as workflow transitions configured in AtroPIM. ' +
      'Run one with run_record_action.',
    input: { entity, id },
    annotations: READ,
    async run(ctx, a) {
      await guard(ctx, 'action', a.entity);
      return (await recordActions(ctx, a.entity, a.id)).map((x) => ({ actionId: x.data!.action_id, label: x.label, type: x.type }));
    },
  }),

  tool({
    name: 'run_record_action',
    op: 'action',
    title: 'Run record action',
    description:
      'Run an action from list_record_actions on a record. AtroPIM validates it; on failure the message names what is missing.',
    input: { entity, id, actionId: z.string().describe('actionId from list_record_actions') },
    annotations: { readOnlyHint: false, destructiveHint: true, idempotentHint: false, openWorldHint: false },
    async run(ctx, a) {
      await guard(ctx, 'action', a.entity);
      // Re-read so only actions valid for the record's current state can run.
      const action = (await recordActions(ctx, a.entity, a.id)).find((x) => x.data?.action_id === a.actionId);
      if (!action) throw new AtroError('NOT_FOUND', `Action ${a.actionId} is not available on this record now`);
      const suffix = `${action.type}${action.inBackground ? 'Async' : ''}`;
      const res = await ctx.client.request<Rec>('POST', `/Action/${encodeURIComponent(a.actionId)}/${suffix}`, {
        body: { entityId: a.id },
      });
      if (res && res.success === false) throw new AtroError('INVALID_REQUEST', String(res.message ?? 'Action failed'));
      return compact({ action: action.label, ...res, deepLink: recordLink(ctx.publicUrl, a.entity, a.id) });
    },
  }),

  // catalog-management, admin
  tool({
    name: 'create_record',
    op: 'create',
    title: 'Create record',
    description:
      'Create a record. data holds field values; links take <link>Id / <link>Ids, or an object such as {"brand":{"name":"Acme"}} ' +
      'to find-or-create the linked record.',
    input: { entity, data: data.describe('Field values') },
    annotations: WRITE,
    async run(ctx, a) {
      await guard(ctx, 'create', a.entity);
      return withLink(ctx, a.entity, await ctx.client.request<Rec>('POST', path(a.entity), { body: a.data }));
    },
  }),

  tool({
    name: 'link_records',
    op: 'link',
    title: 'Link records',
    description: 'Link records to a record through a relation, e.g. add categories or files to a Product.',
    input: { entity, id, relation, ids: z.array(z.string()).min(1).max(100) },
    annotations: { ...WRITE, idempotentHint: true },
    async run(ctx, a) {
      await guard(ctx, 'link', a.entity, { target: await relationTarget(ctx, a.entity, a.relation) });
      await ctx.client.request('POST', '/entityRelation', { body: { entityName: a.entity, id: a.id, link: a.relation, ids: a.ids } });
      return { linked: a.ids.length };
    },
  }),

  tool({
    name: 'unlink_records',
    op: 'link',
    title: 'Unlink records',
    description: 'Remove links between a record and related records. The related records are not deleted.',
    input: { entity, id, relation, ids: z.array(z.string()).min(1).max(100) },
    annotations: OVERWRITE,
    async run(ctx, a) {
      await guard(ctx, 'link', a.entity, { target: await relationTarget(ctx, a.entity, a.relation) });
      await ctx.client.request('DELETE', '/entityRelation', {
        query: { entityName: a.entity, id: a.id, link: a.relation, ids: a.ids.join(',') },
      });
      return { unlinked: a.ids.length };
    },
  }),

  // assets
  tool({
    name: 'upload_file_from_url',
    op: 'upload',
    title: 'Upload file from URL',
    description: 'Create a File by letting AtroPIM download it from a URL. Attach it to records with link_records.',
    input: {
      url: z.string().url(),
      name: z.string().min(1).describe('File name including extension'),
      folderId: z.string().optional(),
    },
    annotations: { ...WRITE, openWorldHint: true },
    async run(ctx, a) {
      await guard(ctx, 'upload', 'File');
      return withLink(ctx, 'File', await ctx.client.request<Rec>('POST', '/File', { body: a }));
    },
  }),

  tool({
    name: 'share_file',
    op: 'share',
    title: 'Share file',
    description: 'Create a public URL for a File. Anyone with the URL can download it.',
    input: { id },
    annotations: WRITE,
    async run(ctx, { id }) {
      await guard(ctx, 'share', 'File');
      return ctx.client.request('POST', path('File', id, '/createSharedUrl'));
    },
  }),

  // bulk-data
  tool({
    name: 'upsert_records',
    op: 'bulk',
    title: 'Upsert records',
    description:
      'Create or update many records. Existing records are matched by id, then unique fields. Up to 100 items run ' +
      'immediately and return a status each (Created, Updated, NotModified, Failed); set background for up to 5000 ' +
      'and track the returned jobId with get_job.',
    input: {
      items: z.array(z.object({ entity, payload: data })).min(1).max(5000),
      background: z.boolean().default(false),
    },
    annotations: OVERWRITE,
    async run(ctx, { items, background }) {
      if (!background && items.length > 100) throw new AtroError('INVALID_REQUEST', 'Use background for more than 100 items');
      for (const name of new Set(items.map((i) => i.entity))) await guard(ctx, 'bulk', name);
      if (background) return ctx.client.request('POST', '/upsertAsync', { body: items });
      const res = await ctx.client.request<Rec[]>('POST', '/upsert', { body: items });
      return res.map((r, i) => {
        // Older AtroCore versions nest the record under `entity`; newer ones return `id` directly.
        const recId = r.id ?? (r.entity as Rec | undefined)?.id;
        const name = items[i]!.entity;
        return compact({ status: r.status, message: r.message, id: recId, deepLink: recId ? recordLink(ctx.publicUrl, name, String(recId)) : undefined });
      });
    },
  }),

  tool({
    name: 'mass_update_records',
    op: 'bulk',
    title: 'Mass update records',
    description:
      'Set the same field values on many records, selected by ids (runs now) or by a where filter (runs in the background; ' +
      'track the jobId with get_job). Check the filter with search_records first.',
    input: {
      entity,
      values: data.describe('Field values to apply'),
      ids: z.array(z.string()).min(1).max(500).optional(),
      where: where.min(1).optional(),
    },
    annotations: OVERWRITE,
    async run(ctx, a) {
      if (!a.ids === !a.where) throw new AtroError('INVALID_REQUEST', 'Pass exactly one of ids or where');
      await guard(ctx, 'bulk', a.entity);
      return a.ids
        ? ctx.client.request('PATCH', '/entityMassUpdate', { body: { entityName: a.entity, ids: a.ids, values: a.values } })
        : ctx.client.request('PATCH', '/entityMassUpdateAsync', { body: { entityName: a.entity, where: a.where, values: a.values } });
    },
  }),

  tool({
    name: 'get_job',
    op: 'job',
    title: 'Get job',
    description: 'Get the status of a background job started by upsert_records or mass_update_records.',
    input: { id },
    annotations: READ,
    async run(ctx, { id }) {
      await guard(ctx, 'job', 'Job');
      const job = await ctx.client.get<Rec>(path('Job', id));
      return compact(pick(job, ['id', 'name', 'status', 'message', 'createdAt', 'startedAt', 'endedAt']));
    },
  }),

  // admin
  tool({
    name: 'delete_record',
    op: 'delete',
    title: 'Delete record',
    description: 'Delete a record. It moves to the AtroPIM recycle bin and can be restored there.',
    input: { entity, id },
    annotations: { readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: false },
    async run(ctx, a) {
      await guard(ctx, 'delete', a.entity);
      await ctx.client.request('DELETE', path(a.entity, a.id));
      return { deleted: true, entity: a.entity, id: a.id };
    },
  }),
];

function toResult(value: unknown): CallToolResult {
  return { content: [{ type: 'text', text: JSON.stringify(value ?? null) }] };
}

export function toErrorResult(e: unknown): CallToolResult {
  const text = e instanceof AtroError ? `${e.code}: ${e.message}` : `ERROR: ${(e as Error).message}`;
  return { isError: true, content: [{ type: 'text', text }] };
}

export function registerTools(server: McpServer, ctx: Context): void {
  for (const t of TOOLS) {
    if (!ctx.policy.offers(t.op)) continue;
    server.registerTool(
      t.name,
      { title: t.title, description: t.description, inputSchema: t.input, annotations: { title: t.title, ...t.annotations } },
      async (args: unknown) => {
        try {
          return toResult(await t.run(ctx, args));
        } catch (e) {
          return toErrorResult(e);
        }
      },
    );
  }
}
