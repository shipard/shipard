# Vizuální editor textu — fáze 1: jádro, e-mail a texty tisků (#192)

**Stav:** částečně — kód, testy a dokumentace hotové 2026-12-02 (6 commitů), ručně proklikané texty na tiscích, okno Odeslat, telefon a tmavý vzhled; zbývá skutečné odeslání a vzhled v poštovních klientech, detail a formulář Odeslané pošty, převod D15 na zdroji dat se stávajícím textem e-mailu a nasazení (`ds-upgrade` všech zdrojů dat, `npm run build`) — checklist v #192

> Task pro Claude Code (5 commitů). Design: issue #192 (D1b–D16). Prototyp
> editoru ověřený v ukázce (tři formuláře, tabulky, vkládání z Wordu) je
> v **příloze A** — je to výchozí kód pro `frontend/src/utils/markdown/`,
> ne hotová implementace. Textová pole v Markdownu s editorem WYSIWYG:
> jádro (formát sloupce, prvek formuláře, typ obsahu detailu, renderer),
> první dva uživatelé — texty tisků a tělo e-mailu k dokladu.

## Kontext

- **Markdown v aplikaci dnes:** texty tisků (#90 D50) —
  `Core\Prints\Texts\PrintTextMarkdown` (`league/commonmark`, HTML ve vstupu
  escapované, odkaz jako text s adresou, obrázek jako popisek) a
  `MarkdownEscaper` (hodnoty vkládané Twigem do textu, strategie autoescape
  `markdown` v `PrintTextCompiler`). Chat má vlastní parser
  (`components/chat/markdown.js`) — tato fáze ho **nemění**.
- **Sloty textů** (`PrintTextSlot`): stránkové `header`, `beforeRows`,
  `afterRows`, `footer` jdou Twig → Markdown → HTML; e-mailové
  `emailSubject`, `emailBody` jsou prostý text (`isEmail()`), Markdownem
  neprochází. Formulář `PrintTextsForm` má pro všechny sloty `textarea`
  a pod ním nabídku proměnných `PrintTextVariables.svelte`, která hledá
  `textarea[id^="shpd-<sloupec>-"]` a vkládá na kurzor (`setRangeText`).
- **E-mail k dokladu:** `PrintEmailRenderer` (šablony
  `@docs.core/_layout/email-subject.txt.twig` a `email-body.txt.twig`,
  uživatelský text slotu šablonu přepisuje, D49) → `RecordSendService`
  (návrh `prepare()`, odeslání `send()` → `core_mail_sent_messages.body_text`)
  → `SentMessageTransport::enqueue()` → `OutboundMessage` (umí `bodyHtml`,
  dnes se neplní) → outbox `body_html` → `MailComposer` (text i HTML).
  Dialog `viewer/SendDialog.svelte` má tělo v `TextArea`.
- **Odeslaná pošta** má pevný obsah (`docs/mail/sent.md` D41); detail
  (`SentMessagesViewer::detailTabs`) kreslí tělo blokem `text`.
- **Formuláře:** `text` / `longtext` → `input_type: 'textarea'`
  (`AutoFormBuilder`, `JsoncFormLoader::deriveInputType`,
  `TabBuilder::textarea`); povolené typy `FormElement::ALLOWED_INPUT_TYPES`;
  `TabBuilder` zná definice sloupců (`colDefs`).
- **Detail:** typy obsahu `DetailContent::TYPES` / `SHARED_TYPES`, kreslí
  `components/content/ContentBlock.svelte`; backend HTML se neposílá
  (#137 D30).
- **Frontend** nemá žádnou editorovou knihovnu; testy `node --test
  tests/Unit/**/*.test.mjs`, kontrola překladů `npm run check:i18n`.

## Rozhodnutí (#192, schválena 2026-12-02)

| | |
|---|---|
| D1b | Ukládá se Markdown: CommonMark + přeškrtnutí + tabulky GFM |
| D2 | Přímý ProseMirror + `prosemirror-markdown` + `markdown-it` + `prosemirror-tables`, bez Tiptapu; WYSIWYG se zkratkami při psaní a přepínačem na zdroj |
| D3 | Lišta: H2, H3, tučně, kurzíva, přeškrtnutí, odrážky, číslovaný seznam, citace, odkaz (`http(s)`, `mailto`), tabulka, zpět/znovu, přepínač Markdown; přilepená k horní hraně pole, na telefonu se zalamuje |
| D4 | Enter = odstavec, Shift+Enter = nový řádek uložený jako prostý konec řádku; všude se kreslí jako `<br>` |
| D5 | Markdown se deklaruje u sloupce (`format`) |
| D6 | Jeden backendový renderer v jádru s profily, přesun `PrintTextMarkdown` |
| D7 | Wiki a šablony smluv jsou samostatné issue |
| D8 | Tabulky GFM: první řádek záhlaví, v buňce jen řádkový text, bez slučování a šířek, zarovnání po sloupcích; Tab / Enter jako v ukázce; sloučené buňky z Wordu a Excelu se při vložení rozloží tak, aby obsah zůstal ve svých sloupcích |
| D9 | Detail: typ obsahu `markdown {text}`, kreslí frontend stejným parserem jako editor, bez `{@html}` |
| D10 | E-mail: HTML část z rendereru jádra (inline styly), `text/plain` = uložený Markdown; slot `emailBody` přechází na Markdown (mění #90) |
| D11 | První fáze: tělo v dialogu Odeslat a texty tisků; data se nemigrují; pole přepínané na Markdown projde povinným převodem stávajícího obsahu |
| D12 | Proměnné `{{ … }}` se v editoru zvýrazní a nabídka proměnných vkládá do editoru |
| D13 | `utils/markdown/`, `ui/MarkdownEditor.svelte` načítaný líně, `input_type: 'markdown'`, závislosti pevně verzované, mapa entit nahrazená |
| D14 | Mimo roadmapu |
| D15 | Převod textů slotu `emailBody` (D11): jednorázově v `ds-upgrade`, prostý text → Markdown escapováním mimo značky Twig; hotový převod pozná `core_prints_texts.text_format` |
| D16 | Pole šablony (`format: markdownTemplate`): značky Twig `{{ … }}`, `{% … %}`, `{# … #}` jsou pro Markdown atomy — při čtení ani zápisu se do nich nesahá; ostatní pole (`format: markdown`) berou složené závorky jako text |

D16 vyšla z ověření prototypu: bez ní se `{{ a * b }}` uloží jako
`{{ a \* b }}` (Twig chyba) a `{{ částka|money }}` v buňce tabulky buňku
rozdělí a konec značky se ztratí. Oprava je v příloze A (režim šablony),
ověřená testem převodu tam a zpět.

## Před implementací přečti

- `CLAUDE.md`, `tasks/README.md`
- `docs/prints.md` — §5 Šablony e-mailu, §12 Texty na tiscích (12.4)
- `docs/mail/sent.md` — model, pevný obsah, transport, Odeslat znovu
- `docs/edit-forms.md` — `input_type`, `TabBuilder` (kap. o dedikovaných
  metodách)
- `docs/frontend.md` — Formát detail panelu (typy obsahu)
- `docs/table-definitions.md` — atributy sloupce
- `docs/design-system.md` — tokeny, typografické role, ovládací prvky
- `docs/help-authoring.md` — před úpravou nápovědy
- příloha A tohoto tasku

## Kroky

### Commit 1 — jádro Markdownu na backendu (D1b, D4, D6, D8)

1. Nový namespace `src/Core/Markdown/`:
   - **`MarkdownProfile`** (enum) — `Print`, `Email`. Profil Obrazovka
     nevzniká: detail kreslí frontend (D9), jiný konzument zatím není;
     doplní se s prvním.
   - **`MarkdownRenderer`** — `toHtml(string $markdown, MarkdownProfile
     $profile): string`, převodník per profil v instanci (líně). Obsah
     `PrintTextMarkdown` s rozšířením:
     - `html_input: escape`, `allow_unsafe_links: false`,
       `max_nesting_level: 20` jako dnes;
     - **`renderer.soft_break: "<br>\n"`** (D4);
     - rozšíření CommonMark core, Autolink, Strikethrough a **Table** (D8);
     - obrázek → popisek v obou profilech;
     - odkaz: `Print` → text s adresou v závorce (dnešní `linkAsText`),
       `Email` → `<a href>` jen pro `http(s)` a `mailto`, jinak jen text.
   - **`MarkdownEmailHtml`** — `document(string $markdown): string`: HTML
     profilu `Email` → celý dokument (`<!doctype html>`, `<meta charset>`,
     obal `<div>` s písmem) s **inline styly** doplněnými průchodem
     `DOMDocument` podle tagu: `p`, `h2`, `h3`, `ul`, `ol`, `li`,
     `blockquote`, `table`, `th`, `td`, `a`. Barvy a velikosti z hodnot
     světlého tématu (`frontend/src/styles/variables.css`: text `#0f172a`,
     sekundární `#5b6878`, čára `#cbd5e1`, pozadí záhlaví `#f6f8fa`, odkaz
     `#005089`), písmo systémové (`-apple-system, "Segoe UI", Roboto, Arial,
     sans-serif`), 14 px / 1.5. Zarovnání buňky z výstupu tabulky zachovat
     (viz Pasti 8).
   - **`MarkdownEscaper`** — přesun z `Core\Prints\Texts` beze změny
     `escape()`; nová `fromPlainText(string $text, bool $keepTwigTags):
     string` (D11, D15): prostý text → Markdown, který se vykreslí stejně.
     Escapuje ASCII interpunkci jako `escape()`, ale konce řádků nechává
     `\n` (D4 je vykreslí jako `<br>`), prázdný řádek zůstává odstavcem
     a s `$keepTwigTags` přeskakuje značky `{{ … }}`, `{% … %}`, `{# … #}`
     (regex `\{\{[\s\S]*?\}\}|\{%[\s\S]*?%\}|\{#[\s\S]*?#\}`).
2. `PrintTextMarkdown` smazat; `PrintTextRenderer` volá
   `MarkdownRenderer::toHtml(…, MarkdownProfile::Print)`;
   `PrintTextCompiler` a `PrintSecurityPolicy` berou escaper z nového místa.
3. `modules/docs/core/prints/_layout/doc-base.css` — `.print-text table`:
   `border-collapse: collapse`, čáry stejné jako řádky dokladu (#162
   D135), odsazení buňky, `th` tučně, zarovnání podle výstupu rendereru.
   Nadpisy zůstávají „tučný řádek“.
4. Testy: `tests/Unit/Core/Markdown/MarkdownRendererTest.php` (převzít
   případy z `PrintTextMarkdownTest` + tabulka se zarovnáním, `\|` v buňce,
   jeden `\n` → `<br>`, odkaz v profilu `Email` (`https`, `mailto`,
   `javascript:` → jen text), obrázek), `MarkdownEmailHtmlTest` (styly na
   prvcích, obal, escapované HTML), `MarkdownEscaperTest` přesunout
   + `fromPlainText` (značky Twig beze změny, `1.` a `-` na začátku řádku,
   `*`, `_`, `|`, prázdný řádek, idempotence se **nepředpokládá** — viz D15).
   PHPUnit jen s `--filter` na nové a dotčené třídy.

### Commit 2 — formát sloupce, prvek formuláře, typ obsahu (D5, D9, D16)

1. **`ColumnDefinition`** — `public readonly ?string $format = null`;
   povolené `markdown` a `markdownTemplate`, jen u `text` / `longtext`
   (jinak `InvalidArgumentException` s id sloupce). `MetaController::
   serializeColumn()` posílá `format`, je-li nastavený.
2. **`FormElement`** — `'markdown'` do `ALLOWED_INPUT_TYPES`; nová
   vlastnost `bool $template = false`, na drát jako `template: true` jen
   když platí.
3. **Odvození:** `AutoFormBuilder` a `JsoncFormLoader::deriveInputType` —
   sloupec s `format` → `markdown` (+ `template` pro `markdownTemplate`).
   **`TabBuilder::markdown(column, label, required, readOnly, hidden, hint,
   triggers)`** — `template` z `colDefs[$column]->format`.
4. **`DetailContent`** — `'markdown'` do `TYPES` i `SHARED_TYPES`; tvar
   `{type: 'markdown', text: string, template?: true}`. Kontraktní testy
   (`DetailContractTest`, frontend `detailContent.test.mjs`) doplnit.
5. `modules/core/prints/tables/core_prints_texts.jsonc` — sloupec `text`
   dostane `"format": "markdownTemplate"`. `PrintTextsViewer::detailTabs`
   — text v detailu jako blok `markdown` s `template: true` (místo položky
   ve vlastnostech; skupina Text zůstane pro Umístění a Poznámku).
6. Dokumentace: `docs/table-definitions.md` (atribut `format`),
   `docs/edit-forms.md` (`input_type: markdown`, `template`,
   `TabBuilder::markdown`), `docs/frontend.md` (typ `markdown`).

### Commit 3 — frontend: editor a zobrazení (D2, D3, D4, D8, D9, D12, D13, D16)

1. **Závislosti** v `frontend/package.json`, **přesné verze** (bez `^`),
   ověřené v prototypu:

   ```
   prosemirror-commands 1.7.2      prosemirror-model 1.25.13
   prosemirror-history 1.5.1       prosemirror-schema-list 1.6.0
   prosemirror-inputrules 1.5.1    prosemirror-state 1.4.4
   prosemirror-keymap 1.2.3        prosemirror-tables 1.8.5
   prosemirror-markdown 1.13.9     prosemirror-view 1.42.9
   markdown-it 14.3.3
   ```

   `markdown-it` jen jedna kopie (`npm ls markdown-it` → `deduped`).
2. **Alias `entities`** → `src/utils/markdown/entitiesShim.js` (příloha A,
   konec) ve `vite.config.js` — ušetří ~75 kB mapy entit. Dashboard
   (`vite.dev.config.js`) editor nepotřebuje.
3. **`src/utils/markdown/`** — rozdělit přílohu A:
   - `schema.js` — schéma, `safeHref`;
   - `convert.js` — `parseMarkdown(text, {template})`,
     `toMarkdown(doc, {template})`, `TWIG_TAG`; **prázdný dokument → `''`**
     (prototyp vrací `'\n'`);
   - `commands.js` — příkazy lišty a stavy (`markActive`, `blockActive`,
     `listActive`, `inBlockquote`, `columnAlign`, `isInTable`);
   - `plugins.js` — zkratky (`inputRules`), klávesy (seznamy, tabulky),
     `tableEditing`, `normalizePlugin`, zvýraznění značek Twig **jen
     v režimu šablony** a pro všechny tři druhy značek, zástupný text,
     vkládání (`flattenPastedCells` + rozklad sloučených buněk — výpočet
     mřížky jako **čistá funkce** nad `{colspan, rowspan}[][]`, ať jde
     testovat bez DOM; DOM obal tenký), `clipboardTextParser`;
   - `editor.js` — `createEditor(mount, {markdown, template, placeholder,
     labelledBy, onChange, onLinkRequest})`;
   - `render.js` — `renderMarkdown(text, {template}) → DocumentFragment`
     přes `DOMSerializer.fromSchema(schema)`; odkazy `target="_blank"
     rel="noopener noreferrer"`; tabulka v obalu s vodorovným posuvem.
4. **`components/ui/MarkdownEditor.svelte`** — props `id`, `value`
   (bindable), `template`, `disabled`, `required`, `error`, `placeholder`,
   `labelledBy`. ProseMirror načítá **dynamickým importem**
   `utils/markdown/editor.js` v `onMount`; do načtení drží výšku pole.
   - Lišta podle D3 a ukázky: skupiny nadpisy | písmo | bloky + odkaz +
     tabulka | zpět/znovu | (vpravo) **Markdown**; kontextový řádek pro
     tabulku (řádek nad/pod, sloupec vlevo/vpravo, zarovnání, smazání
     řádku, sloupce, tabulky) — ikona + text, na úzkém displeji jen ikona
     s `aria-label`. V tabulce jsou blokové příkazy vypnuté.
   - `role="toolbar"`, `aria-pressed` u přepínačů, šipky vlevo/vpravo mezi
     tlačítky, `mousedown` na tlačítku `preventDefault` (editor nepřijde
     o výběr).
   - Režim **Markdown**: `<textarea>` neproporcionálním písmem; přepnutí
     zpět = `replaceMarkdown` s historií.
   - Odkaz: `ui/Popover.svelte` u tlačítka, pole adresy, Použít / Zrušit /
     Odebrat odkaz, chybová věta pro adresu, kterou `safeHref` odmítne;
     Ctrl+K. Esc přes zásobník vrstev (Pasti 3).
   - Synchronizace: změna dokumentu → `value = toMarkdown(…)`; změna
     `value` zvenku (načtení záznamu, `reload` formuláře), která se liší od
     posledně vydané hodnoty → nový stav bez historie.
   - Vložení proměnné (D12): kořen editoru nese `id`, posluchač události
     `shpd-insert-text` (`detail.text`) vloží text na výběr ProseMirroru
     (ve zdroji na kurzor textarey) a vrátí fokus.
   - Styly z tokenů `--shpd-*` (žádné pevné barvy), světlé i tmavé téma;
     obsah editoru: odstavec 16 px (`--shpd-font-size-field`), H2/H3 podle
     typografických rolí, tabulka s čarami `--shpd-color-border-strong`,
     záhlaví `--shpd-color-bg-secondary`, zvýraznění značek
     `--shpd-color-accent-soft` / `--shpd-color-accent-hover`. Pravidla pro
     DOM ProseMirroru přes `:global(…)` uvnitř kořene (Pasti 13), včetně
     základního CSS ProseMirroru (`white-space: break-spaces`, výběr buněk).
   - Lišta `position: sticky; top: 0` vůči rolovacímu kontejneru dialogu.
5. **`components/ui/MarkdownView.svelte`** — `text`, `template`; líně
   `render.js`, výsledek `replaceChildren()` do kořene; stejné styly obsahu
   jako editor (sdílený soubor stylů nebo `:global` blok).
6. **`FormElement.svelte`** — `element.input_type === 'markdown'` →
   `MarkdownEditor` (`template={element.template ?? false}`,
   `labelledBy` = id popisku pole). **`ContentBlock.svelte`** — `markdown`
   → `MarkdownView`.
7. **`PrintTextVariables.svelte`** — `findField()` hledá
   `[id^="shpd-<sloupec>-"]`; `<textarea>` jako dnes, jinak
   `dispatchEvent(new CustomEvent('shpd-insert-text', {detail: {text}}))`.
8. **Překlady** `i18n/cs.js`, `en.js` — klíče `markdownEditor.*` (popisky
   tlačítek, tooltipy se zkratkou, popover odkazu, chyba adresy, zástupný
   text); `npm run check:i18n`.
9. **Testy** (`frontend/tests/Unit/markdownConvert.test.mjs`): převod tam
   a zpět stabilní pro e-mail, tabulku se zarovnáním a `\|`, nadpis `#` →
   `##`, `*` → `-` u odrážek, Shift+Enter jako `\n`; režim šablony
   (`{{ a * b }}`, `{{ x|money }}` v buňce, `{% if %}…{% endif %}`,
   `{# … #}`, značka v tučném) a mimo šablonu (`{{ a \* b }}`); `safeHref`;
   rozklad sloučených buněk (`colspan`, `rowspan`, oboje). Node bere
   balíčky bez aliasu Vite — skutečný `entities`, to je v pořádku.

### Commit 4 — e-mail: slot Tělo e-mailu, dialog Odeslat, Odeslaná pošta (D10, D11, D15)

1. **`PrintTextSlot`** — `isEmail()` zůstává; nové `isMarkdown()` (vše
   kromě `emailSubject`) a `isPage()` (`!isEmail()`). `PrintTextRenderer`:
   escapování Markdown podle `isMarkdown()`, převod na HTML jen pro
   `isPage()`; spojení textů beze změny.
2. **Výchozí šablona těla** `email-body.txt.twig` → **`email-body.md.twig`**
   (soubor, `PrintEmailRenderer::BODY_TEMPLATE`, `docs/prints.md`, testy;
   grep na `email-body.txt` přes `--include=*.php,*.twig,*.md`).
   `PrintTwigFactory`: `autoescape` jako callable — `*.md.twig` →
   strategie `markdown` (escaper zaregistrovat jako v `PrintTextCompiler`),
   ostatní `FileExtensionEscapingStrategy::guess()`. Text šablony ověřit:
   nic, co by Markdown změnil (seznamy, `*`).
3. **`PrintTextsForm`** — slot `emailSubject` → `textarea` s nápovědou
   „Prostý text…“; ostatní sloty → `markdown('text')`, nápověda jen
   k proměnným (formátování ukazuje lišta).
4. **Převod textů (D15):** `core_prints_texts` — sloupec `text_format`
   (`varchar(10)`, nullable, bez výchozí hodnoty; existující řádky dostanou
   `NULL`). `PrintTextDocument` nastaví `markdown` při každém uložení.
   Nová `Shipard\Core\Prints\Texts\PrintTextsMarkdownConversion::run():
   int` volaná z `DsUpgradeCommand` **vždy** (jako backfilly kódů): řádky
   `text_format IS NULL` → slot `emailBody`: `text =
   MarkdownEscaper::fromPlainText(text, keepTwigTags: true)`; všem
   `text_format = 'markdown'`. Idempotentní díky sloupci. Výpis
   `[CONVERT] texts on prints: N e-mail bodies converted to Markdown` jen
   když N > 0. Ověřit, jestli datové sady (`dataset-dump` / `-seed`)
   tabulku nesou — pokud ano, sloupec přenést.
5. **Odeslaná pošta** — `core_mail_sent_messages.body_format`
   (`varchar(10)`, NOT NULL, výchozí `text`; hodnoty `text` | `markdown`).
   `RecordSendService::send()` ukládá `markdown`; import (#104) nechává
   `text`. `SentMessageTransport::enqueue()` (a cesta `resend()`):
   `bodyHtml = MarkdownEmailHtml::document(body)` pro `markdown`, jinak
   `null`; `bodyText` = uložené tělo beze změny (D10).
   `SentMessagesViewer::detailTabs` → blok `markdown` pro `markdown`, `text`
   jinak. `SentMessagesForm` (read-only `textarea`) beze změny.
6. **`SendDialog.svelte`** — tělo v `MarkdownEditor` (bez šablony,
   výška ~9 řádků); detekce úprav porovnává s **normalizovaným** tělem
   ze serveru (Pasti 2). Prázdné tělo blokuje Odeslat jako dnes.
7. Testy: `PrintTextRenderer` (slot `emailBody` escapuje hodnoty, nevrací
   HTML), `PrintEmailRenderer` (výchozí tělo: název firmy s `*` a `_`
   projde escapovaný), `PrintTextsMarkdownConversion` (převod, Twig
   značky beze změny, druhý běh nic), `SentMessageTransport` (HTML jen pro
   `markdown`), `SentMessagesViewer` (typ bloku podle `body_format`).
8. Dokumentace: `docs/prints.md` §5 a §12.4 (slot `emailBody` je Markdown,
   šablona `.md.twig`, D4), `docs/mail/sent.md` (`body_format`, HTML část,
   import).

### Commit 5 — dokumentace, nápověda, ověření

1. **`docs/markdown.md`** (nový): formát (D1b, D4, D8), deklarace sloupce
   a režim šablony (D5, D16), editor (D2, D3 — zkratky, tabulky, vkládání),
   zobrazení (D9), renderer a profily (D6), e-mail (D10), převod prostého
   textu (D11, D15), závislosti a velikost (D13), známé meze (hodnota
   s koncem řádku v buňce tabulky rozdělí řádek tabulky). Řádek do tabulky
   dokumentů v `CLAUDE.md`.
2. **Nápověda:** `help/faktury-vydane/texty-na-tiscich.md` (formátování
   lištou místo tabulky hvězdiček, tabulky, Enter / Shift+Enter, e-mail
   s formátováním, z řešení problémů pryč „hvězdičky v e-mailu“),
   `help/faktury-vydane/odeslani-faktury.md` (editor v okně Odeslat),
   `help/co-dnes-nejde.md` (e-mail už není jen prostý text; tabulky do
   textu jdou, obrázky ne). `python3 scripts/help-index.py --check`.
3. Řádek tasku do `tasks/README.md` (Editační formuláře), hlavička
   `**Stav:**`, `python3 scripts/tasks-index.py`.
4. **Ověření** na volném zdroji dat (`CLAUDE.local.md`), `ds-upgrade`,
   `npm run build`:
   - texty tisků: nový text s nadpisem, tabulkou a proměnnou v buňce
     (`{{ … |money }}`) → náhled tisku; nabídka proměnných vkládá do
     editoru; detail textu ukazuje formátování a značky;
   - existující text slotu Tělo e-mailu s `*` a číslem s tečkou na
     začátku řádku před `ds-upgrade` → po něm vypadá v návrhu stejně;
   - Odeslat e-mailem u vydané faktury: tučné, odrážky, tabulka → zpráva
     s HTML i textovou částí (`mail-send-test` / bezpečnostní režim pošty
     podle `docs/mail`), detail v Odeslané poště; starší zpráva dál jako
     text;
   - vložení tabulky z Excelu se sloučenými buňkami (jen ručně);
   - telefon (390 px): lišta se zalamuje, tabulka roluje do strany;
   - tmavé téma; `npm run build` — ProseMirror v samostatném chunku.

## Hotovo když

- [x] `src/Core/Markdown/` (renderer s profily `Print`, `Email`, e-mailový
      dokument, escaper s `fromPlainText`), `PrintTextMarkdown` pryč
- [x] Sloupec `format` (`markdown`, `markdownTemplate`) v definici,
      metadatech a odvození prvku; `TabBuilder::markdown()`
- [x] Typ obsahu `markdown` v kontraktu detailu i ve `ContentBlock`
- [x] Editor podle D2, D3, D8 a ukázky, líně načítaný, světlé i tmavé
      téma, telefon
- [x] Texty tisků v editoru, proměnné vkládané do editoru, tabulky
      v tisku
- [x] Tělo e-mailu je Markdown od šablony po odeslání, HTML i textová
      část, detail Odeslané pošty podle `body_format`
- [x] Převod textů Těla e-mailu v `ds-upgrade` (D15), idempotentní
- [x] Testy PHP (s `--filter`), `npm test`, `npm run check:i18n`,
      `npm run build`
- [x] `docs/markdown.md`, dotčené dokumenty, nápověda,
      `help-index.py --check`, `tasks-index.py --check`,
      `check-sensitive.py`
- [x] Ověření podle kroku 5.4 (bez vložení z Excelu — jen ručně); komentář
      do #192 odesílá člověk

## Pasti

1. **Značky Twig (D16).** V režimu šablony nesmí Markdown escapovat nic
   uvnitř `{{ … }}`, `{% … %}`, `{# … #}` a `|` uvnitř značky v buňce
   tabulky se neescapuje — Twig běží **před** Markdownem nad uloženým
   textem. Při čtení maskovat zástupnými znaky ze soukromé oblasti
   Unicode (`\uE000n\uE001`), po parsování vrátit (příloha A). Mimo režim
   šablony se složené závorky chovají jako text.
2. **Normalizace.** Editor ukládá Markdown ve své podobě (`-` u odrážek,
   `##`, prázdný řádek před seznamem, zarovnané tabulky). Porovnání
   „upraveno“ v `SendDialog` (a kdekoli jinde) dělat proti hodnotě
   prohnané stejným převodem, jinak dialog hlásí změnu hned po otevření.
   Totéž pro synchronizaci `value` zvenku — bez porovnání s posledně
   vydanou hodnotou vznikne smyčka.
3. **Esc** čte jen zásobník vrstev (`utils/layerStack.js`, test
   `escapeUsage.test.mjs`). Popover odkazu otevřít jako vrstvu
   (`openLayer` / `ui/Popover.svelte`), žádný vlastní posluchač Esc.
4. **`<input>` bez automatických oprav** (test
   `inputAutocorrectUsage.test.mjs`): pole adresy odkazu nese
   `autocorrect="off" autocapitalize="off" spellcheck="false"`.
   Zdrojová `<textarea>` opravy ponechává.
5. **Alias `entities`** platí pro celý build aplikace. Dnes ho používá jen
   `markdown-it` (`decodeHTML`, `decodeHTMLStrict`); nová závislost, která
   by chtěla jiné exporty, build shodí — pak alias zúžit.
6. **`PrintEmailRenderer::text()`** maže mezery na konci řádků, takže
   tvrdé zalomení `"  \n"` z escaperu je v těle jen `"\n"`. Díky D4
   (`soft_break` → `<br>`, editor `breaks: true`) se to vykreslí stejně —
   neopravovat.
7. **D4 mění stávající texty tisků:** jeden konec řádku byl dosud mezera,
   teď je to nový řádek. Záměr; zmínit v nápovědě.
8. **Zarovnání buněk v `league/commonmark`** — podle verze jde jako atribut
   `align` nebo styl (`table.alignment_attributes`). Ověřit výstup
   instalované verze a podle něj psát CSS tisku i inline styly e-mailu.
9. **Hodnota s koncem řádku v buňce tabulky** (adresa) se escapuje na
   tvrdé zalomení a řádek tabulky rozdělí. Neřešit, uvést v
   `docs/markdown.md`.
10. **Lišta `sticky`** se lepí k nejbližšímu rolovacímu předkovi — ve
    `FormDialog` je to tělo dialogu, ne okno.
11. **Líné načtení** — `MarkdownEditor.svelte` nesmí ProseMirror
    importovat staticky, jinak skončí v hlavním balíku. Po `npm run build`
    zkontrolovat chunky.
12. **Svelte a ProseMirror** — ProseMirror vlastní DOM uvnitř kořene;
    Svelte do kořene nic nerenderuje. `view.destroy()` při odpojení.
13. **Scoped styly Svelte** nedosáhnou na DOM vytvořený ProseMirrorem —
    `:global()` omezené na třídu kořene.
14. **Nový záznam** — `formData[column]` může být `null`; editor bere `''`.
15. **Prototyp v příloze A** má natvrdo `aria-labelledby: 'field-label'`
    a vrací `'\n'` pro prázdný dokument — v implementaci `labelledBy`
    z props a prázdný dokument `''`.
16. **Převod D15** nikdy na text, který už Markdown je: řídí ho výhradně
    `text_format IS NULL`, ne obsah textu.

## Poznámky k implementaci (2026-12-02)

**Odchylky od zadání**

- **Textová část e-mailu je bez zpětných lomítek** (zpřesnění D10). Funkce
  šablony (`t()`, `money`, `date`) nejsou pro Markdown bezpečné, takže se
  jejich výstup escapuje a uložené tělo nese „Dobrý den\,“ a
  „14\. 10\. 2026“. Uložený text (`body_text`) zůstává escapovaný
  Markdown; do `text/plain` jde přes `MarkdownEscaper::unescape()`.
  Escapovaný text je vidět v odpovědi `send-draft` a v `print-send
  --dry-run`.
- **Krok 2.5** (`format` u sloupce `text`, blok `markdown` v detailu textu)
  se přesunul do commitu 4 — dřív by detail posílal blok, který frontend
  neuměl, a jako Markdown by kreslil i předmět a nepřevedený text e-mailu.
- **Formulář Odeslané pošty** ukazuje tělo zprávy ve formátu Markdown
  editorem jen ke čtení (zadání: beze změny) — obyčejné pole by ukázalo
  zdroj se zpětnými lomítky.
- **`text_format` se zapisuje jen při uložení textu**, ne při každém
  uložení záznamu — změna stavu nepřevedeného řádku ho nesmí označit za
  převedený.
- **Převod D15** je třída modulu `core.prints`
  (`src/Upgrade/PrintTextsMarkdownConversion.php`), `DsUpgradeCommand` ji
  volá jen s aktivním modulem a existujícím sloupcem.
- **HTML část e-mailu má strop 60 kB** — `core_mail_outbox.body_html` je
  `text` a změna typu není bezpečný `MODIFY`; delší zpráva odejde jen
  s textovou částí.
- **Líné načtení** vyžadovalo vyjmout balíčky editoru z chunku `vendor`
  (`vite.config.js`), jinak by se ProseMirror načítal s aplikací.
- **Zarovnání sloupce tabulky** jde z rendereru jako styl `text-align` —
  atribut `align` by přebilo pravidlo ve stylech tisku.
- Sady dat texty tisků ani odeslanou poštu nenesou, krok „ověřit datové
  sady“ odpadl.

**Nález z ověření (šestý commit).** Editor escapoval začátek řádku jen na
začátku odstavce. Zalomení se ukládá jako prostý konec řádku (D4), takže
řádek „1. splátka“ nebo „- zbytek“ uvnitř odstavce se po první úpravě
v editoru uložil bez lomítka a změnil se v seznam — přesně u textů e-mailu
převedených D15. Opraveno v `convert.js` (začátek řádku i za zalomením,
navíc `1)`, osamocené `1.`, `===` a oddělovací řádek tabulky), testy
v `markdownConvert.test.mjs`.

**Ověřeno v prohlížeči** na volném zdroji dat se sadou `it-servis`:

- texty tisků — nový text s nadpisem, tabulkou a proměnnou s filtrem
  `money` v buňce zarovnané vpravo; nabídka proměnných vkládá do editoru
  i do obyčejného pole předmětu; detail ukazuje formátování a zvýrazněné
  značky; text se vytiskl (HTML i PDF) s hodnotou v buňce;
- převod D15 — text e-mailu s `*`, `1.`, `-` a `#` vložený před
  `ds-upgrade` vypadá po něm v návrhu, v editoru i v odeslané zprávě
  stejně; druhý `ds-upgrade` nic nepřevádí; otevření formuláře bez úprav
  nehlásí neuložené změny;
- dialog Odeslat — změna jazyka bez úprav se neptá, po úpravě ano; zpráva
  s tučným textem, odrážkami a tabulkou má ve frontě HTML část s inline
  styly i textovou část bez lomítek (pojistka pošty v režimu zachycení);
  detail Odeslané pošty kreslí Markdown, formulář editor jen ke čtení;
- šířka 390 px (lišta se zalamuje, stránka neroluje do strany), tmavý
  vzhled; chunky `editor`, `convert` a `render` se načítají až s prvním
  polem nebo textem v Markdownu.

**Neověřeno:** vložení tabulky z Excelu se sloučenými buňkami (rozklad
buněk kryje jen test čisté funkce), skutečné doručení zprávy poštovnímu
klientovi a zobrazení starší zprávy `body_format = text` (na ověřovacím
zdroji dat žádná nebyla — kryjí ji testy).

## Příloha A — jádro prototypu (`editor.js`)

Ověřeno: převod tam a zpět (e-mail, tabulky, značky Twig v režimu
šablony) v Node, editor v prohlížeči na počítači i telefonu (ukázka
v #192), rozklad sloučených buněk v jsdom. Sestavené jádro ~340 kB
minifikované, ~107 kB gzip. Lišta a popover odkazu z ukázky nejsou
součástí — patří do `MarkdownEditor.svelte` (krok 3.4).

```js
// Prototyp varianty C (#192): WYSIWYG nad ProseMirrorem, ukládá Markdown.
import { Schema, Slice, Fragment } from 'prosemirror-model';
import { EditorState, Plugin, TextSelection } from 'prosemirror-state';
import { EditorView, Decoration, DecorationSet } from 'prosemirror-view';
import { keymap } from 'prosemirror-keymap';
import { history, undo, redo } from 'prosemirror-history';
import {
  baseKeymap, toggleMark, setBlockType, wrapIn, lift, chainCommands, exitCode,
} from 'prosemirror-commands';
import { wrapInList, splitListItem, liftListItem, sinkListItem } from 'prosemirror-schema-list';
import {
  inputRules, wrappingInputRule, textblockTypeInputRule, InputRule,
  ellipsis, undoInputRule,
} from 'prosemirror-inputrules';
import {
  MarkdownParser, MarkdownSerializer, defaultMarkdownSerializer,
} from 'prosemirror-markdown';
import MarkdownIt from 'markdown-it';
import {
  tableNodes, tableEditing, goToNextCell, isInTable, selectedRect,
  addRowAfter, addRowBefore, addColumnBefore, addColumnAfter, deleteRow, deleteColumn, deleteTable,
} from 'prosemirror-tables';

// ---------- Schéma: jen to, co umí Markdown (D1b, D3, D8) ----------

const clampLevel = (n) => (n <= 2 ? 2 : 3);

// Tabulky v rozsahu GFM (D8): v buňce jen řádkový text, bez slučování a šířek,
// zarovnání per sloupec. První řádek je vždy záhlaví (hlídá normalizePlugin).
const ALIGNS = ['left', 'center', 'right'];
const tNodes = tableNodes({
  tableGroup: 'block',
  cellContent: 'text*',
  cellAttributes: {
    align: {
      default: null,
      getFromDOM: (dom) => {
        const v = (dom.style.textAlign || dom.getAttribute('align') || '').toLowerCase();
        return ALIGNS.includes(v) ? v : null;
      },
      setDOMAttr: (v, attrs) => { if (v) attrs.style = `text-align:${v}`; },
    },
  },
});
// Sloučené buňky GFM neumí: colspan/rowspan se při čtení zahodí, chybějící
// buňky doplní fixTables z prosemirror-tables.
for (const k of ['table_cell', 'table_header']) {
  const pd = tNodes[k].parseDOM[0];
  const orig = pd.getAttrs;
  tNodes[k].parseDOM = [{ ...pd, getAttrs: (dom) => ({ ...orig(dom), colspan: 1, rowspan: 1, colwidth: null }) }];
}
tNodes.table.toDOM = () => ['div', { class: 'tableWrapper' }, ['table', ['tbody', 0]]];

export const schema = new Schema({
  nodes: {
    doc: { content: 'block+' },
    paragraph: {
      content: 'inline*', group: 'block',
      parseDOM: [{ tag: 'p' }], toDOM: () => ['p', 0],
    },
    heading: {
      attrs: { level: { default: 2 } },
      content: 'text*', group: 'block', defining: true,
      parseDOM: [1, 2, 3, 4, 5, 6].map((l) => ({ tag: 'h' + l, attrs: { level: clampLevel(l) } })),
      toDOM: (n) => ['h' + n.attrs.level, 0],
    },
    blockquote: {
      content: 'block+', group: 'block', defining: true,
      parseDOM: [{ tag: 'blockquote' }], toDOM: () => ['blockquote', 0],
    },
    ordered_list: {
      content: 'list_item+', group: 'block',
      attrs: { order: { default: 1 }, tight: { default: true } },
      parseDOM: [{ tag: 'ol', getAttrs: (d) => ({ order: d.hasAttribute('start') ? +d.getAttribute('start') : 1 }) }],
      toDOM: (n) => ['ol', n.attrs.order === 1 ? {} : { start: n.attrs.order }, 0],
    },
    bullet_list: {
      content: 'list_item+', group: 'block',
      attrs: { tight: { default: true } },
      parseDOM: [{ tag: 'ul' }], toDOM: () => ['ul', 0],
    },
    list_item: {
      content: 'paragraph block*', defining: true,
      parseDOM: [{ tag: 'li' }], toDOM: () => ['li', 0],
    },
    ...tNodes,
    text: { group: 'inline' },
    hard_break: {
      inline: true, group: 'inline', selectable: false,
      parseDOM: [{ tag: 'br' }], toDOM: () => ['br'],
    },
  },
  marks: {
    strong: {
      parseDOM: [
        { tag: 'strong' },
        { tag: 'b', getAttrs: (n) => n.style.fontWeight !== 'normal' && null },
        { style: 'font-weight', getAttrs: (v) => /^(bold(er)?|[6-9]\d{2,})$/.test(v) && null },
      ],
      toDOM: () => ['strong', 0],
    },
    em: {
      parseDOM: [{ tag: 'i' }, { tag: 'em' }, { style: 'font-style=italic' }],
      toDOM: () => ['em', 0],
    },
    strike: {
      parseDOM: [{ tag: 's' }, { tag: 'del' }, { tag: 'strike' },
        { style: 'text-decoration', getAttrs: (v) => v.includes('line-through') && null }],
      toDOM: () => ['s', 0],
    },
    link: {
      attrs: { href: {}, title: { default: null } },
      inclusive: false,
      parseDOM: [{
        tag: 'a[href]',
        getAttrs: (d) => {
          const href = safeHref(d.getAttribute('href'));
          return href ? { href, title: d.getAttribute('title') } : false;
        },
      }],
      toDOM: (m) => ['a', { href: m.attrs.href, title: m.attrs.title, rel: 'noopener noreferrer' }, 0],
    },
  },
});

// Odkaz jen http(s) a mailto (D3); holý e-mail → mailto:, bez schématu → https://.
export function safeHref(raw) {
  const v = (raw || '').trim();
  if (v === '') return null;
  if (/^(https?:|mailto:)/i.test(v)) return v;
  if (/^[a-z][a-z0-9+.-]*:/i.test(v)) return null; // javascript:, data: …
  if (/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v)) return 'mailto:' + v;
  return 'https://' + v;
}

// ---------- Markdown ↔ dokument ----------

// Enter v textu = zalomení řádku (D4): markdown-it `breaks`, softbreak → hard_break.
const md = MarkdownIt('commonmark', { html: false, breaks: true })
  .enable(['strikethrough', 'table'])
  .disable(['code', 'fence', 'image', 'hr', 'html_block', 'html_inline', 'backticks']);

function listIsTight(tokens, i) {
  while (++i < tokens.length) if (tokens[i].type !== 'list_item_open') return tokens[i].hidden;
  return false;
}

function cellAlign(tok) {
  const mt = /text-align:\s*(left|center|right)/.exec(tok.attrGet('style') || '');
  return { align: mt ? mt[1] : null };
}

const parser = new MarkdownParser(schema, md, {
  blockquote: { block: 'blockquote' },
  paragraph: { block: 'paragraph' },
  list_item: { block: 'list_item' },
  bullet_list: { block: 'bullet_list', getAttrs: (_t, tokens, i) => ({ tight: listIsTight(tokens, i) }) },
  ordered_list: {
    block: 'ordered_list',
    getAttrs: (tok, tokens, i) => ({ order: +tok.attrGet('start') || 1, tight: listIsTight(tokens, i) }),
  },
  heading: { block: 'heading', getAttrs: (tok) => ({ level: clampLevel(+tok.tag.slice(1)) }) },
  table: { block: 'table' },
  thead: { ignore: true },
  tbody: { ignore: true },
  tr: { block: 'table_row' },
  th: { block: 'table_header', getAttrs: cellAlign },
  td: { block: 'table_cell', getAttrs: cellAlign },
  hardbreak: { node: 'hard_break' },
  softbreak: { node: 'hard_break' },
  em: { mark: 'em' },
  strong: { mark: 'strong' },
  s: { mark: 'strike' },
  link: {
    mark: 'link',
    getAttrs: (tok) => ({ href: safeHref(tok.attrGet('href')) || '#', title: tok.attrGet('title') || null }),
  },
});

const base = defaultMarkdownSerializer;

function cellMarkdown(cell) {
  const doc = schema.node('doc', null, [schema.node('paragraph', null, cell.content)]);
  const out = serializer.serialize(doc).trim().replace(/\n+/g, ' ');
  if (!templateMode) return out.replace(/\|/g, '\\|');
  // Svislá čára mimo značky Twig se escapuje; uvnitř značky je to filtr.
  let res = '';
  let last = 0;
  for (const mt of out.matchAll(TWIG_TAG)) {
    res += out.slice(last, mt.index).replace(/\|/g, '\\|') + mt[0];
    last = mt.index + mt[0].length;
  }
  return res + out.slice(last).replace(/\|/g, '\\|');
}

// Tabulka GFM se zarovnanými sloupci — uložený Markdown jde číst i bez editoru.
function serializeTable(state, node) {
  const rows = [];
  node.forEach((row) => { const cells = []; row.forEach((c) => cells.push(cellMarkdown(c))); rows.push(cells); });
  const cols = Math.max(...rows.map((r) => r.length));
  const head = node.firstChild;
  const aligns = Array.from({ length: cols }, (_, i) => (i < head.childCount ? head.child(i).attrs.align : null));
  const len = (t) => [...t].length;
  const widths = Array.from({ length: cols }, (_, i) => Math.max(3, ...rows.map((r) => len(r[i] || ''))));
  const pad = (t, i) => {
    const d = widths[i] - len(t);
    if (aligns[i] === 'right') return ' '.repeat(d) + t;
    if (aligns[i] === 'center') { const l = Math.floor(d / 2); return ' '.repeat(l) + t + ' '.repeat(d - l); }
    return t + ' '.repeat(d);
  };
  const line = (cells) => '| ' + widths.map((_, i) => pad(cells[i] || '', i)).join(' | ') + ' |';
  const delim = '| ' + widths.map((w, i) => {
    const a = aligns[i];
    if (a === 'center') return ':' + '-'.repeat(w - 2) + ':';
    if (a === 'right') return '-'.repeat(w - 1) + ':';
    if (a === 'left') return ':' + '-'.repeat(w - 1);
    return '-'.repeat(w);
  }).join(' | ') + ' |';
  const lines = [line(rows[0]), delim, ...rows.slice(1).map(line)];
  lines.forEach((l, i) => { state.write(l); if (i < lines.length - 1) state.ensureNewLine(); });
  state.closeBlock(node);
}

const serializer = new MarkdownSerializer({
  blockquote: base.nodes.blockquote,
  heading: base.nodes.heading,
  paragraph: base.nodes.paragraph,
  bullet_list(state, node) { state.renderList(node, '  ', () => '- '); },
  ordered_list: base.nodes.ordered_list,
  list_item: base.nodes.list_item,
  text(state, node) {
    if (!templateMode) return base.nodes.text(state, node);
    let last = 0;
    for (const mt of node.text.matchAll(TWIG_TAG)) {
      if (mt.index > last) state.text(node.text.slice(last, mt.index), !state.inAutolink);
      state.text(mt[0], false);
      last = mt.index + mt[0].length;
    }
    if (last < node.text.length) state.text(node.text.slice(last), !state.inAutolink);
  },
  table: serializeTable,
  // Zalomení řádku = prostý konec řádku (D4), ne CommonMark `\`.
  hard_break(state, node, parent, index) {
    for (let i = index + 1; i < parent.childCount; i++) {
      if (parent.child(i).type !== node.type) { state.write('\n'); return; }
    }
  },
}, {
  em: base.marks.em,
  strong: base.marks.strong,
  link: base.marks.link,
  strike: { open: '~~', close: '~~', mixable: true, expelEnclosingWhitespace: true },
});

// Značky Twig (`{{ … }}`, `{% … %}`, `{# … #}`) jsou v šabloně atomy: Markdown
// do nich nesmí sáhnout při čtení (`|` filtru by v tabulce rozdělil buňku)
// ani při zápisu (`*` násobení by dostala `\`). Platí jen v režimu šablony
// (texty tisků, šablony smluv); jinde jsou složené závorky obyčejný text.
export const TWIG_TAG = /\{\{[\s\S]*?\}\}|\{%[\s\S]*?%\}|\{#[\s\S]*?#\}/g;
const PH_OPEN = '\uE000';
const PH_CLOSE = '\uE001';
const PH = /\uE000(\d+)\uE001/g;

let templateMode = false;

export function parseMarkdown(text, { template = false } = {}) {
  if (!template) return parser.parse(text || '');
  const tags = [];
  const masked = (text || '').replace(TWIG_TAG, (t) => PH_OPEN + (tags.push(t) - 1) + PH_CLOSE);
  const doc = parser.parse(masked);
  return restoreTags(doc, tags);
}

function restoreTags(doc, tags) {
  const fix = (s) => s.replace(PH, (_, i) => tags[+i] ?? '');
  const walk = (node) => {
    if (node.isText) {
      const t = fix(node.text);
      return t === node.text ? node : schema.text(t, node.marks);
    }
    const kids = [];
    node.forEach((c) => kids.push(walk(c)));
    return node.copy(Fragment.from(kids));
  };
  return walk(doc);
}

export function toMarkdown(doc, { template = false } = {}) {
  templateMode = template;
  try {
    return serializer.serialize(doc, { tightLists: true }).replace(/\n+$/, '') + '\n';
  } finally {
    templateMode = false;
  }
}

// ---------- Markdown zkratky při psaní (varianta C) ----------

function markRule(re, markType, delimLen) {
  return new InputRule(re, (state, match, start, end) => {
    const inner = match[2];
    const lead = match[1].length;
    const textStart = start + lead;
    const tr = state.tr;
    tr.delete(textStart + delimLen + inner.length, end);
    tr.delete(textStart, textStart + delimLen);
    tr.addMark(textStart, textStart + inner.length, markType.create());
    tr.removeStoredMark(markType);
    return tr;
  });
}

const n = schema.nodes;
const m = schema.marks;

const rules = inputRules({
  rules: [
    ellipsis,
    textblockTypeInputRule(/^(#{1,3})\s$/, n.heading, (mt) => ({ level: clampLevel(mt[1].length) })),
    wrappingInputRule(/^\s*([-+*])\s$/, n.bullet_list),
    wrappingInputRule(/^(\d+)\.\s$/, n.ordered_list, (mt) => ({ order: +mt[1] }),
      (mt, node) => node.childCount + node.attrs.order === +mt[1]),
    wrappingInputRule(/^\s*>\s$/, n.blockquote),
    markRule(/(^|[^*])\*\*([^*\s](?:[^*]*[^*\s])?)\*\*$/, m.strong, 2),
    markRule(/(^|[^*\w])\*([^*\s](?:[^*]*[^*\s])?)\*$/, m.em, 1),
    markRule(/(^|[^_\w])_([^_\s](?:[^_]*[^_\s])?)_$/, m.em, 1),
    markRule(/(^|[^~])~~([^~\s](?:[^~]*[^~\s])?)~~$/, m.strike, 2),
  ],
});

// ---------- Příkazy pro lištu ----------

export function markActive(state, type) {
  const { from, $from, to, empty } = state.selection;
  if (empty) return !!type.isInSet(state.storedMarks || $from.marks());
  return state.doc.rangeHasMark(from, to, type);
}

export function blockActive(state, type, attrs = {}) {
  const { $from, to } = state.selection;
  const parent = $from.parent;
  if (parent.type !== type || to > $from.end()) return false;
  return Object.keys(attrs).every((k) => parent.attrs[k] === attrs[k]);
}

function findAncestor(state, pred) {
  const { $from } = state.selection;
  for (let d = $from.depth; d > 0; d--) {
    const node = $from.node(d);
    if (pred(node)) return { node, depth: d, pos: $from.before(d) };
  }
  return null;
}

export function listActive(state, type) {
  const found = findAncestor(state, (nd) => nd.type === n.bullet_list || nd.type === n.ordered_list);
  return !!found && found.node.type === type;
}

export function inBlockquote(state) {
  return !!findAncestor(state, (nd) => nd.type === n.blockquote);
}

export const commands = {
  heading: (level) => (state, dispatch) => (blockActive(state, n.heading, { level })
    ? setBlockType(n.paragraph)(state, dispatch)
    : setBlockType(n.heading, { level })(state, dispatch)),
  strong: toggleMark(m.strong),
  em: toggleMark(m.em),
  strike: toggleMark(m.strike),
  list: (type) => (state, dispatch) => {
    const found = findAncestor(state, (nd) => nd.type === n.bullet_list || nd.type === n.ordered_list);
    if (found && found.node.type === type) return liftListItem(n.list_item)(state, dispatch);
    if (found) {
      if (dispatch) dispatch(state.tr.setNodeMarkup(found.pos, type, type === n.ordered_list ? { order: 1, tight: true } : { tight: true }));
      return true;
    }
    return wrapInList(type)(state, dispatch);
  },
  quote: (state, dispatch) => (inBlockquote(state) ? lift(state, dispatch) : wrapIn(n.blockquote)(state, dispatch)),
  undo, redo,
  insertTable: (state, dispatch) => {
    if (isInTable(state)) return false;
    const { $from } = state.selection;
    if (!$from.parent.isTextblock) return false;
    if (dispatch) {
      const row = (type) => n.table_row.create(null, [type.createAndFill(), type.createAndFill(), type.createAndFill()]);
      const table = n.table.create(null, [row(n.table_header), row(n.table_cell), row(n.table_cell)]);
      const tr = state.tr;
      const start = $from.depth >= 1 ? $from.before(1) : 0;
      if ($from.parent.content.size === 0 && $from.depth === 1) tr.replaceWith($from.before(), $from.after(), table);
      else tr.replaceSelectionWith(table);
      let target = null;
      tr.doc.nodesBetween(start, tr.doc.content.size, (nd, pos) => {
        if (target !== null) return false;
        if (nd.type === n.table_header) { target = pos + 1; return false; }
        return true;
      });
      if (target !== null) tr.setSelection(TextSelection.create(tr.doc, target));
      dispatch(tr.scrollIntoView());
    }
    return true;
  },
  addRowBefore, addRowAfter, addColumnBefore, addColumnAfter, deleteRow, deleteColumn, deleteTable,
  align: (dir) => (state, dispatch) => {
    if (!isInTable(state)) return false;
    const rect = selectedRect(state);
    const val = columnAlign(state) === dir ? null : dir;
    if (dispatch) {
      const tr = state.tr;
      for (let col = rect.left; col < rect.right; col++) {
        for (let row = 0; row < rect.map.height; row++) {
          const cp = rect.tableStart + rect.map.map[row * rect.map.width + col];
          const cell = tr.doc.nodeAt(cp);
          tr.setNodeMarkup(cp, null, { ...cell.attrs, align: val });
        }
      }
      dispatch(tr);
    }
    return true;
  },
};

export function columnAlign(state) {
  if (!isInTable(state)) return null;
  const rect = selectedRect(state);
  return state.doc.nodeAt(rect.tableStart + rect.map.map[rect.left]).attrs.align;
}

export { isInTable };

export const nodes = n;
export { m as marks };

// Enter v buňce = buňka pod; v posledním řádku přidá řádek, prázdný poslední
// řádek smaže a kurzor dá za tabulku.
function cellDown(state, dispatch, view) {
  if (!isInTable(state)) return false;
  const rect = selectedRect(state);
  if (!dispatch) return true;
  if (rect.bottom >= rect.map.height) {
    const tablePos = rect.tableStart - 1;
    const lastRow = rect.table.lastChild;
    let rowEmpty = true;
    lastRow.forEach((c) => { if (c.content.size > 0) rowEmpty = false; });
    if (rowEmpty && rect.map.height > 2) {
      deleteRow(state, dispatch);
      const st = view.state;
      const after = tablePos + st.doc.nodeAt(tablePos).nodeSize;
      view.dispatch(st.tr.setSelection(TextSelection.near(st.doc.resolve(Math.min(after + 1, st.doc.content.size)))).scrollIntoView());
      return true;
    }
    addRowAfter(state, dispatch);
    return cellDown(view.state, view.dispatch, view);
  }
  const cp = rect.tableStart + rect.map.map[rect.bottom * rect.map.width + rect.left];
  const cell = state.doc.nodeAt(cp);
  dispatch(state.tr.setSelection(TextSelection.create(state.doc, cp + 1 + cell.content.size)).scrollIntoView());
  return true;
}

function cellTab(state, dispatch, view) {
  if (!isInTable(state)) return false;
  if (goToNextCell(1)(state, dispatch)) return true;
  if (!dispatch) return true;
  addRowAfter(state, dispatch);
  goToNextCell(1)(view.state, view.dispatch);
  return true;
}

const tableKeys = keymap({
  Tab: cellTab,
  'Shift-Tab': (state, dispatch) => (isInTable(state) ? (goToNextCell(-1)(state, dispatch), true) : false),
  Enter: cellDown,
  'Shift-Enter': (state) => isInTable(state),
});

// První řádek tabulky = záhlaví, ostatní = buňky; za tabulkou na konci
// dokumentu vždy odstavec, aby se z ní dalo odejít.
const normalizePlugin = new Plugin({
  appendTransaction(trs, _old, state) {
    if (!trs.some((t) => t.docChanged)) return null;
    let tr = null;
    state.doc.descendants((node, pos) => {
      if (node.type !== n.table) return !node.isTextblock;
      let rowPos = pos + 1;
      node.forEach((row, _o, ri) => {
        let cellPos = rowPos + 1;
        row.forEach((cell) => {
          const want = ri === 0 ? n.table_header : n.table_cell;
          if (cell.type !== want) { tr = tr || state.tr; tr.setNodeMarkup(cellPos, want, cell.attrs); }
          cellPos += cell.nodeSize;
        });
        rowPos += row.nodeSize;
      });
      return false;
    });
    const doc = tr ? tr.doc : state.doc;
    if (doc.lastChild && doc.lastChild.type === n.table) {
      tr = tr || state.tr;
      tr.insert(doc.content.size, n.paragraph.create());
    }
    return tr;
  },
});

// Sloučené buňky (colspan/rowspan) rozloží na mřížku: obsah zůstane v buňce
// vlevo nahoře, ostatní pozice dostanou prázdnou buňku — data se neposunou
// do cizích sloupců (D8).
export function expandSpans(table) {
  const doc = table.ownerDocument;
  const rows = [...table.querySelectorAll('tr')].filter((tr) => tr.closest('table') === table);
  const pending = []; // pending[col] = počet řádků, které ještě obsadí rowspan shora
  rows.forEach((tr) => {
    const cells = [...tr.children].filter((c) => /^T[DH]$/.test(c.tagName));
    let col = 0;
    const out = [];
    const take = () => {
      while (pending[col] > 0) { pending[col]--; out.push(doc.createElement('td')); col++; }
    };
    for (const cell of cells) {
      take();
      const cs = Math.max(1, +cell.getAttribute('colspan') || 1);
      const rs = Math.max(1, +cell.getAttribute('rowspan') || 1);
      cell.removeAttribute('colspan');
      cell.removeAttribute('rowspan');
      out.push(cell);
      if (rs > 1) pending[col] = Math.max(pending[col] || 0, rs - 1);
      for (let i = 1; i < cs; i++) {
        out.push(doc.createElement(cell.tagName.toLowerCase()));
        if (rs > 1) pending[col + i] = Math.max(pending[col + i] || 0, rs - 1);
      }
      col += cs;
    }
    take();
    tr.replaceChildren(...out);
  });
}

// Buňky z Wordu nesou odstavce a zalomení — GFM buňka je jeden řádek.
export function flattenPastedCells(html) {
  if (!/<t[dh][\s>]/i.test(html)) return html;
  const tpl = document.createElement('template');
  tpl.innerHTML = html;
  tpl.content.querySelectorAll('table').forEach(expandSpans);
  tpl.content.querySelectorAll('td, th').forEach((cell) => {
    cell.querySelectorAll('br').forEach((br) => br.replaceWith(' '));
    cell.querySelectorAll('p, div, li, ul, ol, h1, h2, h3, h4, h5, h6, blockquote').forEach((el) => {
      el.after(' ');
      el.replaceWith(...el.childNodes);
    });
  });
  return tpl.innerHTML;
}

// ---------- Proměnné šablony {{ … }} — jen zvýraznění ----------

const variablePlugin = new Plugin({
  props: {
    decorations(state) {
      const decos = [];
      state.doc.descendants((node, pos) => {
        if (!node.isText) return;
        const re = /\{\{\s*[^{}]+?\s*\}\}/g;
        let mt;
        while ((mt = re.exec(node.text)) !== null) {
          decos.push(Decoration.inline(pos + mt.index, pos + mt.index + mt[0].length, { class: 'pm-var' }));
        }
      });
      return DecorationSet.create(state.doc, decos);
    },
  },
});

const placeholderPlugin = (text) => new Plugin({
  props: {
    decorations(state) {
      const doc = state.doc;
      if (doc.childCount === 1 && doc.firstChild.isTextblock && doc.firstChild.content.size === 0) {
        return DecorationSet.create(doc, [Decoration.node(0, doc.firstChild.nodeSize, { class: 'pm-empty', 'data-placeholder': text })]);
      }
      return null;
    },
  },
});

// ---------- Vytvoření editoru ----------

export function createEditor(mount, { markdown = '', placeholder = '', onUpdate, onLinkRequest }) {
  const hardBreak = chainCommands(exitCode, (state, dispatch) => {
    if (dispatch) dispatch(state.tr.replaceSelectionWith(n.hard_break.create()).scrollIntoView());
    return true;
  });

  const keys = keymap({
    'Mod-z': undo, 'Shift-Mod-z': redo, 'Mod-y': redo,
    Backspace: undoInputRule,
    'Mod-b': toggleMark(m.strong), 'Mod-i': toggleMark(m.em), 'Mod-Shift-x': toggleMark(m.strike),
    'Shift-Enter': hardBreak,
    Enter: splitListItem(n.list_item),
    Tab: sinkListItem(n.list_item), 'Shift-Tab': liftListItem(n.list_item),
    'Mod-Alt-2': commands.heading(2), 'Mod-Alt-3': commands.heading(3),
    'Mod-Alt-0': setBlockType(n.paragraph),
    'Mod-k': () => { onLinkRequest?.(); return true; },
  });

  const makeState = (doc) => EditorState.create({
    doc,
    plugins: [rules, tableKeys, keys, keymap(baseKeymap), tableEditing(), history(), normalizePlugin, variablePlugin, placeholderPlugin(placeholder)],
  });

  const view = new EditorView(mount, {
    state: makeState(parseMarkdown(markdown)),
    attributes: { class: 'pm-content', role: 'textbox', 'aria-multiline': 'true', 'aria-labelledby': 'field-label', spellcheck: 'true', lang: 'cs' },
    transformPastedHTML: flattenPastedCells,
    // Vložený prostý text (např. odpověď z chatu) se čte jako Markdown.
    clipboardTextParser(text) {
      const doc = parseMarkdown(text);
      // Jeden odstavec vloží do řádku, víc bloků (nadpis, seznam) vloží jako bloky.
      if (doc.childCount === 1 && doc.firstChild.type === schema.nodes.paragraph) return Slice.maxOpen(doc.content);
      return new Slice(doc.content, 0, 0);
    },
    dispatchTransaction(tr) {
      view.updateState(view.state.apply(tr));
      onUpdate?.(view);
    },
  });

  return {
    view,
    getMarkdown: () => toMarkdown(view.state.doc),
    // Nový obsah se zachovanou historií (návrat ze zdroje jde vrátit Ctrl+Z).
    replaceMarkdown(text) {
      const doc = parseMarkdown(text);
      const tr = view.state.tr.replaceWith(0, view.state.doc.content.size, doc.content);
      tr.setSelection(TextSelection.atStart(tr.doc));
      view.dispatch(tr);
    },
    // Úplně nový dokument bez historie (přepnutí ukázky).
    load(text) {
      view.updateState(makeState(parseMarkdown(text)));
      onUpdate?.(view);
    },
    run(cmd) {
      cmd(view.state, view.dispatch, view);
      view.focus();
    },
    can: (cmd) => cmd(view.state),
  };
}
```

`entitiesShim.js`:

```js
// Prohlížeč umí entity dekódovat sám — ušetří ~75 kB mapy z balíku `entities`.
const ta = typeof document !== 'undefined' ? document.createElement('textarea') : null;
export function decodeHTML(s) { if (!ta || s.indexOf('&') < 0) return s; ta.innerHTML = s; return ta.value; }
export const decodeHTMLStrict = decodeHTML;
```
