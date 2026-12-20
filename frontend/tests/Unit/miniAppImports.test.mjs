// Rozdělení buildu (#184 U9): hlavní aplikace a miniaplikace jsou oddělené
// chunky. Drží to jen graf statických importů — jediný `import` navíc by
// celou hlavní aplikaci přibalil k miniaplikaci (nebo naopak) a build by
// přitom prošel. Test proto graf projde a hlídá:
//
//  1. hostitel miniaplikací a vše v `miniApps/` staticky nedosáhne na obal
//     hlavní aplikace (`AppShell`), `Sidebar`, `ContentArea` ani shelly;
//  2. vstup aplikace (`main.js` → `App.svelte`) na ně staticky nedosáhne
//     taky — jinak by je nesl vstupní chunk a stáhla je i miniaplikace;
//  3. vstup staticky nedosáhne na hostitele ani na komponentu žádné
//     miniaplikace — hlavní aplikace je nestahuje;
//  4. komponenty miniaplikací (`miniApps/<klíč>/`) staticky neimportuje nic
//     mimo ně samé — do buildu vstupují jen dynamickým importem z registru.
//
// Dynamický `import()` hranu grafu netvoří: právě on dělá hranici chunku.
//
// Že hotový build miniaplikaci hlavní aplikaci ani **nepřednačítá** (seznamy
// přednačítání skládá Vite až po minifikaci), hlídá `scripts/check-chunks.mjs`
// po `npm run build`.

import { test } from 'node:test';
import assert from 'node:assert/strict';
import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs';
import { dirname, join, relative, resolve, sep } from 'node:path';
import { fileURLToPath } from 'node:url';

const SRC = join(dirname(fileURLToPath(import.meta.url)), '..', '..', 'src');

const MAIN_APP = [
  'components/layout/AppShell.svelte',
  'components/layout/Sidebar.svelte',
  'components/layout/ContentArea.svelte',
];
const MAIN_APP_DIRS = ['components/shells/'];

const HOST = 'components/miniApps/MiniAppHost.svelte';
const REGISTRY = 'miniApps/index.js';

const rel = (path) => relative(SRC, path).split(sep).join('/');

function sources(dir) {
  const out = [];
  for (const name of readdirSync(dir)) {
    const path = join(dir, name);
    if (statSync(path).isDirectory()) {
      if (path !== join(SRC, 'dev')) out.push(...sources(path));
    } else if (/\.(js|svelte)$/.test(name)) {
      out.push(path);
    }
  }
  return out;
}

/** Zdroj bez komentářů — `import` zmíněný v komentáři hranou není. */
function stripComments(text) {
  return text
    .replace(/\/\*[\s\S]*?\*\//g, '')
    .replace(/<!--[\s\S]*?-->/g, '')
    .replace(/(^|[^:'"`\\])\/\/[^\n]*/g, '$1');
}

/** Relativní statické importy souboru jako cesty od `src/`. */
export function staticImports(file) {
  const text = stripComments(readFileSync(file, 'utf8'));
  const found = [];
  // `import … from '…'`, `import '…'`, `export … from '…'`; ne `import('…')`.
  const pattern = /(?:^|[\s;{}])(?:import|export)\s+(?:[^'"()]*?\s+from\s+)?['"]([^'"]+)['"]/g;
  for (const match of text.matchAll(pattern)) {
    const spec = match[1];
    if (!spec.startsWith('.')) continue;
    const target = resolve(dirname(file), spec);
    if (existsSync(target) && statSync(target).isFile()) found.push(rel(target));
  }
  return found;
}

const FILES = sources(SRC);
const GRAPH = new Map(FILES.map((file) => [rel(file), staticImports(file)]));

/** Vše, kam se z `roots` dojde po statických importech (včetně kořenů). */
function closure(roots) {
  const seen = new Map(); // soubor → odkud se na něj přišlo
  const queue = roots.map((root) => [root, null]);
  while (queue.length > 0) {
    const [file, from] = queue.shift();
    if (seen.has(file)) continue;
    seen.set(file, from);
    for (const next of GRAPH.get(file) ?? []) queue.push([next, file]);
  }
  return seen;
}

/** Cesta importů od kořene k souboru — do hlášky testu. */
function trail(seen, file) {
  const steps = [];
  for (let at = file; at !== null; at = seen.get(at)) steps.unshift(at);
  return steps.join(' → ');
}

const isMainApp = (file) => MAIN_APP.includes(file) || MAIN_APP_DIRS.some((dir) => file.startsWith(dir));
/** Komponenta miniaplikace: soubor v podadresáři `miniApps/`. */
const isMiniAppComponent = (file) => /^miniApps\/[^/]+\//.test(file);

test('čtení importů: statický ano, dynamický a zakomentovaný ne', () => {
  assert.ok(GRAPH.get('main.js').includes('App.svelte'), 'main.js importuje App.svelte');
  assert.ok(GRAPH.get('components/layout/AppShell.svelte').includes('components/shells/index.js'));
  // App.svelte načítá oba obaly dynamicky — hranu to tvořit nesmí.
  const app = GRAPH.get('App.svelte');
  assert.ok(!app.includes('components/layout/AppShell.svelte'), 'AppShell je v App.svelte dynamický import');
  assert.ok(!app.includes(HOST), 'hostitel je v App.svelte dynamický import');
  assert.ok(app.includes('components/auth/LoginScreen.svelte'), 'přihlášení zůstává statické');
});

test('hlídané soubory hlavní aplikace existují', () => {
  for (const file of [...MAIN_APP, HOST, REGISTRY]) {
    assert.ok(GRAPH.has(file), `${file} chybí — test by nic nehlídal`);
  }
  assert.ok([...GRAPH.keys()].some((file) => file.startsWith(MAIN_APP_DIRS[0])));
});

test('hostitel a miniaplikace nedosáhnou na hlavní aplikaci', () => {
  const roots = [HOST, ...[...GRAPH.keys()].filter((file) => file.startsWith('miniApps/'))];
  const seen = closure(roots);
  const hits = [...seen.keys()].filter(isMainApp).map((file) => trail(seen, file));
  assert.deepEqual(hits, [], `miniaplikace by s sebou nesla hlavní aplikaci:\n${hits.join('\n')}`);
});

test('vstup aplikace nedosáhne na hlavní aplikaci ani na miniaplikace staticky', () => {
  const seen = closure(['main.js']);
  const hits = [...seen.keys()]
    .filter((file) => isMainApp(file) || file === HOST || isMiniAppComponent(file))
    .map((file) => trail(seen, file));
  assert.deepEqual(hits, [], `vstupní chunk by nesl, co má být zvlášť:\n${hits.join('\n')}`);
});

test('komponenty miniaplikací vstupují do buildu jen z registru', () => {
  const hits = [];
  for (const [file, imports] of GRAPH) {
    if (isMiniAppComponent(file)) continue;
    for (const target of imports) {
      if (isMiniAppComponent(target)) hits.push(`${file} → ${target}`);
    }
  }
  assert.deepEqual(hits, [], `komponentu miniaplikace smí načíst jen registr dynamickým importem:\n${hits.join('\n')}`);
});

test('registr načítá komponenty jen dynamicky', () => {
  const text = stripComments(readFileSync(join(SRC, REGISTRY), 'utf8'));
  const keys = [...text.matchAll(/^\s*([a-z][a-zA-Z0-9]*):\s*\(\)\s*=>\s*import\(\s*['"]\.\/([^'"]+)['"]\s*\)/gm)];
  for (const [, key, target] of keys) {
    assert.ok(target.startsWith(`${key}/`), `komponenta '${key}' má ležet v miniApps/${key}/, ne v ${target}`);
    assert.ok(GRAPH.has(`miniApps/${target}`), `miniApps/${target} neexistuje`);
  }
  // Každý adresář miniaplikace má v registru svůj klíč.
  const dirs = new Set([...GRAPH.keys()].filter(isMiniAppComponent).map((file) => file.split('/')[1]));
  assert.deepEqual([...dirs].sort(), keys.map(([, key]) => key).sort());
});
