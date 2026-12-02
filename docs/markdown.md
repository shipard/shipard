# Markdown — formátovaný text

Textové pole, do kterého uživatel píše formátovaný text, ukládá **Markdown**
a upravuje se ve vizuálním editoru (#192 D1b–D16). Tenhle dokument je
rozcestník: říká, co formát je, kde se deklaruje, kudy teče od editoru po
tisk a e-mail, a jaké má meze. Podrobnosti jednotlivých vrstev jsou
v dokumentech, na které odkazuje.

První dva uživatelé (fáze 1, `tasks/markdown-editor-phase1.md`): **texty na
tiscích** (`core_prints_texts.text`) a **text e-mailu**, kterým odchází
záznam (dialog Odeslat, `core_mail_sent_messages.body_text`).

## 1. Formát

| | |
|---|---|
| Základ | CommonMark |
| Navíc | přeškrtnutí `~~text~~`, tabulky GFM |
| Nadpisy | jen druhá a třetí úroveň — `#` se uloží jako `##`, `####` a hlubší jako `###` |
| Konec řádku | **jeden konec řádku v odstavci je nový řádek** (D4), prázdný řádek je nový odstavec |
| Odkaz | jen `http(s)` a `mailto` |
| Není | obrázky, HTML, kód (řádkový ani blok), vodorovná čára, vnořené bloky v buňce tabulky |

**Konec řádku (D4).** Enter v editoru je nový odstavec, Shift+Enter nový
řádek. Nový řádek se ukládá jako prostý konec řádku — ne jako dvě mezery
ani zpětné lomítko CommonMarku — a všude se kreslí jako `<br>`: v editoru,
v detailu, v tisku i v e-mailu. Text psaný do obyčejného pole proto po
přechodu na Markdown vypadá stejně, jak ho autor napsal.

**Tabulky (D8).** První řádek je záhlaví. Buňka nese jen řádkový text
(tučné, kurzíva, přeškrtnutí, odkaz) — žádný odstavec, seznam ani zalomení.
Buňky nejdou slučovat a sloupce nemají šířku; zarovnat jde celý sloupec
(dvojtečky v oddělovacím řádku).

**Co formát nezná, zůstává textem.** Značky obrázku, kódu nebo HTML se
v editoru ukážou tak, jak jsou napsané, a tak se i uloží — nic se tiše
neztratí. Renderer na serveru HTML ve vstupu escapuje a obrázek nahradí
jeho popiskem (kap. 5).

### Podoba, kterou ukládá editor

Editor zapisuje Markdown jedním způsobem: odrážky pomlčkou, číslování
`1.`, nadpisy `##` / `###`, tabulku se zarovnanými sloupci (uložený text
jde číst i bez editoru), zalomení prostým koncem řádku. Text zapsaný jinak
(`*` u odrážek, `#`) se při první úpravě přepíše do téhle podoby; do té
doby zůstává, jak je — editor hodnotu po otevření sám nemění
(`docs/frontend.md` → Editor Markdownu).

Zpětné lomítko editor píše jen tam, kde by bez něj Markdown četl něco
jiného: před znaky formátování v textu (`*`, `_`, `` ` ``, `~`, `[`, `]`,
`\`) a na **začátku řádku**, který by jinak začal blok — `- `, `+ `, `>`,
`#`, `1.` a `1)`. Začátek řádku je začátek odstavce **i text hned za
zalomením řádku**: zalomení je prostý konec řádku, takže „1. splátka“ na
druhém řádku odstavce by se bez lomítka přečetlo jako číslovaný seznam. Za
zalomením se navíc escapuje podtržení nadpisu (`===`) a řádek, který
vypadá jako oddělovací řádek tabulky. V buňce tabulky se číslo s tečkou
neescapuje. Pravidla jsou v `frontend/src/utils/markdown/convert.js`
(`lineStartPrefix`, `writeText`), případy v
`frontend/tests/Unit/markdownConvert.test.mjs`.

## 2. Deklarace: `format` u sloupce

Že je obsah sloupce Markdown, říká **definice tabulky** (D5) — atribut
`format` u sloupce typu `text` nebo `longtext`
(`docs/table-definitions.md` § 5 → Formát obsahu):

| `format` | |
|---|---|
| `markdown` | text je Markdown; složené závorky jsou obyčejný text |
| `markdownTemplate` | Markdown, který před vykreslením projde Twigem (D16) |

Databáze se nemění. Atribut čte:

- **metadata** (`MetaController::serializeColumn()`),
- **formulář** — `AutoFormBuilder` a `JsoncFormLoader` odvodí prvek
  `input_type: markdown`, `TabBuilder::markdown()` vezme `template` ze
  sloupce (`docs/edit-forms.md` §4.1, cookbook),
- **viewer**, který text ukazuje, typem obsahu `markdown` (kap. 4).

### Šablona (`markdownTemplate`, D16)

V poli šablony jsou značky Twig `{{ … }}`, `{% … %}` a `{# … #}` pro
Markdown **atomy**: při čtení ani zápisu se do nich nesahá. Bez toho by se
`{{ a * b }}` uložilo jako `{{ a \* b }}` (chyba Twigu) a svislá čára
filtru v `{{ částka|money }}` by rozdělila buňku tabulky. Editor značky
zvýrazní; v poli s `format: markdown` jsou složené závorky text a escapují
se jako každý jiný.

Pořadí zpracování šablony na serveru je vždy **Twig → Markdown → HTML**
a hodnoty vložené Twigem se escapují pro Markdown (kap. 5 → Hodnoty
z dat).

## 3. Editor

Prvek formuláře `input_type: markdown` kreslí `ui/MarkdownEditor.svelte`
nad ProseMirrorem (D2): píše se v něm jako ve Wordu, ukládá se Markdown.
Chování komponenty (líné načtení, kdy se mění `value`, popisek, vkládání
textu zvenku, lišta) popisuje `docs/frontend.md` → Editor Markdownu; tady
je jen to, co je vidět zvenku.

**Lišta (D3):** nadpis a podnadpis, tučně, kurzíva, přeškrtnutí, odrážky,
číslovaný seznam, citace, odkaz, tabulka, zpět / znovu a vpravo přepínač
**Markdown** (zdrojový text). V tabulce přibude řádek tlačítek pro řádky,
sloupce a zarovnání sloupce. Lišta se lepí k horní hraně rolovaného
obsahu a na úzkém poli se zalamuje.

**Klávesy:**

| | |
|---|---|
| Ctrl+B / Ctrl+I / Ctrl+Shift+X | tučně / kurzíva / přeškrtnutí |
| Ctrl+Alt+2 / Ctrl+Alt+3 / Ctrl+Alt+0 | nadpis / podnadpis / odstavec |
| Ctrl+K | odkaz |
| Ctrl+Z / Ctrl+Y (Ctrl+Shift+Z) | zpět / znovu |
| Enter / Shift+Enter | nový odstavec / nový řádek |
| Tab / Shift+Tab v seznamu | odsadit / předsadit položku |
| Tab / Shift+Tab v tabulce | další / předchozí buňka; z poslední buňky Tab přidá řádek |
| Enter v tabulce | buňka pod; v posledním řádku přidá řádek, prázdný poslední řádek smaže a odejde za tabulku |

Mimo seznam a tabulku Tab editoru nepatří — fokus jde dál.

**Zkratky při psaní:** `# `, `## `, `### ` na začátku řádku udělají nadpis,
`- ` (`* `, `+ `) odrážku, `1. ` číslovaný seznam, `> ` citaci; `**text**`,
`*text*`, `_text_` a `~~text~~` formátují text po dopsání uzavírací značky.

**Vkládání ze schránky.** Prostý text se čte jako Markdown (odpověď
z chatu, text z poznámek). Text s formátováním z Wordu, Excelu nebo webu
projde schématem editoru: zůstane, co formát umí, ostatní (barvy, písma,
obrázky) odpadne. Sloučené buňky tabulky se při vložení rozloží tak, aby
obsah zůstal ve svých sloupcích (`utils/markdown/spanGrid.js`).

**Proměnné (D12).** Nabídka proměnných textů na tiscích
(`PrintTextVariables.svelte`) vkládá značku do editoru událostí
`shpd-insert-text`; do obyčejného pole (předmět e-mailu) dál přes DOM.

## 4. Zobrazení jen ke čtení

Typ obsahu **`markdown` `{text, template?}`** (D9) patří do sdílených typů
kontraktu detailu (`DetailContent::SHARED_TYPES`) — jde do detailu záznamu
i do prvku `content` formuláře. Kreslí ho `ui/MarkdownView.svelte` tímtéž
parserem a schématem jako editor (`utils/markdown/render.js`): výsledek je
DOM, žádné `{@html}`, a text vypadá stejně jako při psaní. S `template:
true` se značky Twig zvýrazní.

Server pro obrazovku Markdown na HTML **nepřevádí** — profil rendereru pro
obrazovku neexistuje.

## 5. Renderer na serveru

Jediný převod Markdownu na HTML na serveru je
`Shipard\Core\Markdown\MarkdownRenderer::toHtml($markdown, MarkdownProfile)`
(D6, `league/commonmark`). Cíl říká profil:

| Profil | Kam | Odkaz |
|---|---|---|
| `Print` | stránka tisku (`texts.<slot>` v šabloně, `docs/prints.md` §12) | text s adresou v závorce — papír odkaz neotevře |
| `Email` | HTML část zprávy | `<a href>`, jen `http(s)` a `mailto`; jiná adresa se nevypíše a zůstane text |

Výstup se vkládá bez dalšího escapování, proto je bezpečný sám o sobě: HTML
ve vstupu se escapuje, obrázek se nahradí popiskem. Jeden konec řádku je
`<br />` (D4). Zarovnání sloupce tabulky jde do buňky jako styl
`text-align`, ne atribut `align` — pravidlo ve stylech tisku by atribut
přebilo. Vzhled tabulky v tisku je v `_layout/doc-base.css`
(`.print-text table`).

Nový cíl (obrazovka ze serveru, export) = nový případ `MarkdownProfile`,
ne druhý renderer.

### Hodnoty z dat: `MarkdownEscaper`

Hodnota z dokladu vložená do Markdownu (název firmy s hvězdičkou, „1.“ na
začátku poznámky) nesmí formátování změnit. `MarkdownEscaper`:

| Metoda | |
|---|---|
| `escape($value)` | zpětné lomítko před každý znak ASCII interpunkce; konce řádků hodnoty zůstávají |
| `registerTwig($twig)` | zaregistruje strategii escapování `markdown` (`MarkdownEscaper::STRATEGY`) |
| `fromPlainText($text, keepTwigTags)` | prostý text → Markdown, který vypadá stejně; s `keepTwigTags` nechá značky Twig být |
| `unescape($markdown)` | odstraní zpětná lomítka před interpunkcí — pro textovou část e-mailu |

Šablony s příponou `.md.twig` escapují hodnoty strategií `markdown`
(`PrintTwigFactory::escapingStrategy()` — příponu `md` by Twig sám bral
jako HTML); texty uživatele ze slotů kompiluje `PrintTextCompiler` toutéž
strategií.

## 6. E-mail

Text zprávy je Markdown od šablony po odeslání (D10):

```
email-body.md.twig / text slotu emailBody
        │  Twig, hodnoty escapované pro Markdown
        ▼
návrh v dialogu Odeslat (editor) ──► core_mail_sent_messages
                                      body_text (Markdown) + body_format = markdown
                                              │  SentMessageTransport
                                              ▼
                              HTML část: MarkdownEmailHtml::document()
                              text část: MarkdownEscaper::unescape()
```

- **HTML část** je celý dokument s **inline styly** — poštovní klienti
  `<style>` zahazují a třídy neznají. Barvy odpovídají světlému vzhledu
  aplikace, písmo je systémové.
- **Textová část** je tentýž Markdown **bez zpětných lomítek** (zpřesnění
  D10). Uložený text hodnoty escapuje („Dobrý den\,“, „14\. 10\. 2026“),
  protože funkce šablony nejsou pro Markdown bezpečné; příjemce s poštou
  v prostém textu by lomítka viděl. Značky formátování (`**tučně**`,
  tabulka) v textové části zůstávají — čtou se i bez vykreslení.
- **`body_format`** (`text` | `markdown`) říká, jak zprávu číst: zprávy
  z doby před editorem a importované zprávy jsou `text` a odcházejí i se
  zobrazují beze změny; detail Odeslané pošty podle něj volí typ obsahu
  `markdown`, nebo `text`.
- Kdo posílá vlastní text přes REST `send` nebo `print-send`, píše
  Markdown (`docs/prints.md` §9).

Předmět zprávy je vždy prostý text.

## 7. Převod stávajícího obsahu

Pole, které přechází z prostého textu na Markdown, **musí převést obsah**
(D11) — jinak hvězdička nebo číslo s tečkou na začátku řádku změní vzhled
textu, který nikdo neupravil. Převod je `MarkdownEscaper::fromPlainText()`.

Fáze 1 převádí texty slotu **Text e-mailu** (`emailBody`, D15):
`PrintTextsMarkdownConversion` (modul `core.prints`, `src/Upgrade/`) běží
v `ds-upgrade` vždy, je idempotentní a hotový převod pozná podle sloupce
`core_prints_texts.text_format` (`NULL` = ještě nepřevedeno). Texty slotů
stránky byly Markdown už dřív a jen dostanou značku; předmět zůstává
prostý text. `PrintTextDocument` značku zapisuje při každém uložení textu.

Nový uživatel formátu = `format` u sloupce + převod stávajících řádků
krokem `ds-upgrade` (vzor výše) + typ obsahu `markdown` ve vieweru +
případně renderer na výstupu.

## 8. Závislosti a velikost

Backend: `league/commonmark` (už dřív kvůli textům tisků).

Frontend (D13) — `prosemirror-*`, `prosemirror-markdown`, `markdown-it`.
Verze jsou v `frontend/package.json` **přesné** (bez `^`): editor stojí na
souhře balíčků ProseMirroru a tichý posun jedné verze umí rozbít výběr
nebo historii. Povyšují se společně a s ručním ověřením editoru.

Editor se načítá **líně** — s prvním polem nebo textem v Markdownu, ne
s aplikací:

| Chunk | Co | Velikost (gzip) |
|---|---|---|
| `render-*.js` | zobrazení jen ke čtení | pod 1 kB |
| `convert-*.js` | parser, schéma, převod (sdílí editor i zobrazení) | ~310 kB (~100 kB) |
| `editor-*.js` | editor, příkazy, klávesy | ~35 kB (~12 kB) |

`vite.config.js` proto balíčky editoru (`MARKDOWN_PACKAGES`) vyjímá
z chunku `vendor` a balík `entities` nahrazuje malou náhradou
(`utils/markdown/entitiesShim.js`) — `markdown-it` z něj bere jen dekódování
entit, které umí prohlížeč. Po `npm run build` má být v `public/app/assets/`
chunk `convert-*` a `editor-*` a hlavní balík bez ProseMirroru.

## 9. Známé meze

- **`format` jen u typů `text` a `longtext`.** Jiný typ je chyba definice.
- **D4 mění existující texty tisků.** Konec řádku uvnitř odstavce byl dřív
  mezera, teď je nový řádek — text psaný s ručně zalomenými řádky se
  vytiskne zalomený.
- **Hodnota s koncem řádku v buňce tabulky rozdělí řádek tabulky.** Twig
  hodnotu vloží před zpracováním Markdownu; víceřádková hodnota (adresa,
  poznámka) do buňky nepatří.
- **Značka Twig na začátku řádku se neescapuje.** `{{ n }}. položka`
  může po vložení hodnoty začít číslovaný seznam.
- **HTML část e-mailu má strop 60 kB** (`SentMessageTransport::HTML_LIMIT`):
  sloupec fronty `core_mail_outbox.body_html` je `text`. Delší zpráva
  odejde jen s textovou částí a zapíše se varování do logu.
- **Řádek textu tisku vložený mimo `Document`** (přímý `INSERT`) má
  `text_format NULL` a další `ds-upgrade` ho převede jako prostý text —
  u slotu Text e-mailu tím escapuje i záměrné formátování. Kdo vkládá
  mimo dokument, nastaví `text_format` sám.
- **Prázdný odstavec Markdown zapsat neumí.** Víc prázdných řádků pod
  sebou se po uložení slije do jedné mezery mezi odstavci; prázdná
  položka seznamu, za kterou následuje další blok, se po uložení rozpadne.
- **Server uložený Markdown nenormalizuje ani nekontroluje** (u textu
  tisku jen to, že jde zkompilovat jako šablona Twig) — bezpečnost dává
  renderer (kap. 5), ne vstup.
- Wiki a šablony smluv nad tímtéž editorem jsou samostatná zadání (D7).

## 10. Testy

- PHP: `tests/Unit/Core/Markdown/` (`MarkdownRendererTest`,
  `MarkdownEmailHtmlTest`, `MarkdownEscaperTest`), deklarace a prvek
  (`ColumnDefinitionTest`, `FormElementTest`, `TabBuilderTest`,
  `AutoFormBuilderTest`, `JsoncFormLoaderTest`, `DetailContractTest`),
  e-mail (`PrintEmailRendererTest`, `SentMessageTransportTest`,
  `RecordSendServiceTest`), převod
  (`Upgrade/PrintTextsMarkdownConversionTest`).
- Frontend: `frontend/tests/Unit/markdownConvert.test.mjs` — převod tam
  a zpět je pevný bod, šablona, začátek řádku, adresy odkazů, rozklad
  sloučených buněk.
