# Design system — editační formulář s náhledem přílohy vedle polí

**Stav:** hotovo — 2026-12-11 (6 commitů, #202 D165, D166, U7–U14), ručně proklikáno ve Firefoxu 2026-12-11 včetně doplnění U14 (výsledek níže); Odeslaná pošta ověřená jen testy — na vývojových zdrojích dat se nic neodesílá

## Kontext / Cíl

Část 2 issue #202 (velké monitory). Část 1 (`tasks/design-system-detail-
preview.md`, hotovo 2026-12-11) dala detailu záznamu náhled přílohy vedle
údajů. Editační formulář ho zatím nemá:

- doklad (přijatá faktura) má PDF z došlé pošty jen v detailu — formulář
  zná jen vlastní přílohy záznamu (tab Přílohy), takže se při opisování
  údajů musí přepínat;
- Spisovna, Došlá a Odeslaná pošta mají náhled jako druhý sloupec prvního
  tabu (prvek `component` `attachmentsView`, `FormAttachmentsView.svelte`)
  — na ostatních tabech zmizí a u došlé pošty vylučuje raw .eml vlastním
  parametrem.

**Cíl:** formulář existujícího záznamu s přílohou, kterou jde zobrazit, má
na dost široké ploše vpravo **panel náhledu nad všemi taby** — stejný
sloupec jako v detailu (nadpis skupiny, PDF / obrázek se záložkami,
ostatní soubory jako dlaždice). Přílohy bere ze **stejného zdroje jako
detail** přes sdílenou službu na backendu, takže přijatá faktura ukáže
i PDF z došlé pošty. Spisovna, Došlá a Odeslaná pošta přejdou na tento
panel a prvek `attachmentsView` zanikne.

**Mimo rozsah:**

- detail (hotovo v části 1) — mění se jen zdroj skupin na backendu (U7),
  výsledek pro uživatele stejný;
- nový záznam a čekající soubory před prvním uložením (#199 D19) — panel
  až po uložení;
- šířka modalu formuláře (D166 — beze změny);
- formuláře na telefonu a v úzkém okně — pod prahem panel není;
- „Na později“ z #202.

## Návaznost

- **#202** — D165, D166; část 1: D162–D164, D167, D168, D170, U1–U6
- `tasks/design-system-detail-preview.md` — `detailPreview.js`,
  `AttachmentPreview`, `AttachmentGroupTitle`, `DETAIL_SPLIT_MIN`,
  `attachmentViewStore.previewHidden`
- **#172** D16–D19 — body rozšíření modulů (`ModuleUiExtensions`), vzor
  pro nový druh `attachmentGroups`
- **#199** D19 — čekající přílohy nového záznamu (`AttachmentPanel`)

## Před implementací přečti

- `docs/design-system.md` §8 *Responzivita* (`DETAIL_SPLIT_MIN`), §12
  *Široký detail s náhledem přílohy*
- `docs/edit-forms.md` — kontrakt definice formuláře, prvek `component`
  (`attachmentsView`), tab `attachments`; `docs/edit-forms-cookbook.md`
- `docs/frontend.md` → `detail.attachments` (tvar skupin)
- `src/Core/Viewer/TableViewer.php` — `renderDetail()`,
  `detailAttachmentSection()`, háček `detailAttachmentGroups()`,
  `detailFromModules()` (vzor volání `ModuleUiExtensions`)
- `src/Core/Viewer/Detail/RecordAttachments.php`
- `modules/docs/core/src/DocsHeadsViewer.php` — `detailAttachmentGroups()`,
  `sourceMessages()`, `sourceAttachmentGroups()`
- `src/Core/Module/ModuleUiExtensions.php`, `ModuleExtensionContext.php`,
  `src/Core/Viewer/DetailExtension.php`, registrace v `module.jsonc`
  (`detailExtensions` v `modules/economy/accounting/module.jsonc`)
- `src/Api/Controller/FormController.php` (`meta`, `TableAccessGuard`),
  routy `/_ui/form/` v `src/Api/Router.php`
- `src/Core/Form/FormDefinition.php`, `TableForm::attachmentsTab()`
- `frontend/src/components/form/FormEditor.svelte` (lišta tabů, bannery,
  obsah, `FormStateBar`, `AttachmentPanel`, `currentId`),
  `FormDialog.svelte`, `AttachmentPanel.svelte`, `FormAttachmentsView.svelte`,
  `formComponents.js`
- `frontend/src/components/viewer/ViewerDetail.svelte` (sloupec náhledu,
  měření šířky), `detailPreview.js`, `AttachmentGroupTitle.svelte`,
  `ui/AttachmentPreview.svelte`
- formuláře `RegistryDocumentsForm`, `IncomingMessagesForm`,
  `SentMessagesForm`, `AssetsForm`, `TasksForm`

## Rozhodnutí (potvrzená v #202)

- ✓ **D165** Náhled je **panel celého formuláře** vedle všech tabů, ne
  prvek v prvním tabu. Data ze **stejného zdroje jako detail**
  (`TableViewer::detailAttachmentSection` — přílohy došlé pošty
  i vlastní) přes sdílenou službu na backendu, ne kopii. Spisovna a Došlá
  pošta přejdou z dnešního sloupce v prvním tabu na tento panel. Po
  nahrání přílohy v tabu Přílohy se panel obnoví. Na úzké šířce
  (formulář pod prahem D162) se panel nekreslí.
- ✓ **D166** Šířka formuláře se nemění — modal zůstává `clamp(75rem,
  80vw, 106.25rem)`; náhled si bere asi 40 % těla.
- Z části 1 platí beze změny: D164 (co je v sloupci, sdílená komponenta),
  D167 (Skrýt náhled s pamětí), D170 (pořadí příloh).

## Upřesnění v tasku (schválená 2026-12-11, komentář v #202)

- **U7 Sdílený zdroj na backendu.** Nový bod rozšíření modulů
  `attachmentGroups` (druh v `ModuleUiExtensions`, registrace `{table,
  class}` v `module.jsonc`) s rozhraním `AttachmentGroupProvider`:
  `groups(table, recordId, context)` — skupiny před vlastními přílohami
  záznamu (tvar skupiny `mail` z `docs/frontend.md`) — a
  `excludedAttachmentIds(table, recordId, context)` — vlastní přílohy, které
  do náhledu ani sekce nepatří. Služba jádra `RecordAttachmentSection`
  skládá skupiny poskytovatelů + skupinu `record` (`RecordAttachments`
  bez vyloučených) a používá ji **detail i formulář**. Poskytovatelé:
  `docs.core` pro `docs_core_heads` (přílohy zdrojových zpráv — kód
  přesunutý z `DocsHeadsViewer`), `core.mail` pro došlou zprávu (vylučuje
  raw .eml). Háček vieweru `detailAttachmentGroups()` zaniká (jediný
  uživatel byl `DocsHeadsViewer`).
- **U8 Endpoint.** `GET /_ui/form/{table}/attachment-preview/{id}` →
  `{groups}` ve tvaru `detail.attachments.groups`, se stejnou kontrolou
  přístupu k tabulce jako `meta` (`TableAccessGuard`); nenalezený záznam
  404. Formulář ho volá, když definice nese `attachment_preview: true`
  a záznam existuje, a znovu po změně příloh v tabu Přílohy (nahrání,
  smazání, přejmenování, obnova) a po prvním uložení nového záznamu.
- **U9 Které formuláře.** Výchozí: formulář s tabem Přílohy
  (`attachmentsTab()`) má `attachment_preview: true`; formulář to smí
  přepsat parametrem `FormDefinition`. Vypnuto u **Majetku a Úkolů**
  (stejně jako v detailu, D168); zapnuto výslovně u **Odeslané pošty**
  (nemá tab Přílohy, dnes má `attachmentsView`). Panel se ukáže, jen když
  je co zobrazit (PDF, obrázek) — formulář osoby nebo místa bez takové
  přílohy vypadá jako dnes.
- **U10 Práh.** Tentýž `DETAIL_SPLIT_MIN` (`70rem`), měřený na kořeni
  formuláře (`FormEditor`) — rozdělí se tedy i na notebooku (modal má
  aspoň `75rem`). Spisovna a Došlá pošta dnes mají náhled ve formuláři
  i na notebooku; vyšší práh by jim ho vzal. Sloupce `minmax(36rem, 3fr)
  minmax(30rem, 2fr)` — nad minimy 60 : 40 (D166), při okně 1920 px pole
  asi 54rem, náhled asi 38rem.
- **U11 Sdílený sloupec náhledu.** Sloupec z části 1 (nadpis skupiny se
  „Skrýt náhled“, `AttachmentPreview`, dlaždice ostatních souborů) se
  vytáhne z `ViewerDetail` do `viewer/AttachmentPreviewColumn.svelte`
  a použije ho detail i formulář. Ve formuláři je kód zprávy v nadpisu
  **bez odkazu** — odkaz by odešel z rozepsaného formuláře.
- **U12 Skrytí ve formuláři.** Stejná volba jako v detailu (jeden
  přepínač „náhled vedle údajů“, `attachmentViewStore.previewHidden`).
  Skrytý náhled = formulář jako dnes; „Zobrazit náhled“ je v liště tabu
  Přílohy (`AttachmentPanel`), jen když je formulář dost široký a má co
  ukázat.
- **U13 Formulář bez tabu Přílohy** (doplněno při implementaci,
  2026-12-11). Odeslaná pošta tab Přílohy nemá, takže by skrytý náhled
  neměl cestu zpět. Formulář bez tabu typu `attachments` kreslí „Zobrazit
  náhled“ sám — řádek nad obsahem, za stejných podmínek jako U12.

## 1. Bod rozšíření a sdílená služba (U7)

- `src/Core/Viewer/Detail/AttachmentGroupProvider.php` (rozhraní, vzor
  `DetailExtension`: třída bez argumentů konstruktoru, data z
  `ModuleExtensionContext`), druh `ModuleUiExtensions::ATTACHMENT_GROUPS
  = 'attachmentGroups'` v `KINDS`, načtení z `module.jsonc` (stejně jako
  ostatní druhy, včetně kontroly deklarace a isolace D19 — výjimka
  poskytovatele = zalogovat a pokračovat bez něj).
- `src/Core/Viewer/Detail/RecordAttachmentSection.php` — `forRecord(table,
  tableId, recordId): list<group>`: skupiny poskytovatelů v pořadí
  registrace, prázdné vynechat; pak skupina `record` z `RecordAttachments`
  bez vyloučených id, jen neprázdná. Tvar beze změny proti dnešku.
- `TableViewer::detailAttachmentSection()` volá službu; háček
  `detailAttachmentGroups()` odstranit (i z dokumentace a testů, které ho
  zmiňují).
- `docs.core`: třída poskytovatele (např.
  `DocSourceMailAttachmentGroups`) s kódem `sourceMessages()`
  a `sourceAttachmentGroups()` z `DocsHeadsViewer` (datum přes sdílený
  `DisplayDate` s jazykem z `ModuleExtensionContext`, ne metodu vieweru); registrace v `module.jsonc`
  pro `docs_core_heads`. `DocsHeadsViewer` kód ztratí.
- `core.mail`: poskytovatel pro tabulku došlé pošty —
  `excludedAttachmentIds` = `raw_source_attachment` zprávy; `groups` [].
  Detail Došlé pošty se nemění (přílohy v obsahu, `content`), služba ho
  nevolá.
- Testy: unit `RecordAttachmentSection` (pořadí skupin, vyloučená id,
  prázdné skupiny, selhávající poskytovatel), `ModuleUiExtensions` s novým
  druhem; integrační: detail přijaté faktury s přílohou zprávy má stejné
  `detail.attachments.groups` jako před změnou (`ViewerDetailContractTest`
  nebo vlastní test nad volným zdrojem dat).

## 2. Endpoint a definice formuláře (U8, U9)

- `FormController::attachmentPreview(table, id, …)` a routa
  `GET /_ui/form/{table}/attachment-preview/{id}` v `Router.php` vedle
  `meta`; kontrola tabulky `TableAccessGuard::guardTable`, záznam musí
  existovat (404), odpověď `{groups}` ze služby §1.
- `FormDefinition`: `attachmentPreview` (`?bool`, výchozí `null` = podle
  toho, jestli definice má tab typu `attachments`), do JSON jako
  `attachment_preview` (bool). `AssetsForm` a `TasksForm` → `false`,
  `SentMessagesForm` → `true`.
- Testy: unit `FormDefinition` (výchozí podle tabu, přepsání), routa
  a odpověď endpointu (existující záznam, neexistující, tabulka bez
  přístupu), formulář přijaté faktury dostane skupinu `mail`.

## 3. Panel ve formuláři (D165, D166, U10–U12)

- `AttachmentPreviewColumn.svelte` (§U11) vytáhnout z `ViewerDetail`
  beze změny vzhledu detailu; prop `linkable` (výchozí `true`) — ve
  formuláři `false`, `AttachmentGroupTitle` pak kreslí kód zprávy jako
  text.
- `FormEditor`:
  - měření šířky kořene (`rootEl` už existuje) stejně jako `ViewerDetail`
    (`ResizeObserver`, první měření synchronně, šířka 0 se ignoruje,
    `isWideDetail` s `DETAIL_SPLIT_MIN`);
  - načtení skupin (stejnou cestou jako volání `meta` ve `FormEditor`)
    když `formDef.attachment_preview && currentId != null && isWide`;
    při změně záznamu (navigace šipkami ve `FormDialog`) znovu, staré
    skupiny zahodit hned (žádné PDF cizího záznamu); chyba načtení =
    formulář bez panelu, bez hlášky;
  - `split = isWide && previewModel(groups).items.length > 0 &&
    !attachmentViewStore.previewHidden`;
  - struktura: lišta tabů, živý pruh součtů, bannery a obsah tabů v hlavním
    sloupci; panel vpravo **pod hlavičkou modalu a nad `FormStateBar`**
    (patička zůstává přes celou šířku); `grid-template-columns:
    minmax(36rem, 3fr) minmax(30rem, 2fr)`; řetěz výšky jako v detailu
    (`min-height: 0`, panel neroluje s obsahem);
  - bez rozdělení formulář pixelově jako dnes.
- `AttachmentPanel`: nový prop `onChanged` volaný po nahrání, smazání,
  přejmenování a obnově (vedle `notifyAttachmentChange`); `FormEditor`
  přes něj obnoví skupiny. Po prvním uložení nového záznamu (`currentId`
  dostane id, čekající soubory nahrané) se skupiny načtou.
- „Zobrazit náhled“ (U12): prop `onShowPreview` do `AttachmentPanel`,
  tlačítko v jeho liště ve stylu přepínače Miniatury / Velké náhledy —
  jen když `FormEditor` ví, že by se rozdělil.
- Komentáře u měření a struktury s odkazem na D165, D166, U10.

## 4. Přechod Spisovny, Došlé a Odeslané pošty (D165)

- `RegistryDocumentsForm`, `IncomingMessagesForm`, `SentMessagesForm`:
  odstranit sloupec s `->component('attachmentsView', …)`; pole prvního
  tabu zůstávají v jednom sloupci (u Odeslané pošty zůstává
  `sentMessageTransport`). Docblocky formulářů upravit.
- Smazat `FormAttachmentsView.svelte` a záznam v `formComponents.js`;
  texty `attachments.view.*`, pokud je nic jiného nepoužívá.
- Testy: `SentMessagesViewerTest` (komponenty formuláře jen
  `sentMessageTransport`); `TabBuilderTest` a `FormElementTest` používají
  `attachmentsView` jen jako příklad obecné komponenty — přejmenovat na
  neutrální jméno, ať nezmiňují zaniklý prvek.
- Došlá zpráva: raw .eml v panelu není (poskytovatel §1), vygenerované
  přílohy předzpracování ano.

## 5. Dokumentace

- `docs/design-system.md` §12: podkapitola o širokém detailu doplněná
  o formulář (panel nad taby, 60 : 40, bez odkazu v nadpisu, U10–U12) nebo
  nová *Formulář s náhledem přílohy*; §8 *Responzivita* řádek
  `DETAIL_SPLIT_MIN` — platí pro detail i formulář; §14 soubory
  (`AttachmentPreviewColumn`, pryč `FormAttachmentsView`).
- `docs/edit-forms.md`: prvek `attachmentsView` pryč, nová vlastnost
  definice `attachment_preview` a endpoint; `docs/edit-forms-cookbook.md`
  pokud zmiňuje náhled příloh.
- `docs/frontend.md` → `detail.attachments`: skupiny skládá
  `RecordAttachmentSection`, poskytovatelé `attachmentGroups`; háček
  `detailAttachmentGroups` pryč. `docs/modules.md` (nebo kde jsou
  popsané druhy `module.jsonc`): nový druh `attachmentGroups`.
- `CLAUDE.md`: odstavec o širokém detailu doplnit o formulář jednou větou.
- `modules/core/mail/docs/documentation.md`, `docs/mail/sent.md`: místo
  `attachmentsView` panel formuláře.
- Nápověda: `help/co-dnes-nejde.md` — odstavec „Při úpravě dokladu nemáš
  PDF vedle formuláře“ odstranit; `help/faktury-prijate/dokonceni-dokladu.md`
  — věta o formuláři (náhled i ve formuláři, i PDF z pošty); nápověda
  Spisovny a pošty, pokud popisuje náhled v prvním tabu formuláře.
- `**Stav:**` tasku, `python3 scripts/tasks-index.py`.

## Commity

1. `refactor(core): skupiny příloh záznamu z bodu rozšíření attachmentGroups (#202, D165)` — §1
2. `feat(core): náhled příloh ve formuláři — endpoint a definice (#202, D165)` — §2
3. `feat(frontend): panel náhledu přílohy ve formuláři (#202, D165, D166)` — §3
4. `refactor(frontend): Spisovna a pošta na panel náhledu, konec attachmentsView (#202, D165)` — §4
5. `docs: formulář s náhledem přílohy (#202)` — §5, `**Stav:**`, `tasks-index.py`

## Ověření

```bash
cd frontend && npm test && npm run build && npm run check:i18n
python3 scripts/check-css-tokens.py && python3 scripts/check-css-units.py
vendor/bin/phpunit --filter 'RecordAttachmentSection|ModuleUiExtensions|FormDefinition|FormController|SentMessagesViewerTest|TabBuilderTest|FormElementTest|DetailContractTest'
```

V prohlížeči (Chromium i Firefox, volný zdroj dat s došlou poštou
a doklady):

- **okno 1920 px**, přijatá faktura z došlé pošty → Upravit: pole vlevo,
  PDF z pošty vpravo, nadpis „#kód · datum“ jako text; přepnutí na Řádky,
  Rekapitulaci, Přílohy — panel zůstává; patička přes celou šířku;
- faktura s PDF a ISDOC, faktura se dvěma PDF (záložky), faktura
  s vlastní přílohou i PDF z pošty (pořadí D170);
- nahrát v tabu Přílohy obrázek → objeví se v panelu; smazat → zmizí;
  formulář bez náhledovatelné přílohy (osoba, položka) jako dnes;
- nový doklad: bez panelu; po prvním uložení s přiloženým PDF se panel
  objeví;
- Spisovna, Došlá a Odeslaná pošta: první tab jeden sloupec polí, náhled
  vpravo nad všemi taby, u došlé zprávy bez .eml;
- Majetek a Úkoly: beze změny (náhled jen v tabu Přílohy);
- **Skrýt náhled** ve formuláři → skryje se i v detailu a naopak;
  „Zobrazit náhled“ v tabu Přílohy;
- **notebook / okno 1440 px**: formulář se rozdělí (U10), pole ve dvou
  sloupcích sekce; okno 1200 px a méně (modal pod `70rem`) — bez panelu;
- šipky Předchozí / Další ve formuláři: panel ukazuje přílohy nového
  záznamu, nikdy předchozího;
- detail přijaté faktury (část 1) beze změny — skupiny ze služby;
- telefon a tmavý vzhled.

## Hotovo když

- [x] bod rozšíření `attachmentGroups`, služba `RecordAttachmentSection`, poskytovatelé `docs.core` a `core.mail`, háček `detailAttachmentGroups` pryč, detail beze změny
- [x] endpoint `attachment-preview`, `attachment_preview` v definici (výchozí podle tabu Přílohy, Majetek a Úkoly vypnuté, Odeslaná pošta zapnutá)
- [x] panel ve formuláři nad všemi taby, 60 : 40, obnova po změně příloh a po prvním uložení, žádné přílohy cizího záznamu při navigaci
- [x] sdílený `AttachmentPreviewColumn`, v formuláři nadpis bez odkazu; Skrýt / Zobrazit náhled společné s detailem
- [x] Spisovna, Došlá a Odeslaná pošta na panelu, `FormAttachmentsView` a `attachmentsView` pryč
- [x] dokumentace a nápověda (`co-dnes-nejde.md` bez odstavce o formuláři)
- [x] `**Stav:**` aktualizovaný, `tasks-index.py`

## Odchylky od zadání (2026-12-11)

- **U13** — „Zobrazit náhled“ u formuláře bez tabu Přílohy (výše).
- **U8, obnova po změně příloh.** `AttachmentPanel` akci obnovení přílohy
  nemá; změnu hlásí po nahrání, smazání a přejmenování.
- **U9, `attachment_preview` v JSON.** Klíč je v definici jen s hodnotou
  `true` (jako `close_on_create`) — výstup formulářů bez náhledu se nemění.
- **`ReadOnlyPolicy`.** Routa `form` / `attachmentPreview` je ve zdroji dat
  jen pro čtení povolená (čte, nic nemění); zadání ji nezmiňovalo.
- **Služba.** `new RecordAttachmentSection(ModuleUiExtensions,
  ModuleExtensionContext)` + `forRecord(int $recordId)` — tabulku a její
  definici nese kontext.
- **Stav transportu odeslané zprávy** je v `flowFormComponents`: po odchodu
  náhledů příloh zůstal ve sloupci sám a fill mechanismus by ho roztáhl na
  výšku tabu. Fill sloupec dnes žádný formulář jádra nemá.
- **Přepínače zobrazení příloh** (Miniatury / Velké náhledy, Skrýt /
  Zobrazit náhled) sjednocené do `ui/ViewToggle.svelte` — stejný vzhled
  byl na čtyřech místech, formulář by přidal páté.

## Automatický proklik (2026-12-11)

Headless Chromium (Playwright), volný zdroj dat s demo sadou `zey0-g…`;
vložený náhled PDF headless prohlížeč nekreslí, ověřené je rozložení
a chování, ne obraz PDF:

- **1920 px**, přijatá faktura z došlé pošty: formulář 1536 px = pole 922
  + náhled 614 (60 : 40), patička přes celou šířku pod oběma, nadpis
  „#kód · datum“ bez odkazu, jeden dotaz na přílohy; na všech sedmi tabech
  zůstává tentýž prvek náhledu a další dotaz neodchází;
- Skrýt náhled → pole přes celou šířku, „Zobrazit náhled“ jen v liště tabu
  Přílohy, klik náhled vrátí;
- **1440 px**: formulář 1200 px = pole 720 + náhled 480, nic nepřetéká;
  **1000 px**: bez rozdělení a bez dotazu na přílohy; nový záznam bez
  náhledu a bez dotazu;
- Došlá pošta a Spisovna: první tab jeden sloupec polí, náhled vpravo nad
  všemi taby, u došlé zprávy bez `.eml`; zpráva bez přílohy jako dřív;
- nahrání obrázku v tabu Přílohy → objeví se v náhledu jako druhá záložka
  (panel zůstává tentýž prvek), smazání → zmizí.

Šipky Předchozí / Další v prohlížeči ověřit nešly: má je jen formulář
řádku sub-tabulky (`FormSubTable`) a žádný takový formulář dnes tab
Přílohy nemá. Zahození starých skupin při změně záznamu a zastaralé
odpovědi je ve `FormEditor` obecně (efekt nad klíčem záznamu, pořadí
dotazů).

Neověřeno: **Firefox**, obraz PDF, telefon, faktura s ISDOC / dvěma PDF /
vlastní přílohou vedle PDF z pošty (sdílený sloupec z části 1), první
uložení nového dokladu s přiloženým PDF a **Odeslaná pošta** (U13) —
demo sada žádnou odeslanou zprávu nemá; pokrývá ji `SentMessagesViewerTest`.

## Ruční ověření (2026-12-11)

Firefox, velký monitor a notebook, vývojový zdroj dat `free`; prošlo:

- přijatá faktura z došlé pošty: PDF vpravo nad všemi taby, víc PDF dá
  záložky, ISDOC jako dlaždice; nahrání, přejmenování a smazání přílohy
  v tabu Přílohy se v náhledu projeví; detail téže faktury dál ukazuje
  PDF z pošty (U7);
- Skrýt / Zobrazit náhled funguje (zatím společné s detailem — viz
  Doplnění);
- nový doklad bez náhledu, po prvním uložení s přiloženým PDF se objeví;
- Spisovna (náhled i na tabu Metadata), Došlá zpráva bez .eml, zpráva bez
  přílohy jako dřív; Majetek, Úkoly, osoba a položka bez přílohy beze
  změny;
- notebook: formulář rozdělený, Hlavička faktury čitelná; tmavý vzhled
  a telefon v pořádku.

Poznámky k rozvržení formuláře na notebooku (malý náhled, natěsnaná pole,
řádky dokladu) jsou mimo #202 — samostatná issue #209.

## Doplnění po ručním ověření (2026-12-11)

Drobnost z ověření podle `docs/ai-workflow.md` §2, řeší se v tomto tasku.

- **U14** (nahrazuje část U12 „volba je společná s detailem“): **Skrýt /
  Zobrazit náhled ve formuláři je samostatná volba**, oddělená od detailu
  záznamu. Detail (panel vieweru, drawer, read-only modal) má dál jednu
  společnou volbu (D167); formulář svou. Skrytí ve formuláři detail
  neovlivní a naopak.

Úprava:

- `attachmentViewStore`: druhá volba pro formulář — getter
  `formPreviewHidden` a `toggleFormPreview()`, vlastní klíč
  v `localStorage` (vedle `shpd_att_preview_hidden`), výchozí náhled
  zobrazený, stejné ošetření nedostupného `localStorage`. Detail beze
  změny (`previewHidden`).
- `AttachmentPreviewColumn`: „Skrýt náhled“ nevolá store přímo, ale
  prop hostitele (`onHide`) — `ViewerDetail` předá
  `attachmentViewStore.togglePreview`, `FormEditor`
  `attachmentViewStore.toggleFormPreview`.
- `FormEditor`: `previewState(…, attachmentViewStore.formPreviewHidden)`,
  „Zobrazit náhled“ v liště tabu Přílohy i v řádku nad obsahem (U13)
  přepíná `toggleFormPreview()`.
- Unit test volby, pokud store testovatelný je; jinak test čisté funkce
  nebo ověření ručně.
- Dokumentace: `docs/design-system.md` §12 (formulář — vlastní volba,
  U14), nápověda `help/faktury-prijate/dokonceni-dokladu.md`, pokud
  popisuje společnou volbu.

Ověření: skrýt náhled ve formuláři → zavřít → detail téže faktury má
náhled; skrýt v detailu → formulář má náhled; obě volby přežijí obnovení
stránky; „Zobrazit náhled“ v tabu Přílohy vrací jen náhled formuláře.

Commit: `fix(frontend): samostatná volba náhledu přílohy ve formuláři (#202, U14)`
— s `**Stav:** hotovo` a výsledkem ověření.

### Provedeno (2026-12-11)

- Store má druhou volbu `formPreviewHidden` / `toggleFormPreview()` pod
  klíčem `shpd_att_form_preview_hidden`; čtení a zápis příznaku obou voleb
  jsou v čistém `utils/storedFlag.js` (store s runami v testech frontendu
  importovat nejde) s testem `storedFlag.test.mjs` — nezávislost dvou klíčů
  a nedostupné úložiště.
- `AttachmentPreviewColumn` do store nesahá, „Skrýt náhled“ volá prop
  `onHide`; `ViewerDetail` předává volbu detailu, `FormEditor` volbu
  formuláře (i „Zobrazit náhled“ v liště tabu Přílohy a v řádku U13).
- Dokumentace: `docs/design-system.md` §12 a §14, `docs/edit-forms.md`
  kap. 29, `docs/frontend.md`; nápověda
  `help/faktury-prijate/dokonceni-dokladu.md`.

Ověření — `npm test` (709), build, `check:i18n`, kontroly CSS; proklik
v headless Chromiu na volném zdroji dat s demo sadou `zey0-g…` (přijatá
faktura z došlé pošty, okno 2560 px, aby byl široký i detail), 18 kontrol:

- skrýt ve formuláři → uložený jen klíč formuláře, detail téže faktury
  náhled má; po obnovení stránky stejně;
- „Zobrazit náhled“ v tabu Přílohy vrací náhled formuláře a klíče detailu
  se nedotkne;
- skrýt v detailu → uložený jen klíč detailu, formulář náhled má; po
  obnovení stránky stejně; „Zobrazit náhled“ v detailu vrací jen detail.

Ve Firefoxu U14 ručně ověřené není; řádek „Zobrazit náhled“ u Odeslané
pošty (U13) přepíná tutéž volbu formuláře, v prohlížeči neověřeno (demo
sada odeslanou zprávu nemá).

**Ruční ověření U14 (2026-12-11, Firefox):** skrytý náhled ve formuláři
nechá náhled v detailu téže faktury vidět a skrytý v detailu nechá náhled
ve formuláři; obě volby přežijí obnovení stránky.

## Pasti

- **Přílohy cizího záznamu.** Navigace šipkami ve formuláři mění
  `currentId`; odpověď pro předchozí záznam může dorazit po přepnutí —
  zahodit odpověď, jejíž id už neplatí, a skupiny vyprázdnit hned při
  změně.
- **Rozepsaný formulář.** Nic v panelu nesmí navigovat pryč (odkaz na
  zprávu, U11); stažení / otevření souboru v nové záložce je v pořádku.
- **Řetěz výšky modalu.** `FormDialog` má modal `flush` s pevnou výškou;
  hlavní sloupec roluje obsah tabu, panel ne — `min-height: 0` na celé
  cestě, jinak panel natáhne modal nebo zmizí patička.
- **Kontejnery uvnitř polí** (`form-section` 30rem, `doc-rows` 36rem) dál
  reagují na šířku hlavního sloupce — při `36rem` mají sekce dva sloupce
  těsně; ověřit Hlavičku faktury při okně 1440 px.
- **Pořadí poskytovatelů** se řídí registrací (`order`, modul) — skupiny
  `mail` stejně jdou v náhledu první (D170, `previewModel`), sekce Přílohy
  v detailu kreslí pořadí ze serveru; zachovat dnešní (zprávy, pak
  vlastní přílohy).
- **Isolace D19.** Selhání poskytovatele (např. vypnutý modul pošty) nesmí
  shodit detail ani formulář — skupina chybí, zbytek se ukáže.
- **Raw .eml** — dnes ho vylučuje parametr `exclude_attachment_id`; po
  přechodu jen poskytovatel `core.mail`. Ověřit na zprávě s .eml.
- **JS řetězce** jen s ASCII uvozovkami; texty z `i18n`.
