// End-to-end tests against a running WordPress with the plugin active
// (tests/playground.sh starts one in WordPress Playground).
//
//   node tests/integration.mjs http://127.0.0.1:9481 creds.json
//
// creds.json: { manager, manager2, admin, adminManager, managerLogin,
// adminLogin }, each "login:password": application passwords of the user
// with the role opensheaf_manager (two, made for the Manager), an
// administrator's for another application, and an administrator's made for
// the Manager (made as before the plugin refused it); and the login
// passwords of the Manager's user and of the administrator.

import { readFileSync } from 'node:fs';
import { createHash, randomBytes } from 'node:crypto';
import assert from 'node:assert/strict';
import { test } from 'node:test';

const [site, credsFile] = process.argv.slice(2);
const creds = JSON.parse(readFileSync(credsFile, 'utf8'));
const MANAGER = 'https://manager.opensheaf.org';
const api = (route) => `${site}/wp-json/opensheaf/v1/${route}`;
const auth = (who) => ({ authorization: 'Basic ' + Buffer.from(creds[who]).toString('base64') });
const sha256 = (b) => createHash('sha256').update(b).digest('hex');

async function json(r) {
  const text = await r.text();
  try {
    return JSON.parse(text);
  } catch {
    throw new Error(`not JSON (${r.status}): ${text.slice(0, 300)}`);
  }
}

async function archive(who = 'manager') {
  const r = await fetch(api('archive'), { headers: auth(who) });
  assert.equal(r.status, 200, JSON.stringify(await r.clone().json().catch(() => null)));
  return json(r);
}

// Upload files in pieces and apply them, as WordPressStorage does.
async function put(files, { remove = [], headers = {}, base = null, piece = 1 << 20 } = {}) {
  const now = await archive();
  const op = 'op' + randomBytes(8).toString('hex');
  const write = [];
  for (const [path, text] of Object.entries(files)) {
    const bytes = Buffer.from(text);
    for (let offset = 0; offset < Math.max(1, bytes.length); offset += piece) {
      const r = await fetch(api('upload'), {
        method: 'POST',
        headers: { ...auth('manager'), 'content-type': 'application/json' },
        body: JSON.stringify({ op, pieces: [{ path, offset, data: bytes.subarray(offset, offset + piece).toString('base64') }] }),
      });
      assert.equal(r.status, 200, JSON.stringify(await json(r)));
    }
    write.push({ path, size: bytes.length, sha256: sha256(bytes) });
  }
  const r = await fetch(api('apply'), {
    method: 'POST',
    headers: { ...auth('manager'), 'content-type': 'application/json' },
    body: JSON.stringify({ id: op, base: base ?? now.revision, write, order: Object.keys(files), remove, headers }),
  });
  return { status: r.status, body: await json(r) };
}

test('the routes need the capability', async () => {
  assert.equal((await fetch(api('archive'))).status, 401);
  const a = await archive('admin');
  assert.equal(typeof a.revision, 'number');
  assert.equal(a.base, `${site}/archive/`);
  assert.ok(Number.isInteger(a.maxPiece) && Number.isInteger(a.maxPieces), 'the limits of an upload');
  // No JSONP: a script tag would read it from any origin.
  const j = await fetch(`${api('archive')}?_jsonp=cb`, { headers: auth('admin') });
  assert.equal(j.status, 400);
});

test('the Manager\'s passwords are kept to the plugin\'s routes; an administrator\'s are refused everywhere', async () => {
  const a = await fetch(api('archive'), { headers: auth('adminManager') });
  assert.equal(a.status, 401, 'an administrator\'s password for the Manager, even on the plugin\'s routes');
  for (const who of ['manager', 'adminManager']) {
    const r = await fetch(`${site}/wp-json/wp/v2/users/me?context=edit`, { headers: auth(who) });
    assert.ok([401, 403].includes(r.status), `${who}: ${r.status}`);
    // Refused as the password is checked: WordPress then answers as to
    // no login at all.
    assert.ok(['opensheaf_confined', 'rest_not_logged_in'].includes((await json(r)).code));
    const p = await fetch(`${site}/wp-json/wp/v2/posts`, { method: 'POST', headers: { ...auth(who), 'content-type': 'application/json' }, body: '{"title":"x"}' });
    assert.ok([401, 403].includes(p.status), `${who}: ${p.status}`);
    const x = await fetch(`${site}/xmlrpc.php`, { method: 'POST', headers: { 'content-type': 'text/xml' },
      body: `<?xml version="1.0"?><methodCall><methodName>wp.getProfile</methodName><params><param><value>0</value></param><param><value>${creds[who].split(':')[0]}</value></param><param><value>${creds[who].split(':')[1]}</value></param></params></methodCall>` });
    assert.match(await x.text(), /faultCode/, `${who}: XML-RPC`);
  }
  // Finding its own password is allowed.
  const i = await fetch(`${site}/wp-json/wp/v2/users/me/application-passwords/introspect`, { headers: auth('manager') });
  assert.equal(i.status, 200);
  // Another application's password of an administrator is not confined.
  assert.equal((await fetch(`${site}/wp-json/wp/v2/users/me`, { headers: auth('admin') })).status, 200);
});

test('a confined password revokes itself alone, by the method WordPress dispatches', async () => {
  const pw = `${site}/wp-json/wp/v2/users/me/application-passwords`;
  const uuid = async (who) => (await json(await fetch(`${pw}/introspect`, { headers: auth(who) }))).uuid;
  const other = await uuid('manager'), own = await uuid('manager2');
  // Another password of its user: not deleted.
  const d = await fetch(`${pw}/${other}`, { method: 'DELETE', headers: auth('manager2') });
  assert.ok([401, 403].includes(d.status), `delete another: ${d.status}`);
  assert.equal(await uuid('manager'), other);
  // Its own, updated through a method override: refused.
  for (const [url, headers] of [[`${pw}/${own}?_method=POST`, {}], [`${pw}/${own}`, { 'x-http-method-override': 'POST' }]]) {
    const r = await fetch(url, { method: 'DELETE', headers: { ...auth('manager2'), ...headers, 'content-type': 'application/json' }, body: '{"name":"renamed"}' });
    assert.ok([401, 403].includes(r.status), `override: ${r.status}`);
  }
  assert.equal(await uuid('manager2'), own);
});

// A browser's session on the site: logged in with a login password.
async function login(who) {
  const [log, pwd] = creds[who].split(':');
  const r = await fetch(`${site}/wp-login.php`, {
    method: 'POST', redirect: 'manual',
    headers: { 'content-type': 'application/x-www-form-urlencoded', cookie: 'wordpress_test_cookie=WP%20Cookie%20check' },
    body: new URLSearchParams({ log, pwd, testcookie: '1', 'wp-submit': 'Log In' }),
  });
  assert.equal(r.status, 302, `${who} logged in`);
  return r.headers.getSetCookie().map((c) => c.split(';')[0]).join('; ');
}

test('the approval page: the Manager approved only by its own user, and only with its app_id', async () => {
  const page = async (who, params) => {
    const r = await fetch(`${site}/wp-admin/authorize-application.php?${new URLSearchParams(params)}`, { headers: { cookie: await login(who) } });
    return r.text();
  };
  const relay = `${api('connect')}?to=${encodeURIComponent(`${MANAGER}/`)}`;
  const manager = { app_name: 'OpenSheaf Manager', app_id: '5d1c3f8a-0b7e-4c52-9a61-0f3e2b8d4c17', success_url: relay, reject_url: `${MANAGER}/` };
  assert.match(await page('managerLogin', manager), /name="approve"/, 'the Manager\'s user may approve');
  // Straight to the Manager, the password would reach its host in the query string.
  const direct = await page('managerLogin', { ...manager, success_url: `${MANAGER}/` });
  assert.doesNotMatch(direct, /name="approve"/);
  assert.match(direct, /goes through this site/);
  const admin = await page('adminLogin', manager);
  assert.doesNotMatch(admin, /name="approve"/);
  assert.match(admin, /only by the user made for it/);
  const noId = await page('managerLogin', { app_name: 'Something', success_url: `${MANAGER}/back` });
  assert.doesNotMatch(noId, /name="approve"/);
  assert.match(noId, /app_id is missing/);
  // Another application, elsewhere: WordPress's to decide, as before.
  assert.match(await page('adminLogin', { app_name: 'Other', success_url: 'https://other.example/' }), /name="approve"/);
});

test('the settings page: the data folder, looked for over HTTP', async () => {
  const r = await fetch(`${site}/wp-admin/options-general.php?page=opensheaf`, { headers: { cookie: await login('adminLogin') } });
  const html = await r.text();
  assert.equal(r.status, 200);
  assert.match(html, /<code>\/opensheaf-data<\/code>/);
  assert.match(html, /Not served at the \d+ addresses of this site/);
});

test('the route connect sends the answer on to the Manager, in the fragment', async () => {
  const q = new URLSearchParams({ to: `${MANAGER}/?keep=1#old`, site_url: site, user_login: 'manager', password: 'abcd efgh' });
  const r = await fetch(`${api('connect')}?${q}`, { redirect: 'manual' });
  assert.equal(r.status, 303);
  const to = new URL(r.headers.get('location'));
  assert.equal(to.origin + to.pathname + to.search, `${MANAGER}/?keep=1`);
  const h = new URLSearchParams(to.hash.slice(1));
  assert.deepEqual([h.get('site_url'), h.get('user_login'), h.get('password')], [site, 'manager', 'abcd efgh']);
  assert.equal(r.headers.get('referrer-policy'), 'no-referrer');
  assert.match(r.headers.get('cache-control'), /no-store/);
  // Nowhere else: the route would carry passwords to anyone.
  for (const bad of ['https://evil.example/', 'https://manager.opensheaf.org.evil.example/', 'javascript:alert(1)', `https://x@${MANAGER.slice(8)}/`]) {
    const b = await fetch(`${api('connect')}?${new URLSearchParams({ to: bad, site_url: site, user_login: 'manager', password: 'p' })}`, { redirect: 'manual' });
    assert.equal(b.status, 400, bad);
  }
  const none = await fetch(`${api('connect')}?${new URLSearchParams({ to: `${MANAGER}/` })}`, { redirect: 'manual' });
  assert.equal(none.status, 400);
});

test('a password for the Manager made by an administrator through the API is revoked at once', async () => {
  const r = await fetch(`${site}/wp-json/wp/v2/users/me/application-passwords`, {
    method: 'POST', headers: { ...auth('admin'), 'content-type': 'application/json' },
    body: JSON.stringify({ name: 'sneaky', app_id: '5d1c3f8a-0b7e-4c52-9a61-0f3e2b8d4c17' }),
  });
  const made = await json(r);
  const login = `admin:${made.password}`;
  if (made.password) {
    const t = await fetch(`${site}/wp-json/wp/v2/users/me`, { headers: { authorization: 'Basic ' + Buffer.from(login).toString('base64') } });
    assert.equal(t.status, 401);
  }
  const list = await json(await fetch(`${site}/wp-json/wp/v2/users/me/application-passwords`, { headers: auth('admin') }));
  assert.ok(!list.some((p) => p.name === 'sneaky'), 'not kept');
});

test('CORS: the plugin\'s routes answer the Manager\'s origin only', async () => {
  const ok = await fetch(api('archive'), { headers: { ...auth('manager'), origin: MANAGER } });
  assert.equal(ok.headers.get('access-control-allow-origin'), MANAGER);
  const no = await fetch(api('archive'), { headers: { ...auth('manager'), origin: 'https://evil.example' } });
  assert.equal(no.headers.get('access-control-allow-origin'), null);
  // WordPress matches routes ignoring case; so does the check.
  const upper = await fetch(`${site}/wp-json/OPENSHEAF/v1/archive`, { headers: { ...auth('admin'), origin: 'https://evil.example' } });
  assert.equal(upper.headers.get('access-control-allow-origin'), null);
});

test('an operation is applied, then served byte for byte', async () => {
  const files = {
    'opensheaf.json': '{"storageRoot":"ocfl"}\n',
    'ocfl/0=ocfl_1.1': 'ocfl_1.1\n',
    'ocfl/ab/sheaf%3aabc/v1/content/run.php': '<?php echo "ran";',
    'ocfl/ab/sheaf%3aabc/v1/content/.htaccess': 'Deny from all\n',
    'ocfl/ab/sheaf%3aabc/v1/content/fig.png': '\x89PNG not really',
    'ocfl/ab/sheaf%3aabc/v1/content/page.html': '<script>document.cookie</script>',
    'papers/p/index.html': '<h1>p</h1>',
  };
  const r = await put(files, { headers: { 'papers/p/index.html': { link: '<https://e.org/x>; rel="cite-as"' } } });
  assert.equal(r.status, 200, JSON.stringify(r.body));

  const listed = await archive();
  assert.equal(listed.storageRoot, 'ocfl');
  for (const [path, text] of Object.entries(files)) {
    const f = listed.files.find((x) => x.path === path);
    assert.equal(f?.sha256, sha256(Buffer.from(text)), path);
    const url = `${site}/archive/` + path.split('/').map(encodeURIComponent).join('/');
    const g = await fetch(url, { credentials: 'omit' });
    assert.equal(g.status, 200, url);
    assert.equal(sha256(Buffer.from(await g.arrayBuffer())), sha256(Buffer.from(text)), path);
    assert.equal(g.headers.get('x-content-type-options'), 'nosniff');
    assert.equal(g.headers.get('access-control-allow-origin'), '*');
    assert.equal(g.headers.get('content-security-policy'), path.startsWith('ocfl/') ? 'sandbox' : 'sandbox allow-scripts', path);
  }
  const page = await fetch(`${site}/archive/papers/p/`);
  assert.equal(page.headers.get('link'), '<https://e.org/x>; rel="cite-as"');
  const php = await fetch(`${site}/archive/ocfl/ab/sheaf%253aabc/v1/content/run.php`);
  assert.equal(php.headers.get('content-type'), 'application/octet-stream');
  assert.equal(await php.text(), '<?php echo "ran";');
  const range = await fetch(`${site}/archive/ocfl/0=ocfl_1.1`, { headers: { range: 'bytes=0-3' } });
  assert.equal(range.status, 206);
  assert.equal(await range.text(), 'ocfl');
  const slash = await fetch(`${site}/archive/papers/p`, { redirect: 'manual' });
  assert.equal(slash.status, 301);

  // The REST route gives the same bytes.
  const b = await fetch(api('file?path=' + encodeURIComponent('ocfl/ab/sheaf%3aabc/v1/content/run.php')), { headers: auth('manager') });
  assert.equal(b.status, 200);
  assert.equal(await b.text(), '<?php echo "ran";');
});

test('an operation on an old revision is refused', async () => {
  const { revision } = await archive();
  const r = await put({ 'x.txt': 'x' }, { base: revision - 1 });
  assert.equal(r.status, 409);
  assert.equal(r.body.code, 'opensheaf_conflict');
});

test('a file in pieces, and a removal', async () => {
  const big = randomBytes(300_000).toString('hex');
  const up = await put({ 'big.txt': big }, { piece: 100_000 });
  assert.equal(up.status, 200, JSON.stringify(up.body));
  const g = await fetch(`${site}/archive/big.txt`);
  assert.equal(sha256(Buffer.from(await g.arrayBuffer())), sha256(Buffer.from(big)));
  assert.equal((await put({ 'y.txt': 'y' }, { remove: ['big.txt'] })).status, 200);
  assert.equal((await fetch(`${site}/archive/big.txt`)).status, 404);
});

test('paths out of the archive are not found', async () => {
  // fetch() resolves a literal ../ itself; the encoded forms reach the site.
  for (const p of ['%2e%2e/wp-config.php', '%2E%2E/%2e%2e/wp-config.php', 'ocfl%2f0=ocfl_1.1', 'ocfl%5c0=ocfl_1.1']) {
    // The server may resolve %2e%2e itself, and the request then never
    // reaches the archive; what matters is that the archive serves nothing.
    const r = await fetch(`${site}/archive/${p}`, { redirect: 'manual' });
    assert.ok(r.status !== 200 || r.headers.get('content-security-policy') === null, p);
    assert.doesNotMatch(await r.text(), /DB_PASSWORD|DB_NAME/, p);
  }
});

// WordPressStorage of opensheaf-js against the plugin itself, when
// OPENSHEAF_JS names a clone of opensheaf-js (with its packages installed).
const js = process.env.OPENSHEAF_JS;
test('WordPressStorage of opensheaf-js writes through the plugin', { skip: !js && 'OPENSHEAF_JS not set' }, async () => {
  const { WordPress, WordPressStorage, OperationConflict, oneOperation } = await import(`${js}/core/wordpress.js`);
  const [login, password] = creds.manager.split(':');
  const wordpress = new WordPress({ api: `${site}/wp-json/opensheaf/v1/`, login, password });
  const s = await WordPressStorage.open(wordpress);
  const enc = (t) => new TextEncoder().encode(t);
  const big = randomBytes(700_000);
  await s.write('.stage/v1/content/paper.pdf', big);
  await s.write('.stage/v1/content/object.json', enc('{}'));
  await s.write('.stage/v1/inventory.json', enc('{"id":"sheaf:p:jane","head":"v1"}'));
  await s.rename('.stage/v1', 'ocfl/jane/p/v1');
  await s.write('ocfl/jane/p/0=ocfl_object_1.1', enc('ocfl_object_1.1\n'));
  await s.write('ocfl/jane/p/inventory.json', enc('{"id":"sheaf:p:jane","head":"v1"}'));
  await s.write('ocfl/jane/p/extensions/opensheaf-witnesses/v1/signature-k.json', enc('{}'));
  await s.rename('opensheaf.json', 'opensheaf.json.old');
  await s.write('opensheaf.json', enc('{"storageRoot":"ocfl","v":"js"}\n'));
  const done = await s.commit('a version');
  assert.equal(done.changed, 8);

  const pdf = await fetch(`${site}/archive/ocfl/jane/p/v1/content/paper.pdf`);
  assert.equal(sha256(Buffer.from(await pdf.arrayBuffer())), sha256(big));
  assert.match(pdf.headers.get('cache-control'), /immutable/);
  assert.doesNotMatch((await fetch(`${site}/archive/ocfl/jane/p/inventory.json`)).headers.get('cache-control'), /immutable/);
  const fresh = await WordPressStorage.open(wordpress);
  assert.equal(await fresh.kind('ocfl/jane/p/v1'), 'dir');
  assert.equal(new TextDecoder().decode(await fresh.read('opensheaf.json.old')), '{"storageRoot":"ocfl"}\n');

  // Another page writes meanwhile: refused, then run again.
  await s.write('z.txt', enc('z'));
  await fresh.write('y.txt', enc(`y ${Date.now()}`));
  assert.ok(await fresh.commit('y'));
  await assert.rejects(s.commit('z'), OperationConflict);
  let runs = 0;
  const again = await oneOperation(wordpress, async (st) => {
    runs++;
    await st.write('z.txt', enc(`z beside ${await st.kind('y.txt')}`));
    return { message: 'z' };
  });
  assert.equal(runs, 1);
  assert.equal(again.attempts, 1);
  assert.equal(await (await fetch(`${site}/archive/z.txt`)).text(), 'z beside file');
});
