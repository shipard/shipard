// Kontrola rozdělení hotového buildu aplikace (#184 U9): miniaplikace
// nestahuje hlavní aplikaci a hlavní aplikace nestahuje miniaplikace.
//
// Graf statických importů ve zdroji hlídá `tests/Unit/miniAppImports.test.mjs`.
// Tady se čte až výsledek v `public/app/assets/`, protože prohlížeč stahuje
// i to, co se nikdy nespustí: Vite dává každému dynamickému importu seznam
// chunků k **přednačtení** a skládá ho až po minifikaci. Dva dynamické
// importy, které minifikátor sloučí do jednoho výrazu, dostanou jeden
// společný seznam — a miniaplikace přednačte celý chunk hlavní aplikace,
// aniž by ho graf importů kdy obsahoval.
//
// Pro každý vstup strany miniaplikací (`MiniAppHost-*` a komponenty
// miniaplikací z registru) se spočítá, co prohlížeč stáhne: chunk sám, jeho
// statické importy a seznam přednačítání u jeho dynamického importu.
// Chunk `AppShell-*` v tom být nesmí; a co stáhne hlavní aplikace, nesmí
// obsahovat hostitele ani komponentu miniaplikace.
//
//   node scripts/check-chunks.mjs          (běží na konci `npm run build:app`)

import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..');
const ASSETS = join(ROOT, '..', 'public', 'app', 'assets');
const REGISTRY = join(ROOT, 'src', 'miniApps', 'index.js');

function fail(message) {
  console.error(`✗ chunky: ${message}`);
  process.exit(1);
}

if (!existsSync(ASSETS)) fail(`build nenalezen (${ASSETS}) — nejdřív \`npm run build:app\``);

const chunks = new Map(
  readdirSync(ASSETS).filter((name) => name.endsWith('.js')).map((name) => [name, readFileSync(join(ASSETS, name), 'utf8')]),
);
const named = (prefix) => [...chunks.keys()].filter((name) => name.startsWith(`${prefix}-`));

/** Statické importy chunku: `from"./x.js"` i holé `import"./x.js"`. */
function staticImports(name) {
  const text = chunks.get(name) ?? '';
  return [...text.matchAll(/(?:from|import)\s*"\.\/([^"]+\.js)"/g)].map((m) => m[1]);
}

/** Seznam `__vite__mapDeps` chunku (jen `.js`, bez adresáře). */
function depTable(name) {
  const match = (chunks.get(name) ?? '').match(/__vite__mapDeps=[^;]*?m\.f=(\[[^\]]*\])/);
  return match ? JSON.parse(match[1]).map((file) => file.replace(/^assets\//, '')) : [];
}

/**
 * Dynamické importy chunku: cíl a soubory, které Vite s ním přednačte.
 * Čte se nejbližší seznam za importem — u dvou importů sloučených do
 * jednoho výrazu je to pro oba tentýž, a právě to má kontrola chytit.
 */
function dynamicImports(name) {
  const text = chunks.get(name) ?? '';
  const table = depTable(name);
  const found = [];
  for (const match of text.matchAll(/import\("\.\/([^"]+\.js)"\)/g)) {
    const rest = text.slice(match.index + match[0].length, match.index + match[0].length + 400);
    const deps = rest.match(/^[^;{}]*?__vite__mapDeps\(\[([\d,]*)\]\)/);
    const preload = deps
      ? deps[1].split(',').filter((i) => i !== '').map((i) => table[Number(i)]).filter((file) => file?.endsWith('.js'))
      : [];
    found.push({ target: match[1], preload });
  }
  return found;
}

/** Vše, co se stáhne se vstupem: statické importy do hloubky. */
function staticClosure(roots) {
  const seen = new Set();
  const queue = [...roots];
  while (queue.length > 0) {
    const name = queue.pop();
    if (seen.has(name) || !chunks.has(name)) continue;
    seen.add(name);
    queue.push(...staticImports(name));
  }
  return seen;
}

/** Co prohlížeč stáhne, když `from` dynamicky naimportuje `target`. */
function downloaded(from, target) {
  const entry = dynamicImports(from).find((item) => item.target === target);
  if (!entry) fail(`${from} dynamicky neimportuje ${target}`);
  return staticClosure([target, ...entry.preload]);
}

const index = named('index');
const host = named('MiniAppHost');
const shell = named('AppShell');
if (index.length !== 1 || host.length !== 1 || shell.length !== 1) {
  fail(`čekám právě jeden chunk index, MiniAppHost a AppShell — mám ${index.length}, ${host.length}, ${shell.length}`);
}

// Komponenty miniaplikací podle registru: `klíč: () => import('./klíč/Název.svelte')`.
const registry = readFileSync(REGISTRY, 'utf8');
const components = [...registry.matchAll(/^\s*[a-z][a-zA-Z0-9]*:\s*\(\)\s*=>\s*import\(\s*'\.\/[^/']+\/([A-Za-z0-9]+)\.svelte'\s*\)/gm)].map((m) => m[1]);
const componentChunks = components.map((component) => {
  const found = named(component);
  if (found.length !== 1) fail(`komponenta miniaplikace ${component} nemá vlastní chunk`);
  return found[0];
});

const problems = [];
const isMiniAppSide = (name) => name === host[0] || componentChunks.includes(name);

// 1. Vstupní chunk nesmí nic z obou stran nést staticky.
for (const name of staticClosure(index)) {
  if (name === shell[0] || isMiniAppSide(name)) problems.push(`vstupní chunk staticky importuje ${name}`);
}

// 2. Miniaplikace: hostitel a každá komponenta bez chunku hlavní aplikace.
const hostDownload = downloaded(index[0], host[0]);
if (hostDownload.has(shell[0])) problems.push(`s hostitelem miniaplikací se stahuje ${shell[0]}`);
for (const chunk of componentChunks) {
  if (downloaded(host[0], chunk).has(shell[0])) problems.push(`s miniaplikací ${chunk} se stahuje ${shell[0]}`);
}

// 3. Hlavní aplikace bez hostitele a bez komponent miniaplikací.
for (const name of downloaded(index[0], shell[0])) {
  if (isMiniAppSide(name)) problems.push(`s hlavní aplikací se stahuje ${name}`);
}

if (problems.length > 0) {
  fail(`${problems.join('; ')} — viz docs/mini-apps.md → Rozdělení buildu`);
}
console.log(`✓ chunky: hostitel a komponenty miniaplikací (${componentChunks.length}) bez ${shell[0]}, hlavní aplikace bez miniaplikací`);
