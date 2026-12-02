import assert from 'node:assert/strict';
import { test } from 'node:test';
import { AtroClient, AtroError, toQueryString } from '../src/atropim.js';
import { classify, parseGroups, Policy } from '../src/groups.js';
import { compact, page } from '../src/format.js';

test('toQueryString encodes nested arrays PHP-style', () => {
  const qs = toQueryString({ maxSize: 2, where: [{ type: 'in', attribute: 'id', value: ['a', 'b'] }], skip: undefined });
  assert.equal(
    decodeURIComponent(qs),
    'maxSize=2&where[0][type]=in&where[0][attribute]=id&where[0][value][0]=a&where[0][value][1]=b',
  );
});

test('compact drops empty values and unit tables but keeps false and 0', () => {
  const out = compact({ a: null, b: '', c: [], d: {}, e: false, f: 0, deleted: false, widthAllUnits: { px: 1 }, g: [null, 1] });
  assert.deepEqual(out, { e: false, f: 0, g: [1] });
});

test('page reports next_offset only when more results exist', () => {
  assert.deepEqual(page(25, 20, 0), { total_count: 25, count: 20, offset: 0, has_more: true, next_offset: 20 });
  assert.deepEqual(page(25, 5, 20), { total_count: 25, count: 5, offset: 20, has_more: false });
});

test('parseGroups always includes catalog-read and rejects unknown names', () => {
  assert.deepEqual([...parseGroups(undefined)], ['catalog-read']);
  assert.deepEqual([...parseGroups('assets')].sort(), ['assets', 'catalog-read']);
  assert.equal(parseGroups('all').size, 6);
  assert.throws(() => parseGroups('review'), /Unknown tool group/);
});

test('classify keeps system and ACL-less entities out of the catalog', () => {
  assert.equal(classify('Product', { acl: true }), 'catalog');
  assert.equal(classify('MyCustomEntity', { acl: true }), 'catalog');
  assert.equal(classify('Attribute', { acl: true }), 'reference');
  assert.equal(classify('User', { acl: true }), 'system');
  assert.equal(classify('AuthToken', { acl: false }), 'system');
});

test('policy grants operations per group', () => {
  const product = { name: 'Product', cls: 'catalog' as const, hasAttributes: true };
  const brand = { name: 'Brand', cls: 'catalog' as const, hasAttributes: false };
  const file = { name: 'File', cls: 'catalog' as const, hasAttributes: false };
  const user = { name: 'User', cls: 'system' as const, hasAttributes: false };

  const read = new Policy(parseGroups('catalog-read'));
  assert.ok(read.allows({ op: 'read', entity: product }));
  assert.ok(!read.allows({ op: 'read', entity: user }));
  assert.ok(!read.offers('update'));

  const enrich = new Policy(parseGroups('product-enrichment'));
  assert.ok(enrich.allows({ op: 'update', entity: product, fieldTypes: ['varchar'] }));
  assert.ok(!enrich.allows({ op: 'update', entity: brand, fieldTypes: ['varchar'] }));
  assert.ok(!enrich.allows({ op: 'create', entity: product }));

  const assets = new Policy(parseGroups('assets'));
  assert.ok(assets.allows({ op: 'update', entity: product, fieldTypes: ['file'] }));
  assert.ok(!assets.allows({ op: 'update', entity: product, fieldTypes: ['file', 'varchar'] }));
  assert.ok(assets.allows({ op: 'link', entity: product, target: file }));
  assert.ok(!assets.allows({ op: 'link', entity: product, target: brand }));

  assert.deepEqual(read.groupsAllowing({ op: 'delete', entity: product }), ['admin']);
  assert.ok(new Policy(parseGroups('admin')).allows({ op: 'update', entity: user, fieldTypes: ['varchar'] }));
});

function fakeFetch(handler: (url: string, init: RequestInit) => Response) {
  const calls: { url: string; init: RequestInit }[] = [];
  const fn = (async (url: string, init: RequestInit) => {
    calls.push({ url, init });
    return handler(url, init);
  }) as typeof fetch;
  return { fn, calls };
}

test('client maps HTTP status to error codes and uses X-Status-Reason', async () => {
  const { fn } = fakeFetch(() => new Response('', { status: 403, headers: { 'X-Status-Reason': 'No access' } }));
  const client = new AtroClient({ url: 'http://x', token: 't', fetch: fn });
  await assert.rejects(client.get('/Product'), (e: AtroError) => e.code === 'FORBIDDEN' && /No access/.test(e.message));
});

test('client logs in with credentials and re-logs in once after 401', async () => {
  let session = 0;
  const { fn, calls } = fakeFetch((url, init) => {
    const h = init.headers as Record<string, string>;
    if (url.endsWith('/api/userSession')) {
      assert.equal(h.Authorization, `Basic ${Buffer.from('u:p').toString('base64')}`);
      return Response.json({ authorizationToken: `tok${++session}` });
    }
    return h['Authorization-Token'] === 'tok2' ? Response.json({ ok: true }) : new Response('', { status: 401 });
  });
  const client = new AtroClient({ url: 'http://x', username: 'u', password: 'p', fetch: fn });
  assert.deepEqual(await client.get('/Product'), { ok: true });
  assert.equal(calls.length, 4);
});
