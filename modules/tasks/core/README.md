# Modul: Úkoly (tasks.core)

Úkoly po vzoru issues (#199, `tasks/tasks-rebuild-phase1.md`): úkol má
pořadové číslo, řešitele, termín, popis v Markdownu a **časovou osu**
s komentáři a událostmi. Komentuje se a uzavírá přímo v detailu. Modul
jádra v `install.base`, položka **Úkoly** na nejvyšší úrovni navigace.

## Závislosti

- `core.system`

## Tabulky

| Tabulka | Popis |
|---|---|
| `tasks_core_tasks` | Úkol — číslo, název, popis (Markdown), řešitel, termín, zakladatel, čas uzavření. Přechody stavů jdou přes dokument (`stateTransitionsRunDocumentHooks`) |
| `tasks_core_timeline` | Časová osa — komentáře (`kind = comment`) a události (`kind = event`, druh v `event`, hodnoty v `data`). `systemManaged`, všechny sloupce `system`; zapisuje jen `TimelineWriter` |

Sloupec `priority` z dřívější podoby modulu v databázi zůstává
(synchronizace sloupce nemaže) — nikdo ho nečte.

## Stavy

`config/docStatesTasks.jsonc`:

```
 Otevřený (10) ──▶ Vyřešený (40)             ──┐
        │                                      ├──▶ Otevřený (10)
        └────────▶ Uzavřený bez řešení (70)  ──┘
```

- Bez konceptu a bez koše. Úkol vzniká vždy otevřený (`TaskDocument` stav
  při založení vynutí a novému záznamu žádný přechod nenabídne); omylem
  založený úkol se uzavře bez řešení.
- **Otevřený** má `detailBadge: false` — štítek stavu v řádku i v detailu
  nesou jen uzavřené úkoly.
- Uzavřený úkol je ve formuláři jen ke čtení; komentovat jde dál.
- Kdo má úkol na stole, říká řešitel, ne stav.

## Zdrojové soubory

| Soubor | Popis |
|---|---|
| `src/TaskDocument.php` | Validace (název, termín, řešitel = aktivní ne-systémový uživatel), číslo úkolu, `closed_at`, `modified`, události osy |
| `src/Timeline/TimelineWriter.php` | **Jediný zápis do osy** — `comment()`, `editComment()`, `event()` |
| `src/TimelineDocument.php` | Dokument osy, který zápis přes gateway odmítá (osa se generickou cestou nemění) |
| `src/TaskComments.php` | Služba komentářů: přidání (i s uzavřením / znovuotevřením) a úprava vlastního komentáře; chyby `TaskCommentException` |
| `src/Timeline/TaskTimelineBuilder.php` | Blok detailu `task-timeline` — položky osy, pole pro komentář, údaje úkolu |
| `src/TasksViewer.php` | Seznam (záložky, filtry, hledání podle čísla) a detail (hlavička, tab Úkol) |
| `src/TasksForm.php` | Formulář — Název, Popis, Řešitel, Termín, tab Přílohy; nový úkol se založí tlačítkem **Založit úkol** a formulář se zavře |
| `src/Actions/AssignAction.php` | Akce záznamu **Přeřadit** |
| `src/TaskUsers.php`, `src/TaskTexts.php` | Jména a iniciály uživatelů jedním dotazem; texty z katalogu pro třídy mimo viewer |
| `src/Upgrade/TasksRebuildConversion.php` | Jednorázový převod záznamů z dřívější podoby modulu (volá `ds-upgrade`) |

Mimo modul: `src/Api/Controller/TasksController.php` (routy `/_tasks/…`)
a frontend `components/tasks/TaskTimeline.svelte`, `api/tasks.js`.

## Konfigurace

| Klíč | Soubor | Popis |
|---|---|---|
| `tasks.core.docStatesTasks` | `config/docStatesTasks.jsonc` | Stavy a přechody |
| `tasks.core.timelineKinds` | `config/timelineKinds.jsonc` | Druhy položek osy (komentář, událost) |
| `tasks.core.timelineEvents` | `config/timelineEvents.jsonc` | Druhy událostí a jejich ikony |
| `tasks.core.viewerDetailLabels` | `config/viewerDetailLabels.jsonc` | Texty seznamu, detailu, osy a akce Přeřadit |
| `tasks.core.formTexts` | `config/formTexts.jsonc` | Texty formuláře |

## Pořadové číslo

Číslo přiděluje `TaskDocument::afterPersist()` po vložení řádku: `MAX + 1`
se zámkem, zapsané jedním `UPDATE`; kolizi unikátního indexu `uq_number`
zkusí jednou znovu. Číslo je v transakci uložení — neúspěšné uložení ho
nespotřebuje. V seznamu se hledá i podle čísla (`14`, `#14`).

Úkol musí vzniknout **přes dokument** (formulář, `TableGateway`). Generické
CRUD API zapisuje mimo dokument — úkol založený přes `POST
/tasks_core_tasks` číslo ani události nedostane. Rozhraní aplikace tuhle
cestu nepoužívá.

## Časová osa

Události zapisuje **jen `TaskDocument`**, a to z rozdílu proti uloženému
záznamu — ať změna přišla z formuláře, akce Přeřadit nebo z API:

| Změna | Událost |
|---|---|
| řešitel | `assigned` (`data.assignee`) / `unassigned` |
| termín | `dueDate` (`data.dueDate`) / `dueDateCleared` |
| stav | `resolved` / `notPlanned` / `reopened` |

Pořadí při jednom uložení: komentář → řešitel → termín → stav. Změna názvu
ani popisu událost nezapisuje. Založení úkolu s řešitelem nebo termínem
zapíše událost hned.

V `data` jsou jen id a hodnoty; větu skládá `TaskTimelineBuilder` při čtení
z katalogu (`event.<druh>`), bez rodu — „řešitel: Petr Svoboda“.
Přejmenovaný uživatel se tak v ose ukáže novým jménem, smazaný jako
„neznámý uživatel“.

## Komentáře a uzavírání z detailu

`POST /_tasks/tasks/{id}/comments` a `PATCH /_tasks/comments/{id}`
(`docs/rest-api.md`). Komentář s uzavřením nebo znovuotevřením je jedno
uložení úkolu: služba předá dokumentu text v klíči `_comment`,
`TaskDocument` ho v `beforeSave()` vyjme a v `afterPersist()` zapíše před
událostí stavu — v téže transakci. Neplatný přechod nezapíše nic.

Komentář upraví jen jeho autor (v ose pak nese „upraveno“); komentáře se
nemažou a historie úprav se nevede.

## Detail

Tab **Úkol** nese jediný blok `task-timeline` (`docs/frontend.md` → Formát
detail panelu): vlevo osa — popis úkolu jako první položka, pak komentáře
a události od nejstarší — a pod ní pole pro komentář; vpravo údaje úkolu.
Na úzkém panelu a na telefonu jsou údaje nad osou. Přílohy jsou ve vlastním
tabu **Přílohy** (`detailAttachments: "tab"`), přidávají se ve formuláři
— i ve formuláři nového úkolu, soubory se nahrají po založení
(`docs/attachments.md` § 7).

Vedle **Komentovat** je u otevřeného úkolu dělené tlačítko: hlavní část
uzavře úkol jako vyřešený, nabídka šipky bez řešení (#199 D20). Obě akce
posílá server v `composer.actions` — první je hlavní, další jdou do
nabídky; uzavřený úkol má jedinou akci Znovu otevřít.

Texty bloku posílá server; komponenta frontendu žádný text úkolů ve
slovníku nemá (jen hlášky chyb `error.TASK_*`).

## Převod dřívějších záznamů

`TasksRebuildConversion` běží v `ds-upgrade` s aktivním modulem. Řádky bez
čísla očísluje podle vzniku, stavy V práci a Pozastaveno převede na
Otevřený, Smazáno na Uzavřený bez řešení, doplní čas uzavření a popis
převede z prostého textu do Markdownu. Značka je `number IS NULL` — druhý
běh nic nezmění. Výpis `[CONVERT] tasks: N tasks numbered` jen při N > 0.

## Mimo rozsah fáze 1

Vazba úkolu na záznam, karty na Dashboardu, nástroje pro AI asistenta,
e-mailová upozornění, štítky, práva, mazání komentářů (#199 D6, D10).
