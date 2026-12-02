import assert from 'node:assert/strict';
import { test } from 'node:test';
import { AtroClient, AtroError, toQueryString } from '../src/atropim.js';
import { parseToolsets } from '../src/config.js';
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

test('parseToolsets always includes read and rejects unknown names', () => {
  assert.deepEqual([...parseToolsets(undefined)], ['read']);
  assert.deepEqual([...parseToolsets('files')].sort(), ['files', 'read']);
  assert.equal(parseToolsets('all').size, 4);
  assert.throws(() => parseToolsets('admin'), /Unknown toolset/);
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
