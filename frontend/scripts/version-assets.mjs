// After `ng build` (npm run build): version the app's own JavaScript and CSS in index.html,
// e.g. main-VTSNHQ6U.js → main-VTSNHQ6U.js?v=7. The number goes up by one whenever the built
// code changes (any change to the .ts sources or styles), and stays the same when it doesn't.
// The build's content hash in the file name stays too; ?v= makes the release visible.
// The number also goes into the page (<meta name="app-version">) and version.json, so an open
// tab can tell a newer build is out (src/app/core/updates.ts).
//
// Usage: node scripts/version-assets.mjs [distDir] [recordFile]
import { createHash } from 'node:crypto';
import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import { resolve } from 'node:path';

const here = import.meta.dirname;
const dist = resolve(process.argv[2] ?? resolve(here, '../dist/vetpal/browser'));
const recordFile = resolve(process.argv[3] ?? resolve(here, '../assets-version.json'));
const indexFile = resolve(dist, 'index.html');

// <script src="…js"> and <link href="…css"> pointing at the app's own files (no URL scheme, no query yet).
const LINK = /(<(?:script|link)\b[^>]*?\s(?:src|href)=")([^"?#:]+\.(?:js|css))(")/g;

let html = readFileSync(indexFile, 'utf8');
const files = [...new Set([...html.matchAll(LINK)].map(m => m[2]))].sort();
if (!files.length) {
  console.log(`version-assets: nothing to version in ${indexFile} (already done?)`);
  process.exit(0);
}

// The release's fingerprint: every linked file's name and content — and the page
// itself and boot.js, which a release can change on their own (a new meta, a
// boot.js?v= bump): with only the bundles hashed, such a build kept its number
// and no open tab was told of it.
const hash = createHash('sha256');
for (const file of files) hash.update(file).update(readFileSync(resolve(dist, file)));
hash.update('index.html').update(html);
if (existsSync(resolve(dist, 'boot.js'))) hash.update('boot.js').update(readFileSync(resolve(dist, 'boot.js')));
const fingerprint = hash.digest('hex').slice(0, 16);

const previous = existsSync(recordFile) ? JSON.parse(readFileSync(recordFile, 'utf8')) : { version: 0, fingerprint: '' };
const version = previous.fingerprint === fingerprint ? previous.version : previous.version + 1;
writeFileSync(recordFile, JSON.stringify({ version, fingerprint, files }, null, 2) + '\n');

html = html.replace(LINK, (_, before, file, after) => `${before}${file}?v=${version}${after}`);
html = html.replace('</head>', `<meta name="app-version" content="${version}">\n</head>`);
writeFileSync(indexFile, html);
writeFileSync(resolve(dist, 'version.json'), JSON.stringify({ version }) + '\n');
console.log(`version-assets: v=${version}${version === previous.version ? ' (code unchanged)' : ''} → ${files.join(', ')}`);
