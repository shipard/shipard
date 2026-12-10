# Task: Úkoly — přílohy v novém záznamu a Uzavřít bez řešení v detailu (#199 D19, D20)

**Stav:** hotovo — implementováno 2026-12-09 ve dvou krocích (odchylky na konci); ručně proklikáno 2026-12-09 (přílohy nového úkolu, osoby a faktury přijaté, dělené tlačítko, telefon, tmavý vzhled); po prokliku bublina nabídky bez vlastního odsazení (`Popover flush` v kebabu i děleném tlačítku)

**Issue:** #199 (komentář „Po prokliku fáze 1 — rozhodnutí D19, D20“)

**Předpoklad:** `tasks/tasks-rebuild-phase1.md` (hotovo)

**Cíl:** Dvě úpravy z ručního prokliku přestavěných Úkolů:

1. Přílohy jde přidat už ve formuláři **nového** záznamu. Soubory počkají
   v prohlížeči a nahrají se hned po založení záznamu. Obecně v jádru,
   ne jen pro úkoly — bez konceptu (D4) se úkol nedá uložit „na později“
   a přílohy dnes vyžadují uložený záznam.
2. V detailu úkolu jde uzavřít i **bez řešení**, s komentářem i bez něj,
   přes dělené tlačítko (jako na GitHubu).

## Před implementací přečti

- issue #199 — komentář s D19, D20; `tasks/tasks-rebuild-phase1.md`
  (U7, U11, Odchylky)
- `frontend/src/components/form/AttachmentPanel.svelte` (větev
  `recordId == null` → `attachments.saveFirst`, `handleFiles`,
  `changeEndpoint`), `FormEditor.svelte` (`handleSave`, větev
  `close_on_create`, dirty snapshot, render záložky `attachments`),
  `FormTab.svelte` (druhé místo s `AttachmentPanel` — `parentId`),
  `FormDialog.svelte` (`guardDirty`), `frontend/src/api/attachments.js`
  (`uploadAttachment`), `stores/notice.svelte.js`
- `docs/attachments.md` § 4 Upload, § 7 Frontend; `docs/edit-forms.md`
  (toolbar formuláře, kap. 16 dirty, kap. 19 race po uložení nového
  záznamu)
- `frontend/src/components/tasks/TaskTimeline.svelte` (render
  `composer.actions`, `submit(action)`),
  `modules/tasks/core/src/Timeline/TaskTimelineBuilder.php` (`composer()`),
  `modules/tasks/core/config/viewerDetailLabels.jsonc`
- `frontend/src/components/ui/KebabMenu.svelte`, `Popover.svelte`
  (vzor nabídky), `ui/Button.svelte`; `docs/design-system.md` § 8
  (Výška ovládacího prvku, Akce na telefonu, Zavírání vrstev)

## Rozhodnutí (potvrzená 2026-12-09, #199)

- ✓ **D19** Záložka Přílohy ve formuláři nového záznamu je aktivní hned.
  Vybrané soubory drží prohlížeč a nahrají se k záznamu po jeho založení;
  teprve pak se formulář zavře (`close_on_create`) nebo znovu načte. Když
  nahrání selže, záznam už existuje a hláška vyjmenuje soubory, které
  chybí. Obecně v jádru pro formuláře nových záznamů. Přílohy přetažené do
  pole komentáře v detailu jsou případně později (mimo rozsah).
- ✓ **D20** Akce pod polem pro komentář je dělené tlačítko: hlavní část
  „Uzavřít jako vyřešené“, v nabídce šipky „Uzavřít bez řešení“;
  s rozepsaným textem „Komentovat a uzavřít“ / „Komentovat a uzavřít bez
  řešení“. Dělené tlačítko je sdílená komponenta `ui/` zapsaná
  v `docs/design-system.md`.

## Upřesnění pro implementaci

### U1 — Čekající přílohy v `AttachmentPanel` (D19)

- Nový nepovinný režim panelu: `recordId == null` **a** zadaná vazba
  `bind:pending` (pole `File`). Bez ní zůstává dnešní hláška
  `attachments.saveFirst` — týká se to hlavně `FormTab` (přílohy
  pod-záznamu z `parentId`), který se nemění.
- V čekajícím režimu panel ukáže tlačítko Přidat přílohu, drag-and-drop
  zónu a seznam čekajících souborů (název, velikost, Odebrat). Náhledy
  se negenerují (soubor není na serveru) — jen ikona podle typu, pokud ji
  `AttachmentGrid` umí bez serveru; jinak obecná ikona souboru.
- Přejmenování, „Odeslat se záznamem“ a pořadí v čekajícím režimu nejsou
  — nabídnou se po založení jako dnes.
- Krátká nápověda nad seznamem: „Soubory se nahrají po založení
  záznamu.“ (`attachments.pendingHint`, cs + en v i18n frontendu —
  obecný text jádra formuláře, ne text modulu).

### U2 — Nahrání po založení (D19)

`FormEditor` drží `pendingAttachments` (`$state([])`) a předá je panelu
přes `bind:pending`. V `handleSave` po úspěšném **insertu**
(`currentId == null` před uložením, záznam vrátil `id`):

1. nahraje čekající soubory **postupně** (`uploadAttachment(tableId,
   newId, file)`), selhání sbírá do seznamu názvů a pokračuje dalším
   souborem
2. po nahrání aspoň jednoho souboru zavolá `changeEndpoint` panelu
   (stejně jako panel po svém uploadu) — s novým id
3. vyprázdní `pendingAttachments`
4. selhání → `noticeStore` (varování) s obecným textem formuláře
   „Záznam se založil, ale tyto přílohy se nenahrály: {names}. Přidejte
   je v detailu nebo přetažením na řádek.“ (`attachments.pendingFailed`,
   cs + en)
5. teprve pak pokračuje dnešní cestou: `close_on_create` → `onSaved`
   + zavření; jinak `onSaved` + reload formuláře (panel pak ukáže
   nahrané přílohy normálně)

Během nahrávání drží tlačítko formuláře stav `saving` (nedá se kliknout
znovu). Neúspěšné **uložení** záznamu (validace) soubory nechá ve frontě
— uživatel opraví chybu a uloží znovu.

### U3 — Dirty a zavření (D19)

- Čekající soubory se počítají do dirty stavu formuláře
  (`FormDialog.guardDirty()` — zavření s čekajícími soubory se zeptá
  Zahodit / Zůstat, stejně jako u neuložených polí).
- `Přidat a pokračovat` (sub-tabulky) s frontou: po uložení se fronta
  nahraje k právě založenému záznamu a pro další nový záznam je prázdná.
  Ověř, jestli sub-tabulky vůbec záložku Přílohy mají; pokud ne, nic
  neřeš a zapiš do Odchylek.

### U4 — Kde se fronta nabízí

Ve všech formulářích **nového top-level záznamu**, které mají záložku
`attachments` (`FormEditor` větev `tab.type === 'attachments'`). Projdi
formuláře s přílohami (osoby, doklady, spisovna, majetek, zakázky,
úkoly…) a ověř, že u žádného nevadí, že soubor dorazí až po insertu —
např. doklad, jehož uložení přílohu vyžaduje nebo ji čte v `beforeSave`.
Takový formulář frontu nenabídne (nepovinný příznak záložky
`pending_upload: false` v `FormTab` JSON) a zapiš ho do Odchylek.

### U5 — Dělené tlačítko `ui/SplitButton.svelte` (D20)

- Props: `label`, `variant` (`secondary` výchozí), `disabled`, `loading`,
  `onclick` (hlavní část), `items` `[{key, label, run, danger?}]`
  (nabídka), `menuLabel` (aria-label šipky), `testid`.
- Vzhled: jedno tlačítko výšky `--shpd-control-height` rozdělené svislou
  čarou `--shpd-color-border`; vpravo šipka (ikona chevron z `icons.js`)
  jako samostatný `<button>` s `aria-haspopup="menu"`
  a `aria-expanded`. Nabídka přes `Popover` (zavírání Esc / klik mimo
  podle `docs/design-system.md` → Zavírání vrstev), položky jako
  v `KebabMenu`.
- Bez položek se kreslí jako obyčejné tlačítko.
- Telefon: stejné chování, šipka s dotykovou plochou ≥ 44 px (výška
  ovládacího prvku na telefonu už je vyšší).
- Zápis do `docs/design-system.md` § 8 (nová podsekce „Dělené tlačítko“:
  kdy ho použít — hlavní akce + vzácnější varianta téže akce; ne pro
  nesouvisející akce, na ty je kebab).

### U6 — Akce pole pro komentář (D20)

`TaskTimelineBuilder::composer()`:

- otevřený úkol: `actions` = `[close (resolved), closeNotPlanned
  (notPlanned)]`; druhá akce má `label` z `actionName` stavu 70
  („Uzavřít bez řešení“) a `labelWithText` „Komentovat a uzavřít bez
  řešení“ (nový klíč katalogu `composerCloseNotPlannedWithText`, cs + en)
- uzavřený úkol: beze změny (`reopen`)
- kontrakt `actions` zůstává seznam; **první akce je hlavní, další jdou do
  nabídky děleného tlačítka** — zapiš do `docs/frontend.md` → Formát
  detail panelu (`task-timeline`)

`TaskTimeline.svelte`: místo samostatných tlačítek `SplitButton` — hlavní
část = první akce, `items` = ostatní; popisky podle rozepsaného textu
(`labelWithText`) u hlavní části **i** v nabídce. Odeslání stejné jako
dnes (`submit(action)`), API se nemění (`close: "notPlanned"` už umí).

Formulář úkolu se nemění — „Uzavřít bez řešení“ v něm zůstává.

## Kroky (commity)

1. **Přílohy v novém záznamu** — U1–U4, `docs/attachments.md` § 7
   (Tab Přílohy: čekající soubory), `docs/edit-forms.md` (uložení nového
   záznamu s frontou příloh), nápověda (zmínka v `help/ukoly/ukoly.md`
   a obecně tam, kde nápověda dnes píše „nejdřív ulož, pak přílohy“ —
   `grep` v `help/`), `help-index.py --check`.
2. **Dělené tlačítko a uzavření bez řešení** — U5, U6, testy
   `TaskTimelineBuilderTest`, `docs/design-system.md`, `docs/frontend.md`,
   nápověda Úkolů (uzavření bez řešení z detailu). Hlavička tasku.

## Testy

- `TaskTimelineBuilderTest`: otevřený úkol má dvě akce v pořadí resolved,
  notPlanned s oběma popisky; uzavřený jednu (`reopen`)
- frontend: pokud repo má testy komponent, `SplitButton` (bez položek =
  tlačítko, nabídka, Esc) a fronta příloh ve `FormEditor` (insert →
  upload → zavření; selhání jednoho souboru → hláška, zavření proběhne)
- PHPUnit s úzkým `--filter`

## Hotovo když

- [ ] nový úkol: přidám 2 soubory (tlačítkem i přetažením), jeden odeberu,
      Založit úkol → formulář se zavře, v detailu (Přílohy) je jeden soubor
- [ ] zavření nového formuláře s čekajícím souborem se zeptá Zahodit /
      Zůstat
- [ ] chyba validace (prázdný název) frontu nezahodí
- [ ] selhání nahrání (např. příliš velký soubor) → úkol existuje,
      hláška jmenuje soubor
- [ ] jiný formulář s přílohami (osoba, doklad) — nový záznam s přílohou
      funguje, existující záznam beze změny
- [ ] detail otevřeného úkolu: dělené tlačítko, nabídka „Uzavřít bez
      řešení“; s textem „Komentovat a uzavřít bez řešení“ → v ose
      komentář a pak událost „uzavřeno bez řešení“
- [ ] telefon a tmavý vzhled (dělené tlačítko, seznam čekajících souborů)
- [ ] `tasks-index.py --check`, `check-sensitive.py`, `help-index.py --check`

## Pasti

- **Kap. 19 `docs/edit-forms.md`** — po uložení nového záznamu se
  `formDefaultData` neresetuje; nahrávání příloh mezi insertem a reloadem
  formuláře nesmí spustit druhý `loadForm` s `null`.
- **`currentId` se po insertu mění** — fronta se musí nahrát s id vráceným
  z uložení, ne s `recordId` prop (ten zůstává `null`).
- **Upload je multipart přes `fetch`** (`tasks/auth-fail-closed.md`) — použij
  existující `uploadAttachment`, ne vlastní volání.
- **Soubory v `$state`** — `File` je neměnný objekt; do `$state` dávej
  pole a nové pole při změně, ne mutaci (Svelte 5 proxy).
- **Čas posunutý o hodinu** v ose není chyba tohoto tasku — #179.

## Mimo rozsah

Přílohy v poli komentáře / přetažení do osy; přílohy jako položka osy
(„přidal přílohu“); čekající přílohy v pod-záznamech (`FormTab` s
`parentId`); časová zóna (#179); generické CRUD API (#113).

## Odchylky

### Krok 1 — přílohy v novém záznamu

- **Fronta se nahrává po každém insertu, ne jen v `handleSave`** (U2).
  Nový záznam vzniká třemi cestami — Uložit, přechod stavu nového záznamu
  (`handleTransition`, typicky „V pořádku“ u nového dokladu nebo osoby)
  a Přidat a pokračovat. Všechny tři volají
  `FormEditor.uploadPendingAttachments()`; jen `handleSave` by u dokladu
  založeného přechodem přílohy tiše zahodil.
- **`pending_upload: false` nevzniklo** (U4). Záložku Přílohy má 20
  formulářů (osoby, místa, došlá pošta, jednotky, druhy položek a položky,
  bankovní výpisy, podání DPH, majetek, zakázky, doklady včetně účetních,
  číselné řady, spisovna, úkoly, smlouvy Budov a tři formuláře hostingu).
  Žádný přílohu při uložení nečte ani nevyžaduje; guard nahrání mají jen
  Odeslaná pošta (nemá formulář nového záznamu) a soubory podaného tvrzení
  DPH (jen stav Podáno). `change_endpoint` Spisovny (vytěžení textu) se po
  nahrání fronty volá s novým id. Frontu proto nabízí všechny; formulář,
  kterému by pozdější nahrání vadilo, panelu nepředá vazbu `bind:pending`.
- **Sub-tabulky záložku Přílohy nemají** (U3). Všech 20 formulářů je
  top-level, takže „Přidat a pokračovat“ s frontou dnes nenastane.
  `handleSaveAndContinue` frontu přesto nahrává (jeden řádek) — kdyby
  pod-záznam přílohy dostal, patří právě založenému záznamu.
- **Náhledy v čekajícím seznamu nejsou vůbec** (U1) — seznam je řádkový
  s ikonou podle typu souboru (`File.type`); `AttachmentGrid` čte přílohy
  ze serveru a pro soubor v prohlížeči se nehodí.
- **Tentýž soubor se do fronty nezařadí dvakrát** (název + velikost + čas
  změny) — zadání to neříká, druhé přetažení téhož souboru by jinak
  založilo dvě stejné přílohy.
- **Nahrání u existujícího záznamu hlásí selhání** (mimo zadání). Panel
  používá tutéž funkci `uploadPending()`: dřív `uploadAttachment()` na
  odpovědi, která není JSON (413 pro příliš velký soubor), vyhodil výjimku,
  tlačítko zůstalo ve stavu nahrávání a další soubory se nenahrály. Teď
  panel neúspěšné soubory vyjmenuje (`attachments.uploadFailed`) a ostatní
  nahraje.
- **Testy komponent repo nemá** — logika fronty je v čistých funkcích
  `utils/pendingAttachments.js` (`pendingAttachments.test.mjs`), chování
  ve formuláři ověřené v prohlížeči (úkol, osoba — Uložit i založení
  přechodem —, faktura přijatá, soubor 45 MB).
- **Nápověda „nejdřív ulož, pak přílohy“ nikde nebyla** — upravená je jen
  stránka Úkolů.

### Krok 2 — dělené tlačítko a uzavření bez řešení

- **Položky nabídky jsou vytažené z kebabu** do `ui/MenuItems.svelte`
  (U5 to připouštělo). Třídy `.shpd-kebab__menu` / `.shpd-kebab__item`
  zanikly; mimo `KebabMenu` je nikdo nečetl (e2e ani video-runner ne —
  položky hledají přes `data-testid` a roli `menuitem`), vzhled kebabu
  se nezměnil.
- **`SplitButton` má navíc `placement`** (`bottom` výchozí, osa úkolu
  dává `top` — pole pro komentář bývá u spodního okraje panelu) a vlastní
  text popisku šipky `splitButton.menu` („Další možnosti“) ve slovníku
  frontendu; ostatní texty tlačítka dál posílá server.
- **Testid šipky je `task-composer-close-menu`**, ne `task-composer-more`
  — komponenta ho odvozuje z testidu hlavní části (`<testid>-menu`), aby
  ho nemusel vymýšlet každý volající. Položka nese
  `task-composer-closeNotPlanned`.
- **Dělicí čára má u neaktivního tlačítka barvu rámečku** — neaktivní
  prvek rámeček ovládacího prvku nemá (D109), obě části proto přejdou na
  `--shpd-color-border` a čára s rámečkem splyne.
- **Uzavřený úkol má dál obyčejné tlačítko** Znovu otevřít — `SplitButton`
  bez položek kreslí `Button`, šablona osy se nevětví.
- **Nový text katalogu chce `ds-upgrade`** — do té doby je položka
  s rozepsaným textem anglicky („Comment and close as not planned“).

