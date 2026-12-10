# Task: Úkoly — přestavba na úkoly s komentáři, řešitelem a časovou osou (#199, fáze 1)

**Stav:** hotovo — implementováno 2026-12-09 v pěti krocích (odchylky na konci); ručně proklikáno 2026-12-09 (seznam, založení, osa, stavy, Přeřadit, telefon, tmavý vzhled); úpravy z prokliku v `tasks/tasks-rebuild-phase1-fixes.md` (#199 D19, D20)

**Issue:** #199 (D1–D12 v popisu, D13–D18 v komentáři), návaznost #192 (editor
a blok `markdown`), #172 (akce záznamu), #136 D21 (přílohy ve vlastním tabu)

**Cíl:** Modul Úkoly (`tasks.core`) se z nepoužívaného to-do listu přestaví
na úkoly po vzoru GitHub issues. Úkol má pořadové číslo, řešitele, termín,
popis v Markdownu a v detailu **časovou osu** s komentáři a systémovými
událostmi; komentuje se přímo v detailu. Stavy jsou jen Otevřený, Vyřešený
a Uzavřený bez řešení — bez konceptu a bez koše. Modul zůstává modulem jádra
se stejným ID, položkou v navigaci i závislostí v `install.base` (D11).

## Před implementací přečti

- issue #199 — popis (D1–D12) a komentář s D13–D18
- `modules/tasks/core/` celý (README, `module.jsonc`, tabulka, configy,
  `TaskDocument`, `TasksForm`, `TasksViewer`) — tohle se přestavuje
- `docs/doc-states.md` § 4–5, § 9 (`DocStateConfig`, viewGroup, přechody)
- `docs/document-system.md` § 3 (hooky `beforeSave` / `afterPersist` /
  `afterSave`, `trackStateChange`), § 13 (tok `saveDocument`, `created_by`)
- `docs/modules.md` → Pole `recordActions` (rozhraní `RecordAction`,
  pole dialogu `RecordActionField::select()`), Pole `provisioners`
- `docs/frontend.md` → Formát detail panelu (druhy obsahu), Akce detailu;
  `src/Core/Viewer/Detail/DetailContent.php` (seznam typů, kontraktní testy)
- `docs/markdown.md`, `docs/table-definitions.md` → `format: markdown`;
  `src/Core/Markdown/MarkdownEscaper.php`
- `docs/edit-forms.md` → Toolbar formuláře (`FormStateBar`), kap. 19
  (race po Uložit nového záznamu)
- kód viewer/form: `src/Core/Viewer/TableViewer.php` (`getViewGroups()`
  s objekty `{id, label}`, `getFilters()`, `buildViewGroupFilter()`),
  `frontend/src/components/viewer/Viewer.svelte` (`handleFormSaved`,
  `fetchDetail`), `ViewerDetail.svelte` (snippet `viewerBlock` — druhy
  obsahu vázané na viewer), `ViewerFilters.svelte`,
  `frontend/src/components/form/FormStateBar.svelte`, `FormEditor.svelte`,
  `src/Core/Form/FormDefinition.php`
- vzory: `modules/core/system/src/ActiveUsersOptions.php` (nabídka
  uživatelů do selectu), `modules/economy/salesRegistration/src/Actions/`
  (akce záznamu s dialogem), `src/Api/Controller/AlertsController.php`
  + `Router::resolveAlertsRoute()` + `dispatchAlerts()` v `public/index.php`
  (malý controller s vlastními routami),
  `modules/economy/accbal/src/LedgerViewer.php` (viewGroups s popisky
  z backendu), `src/Core/Prints/Texts/` / `modules/core/prints/src/Upgrade/`
  (jednorázový převod v `ds-upgrade`, #192 D15)
- `help/co-shipard-umi.md` (řádek Úkoly), `docs/help-authoring.md`

## Rozhodnutí k designu (potvrzená 2026-12-09, #199)

- ✓ **D1** Jeden pojem — nové úkoly nahradí stávající Úkoly.
- ✓ **D2** Název v UI zůstává „Úkoly“.
- ✓ **D3** Záznam: pořadové číslo v rámci zdroje dat, název, popis
  v Markdownu, stav, autor, jeden řešitel, nepovinný termín, datum
  vytvoření, změny a uzavření; přílohy přes `core.attachments`. Priority
  a štítky ne.
- ✓ **D4** Stavy Otevřený → Vyřešený / Uzavřený bez řešení; **bez konceptu
  a bez koše**. Úkol vzniká rovnou otevřený. Kdo má úkol na stole, říká
  řešitel. Uzavřené stavy jdou znovu otevřít.
- ✓ **D5** Komentáře ve vlastní tabulce (autor, čas, Markdown, příznak
  „upraveno“; vlastní komentář jde upravit). Detail = časová osa, nejstarší
  nahoře, popis jako první položka, pole pro komentář dole; v ose i události
  (přiřazení, termín, uzavření, znovuotevření). Komentuje se v detailu;
  Komentovat a „Uzavřít jako vyřešené“ / s textem „Komentovat a uzavřít“.
- ✓ **D6** Vazba na záznam je 2. fáze — **v tomto tasku není**.
- ✓ **D7** Výchozí záložka Otevřené; údaje v detailu vpravo (řešitel
  s Přeřadit, termín, autor, data). Widget na dashboardu — viz U1.
- ✓ **D8** Všichni uživatelé vidí vše a smí zakládat, komentovat,
  přeřazovat, uzavírat. Žádná práva.
- ✓ **D9** Stávající viewer: záložky Otevřené / Uzavřené / Vše s popisky
  z backendu, filtry Řešitel a Vytvořené mnou, bez počtů v záložkách.
- ✓ **D10** Odznak v navigaci ani karty na dashboardu se nedělají.
- ✓ **D11** Přestavba na místě, převod pokusných záznamů v `ds-upgrade`:
  Nový / V práci / Pozastaveno → Otevřený, Hotovo → Vyřešený, Smazáno →
  Uzavřený bez řešení.
- ✓ **D12** Nový úkol: tlačítko **Založit úkol** (popisek ze serveru), bez
  „Přidat a pokračovat“; po založení se formulář zavře a v seznamu se
  vybere nový úkol. Existující úkol: Uložit + přechody stavů.
- ✓ **D13** Komentáře se nemažou; autor svůj upraví, příznak „upraveno“,
  bez historie verzí.
- ✓ **D14** Jedna tabulka osy pro komentáře i události; události zapisuje
  dokument úkolu při uložení (řešitel, termín, stav); úprava názvu
  a popisu se nezapisuje.
- ✓ **D15** Číslo = nejvyšší + 1 při založení, unikátní index, při kolizi
  se výpočet zopakuje; převod očísluje pokusné záznamy podle vzniku.
- ✓ **D16** Komentování a uzavírání z detailu přes vlastní API; „Komentovat
  a uzavřít“ je jedno volání v jedné transakci.
- ✓ **D17** Přeřadit = akce záznamu s dialogem (výběr uživatele včetně
  Nepřiřazeno).
- ✓ **D18** Texty událostí skládá server z konfigurace.

## Upřesnění pro implementaci

### U1 — Widget Úkolů na dashboardu neexistuje (D7)

Dashboard dnes žádný widget Úkolů nemá (feed nahradil widgety; nápověda
v `help/co-shipard-umi.md` výslovně píše, že úkoly na Dashboard nechodí).
Bod D7 „widget ukáže úkoly přiřazené mně“ proto v této fázi **nic nedělá**
— úkoly na dashboardu přijdou s D10 (karty v K vyřízení). Zmínku
„+ tasks widget pod ním“ v `CLAUDE.md` → Frontend — Dashboard oprav (je
zastaralá).

### U2 — Stavy (D4)

`config/docStatesTasks.jsonc` nahraď:

| docState | Název (cs / en) | stateStyle | mainState | viewGroup | readOnly | goto |
|---|---|---|---|---|---|---|
| 10 | Otevřený / Open | `confirmed` | 1 | `active` | 0 | 40, 70 |
| 40 | Vyřešený / Resolved | `done` | 4 | `archive` | 1 | 10 |
| 70 | Uzavřený bez řešení / Closed — not planned | `archive` | 5 | `archive` | 1 | 10 |

- Akce (`actionName`): 10 „Znovu otevřít“ / „Reopen“, 40 „Uzavřít jako
  vyřešené“ / „Close as resolved“, 70 „Uzavřít bez řešení“ / „Close as not
  planned“. 70 má `mobileKebab: 1`.
- `confirmed` záměrně: otevřený úkol je běžný stav, řádek bez proužku
  (`docs/design-system.md` → Doc-state systém). Žádný nový styl.
- Uzavřený úkol je jen ke čtení (název, popis, termín), ale **komentovat
  ho jde** (jako na GitHubu) — pole pro komentář v detailu zůstává, místo
  „Uzavřít…“ nabízí „Znovu otevřít“. Přeřadit jen u otevřeného.
- `closed_at` nastaví dokument při přechodu do 40 / 70, při návratu do 10
  ho vymaže.

### U3 — Datový model (D3, D11, D14, D15)

**`tasks_core_tasks`** (tableId 406 beze změny):

- nové sloupce: `number` (`int`, nullable — vyplní se v `afterPersist`,
  U5), `assignee` (`int`, nullable, `reference: core_system_users`),
  `closed_at` (`datetime`, nullable, `system: true`)
- `description` dostane `"format": "markdown"` (#192 D5) — formulář z toho
  sám odvodí editor
- `priority` z definice **vypusť** (a `config/priorities.jsonc` smaž).
  Synchronizace schématu sloupce nemaže, v databázi zůstane jako
  nepoužívaný nullable sloupec — to je v pořádku, nic ho nečte.
- indexy: unikátní `uq_number` (`number`); `idx_doc_state` přestav na
  (`docStateMain`, `id`); nový `idx_assignee` (`assignee`, `docStateMain`)
- `displayPattern` → `#{number} {title}` (ověř, že pattern s literálem
  funguje; jinak nech `{title}`)

**`tasks_core_timeline`** (nová; tableId přiděl `shpd-server next-table-id`):

| Sloupec | Typ | Pozn. |
|---|---|---|
| `id` | int, PK, AI | |
| `task` | int, NOT NULL, reference `tasks_core_tasks` | |
| `kind` | enumString(10), NOT NULL | `comment` \| `event`, cfgItem `tasks.core.timelineKinds` |
| `event` | enumString(20), nullable | jen u `event`: `assigned`, `unassigned`, `dueDate`, `dueDateCleared`, `resolved`, `notPlanned`, `reopened` |
| `author` | int, nullable, reference `core_system_users` | `CurrentUser::id()`; CLI/cron = NULL |
| `created` | datetime, NOT NULL | |
| `text` | text, nullable, `format: markdown` | jen komentář |
| `edited` | datetime, nullable | čas poslední úpravy komentáře (D13) |
| `data` | json, nullable | údaje události: `{"assignee": 12}`, `{"dueDate": "2026-12-12"}` — **id a hodnoty, ne texty** (texty skládá server při čtení, D18) |

Index `idx_task_created` (`task`, `created`, `id`). Tabulka bez docStates,
bez vlastního vieweru a formuláře (`hideFromNavigation` jako
`core_alerts_check_states`). Zápisy jdou jen přes službu (U6) a dokument
úkolu (U4) — **ne přes generický CRUD**: ověř, že `CrudController` /
`FormController` k tabulce bez formuláře nepustí zápis; když ano, zablokuj
ho stejně jako u jiných systémových tabulek.

### U4 — Události v `TaskDocument` (D14)

- `beforeSave`: nejdřív `trackStateChange()`, pak si do privátní vlastnosti
  ulož rozdíl proti `$originalData` pro `assignee`, `due_date` a stav
  (u insertu: řešitel vyplněný při založení = událost `assigned`; termín
  při založení událost **není**, je vidět v údajích). Nastav / vymaž
  `closed_at` (U2).
- `afterPersist` (uvnitř transakce): zapiš události do osy — jedna řádka
  na změnu, `author = CurrentUser::id()`. Pořadí v rámci jednoho uložení:
  řešitel, termín, stav.
- Validace: `title` povinný do 200 znaků, `assignee` musí být existující
  aktivní uživatel (nebo NULL; stávající neaktivní hodnota projde),
  `due_date` datum. Priority z validace pryč.
- Uložení, které nic z toho nemění (oprava popisu), osu nemění.

### U5 — Pořadové číslo (D15)

V `afterPersist` při insertu: `SELECT COALESCE(MAX(number), 0) + 1 FROM
tasks_core_tasks FOR UPDATE` (zamykající čtení vidí potvrzená data
a serializuje souběžné zakládání) → `UPDATE … SET number = %i WHERE id =
%i`. Unikátní index je pojistka: při chybě duplicitního klíče výpočet
jednou zopakuj (chyba příkazu v MariaDB transakci nezruší), při druhé
selže uložení. Číslo se nikdy nemění ani nepřečísluje.

### U6 — Komentáře a uzavírání z detailu (D5, D13, D16)

Služba `Shipard\Module\Tasks\Core\TaskComments` (modul) a controller
`src/Api/Controller/TasksController.php` (routy v `Router.php`
`/_tasks/…`, dispatch v `public/index.php`, vzor alerts):

- `POST /_tasks/tasks/{id}/comments` — tělo `{text?: string, close?:
  "resolved"|"notPlanned", reopen?: bool}`.
  - prázdný `text` bez `close` / `reopen` → 422 (`_form`)
  - `text` → vloží komentář; `close` → přechod do 40 / 70 přes
    `TableGateway::saveDocument` s externí transakcí (`setExternalTransaction`),
    takže událost i `closed_at` zapíše dokument (U4); `reopen` → přechod do 10
  - vše v **jedné transakci** (D16); přechod respektuje `goto` z docStates
    (neplatný přechod → 422)
  - komentovat jde i uzavřený úkol (U2)
- `PATCH /_tasks/comments/{commentId}` — `{text}`; jen autor komentáře
  (jinak 403), jen `kind = comment`, prázdný text → 422; nastaví `edited`
- odpověď obou: `{ok: true}`; frontend si pak znovu načte detail
- přístup jako viewer (`TableAccessGuard` nad `tasks_core_tasks`),
  `ReadOnlyPolicy` mutace odmítne; log `ErrorLogger::info('Task comment')`
  bez textu komentáře
- popis v `docs/rest-api.md`

### U7 — Detail: nový druh obsahu `task-timeline` (D5, D7, D18)

Přidej `task-timeline` do `DetailContent::TYPES` (ne do `SHARED_TYPES` —
je vázaný na viewer, jako `proposal` nebo `document`) a popiš ho v
`docs/frontend.md` → Formát detail panelu. Tvar:

```jsonc
{
  "type": "task-timeline",
  "taskId": 14,
  "items": [
    // první položka je vždy popis úkolu
    { "id": "description", "kind": "description", "author": "Petr Svoboda",
      "initials": "PS", "at": "2026-12-02T10:14:00", "atText": "2. 12. 10:14",
      "text": "…markdown…", "label": "popis úkolu" },
    { "id": 51, "kind": "comment", "author": "Jana Horáková", "initials": "JH",
      "at": "…", "atText": "3. 12. 9:40", "text": "…markdown…",
      "edited": false, "canEdit": false },
    { "id": 52, "kind": "event", "icon": "user", "author": "Jana Horáková",
      "atText": "4. 12. 8:56", "text": "řešitel: Petr Svoboda" }
  ],
  "composer": {
    "canComment": true,
    "actions": [
      { "id": "close", "close": "resolved", "label": "Uzavřít jako vyřešené",
        "labelWithText": "Komentovat a uzavřít" }
      // u uzavřeného: { "id": "reopen", "reopen": true, "label": "Znovu otevřít" }
    ],
    "submitLabel": "Komentovat",
    "placeholder": "Napište komentář…"
  },
  "aside": { "type": "properties", … }   // údaje vpravo, sdílený blok
}
```

- Všechny popisky a texty událostí jsou ze serveru (katalog
  `tasks.core.viewerDetailLabels`, D18). **Texty událostí bez rodu** —
  server nezná pohlaví uživatele: jméno autora tučně a za ním neutrální
  věta („řešitel: Petr Svoboda“, „řešitel odebrán“, „termín: 12. 12. 2026“,
  „termín odebrán“, „uzavřeno jako vyřešené“, „uzavřeno bez řešení“,
  „znovu otevřeno“). Ikony: `user`, `calendar`, `check`, `circle-slash`
  (nebo nejbližší z `icons.js`), `rotate`.
- `canEdit` = komentář aktuálního uživatele.
- `aside` = `properties` se skupinou: Řešitel (nebo „Nepřiřazeno“), Termín,
  Založil, Vytvořeno, Změněno, Uzavřeno (jen uzavřený).
- Osa se načítá celá (desítky položek), bez stránkování.

Frontend: komponenta `frontend/src/components/tasks/TaskTimeline.svelte`
a `api/tasks.js`; `ViewerDetail.svelte` ji kreslí ve snippetu
`viewerBlock` pro `task-timeline` a po úspěšném odeslání volá `onRefresh`.

- rozvržení podle návrhu: osa vlevo (`flex: 999 1 440px`), `aside` vpravo
  (`flex: 1 1 200px`), na úzkém panelu se `aside` zalomí **nad** osu
  (`flex-wrap: wrap-reverse`)
- komentář = avatar s iniciálami (vzhled `docs/design-system.md` § 7)
  + rámeček s hlavičkou (autor · čas · „upraveno“) a tělem přes
  `MarkdownView`; popis úkolu má rámeček v `primary-soft`
- událost = malá ikona na svislé lince osy + text `meta` velikosti
- vlastní komentář: menu ⋮ → Upravit → v místě `MarkdownEditor`
  s Uložit / Zrušit
- pole pro komentář = `MarkdownEditor` (líné načtení jako v #192), pod ním
  akce z `composer.actions` (sekundární) a Komentovat (primární, zakázané
  bez textu); tlačítko uzavření přepne popisek na `labelWithText`, když je
  rozepsaný text
- rozepsaný komentář se při přepnutí záznamu ztrácí — při pokusu přepnout
  s neprázdným polem stačí `ConfirmDialog` Zahodit / Zůstat, pokud ho
  viewer umí napojit bez zásahu do jiných detailů; jinak vynech a zapiš
  do Odchylek
- styly jen přes tokeny (`docs/design-system.md` § 6), tmavý vzhled
  a telefon ověřit

### U8 — Detail: taby a hlavička

- `detailHeader`: titulek = název úkolu, podtitul „#14 · Založil Petr
  Svoboda 2. 12. 2026 · 4 komentáře“ (plurál přes katalog); štítek stavu
  přidá builder; štítek „Po termínu“ u otevřeného úkolu po termínu zůstává.
- taby: **Úkol** (`task-timeline`) a **Přílohy** (stávající typ
  `attachments`, #136 D21 — přílohy pak nejsou na konci osy).
- akce detailu: Upravit (otevře formulář — jako dnes) a akce záznamu
  Přeřadit (U9).

### U9 — Přeřadit (D17)

Akce záznamu `recordActions` v `module.jsonc` modulu
(`id: assign`, `table: tasks_core_tasks`), třída
`Shipard\Module\Tasks\Core\Actions\AssignAction`:

- `available()`: jen stav 10
- `describe()`: dialog „Přeřadit úkol“, jedno pole `select('assignee')`
  s volbami „Nepřiřazeno“ (hodnota `0`) + `ActiveUsersOptions` (aktuální
  řešitel předvybraný); tlačítko „Přeřadit“
- `execute()`: uloží `assignee` přes `TableGateway::saveDocument` — událost
  zapíše dokument (U4); beze změny = nic, zpráva „Řešitel se nezměnil“
  (`info`)

### U10 — Seznam (D9)

`TasksViewer`:

- `getViewGroups()` → `[{id: 'active', label: 'Otevřené'}, {id:
  'archive', label: 'Uzavřené'}]` z katalogu (záložku Vše přidá frontend)
- `getFilters()` → select `assignee` „Řešitel“ s volbami `me` „Já“, `none`
  „Nepřiřazeno“ a uživatelé (`ActiveUsersOptions::options`, hodnoty jako
  řetězce); prázdná volba frontendu = kdokoli. Checkbox `createdByMe`
  „Vytvořené mnou“. Uživatele bere z přihlášení
  (`setRecordActionUser` už viewer dostává; ověř, jinak `CurrentUser`).
- řádek: `t1` = název, číslo `#14` jako první štítek v `t2` (nebo pole
  čísla řádku, pokud `ViewerRow` umí — `tasks/viewer-row-icons-and-numbers.md`),
  dál v `t2`: řešitel (nebo „Nepřiřazeno“ tlumeně), počet komentářů
  (plurál z katalogu, jen > 0), termín / „po termínu“ (`danger`);
  `avatar` = iniciály řešitele
- řazení: otevřené podle termínu (bez termínu na konec), pak číslo sestupně;
  v záložce Uzavřené podle `closed_at` sestupně
- hledání: `title`, `description`, a `#14` / `14` přesně na `number`
- `TasksForm`: pole `title`, `description` (Markdown), `assignee` (select
  `ActiveUsersOptions::forForm`, prázdné = nepřiřazeno), `due_date`;
  hlavička formuláře bez priority

### U11 — Formulář nového úkolu (D12)

Obecné rozšíření jádra, ne kód na míru Úkolům:

- `FormDefinition` dostane nepovinné `createLabel` (→ `create_label`)
  a `closeOnCreate` (→ `close_on_create`, bool)
- `FormStateBar`: u nového záznamu s `create_label` je popisek hlavního
  tlačítka `create_label`; „Přidat a pokračovat“ se s `close_on_create`
  nenabízí
- `FormEditor`: po úspěšném **insertu** s `close_on_create` zavolá
  `onSaved` s id nového záznamu a formulář zavře (`onClose({force:
  true})`)
- `Viewer.svelte`: `handleFormSaved` s id nového záznamu ho vybere a načte
  jeho detail. Pozor na race z `docs/edit-forms.md` kap. 19 —
  `formDefaultData` neresetovat v `handleFormSaved`.
- `TasksForm`: `createLabel: 'Založit úkol'` (z katalogu), `closeOnCreate:
  true`
- popis v `docs/edit-forms.md` (toolbar formuláře)

### U12 — Převod pokusných záznamů (D11, D15)

Třída `Shipard\Module\Tasks\Core\Upgrade\TasksRebuildConversion::run():
int`, volaná z `DsUpgradeCommand` vždy, jen s aktivním `tasks.core`
(vzor #192 D15). Idempotentní podle `number IS NULL`:

1. řádky `number IS NULL` očísluj podle `created`, `id` (navazuj na
   `MAX(number)`)
2. stavy: 20, 30 → 10; 90 → 70; `closed_at = modified` (nebo `created`)
   u 40 a 70, kde je prázdné
3. `description` převeď `MarkdownEscaper::fromPlainText()` — jen u řádků
   převáděných v tomto běhu (bod 1 je značka, nikdy podruhé)

Výpis `[CONVERT] tasks: N tasks numbered` jen při N > 0. Ověř, jestli
datové sady (`dataset-dump` / `-seed`) tabulku nesou — pokud ano, přenes
nové sloupce i `tasks_core_timeline`.

## Kroky (commity)

1. **Schéma, stavy, dokument** — tabulky (U3), `docStatesTasks` (U2),
   `TaskDocument` (U4, U5), převod (U12), smazání `priorities.jsonc`,
   `module.jsonc` (config, tabulka osy). Testy U4, U5, U12.
2. **Jádro formuláře** — `createLabel` / `closeOnCreate` (U11) vč.
   frontendu a `docs/edit-forms.md`; `TasksForm`.
3. **Seznam a akce** — `TasksViewer` seznam a filtry (U10), Přeřadit (U9),
   katalog textů.
4. **Osa** — služba a API (U6), `task-timeline` v backendu a frontendu
   (U7, U8), `docs/frontend.md`, `docs/rest-api.md`.
5. **Dokumentace a nápověda** — `modules/tasks/core/README.md` přepsat,
   `docs/frontend.md` řádek `tasks.core` v tabulce viewerů,
   `docs/design-system.md` (zmínka „Úkoly: `edit` = Pozastaveno“ pryč),
   `CLAUDE.md` (U1), `help/` — nová stránka Úkoly (zakládání, řešitel,
   komentáře, uzavření, bez mazání) a řádek v `help/co-shipard-umi.md`;
   `scripts/help-index.py --check`. Hlavička tohoto tasku.

## Testy

- unit `TaskDocument`: události při změně řešitele / termínu / stavu
  a jejich pořadí, nic při změně popisu, `closed_at` tam a zpět, validace
  řešitele
- integrace číslování: dvě založení po sobě, souběh simulovaný kolizí
  (opakování), převod navazuje na `MAX`
- integrace `TasksRebuildConversion`: mapování stavů, číslování podle
  vzniku, escapování popisu, druhý běh nic nezmění
- integrace API: komentář, komentář + uzavření v jedné transakci (chyba
  přechodu = žádný komentář), reopen, úprava cizího komentáře 403,
  prázdný text 422, read-only zdroj dat 403
- kontraktní testy detailu (`DetailContractTest`, `ViewerDetailContractTest`)
  znají `task-timeline`
- `ViewerDetailLabelsCatalogTest`, `NavigationControllerTest` projdou
  (název a pořadí navigace se nemění)
- PHPUnit pouštěj s úzkým `--filter`

## Hotovo když

- [x] `ds-upgrade` na zdroji dat s pokusnými úkoly převede stavy, očísluje
      a druhý běh nic nezmění
- [x] nový úkol: Založit úkol → formulář se zavře, úkol je vybraný, v ose
      popis (a událost řešitele, byl-li vyplněn)
- [x] komentář, úprava vlastního komentáře („upraveno“), cizí komentář
      bez Upravit
- [x] Uzavřít jako vyřešené / Komentovat a uzavřít / Uzavřít bez řešení
      (formulář) / Znovu otevřít — stav, `closed_at` a události v ose
- [x] Přeřadit (včetně Nepřiřazeno) a změna termínu ve formuláři zapíší
      událost; oprava popisu ne
- [x] záložky Otevřené / Uzavřené / Vše, filtry Řešitel (Já, Nepřiřazeno,
      uživatel) a Vytvořené mnou, hledání podle čísla
- [x] telefon (osa nad / pod údaji, pole komentáře) a tmavý vzhled
- [x] `tasks-index.py --check`, `check-sensitive.py`, `help-index.py --check`
- [x] hlavička tasku aktualizovaná

Ověřeno na vlastním volném zdroji dat (převod, integrační testy, proklik
v prohlížeči včetně telefonu a tmavého vzhledu). Jen testy, ne proklikem:
cizí komentář bez **Upravit** (unit builderu, integrace 403) a zdroj dat
jen pro čtení (unit `ReadOnlyPolicyTest` — routy v politice nejsou).

## Pasti

- **`afterPersist` běží v transakci** — zápis do osy a číslo se vrátí
  s neúspěšným uložením; nic mimo databázi tam nedělej.
- **`trackStateChange` bere 10 jako výchozí** — nový úkol vzniká v 10,
  takže insert přechod **nemá**; událost uzavření/otevření jen ze skutečné
  změny stavu.
- **Externí transakce** při uzavření z API — bez
  `setExternalTransaction(true)` by gateway otevřela vnořenou transakci
  a komentář by se mohl uložit bez přechodu.
- **Texty událostí se skládají při čtení**, v `data` jsou jen id a hodnoty
  — přejmenovaný uživatel se v ose ukáže novým jménem, smazaný jako
  „neznámý uživatel“ (z katalogu).
- **Žádný rod v textech** (U7) — návrh na plátně měl „přiřadil(a)“, server
  pohlaví nezná.
- **`priority` zůstane v databázi** — nečti ji a nedávej ji do datových
  sad; synchronizace sloupec nesmaže.
- **Select ve filtru vrací řetězce** — `me` / `none` / id uživatele
  rozliš v `selectRows`, id přetypuj.
- **Kap. 19 `docs/edit-forms.md`** — reset `formDefaultData` po uložení
  nového záznamu přepíše čerstvě uložená data prázdným formulářem.
- **Reálná data** — převod a proklik jen na volných zdrojích dat; na
  zdroji `realCopy` žádná mutace bez schválení.

## Mimo rozsah

Vazba na záznam a „Související úkoly“ (D6), karty na dashboardu a odznak
(D10, U1), vytváření úkolů z karet K vyřízení, nástroje pro AI asistenta
(MCP), e-mailové notifikace, štítky, práva, mazání komentářů, historie
úprav.

## Odchylky

**Uložení a schéma**

- **Komentář s přechodem jde přes dokument, ne přes gateway s externí
  transakcí (U6).** Gateway s externí transakcí žije v `core.exchange`;
  služba proto volá běžné `saveDocument` s textem v klíči `_comment`
  a `TaskDocument` ho zapíše v `afterPersist()` před událostí stavu. Jedna
  transakce uložení, žádná závislost na `core.exchange`. Past „Externí
  transakce“ tím odpadá.
- **Přechody stavů jdou přes dokument** — tabulka úkolů má
  `stateTransitionsRunDocumentHooks`. Bez toho by přechod z formuláře byl
  přímý `UPDATE` a událost ani `closed_at` by nevznikly.
- **`idx_doc_state` zůstal beze změny (U3)** — `ds-upgrade` index změnit
  neumí; přibyly `uq_number` a `idx_assignee`.
- **Osa je chráněná třemi vrstvami, ne jen `systemManaged`** — to blokuje
  jen generické `POST` a `DELETE`. Všechny sloupce osy jsou `system`
  a `TimelineDocument` zápis přes gateway odmítá.
- **`TaskDocument` plní `modified` (vždy) a `created` (při založení)** —
  jinak je plní jen controllery a akce Přeřadit, API komentářů ani přechod
  stavu by `modified` neposunuly.
- **Nový úkol je vždy otevřený**: dokument stav při založení vynutí
  a novému záznamu nenabídne žádný přechod (formulář by jinak nabízel
  „Uzavřít jako vyřešené“ na úkolu, který ještě neexistuje).
- **Datové sady tabulku úkolů nenesou** (U12, poslední věta) — nic se
  nepřenášelo.

**Seznam a formulář**

- **Otevřený nemá štítek stavu** v řádku ani v detailu (`detailBadge:
  false`, jako „V pořádku“) — jinak by ho nesl každý řádek.
- **Počet komentářů má tři klíče katalogu** (`commentsOne` / `Few` /
  `Many`), tvar vybírá PHP — katalogy viewerů nemají ICU.
- **`create_label` přebíjí popisek hlavního tlačítka nového záznamu vždy
  (U11)** — „Přidat a pokračovat“ se ve formuláři otevřeném z vieweru
  nenabízí vůbec, `close_on_create` ho skrývá jen v sub-tabulce.
- **Formulář má záložku Přílohy** — tab Přílohy v detailu se ukáže, jen
  když úkol přílohu má, a jinde ji přidat nejde.

**Osa (U7)**

- **Čas je ve tvaru `DisplayDate`** (`02.12.2026 10:14`), ne zkrácený
  z ukázky — `DisplayDateUsageTest`.
- **Blok `task-timeline` nese navíc** `labels` (upraveno, Upravit, Uložit,
  Zrušit), `emptyText` u prázdného popisu a `labelWithText` i u akce
  znovuotevření („Komentovat a znovu otevřít“).
- **Neplatný přechod má vlastní kód `TASK_TRANSITION_INVALID`** — obecný
  `INVALID_STATE_TRANSITION` nese jinde větu ze serveru a překlad ve
  slovníku frontendu by ji přebil.
- **Nový mechanismus: tiché načtení detailu.** `onRefresh({silent: true})`
  načte detail bez vyprázdnění panelu — jinak by se osa po každém
  komentáři odmontovala a editor načítal znovu. Ostatní detaily beze změny.
- **Rozepsaný komentář hlídá jen přepnutí řádku a zavření draweru**
  (nepovinná prop `onDirtyChange`). Přepnutí záložky stavů, filtr, hledání
  a navigace jinam text zahodí bez dotazu — je to v nápovědě
  (`help/co-dnes-nejde.md`).

**Jádro**

- Generické `PUT` nad tabulkou bez jediného zapisovatelného sloupce končilo
  chybou SQL; nově nic nezapíše a vrátí uložený stav (našel ho test osy).

**Zjištění mimo rozsah**

- Generické CRUD API (`POST` / `PUT` / `PATCH /tasks_core_tasks`) zapisuje
  mimo dokument: úkol založený touto cestou nemá číslo ani události
  a změna řešitele se do osy nezapíše. Je to obecné chování generického
  API u všech tabulek s logikou v dokumentu; rozhraní aplikace tu cestu
  nepoužívá. Kdyby úkoly měly zakládat skripty, patří jim vlastní routa
  nebo `systemManaged` na tabulce úkolů.
