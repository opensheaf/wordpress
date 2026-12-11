// Deactivating the plugin revokes the passwords it confines, which nothing
// would confine with the plugin off; run last, as it revokes those of the
// other tests.
//
//   node tests/deactivate.mjs http://127.0.0.1:9481 creds.json
import { readFileSync } from 'node:fs';
import assert from 'node:assert/strict';

const [site, credsFile] = process.argv.slice(2);
const creds = JSON.parse(readFileSync(credsFile, 'utf8'));
const auth = (who) => ({ authorization: 'Basic ' + Buffer.from(creds[who]).toString('base64') });
const plugin = `${site}/wp-json/wp/v2/plugins/opensheaf/opensheaf`;
const status = (who, url, init = {}) => fetch(url, { ...init, headers: { ...auth(who), ...(init.headers || {}) } }).then((r) => r.status);
const me = `${site}/wp-json/wp/v2/users/me?context=edit`;

for (const who of ['manager', 'adminManager']) assert.equal(await status(who, `${site}/wp-json/opensheaf/v1/archive`), 200, who);
const off = await status('admin', plugin, { method: 'POST', headers: { 'content-type': 'application/json' }, body: '{"status":"inactive"}' });
assert.equal(off, 200, 'deactivated');
try {
  // With the plugin off, the passwords it confined no longer exist.
  for (const who of ['manager', 'adminManager']) assert.equal(await status(who, me), 401, `${who} revoked`);
  // Other passwords are untouched.
  assert.equal(await status('admin', me), 200);
} finally {
  const on = await status('admin', plugin, { method: 'POST', headers: { 'content-type': 'application/json' }, body: '{"status":"active"}' });
  assert.equal(on, 200, 'reactivated');
}
console.log('deactivation: the confined passwords revoked, the others kept');
