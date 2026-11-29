# Nápověda a moduly zdroje dat — stránky nezapnutých doplňků (#178 bod 3, D13)

**Stav:** naplánováno — rozhodnutí #178 D13 a upřesnění U10–U13 schválená; dělá se před `tasks/addons-settings-page.md`

> Task pro Claude Code (2 commity). Design: issue #178, komentář „Bod 3 —
> nápověda podle aktivních modulů“. Nahrazuje #170 D7 v části o asistentovi
> („nabídne jen tam, kde je modul aktivní“). Dělá se **před**
> `tasks/addons-settings-page.md` — zavádí hlavičku `modules:` na
> `HelpPage`, její kontrolu a lokalizované názvy modulů, na kterých stojí
> odkazy na nápovědu ze stránky Doplňky.

## Kontext

- **Kdo nápovědu čte:** člověk na GitHubu (rozcestník `help/README.md` je
  generovaný statický soubor), asistent nástroji `help_search`
  a `help_get_page` (`modules/core/help/src/Mcp/`, registrace
  v `public/index.php` → `buildMcpRegistry()`). Čtečku nápovědy aplikace
  nemá — filtr podle zdroje dat se tedy týká jen asistenta.
- **Hlavička `modules:`** je jen na stránkách Evidence tržeb
  (`modules: [economy.salesRegistration]`); stránky Budov ji nemají.
  `HelpLibrary::parse()` ani `scripts/help-index.py` ji nečtou.
- **Proč neskrývat:** stránka nezapnutého doplňku obsahuje i návod, jak ho
  zapnout (`help/evidence-trzeb/registrace-a-certifikat.md` začíná
  oddílem Zapnutí doplňku). Skrytá by chyběla právě ve zdroji dat, kde se
  na zapnutí někdo ptá.
- **Kontext nástroje:** `McpInvocationContext` nese spojení, tabulky
  a `ConfigRuntime`, ne aktivní moduly. Nástroje, které potřebují víc,
  dostávají závislosti konstruktorem v `buildMcpRegistry()` (vzor
  `FeedCardsTool`, `ReportToolSupport`); `$resolved->config` je
  `DataSourceConfig` zdroje dat. Aktivní moduly zjišťují loadery
  `ModuleResolver::resolve($allModules, $config->getModules(), $errors)`
  (vzor `src/Api/TableLoader.php`).
- **Názvy modulů:** `ModuleDefinition` nese jen holé `name`
  a `description`; `name:cs` a další varianty čte z `module.jsonc` jen
  `ModulesIndex::localized()`.

## Rozhodnutí (#178)

- **D13** — Stránky nápovědy s hlavičkou `modules:` asistent najde ve
  všech zdrojích dat. Když některý z uvedených modulů ve zdroji dat
  aktivní není, nese výsledek `help_search` i `help_get_page` poznámku,
  který doplněk zapnutý není a že ho zapíná administrátor na stránce
  Doplňky. Nástroj modelu řekne, ať funkci nepopisuje jako dostupnou
  a nabídne zapnutí. Pořadí výsledků se nemění. Odkazy ze stránky Doplňky
  vedou na GitHub vždy. Nahrazuje #170 D7 v části „asistent ji nabídne
  jen tam, kde je modul aktivní“.

## Upřesnění (potvrzená)

- ✓ **U10** — Stránka platí, když jsou aktivní **všechny** moduly
  z `modules:`; poznámka vyjmenuje ty, které aktivní nejsou. U doplňku:
  „Doplněk **X** v tomto zdroji dat zapnutý není — zapíná ho administrátor
  v Nastavení aplikace → Aplikace → Doplňky.“ U modulu jiného druhu jen
  „Modul **X** v tomto zdroji dat není.“ (bez rady).
- ✓ **U11** — Když aktivní moduly nejde určit (chyba resolveru, nečitelný
  `main.json`), nástroje poznámky nepřidají a zalogují varování —
  nápověda zůstane použitelná.
- ✓ **U12** — Položka výsledku `help_search` nese `inactiveModules`
  (`id`, `name`, `kind`) a poznámku na začátku textu položky;
  `help_get_page` dá poznámku na začátek textu stránky. Skóre ani pořadí
  se nemění.
- ✓ **U13** — `ModuleDefinition` dostane lokalizované názvy a popisy (dnes je
  čte jen `ModulesIndex`) — #178 U7; poznámky asistenta jsou česky jako
  ostatní texty nástrojů nápovědy, název modulu tedy v `cs`.

## Před implementací přečti

- `docs/help-authoring.md` §3 (hlavička), §6 (kontrola), §7 (asistent)
- `modules/core/help/src/HelpLibrary.php`, `HelpPage.php`,
  `Mcp/HelpSearchTool.php`, `Mcp/HelpGetPageTool.php`,
  `tests/Unit/Module/Core/Help/` (testy nad skutečným `help/` — záměrně
  bez fixtures)
- `public/index.php` → `buildMcpRegistry()`, `src/Api/Mcp/McpInvocationContext.php`,
  `src/Api/Mcp/FeedCardsTool.php` (závislost konstruktorem)
- `src/Core/Module/ModuleDefinition.php`, `ModuleResolver.php`,
  `ModulesIndex.php` (`localized()`), `ModuleKind.php`, `src/Api/TableLoader.php`
- `scripts/help-index.py` (`parse_page`, `nav_agendas` — čtení
  `module.jsonc`), `modules/core/chat/config/settings.jsonc` (`systemPrompt`)

## 1. Hlavička `modules:` a názvy modulů (U10, U13)

- `HelpPage` nese `modules` (seznam id); `HelpLibrary::parse()` ji čte
  stejně jako `related`.
- `scripts/help-index.py --check`: každé id v `modules:` je existující
  modul v `modules/*/*/module.jsonc` (překlep = chyba commitu).
- Stránky `help/budovy/*.md` dostanou `modules: [facility.buildings]`.
- `ModuleDefinition` dostane lokalizované názvy a popisy (`name:<jazyk>`,
  `description:<jazyk>`) a metodu pro název v jazyce s fallbackem
  požadovaný → `en` → holé pole (`docs/modules.md` kap. 3);
  `ModulesIndex` přejde na ni, ať je čtení jedno.
- `docs/help-authoring.md` §3: klíč `modules` v tabulce hlavičky (kdy ho
  dát — stránka, která popisuje jen funkci doplňku nebo modulu mimo
  `install.base`).
- **Testy:** parse `modules`, lokalizovaný název s fallbackem, kontrola
  `help-index.py` s neexistujícím id (vzor stávajících kontrol skriptu,
  pokud testy má; jinak ručně ověřit `--check` s dočasně rozbitou
  stránkou, necommitovat).

Commit 1 (`feat(help): hlavička modules na stránkách nápovědy, lokalizované názvy modulů (#178 U10, U13)`).

## 2. Poznámka o nezapnutém doplňku v nástrojích (D13, U10–U12)

- Malý objekt s aktivními moduly zdroje dat a definicemi (id → název `cs`,
  druh) — staví ho `buildMcpRegistry()` z `$resolved->config` stejným
  resolverem jako loadery, předá oběma nástrojům konstruktorem. Bez něj
  (testy, chyba resolveru — U11) nástroje fungují jako dnes.
- `HelpSearchTool`: položka s neaktivním modulem nese `inactiveModules`
  a text položky začíná poznámkou (U10, U12); pořadí a skóre beze změny.
- `HelpGetPageTool`: poznámka na začátku `text` stránky a
  `inactiveModules` v položce.
- Popis obou nástrojů: stránka s poznámkou popisuje doplněk, který tady
  zapnutý není — funkci nepopisuj jako dostupnou; když se uživatel ptá, jak
  ji získat, řekni, kdo a kde doplněk zapne. Do `systemPrompt` chatu jen
  pokud bez toho model poznámku v testu ignoruje (prompt drž krátký).
- **Testy** (`tests/Unit/Module/Core/Help/Mcp/HelpToolsTest.php`): stránka
  Evidence tržeb ve zdroji dat bez doplňku má poznámku a `inactiveModules`
  v hledání i u celé stránky; se zapnutým doplňkem nic; stránka bez
  `modules:` nic; neurčitelné moduly = žádná poznámka; pořadí výsledků
  stejné jako bez kontextu.
- **Dokumentace:** `docs/help-authoring.md` §7 (poznámka, D13 místo #170
  D7), `docs/modules.md` §9 → Dokumentace doplňku (stránka doplňku nese
  `modules:`, asistent ji najde všude s poznámkou),
  `modules/economy/salesRegistration/docs/sales-registration.md` § 8
  bod 3 jako vyřešený; `**Stav:**` tasku, `python3 scripts/tasks-index.py`.

Commit 2 (`feat(help): asistent označí stránky nezapnutých doplňků (#178 D13)`).

## Hotovo když

- [ ] `HelpPage` nese `modules`; `help-index.py --check` odmítne neexistující
      id; stránky Budov mají hlavičku
- [ ] `ModuleDefinition` vrací název a popis v jazyce s fallbackem;
      `ModulesIndex` na tom staví, rozcestník `modules/README.md` beze změny
- [ ] `help_search` i `help_get_page` ve zdroji dat bez doplňku označí jeho
      stránky poznámkou a `inactiveModules`; se zapnutým doplňkem,
      u stránky bez `modules:` a při neurčitelných modulech beze změny;
      pořadí výsledků beze změny — testy
- [ ] dokumentace podle kroku 2, `help-index.py --check`
      a `tasks-index.py --check` projdou
- [ ] cílené testy zelené, celá sada PHPUnit lokálně zelená

## Implementační poznámky

(doplní implementace)
