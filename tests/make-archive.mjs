// Makes a small archive in memory with opensheaf-js (an owner made here, a
// paper deposited) and writes it to a WordPress site through the plugin.
//   node make-archive.mjs JS SITE CREDS
import { readFile } from 'node:fs/promises';
const [js, site, credsFile] = process.argv.slice(2);
const { MemoryStorage } = await import(`${js}/core/storage.js`);
const { environment } = await import(`${js}/core/folder.js`);
const { init } = await import(`${js}/core/init.js`);
const { carryOut, NEW_PAPER } = await import(`${js}/core/requests.js`);
const { exampleKey } = await import(`${js}/core/keys.js`);
const { loadSchemas } = await import(`${js}/core/schema.js`);
const { WordPress, WordPressStorage } = await import(`${js}/core/wordpress.js`);
const { utf8 } = await import(`${js}/core/crypto.js`);
const { KeeperUnreachable } = await import(`${js}/core/keepers.js`);

const schemas = await loadSchemas(async (url) => JSON.parse(await readFile(new URL(url), 'utf-8')));
const keys = new Map(), exported = new Map();
let n = 0;
const env = environment({
  out: () => {}, err: () => {},
  newKey: () => exampleKey(`e2e key ${n++}`),
  now: () => new Date().toISOString().slice(0, 19) + 'Z', today: () => new Date().toISOString().slice(0, 10),
  fetch: async (url) => { throw new TypeError(`no network: ${url}`); },
  fetchJson: async (url) => { throw new KeeperUnreachable(`${url}: no network`); },
  template: async (name) => new Uint8Array(await readFile(`${js}/templates/${name}`)),
  passphrase: async () => 'correct horse', input: async () => '',
  keyStore: { keptOnDevice: () => true, storeName: () => 'memory',
              current: async (owner, dids) => dids.map((d) => keys.get(`${owner} ${d}`)).filter(Boolean),
              keep: async (owner, key) => { keys.set(`${owner} ${key.did}`, key); return 'memory'; } },
  exportFolder: { inside: async () => null, resolve: async (f) => f,
                  write: async (f, name, t) => exported.set(`${f}/${name}`, t) && `${f}/${name}`, read: async (p) => exported.get(p) },
});
const m = new MemoryStorage();
// The archive's own address on the site (the plugin's default path), in
// https, which the schemas require of a base URL: exact on a real site; on
// a site tried locally over http only the scheme differs.
const baseUrl = new URL('archive/', site.replace(/\/*$/, '/')).href.replace(/^http:/, 'https:');
await init(m, env, { name: 'Papers on a WordPress site', baseUrl, curator: 'Doe, Jane',
                     newOwner: true, export: '/keys', yes: true, cost: { opslimit: 1, memlimit: 8192 } }, '/archive');
const r = await carryOut(m, env, 'deposit', { 'This deposit': NEW_PAPER, Label: 'first', Title: 'A paper on a WordPress site',
                                             Authors: 'Doe, Jane', Licence: 'CC BY 4.0 (cc-by-4.0)' },
                         { 'PDF of this version': [{ name: 'paper.pdf', bytes: utf8('%PDF-1.4 e2e\n') }], Sources: [{ name: 'paper.tex', bytes: utf8('\\documentclass{article}\n') }] }, { schemas });
if (!r.ok) throw new Error(JSON.stringify(r).slice(0, 1500));
const creds = JSON.parse(await readFile(credsFile, 'utf8'));
const [login, password] = creds.manager.split(':');
const s = await WordPressStorage.open(new WordPress({ api: `${site}/wp-json/opensheaf/v1/`, login, password }), { mirror: null });
for (const [p, b] of m.files) await s.write(p, b);
console.log(JSON.stringify(await s.commit('the archive')));
