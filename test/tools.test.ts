import assert from 'node:assert/strict';
import { test } from 'node:test';
import { Client } from '@modelcontextprotocol/sdk/client/index.js';
import { McpServer } from '@modelcontextprotocol/sdk/server/mcp.js';
import { InMemoryTransport } from '@modelcontextprotocol/sdk/inMemory.js';
import { AtroClient } from '../src/atropim.js';
import { parseToolsets } from '../src/config.js';
import { registerTools } from '../src/tools.js';

const metadata = {
  scopes: { Product: { entity: true, object: true, hasAttribute: true }, Category: { entity: true, object: true } },
  entityDefs: {
    Product: {
      fields: {
        id: { type: 'varchar' },
        name: { type: 'varchar', required: true },
        sku: { type: 'varchar' },
        status: { type: 'enum', options: ['draft', 'ready'] },
        data: { type: 'jsonObject' },
        categories: { type: 'linkMultiple', notStorable: true },
      },
      links: { categories: { type: 'manyMany', entity: 'Category' } },
      collection: { textFilterFields: ['name', 'sku', 'type'] },
    },
    Category: { fields: { id: { type: 'varchar' }, name: { type: 'varchar' } } },
  },
};

let n = 0;
async function connect(routes: Record<string, unknown>, toolsets = 'read') {
  const requests: URL[] = [];
  const fetch = (async (url: string) => {
    const u = new URL(url);
    requests.push(u);
    const body = u.pathname === '/api/metadata' ? metadata : routes[`${u.pathname}`];
    return body === undefined ? new Response('', { status: 404 }) : Response.json(body);
  }) as typeof globalThis.fetch;

  const server = new McpServer({ name: 'test', version: '0' });
  // Unique URL per test: metadata is cached per instance.
  const client = new AtroClient({ url: `http://pim${++n}.test`, token: 't', fetch });
  registerTools(server, { client, publicUrl: 'https://pim.example' }, parseToolsets(toolsets));
  const [a, b] = InMemoryTransport.createLinkedPair();
  await server.connect(a);
  const mcp = new Client({ name: 'test', version: '0' });
  await mcp.connect(b);
  const call = async (name: string, args: Record<string, unknown> = {}) => {
    const res = (await mcp.callTool({ name, arguments: args })) as { isError?: boolean; content: { text: string }[] };
    return { isError: Boolean(res.isError), text: res.content[0]!.text, json: () => JSON.parse(res.content[0]!.text) };
  };
  return { mcp, call, requests };
}

test('read toolset hides write tools', async () => {
  const { mcp } = await connect({});
  const names = (await mcp.listTools()).tools.map((t) => t.name);
  assert.ok(names.includes('search_records'));
  assert.ok(!names.includes('update_record'));
  assert.ok(!names.includes('delete_record'));
});

test('search_records turns query into OR-like over text fields and pages results', async () => {
  const { call, requests } = await connect({
    '/api/Product': { total: 3, list: [{ id: 'p1', name: 'Pendant', sku: 'S1', data: { x: 1 } }] },
  });
  const out = (await call('search_records', { entity: 'Product', query: 'pend', limit: 1 })).json();
  const q = requests.at(-1)!.searchParams;
  assert.equal(q.get('select'), 'id,name,sku');
  assert.equal(q.get('maxSize'), '1');
  assert.equal(q.get('where[0][type]'), 'or');
  assert.equal(q.get('where[0][value][1][attribute]'), 'sku');
  assert.equal(q.get('where[0][value][1][value]'), '%pend%');
  assert.equal(q.get('where[0][value][2][attribute]'), null, 'non-text field "type" is skipped');
  assert.deepEqual(out.items, [{ id: 'p1', name: 'Pendant', sku: 'S1', deepLink: 'https://pim.example/#Product/view/p1' }]);
  assert.equal(out.next_offset, 1);
});

test('describe_entity hides JSON blobs and reports relations', async () => {
  const { call } = await connect({});
  const out = (await call('describe_entity', { entity: 'Product' })).json();
  assert.equal(out.fields.data, undefined);
  assert.deepEqual(out.fields.status, { type: 'enum', options: ['draft', 'ready'] });
  assert.deepEqual(out.relations, { categories: 'Category' });
  assert.deepEqual(out.textSearchFields, ['name', 'sku']);
});

test('errors come back as tool errors with a code', async () => {
  const { call } = await connect({});
  const unknown = await call('search_records', { entity: 'Widget' });
  assert.ok(unknown.isError);
  assert.match(unknown.text, /^NOT_FOUND: Unknown entity "Widget"/);
  const missing = await call('get_record', { entity: 'Product', id: 'nope' });
  assert.match(missing.text, /^NOT_FOUND:/);
});
