// API vyžaduje hlavičku Authorization a tu prohlížeč k adrese v `<img src>`,
// `<a href>`, `<iframe src>` ani `window.open` nepřipojí. Soubory z API se
// proto stahují přes `fetch` (`getBlob()` v `api/client.js`) a zobrazují
// z object URL — viz `utils/attachmentObjects.js`.
//
// Test projde zdroje aplikace a hlídá, že adresa API nevznikne tam, odkud
// by se do takového atributu dostala:
//
//  1. z `api/*.js` se neexportuje stavitel adresy (`…Url`),
//  2. cesta `/_attachments/` se nevyskytuje mimo `api/attachments.js`,
//  3. základ adresy `API_BASE_URL` se mimo `api/` neimportuje,
//
// vždy kromě vyjmenovaných výjimek s důvodem. Vývojářský dashboard
// (`src/dev/`) má vlastní API bez přihlášení — test ho neprochází.

import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { dirname, join, relative, sep } from 'node:path';
import { fileURLToPath } from 'node:url';

const SRC = join(dirname(fileURLToPath(import.meta.url)), '..', '..', 'src');

/** `soubor:funkce` → důvod, proč stavitel adresy smí existovat. */
const ALLOWED_BUILDERS = {
  'api/app.js:brandingUrl':
    'branding je veřejný záměrně (výjimka `app.brandingGet` v AuthMiddleware) — logo a ikona před přihlášením',
  'api/auth.js:oidcStartUrl':
    'navigace prohlížeče na `/_auth/oidc/start` — výjimka `auth.oidcStart`, přihlášení teprve vzniká',
  'api/oidc.js:buildOidcStartUrl': 'čisté jádro `oidcStartUrl`',
};

/** Soubor → důvod, proč smí mimo `api/` znát základ adresy API. */
const ALLOWED_BASE_URL = {
  'main.js': 'identita zdroje dat pro nativní most (`apiBase`), ne adresa souboru',
  'components/viewer/ViewerDetail.svelte': 'identita zdroje dat pro tisk na účtenkovou tiskárnu (`apiBase`)',
  'components/devices/ThisDevicePanel.svelte': 'identita zdroje dat pro panel Toto zařízení (`apiBase`)',
  'stores/avatar.svelte.js': 'avatar se stahuje vlastním `fetch` s hlavičkou do object URL',
};

const BUILDER = /export\s+(?:async\s+)?(?:function\s+|const\s+)([A-Za-z0-9_]*Url)\b/g;
const ATTACHMENTS_PATH = '/_attachments/';
// Jen import — zmínka v komentáři (`location.origin + API_BASE_URL`) nevadí.
const BASE_URL_IMPORT = /import\s*\{[^}]*\bAPI_BASE_URL\b[^}]*\}\s*from/;

function sources(dir) {
  const out = [];
  for (const name of readdirSync(dir)) {
    const path = join(dir, name);
    if (statSync(path).isDirectory()) {
      if (path !== join(SRC, 'dev')) out.push(...sources(path));
    } else if (/\.(js|ts|svelte)$/.test(name)) {
      out.push(path);
    }
  }
  return out;
}

/** Názvy exportovaných stavitelů adres ve zdroji. */
function builders(text) {
  return [...text.matchAll(BUILDER)].map((match) => match[1]);
}

/** Čísla řádků, na kterých se vzor vyskytuje. */
function lines(text, test) {
  const found = [];
  text.split('\n').forEach((line, index) => {
    if (test(line)) found.push(index + 1);
  });
  return found;
}

const FILES = sources(SRC).map((path) => ({
  rel: relative(SRC, path).split(sep).join('/'),
  text: readFileSync(path, 'utf8'),
}));

test('rozpozná exportovaný stavitel adresy', () => {
  const text = [
    'export function thumbnailUrl(id) { return `${API_BASE_URL}/x`; }',
    'export const downloadUrl = (id) => `${API_BASE_URL}/y`;',
    'export async function fetchThumbnail(id) {}',
    'function privateUrl() {}',
    'export function urlFor() {}',
  ].join('\n');
  assert.deepEqual(builders(text), ['thumbnailUrl', 'downloadUrl']);
});

test('rozpozná import základu adresy API', () => {
  assert.ok(BASE_URL_IMPORT.test("import { API_BASE_URL } from '../api/config.js';"));
  assert.ok(BASE_URL_IMPORT.test("import {\n  DS_PREFIX,\n  API_BASE_URL,\n} from './config.js';"));
  assert.ok(!BASE_URL_IMPORT.test('// adresa API zdroje dat (`location.origin + API_BASE_URL`)'));
});

test('zdroje aplikace nalezeny', () => {
  assert.ok(FILES.length > 100, 'zdroje aplikace nenalezeny');
  assert.ok(FILES.some((file) => file.rel === 'api/attachments.js'));
});

test('z api/ se neexportuje stavitel adresy API', () => {
  const violations = [];
  const used = new Set();
  for (const { rel, text } of FILES) {
    if (!/^api\/[^/]+\.js$/.test(rel)) continue;
    for (const name of builders(text)) {
      const key = `${rel}:${name}`;
      if (ALLOWED_BUILDERS[key]) {
        used.add(key);
        continue;
      }
      violations.push(key);
    }
  }

  assert.deepEqual(
    violations,
    [],
    'Stavitel adresy API — soubor stáhni přes getBlob() a zobraz z object URL '
      + `(utils/attachmentObjects.js, docs/frontend.md):\n${violations.join('\n')}`,
  );

  const stale = Object.keys(ALLOWED_BUILDERS).filter((key) => !used.has(key));
  assert.deepEqual(stale, [], 'Výjimka bez výskytu — smaž ji ze seznamu ALLOWED_BUILDERS');
});

test('cestu /_attachments/ zná jen api/attachments.js', () => {
  const violations = [];
  for (const { rel, text } of FILES) {
    if (rel === 'api/attachments.js') continue;
    for (const line of lines(text, (row) => row.includes(ATTACHMENTS_PATH))) {
      violations.push(`${rel}:${line}`);
    }
  }

  assert.deepEqual(
    violations,
    [],
    'Adresa přílohy mimo api/attachments.js — použij fetchThumbnail() / fetchAttachment() '
      + `přes utils/attachmentObjects.js:\n${violations.join('\n')}`,
  );
});

test('základ adresy API se mimo api/ neimportuje', () => {
  const violations = [];
  const used = new Set();
  for (const { rel, text } of FILES) {
    if (rel.startsWith('api/')) continue;
    if (!BASE_URL_IMPORT.test(text)) continue;
    if (ALLOWED_BASE_URL[rel]) {
      used.add(rel);
      continue;
    }
    violations.push(rel);
  }

  assert.deepEqual(
    violations,
    [],
    'API_BASE_URL mimo api/ — volání patří do api/*.js přes client.js, adresa API '
      + `do src / href / window.open nesmí:\n${violations.join('\n')}`,
  );

  const stale = Object.keys(ALLOWED_BASE_URL).filter((rel) => !used.has(rel));
  assert.deepEqual(stale, [], 'Výjimka bez výskytu — smaž ji ze seznamu ALLOWED_BASE_URL');
});
