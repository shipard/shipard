// Registr komponent miniaplikací (#184 U9): klíč `component` z deklarace
// `miniApps` v `module.jsonc` → líné načtení komponenty. Vzor
// `components/shells/index.js`, jen s dynamickým importem — každá
// miniaplikace je vlastní chunk a stáhne se, až když ji někdo otevře.
//
// Komponenta dostává props `app` (`{id, name, icon, component}`) a `api`
// (`{read(operace, parametry), write(operace, tělo)}` — vlastní endpointy
// miniaplikace). Hlavní aplikaci (AppShell, Sidebar, ContentArea, shelly)
// neimportuje — hlídá `tests/Unit/miniAppImports.test.mjs`.
//
// Nová miniaplikace = adresář `miniApps/<klíč>/` + řádek tady
// (docs/mini-apps.md → Jak přidat miniaplikaci).
export const miniAppComponents = {
  clock: () => import('./clock/Clock.svelte'),
  pos: () => import('./pos/Pos.svelte'),
};

/**
 * Načte komponentu miniaplikace podle klíče z deklarace.
 *
 * @param {string} key
 * @returns {Promise<import('svelte').Component>|null} `null` = build takovou komponentu nemá
 */
export function loadMiniAppComponent(key) {
  const load = Object.hasOwn(miniAppComponents, key) ? miniAppComponents[key] : null;
  return load ? load().then((module) => module.default) : null;
}
