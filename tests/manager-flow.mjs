// The Manager's connection to a WordPress site, against the real plugin in
// Playground, with the Manager's own modules; the approval on WordPress's
// page is stood in for by the REST API (the same password, for the same user,
// with the Manager's app_id).
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
const [manager, site, credsFile] = process.argv.slice(2);
const wp = await import(`${manager}/wordpress.js`);
const { readStorage } = await import(`${manager}/load.js`);
const creds = JSON.parse(await readFile(credsFile, 'utf8'));
const admin = { Authorization: 'Basic ' + Buffer.from(creds.admin).toString('base64'), 'content-type': 'application/json' };

// 1. discovery
const found = await wp.discover(site);
console.log('discovered', found.api, found.authorize);
const auth = new URL(wp.authorizeUrl(found, 'http://localhost:8765/'));
const page = await fetch(auth, { redirect: 'manual' });
console.log('authorisation page (not logged in):', page.status, page.headers.get('location')?.slice(0, 80));

// 2. "approved": a password for the manager's user, with the Manager's app_id
const users = await (await fetch(`${site}/wp-json/wp/v2/users?search=manager&context=edit`, { headers: admin })).json();
const id = users.find((u) => u.username === 'manager').id;
const made = await (await fetch(`${site}/wp-json/wp/v2/users/${id}/application-passwords`, { method: 'POST', headers: admin,
  body: JSON.stringify({ name: wp.APP_NAME, app_id: wp.APP_ID }) })).json();
// WordPress comes back to success_url with these, as add_query_arg writes them
const back = new URL('http://localhost:8765/');
back.searchParams.set('site_url', `${site}`);
back.searchParams.set('user_login', 'manager');
back.searchParams.set('password', made.password);
const got = wp.fromReturn(back.toString());
assert.equal(got.site, found.site);
assert.equal(got.clean, '/');

// 3. the connection, its uuid
const conn = { site: found.site, api: found.api, login: got.login, password: got.password, uuid: null };
conn.uuid = await wp.introspect(conn);
assert.equal(conn.uuid, made.uuid);
console.log('introspected', conn.uuid);

// 4. the archive read through the plugin, as the page reads it
const storage = await wp.open(conn);
const a = await readStorage(storage);
console.log('archive:', a.settings.name, '|', a.lines.map((l) => `${l.label} (${l.kind})`).join(', '), '| reads', JSON.stringify(storage.reads));
assert.equal(a.empty, false);

// 5. the password kept to the plugin's routes
const other = await fetch(`${site}/wp-json/wp/v2/posts`, { method: 'POST', headers: { Authorization: 'Basic ' +
  Buffer.from(`manager:${conn.password}`).toString('base64'), 'content-type': 'application/json' }, body: '{"title":"x"}' });
console.log('the password on another route:', other.status);
assert.ok([401, 403].includes(other.status));

// 6. revoked at the end
assert.equal(await wp.revoke(conn), true);
await assert.rejects(wp.introspect(conn), /refused the password/);
await assert.rejects(wp.open(conn));
console.log('revoked: the password no longer works');
