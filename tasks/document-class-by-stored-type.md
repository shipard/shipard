# Task: Třída dokumentu podle uloženého typu záznamu

**Stav:** hotovo — kód, testy a dokumentace 2026-12-10 (3 commity, pořadí viz Poznámky); ručně ověřeno 2026-12-10 (viz Výsledek ručního ověření), zaúčtování majetku jen průchodem volajících a testy

**Issue:** #200

**Cíl:** Uložení z formuláře použije stejnou třídu dokumentu jako přechod
stavu. Pokladní doklad, prodejka a účetní doklad bez partnera jdou
z **V opravě** znovu do **V pořádku**. Validace a `beforeSave` per-typ tříd
(`CashDocument`, `AccountingDocument`, `IssuedInvoiceDocument`, …) běží při
každém uložení, ne až při přechodu stavu.

## Před implementací přečti

- issue #200 — příčina, rozsah po typech dokladů, rozhodnutí D1–D3
- `src/Core/Document/TableGateway.php` — `saveDocument()` (pořadí
  `createDocument` → načtení originálu → `validate`), `createDocument()`,
  `loadDocument()`, injektáž `docState` z originálu (vzor pro práci
  s originálem)
- `src/Core/Document/DocumentRegistry.php` — `getDocument()`
- `src/Api/Controller/FormController.php` — větev běžného uložení
  (`filterWritableFields`, `initDocState`, `saveDocument`) a
  `applyStateTransitionViaDocument()` (proč čistý přechod stavu chybou
  netrpí)
- `modules/docs/core/src/DocDocument.php` — `validate()` (kontrola partnera
  ve stavech 40 a 80, `denormalizeFromSeries()` doplňuje `doc_type` z řady)
- `modules/docs/core/src/CashDeskDocumentBase.php`,
  `modules/docs/accountingDocs/src/AccountingDocument.php` —
  `headPartnerRequired()`
- `frontend/src/components/form/FormEditor.svelte` — `handleTransition()`
  (dva požadavky: uložení dat, pak přechod stavu)
- `docs/document-system.md` (registrace `documentClasses`, `typeColumn`),
  `docs/edit-forms.md` kap. 23 (stejný dispatch pro formuláře)
- `tests/Unit/Core/Document/TableGatewayTest.php`,
  `tests/Unit/Core/Document/DocumentRegistryTest.php`

## Kontext

`TableGateway::saveDocument()` volá `createDocument($inputData)` jako první
krok. `DocumentRegistry::getDocument()` čte typ z `$data[typeColumn]`.
`doc_type` je v `docs_core_heads` `system: true`, takže ho
`FormController::filterWritableFields()` z uložení vyhodí. Registr pak vrátí
`defaultClass` (`DocsHeadsDocument`). `doc_type` se do dat doplní až v
`DocDocument::validate()` z číselné řady, kdy je instance už vytvořená.

Čistý přechod stavu (`{docState: N}`) jde přes
`applyStateTransitionViaDocument()`. Ten předá gatewayi celý záznam
z `loadDocument()` i s `doc_type`, a třída je proto správná. Odtud rozdíl:
Koncept → V pořádku projde (uložení dat ve stavu 10 partnera nekontroluje),
V opravě → V pořádku ne (uložení dat běží se stavem 80).

Polymorfní registraci (`typeColumn`) má dnes jen `docs_core_heads`, oprava
je ale v jádru a platí obecně.

Ověřeno 2026-12-10: formuláře dokladů nemají sloupce editovatelné
v read-only stavu (`getReadOnlyEditableColumns()` je prázdné), takže
částečné uložení ve stavu V pořádku, kde by nově běžela validace podtřídy
nad neúplným payloadem, z formuláře nevzniká.

## Rozhodnutí (#200)

- ✓ **D1** — Úprava existujícího záznamu: třída se vybírá podle
  `typeColumn` **uloženého záznamu** (originál z DB), hodnota v payloadu se
  pro výběr třídy ignoruje.
- ✓ **D2** — Nový záznam: `FormController` u insertu předá do dat gatewaye
  `typeColumn` z těla požadavku, přestože je sloupec `system` — jen pro
  tabulku s registrací `typeColumn`. Formulář podle stejné hodnoty už
  vybírá třídu formuláře (`FormRegistry::createForm($table, $body, …)`).
- ✓ **D3** — Pojistka: po `validate()` gateway porovná třídu instance
  s třídou pro efektivní typ v datech. Nesoulad = chyba validace
  `document_type_mismatch`, nic se neuloží. Třída se tiše nepřepíná.

## Co je potřeba udělat

### Commit 1 — registr a gateway (D1, D3)

1. `DocumentRegistry`: přidat
   - `typeColumn(string $tableId): ?string` — sloupec typu registrace, nebo
     `null` (registrace bez `typeColumn` / neregistrovaná tabulka),
   - `documentClass(string $tableId, array $data = []): string` — název
     třídy bez instancování (stejná logika jako dnes, `DefaultDocument::class`
     jako poslední fallback). `getDocument()` ji použije, ať je logika výběru
     na jednom místě.
2. `TableGateway::saveDocument()`:
   - Originál (`$originalData`) načíst **před** vytvořením instance.
   - Data pro výběr třídy: kopie vstupu. Je-li tabulka polymorfní a jde
     o update s originálem, typ se přepíše hodnotou z originálu (D1). Do
     `$data`, které jdou do `validate`/`beforeSave`, se typ **nevkládá** —
     chování validace nad částečným payloadem se jinak nemění (dnes typ
     doplňuje jen `denormalizeFromSeries` z řady).
   - Po `$doc->validate($data)` (D3): efektivní typ = neprázdné
     `$data[typeColumn]`, jinak typ použitý pro výběr. Pokud
     `documentClass($table, [typeColumn => efektivní])` není `$doc::class`,
     přidat chybu validace s kódem `document_type_mismatch` na
     `ValidationError::FIELD_FORM`. Text česky, obecně (gateway je jádro,
     ne doklady), uvede oba typy, např. „Typ záznamu neodpovídá
     (ukládá se jako „%s“, data jsou „%s“) — uložení se nekonalo.“
   - Kontrola D3 jen pro tabulky s `typeColumn`. Neregistrované tabulky
     a registrace `{table, class}` beze změny.
3. Testy v `TableGatewayTest` (testovací registr s `typeColumn`, dvě
   testovací třídy, které si zapíšou, že běžel jejich `validate`):
   - update bez typu v payloadu → třída podle typu originálu,
   - update s jiným typem v payloadu → přesto třída originálu,
   - insert s typem → třída typu; insert bez typu → `defaultClass`,
   - `validate` změní typ v datech na jiný s vlastní třídou → chyba
     `document_type_mismatch`, `insertRow`/`updateRow` se nevolá,
   - insert bez typu, `validate` typ doplní, ale pro něj žádná vlastní třída
     není (dopadne na `defaultClass`) → bez chyby,
   - tabulka bez `typeColumn` → beze změny (stávající testy zelené).
4. `DocumentRegistryTest`: `typeColumn()` a `documentClass()` pro
   polymorfní registraci, `{table, class}` i neregistrovanou tabulku.

### Commit 2 — formulář u nového záznamu (D2)

1. `FormController`, větev běžného uložení: pro `$id === null` a tabulku,
   kde `typeColumn()` vrací sloupec, a neprázdnou hodnotu v těle
   požadavku, ji vložit do `$inputData` (po `filterWritableFields`). U update
   nic — rozhoduje D1.
2. Projít ostatní místa, která přes gateway **zakládají** záznamy
   v `docs_core_heads` (`grep -rln --include=*.php "saveDocument"` nad
   moduly, které pracují s `docs_core_heads` — `DocumentApplier`,
   `AssetPostingDocuments`, `VatReturnAccountingService`,
   `FilingImportService`, seedery datových sad). Kde `doc_type` v datech
   chybí a typ má vlastní třídu, D3 by teď uložení odmítl — doplnit
   `doc_type` u volajícího. Výsledek průchodu (seznam míst, co se změnilo)
   zapsat do Poznámek k implementaci.
3. Testy: `FormController` u nového dokladu předá `doc_type` do gatewaye
   (vzor ve `FormControllerNestedRowsTest` / `FormControllerGuardTest`),
   u update ne.
4. Regresní test chyby z #200 přes gateway se skutečnými třídami
   `DocsHeadsDocument` + `CashDocument` v registru: update pokladního
   dokladu bez partnera, bez `doc_type` v payloadu, se stavem 80 z originálu
   → bez chyby `partner`. Stejně pro `AccountingDocument`. Kde by test
   potřeboval příliš velký mock DB, stačí ověřit výběr třídy a nechat
   chování validace na ručním ověření — zapsat do Poznámek.

### Commit 3 — dokumentace

1. `docs/document-system.md`, kapitola registru: výběr třídy při uložení
   (insert podle dat, update podle uloženého záznamu, kontrola
   `document_type_mismatch` po validaci).
2. `CLAUDE.md`, odrážka „Document třídy … polymorfismus přes `typeColumn`“:
   jedna věta o D1–D3 (třída při update podle uloženého typu, nesoulad je
   chyba).
3. `docs/edit-forms.md` kap. 23: poznámka, že `FormController` u nového
   záznamu předává `typeColumn` i do Document vrstvy (D2).
4. Hlavička tohoto tasku, řádek v `tasks/README.md` (index už obsahuje),
   `python3 scripts/tasks-index.py`.

## Změna chování

Validace per-typ tříd poběží už při uložení dat, ne až při přechodu stavu.
Uživatel uvidí některé chyby dřív (při Uložit, ne až při V pořádku):

- pokladní doklad / prodejka: nepovolený způsob úhrady, měna jiná než
  pokladny, chybějící plátce při platbě kartou / bránou / dobírkou,
- vydaná faktura a zálohová faktura ve stavu V opravě: chybějící bankovní
  účet.

Je to žádoucí — data se dnes uloží a chyba vyskočí až u přechodu. Splatnost
pokladního dokladu (= datum vystavení) a součty účetního dokladu se budou
počítat správně už v Konceptu.

## Existující data

Bez migrace. Doklady ve stavu V pořádku prošly přechodem se správnou
třídou (`beforeSave` podtřídy proběhl). Doklady v Konceptu nebo V opravě se
srovnají při příštím uložení.

## Mimo rozsah

- Vkládání `typeColumn` do `$data` u update pro potřeby validace (D1 typ
  používá jen pro výběr třídy).
- Změna typu existujícího záznamu (přechod řady na jiný typ dokladu) — D3
  ji odmítne, vlastní funkce to není.
- Frontend — posílá `doc_type` už dnes (`sanitizeFormData` nechává klíče
  mimo prvky formuláře).

## Ruční ověření (zdroj dat `free` s pokladnou a datovou sadou)

1. Pokladní doklad bez partnera: V pořádku → Opravit → V pořádku (bez
   změny i se změnou textu) projde.
2. Totéž pro prodejku a účetní doklad bez partnera v hlavičce.
3. Vydaná faktura: Opravit → smazat bankovní účet → V pořádku → chyba
   „Bankovní účet je povinný…“ (z uložení dat, ne z přechodu).
4. Nový pokladní doklad: Uložit → splatnost = datum vystavení už
   v Konceptu.
5. Import / převod dokladů a zaúčtování majetku na zdroji dat `free`
   proběhne bez `document_type_mismatch`.

## Výsledek ručního ověření (2026-12-10)

1. Pokladní doklad bez partnera: V pořádku → Opravit → V pořádku prošel.
2. Prodejka bez odběratele i účetní doklad bez partnera v hlavičce prošly,
   bez změny i se změnou textu; částka účetního dokladu v Konceptu odpovídá
   řádkům.
3. Vydaná faktura i zálohová faktura vydaná ve stavu V opravě bez
   bankovního účtu: chyba „Bankovní účet je povinný…“ už při uložení dat.
4. Nový pokladní doklad uložený jako Koncept má splatnost = datum
   vystavení.
5. Nové doklady všech typů z formuláře (faktury vydané i přijaté, zálohové,
   prodejka, účetní doklad) se uložily bez `document_type_mismatch`.
   Import a převod pokryla integrační sada (viz Testy). Zaúčtování majetku
   ručně neověřeno — `AssetPostingService` `doc_type` posílá (průchod
   volajících výše).

## Poznámky k implementaci

### Pořadí commitů

Proti zadání jsou první dva commity přeskládané, aby byl každý sám
zelený: pojistka D3 bez D2 odmítne **každý** nový doklad z formuláře
(typ v datech chybí, řada ho doplní, třída je výchozí —
`DocumentFormInstructionInvariantTest` to ukázal na všech čtyřech typech).

1. registr (`typeColumn()`, `documentClass()`) + `FormController` (D2),
2. gateway (D1, D3) + regresní test,
3. dokumentace.

### Průchod volajících, kteří zakládají doklady přes gateway

Nikdo `doc_type` doplnit nepotřeboval:

| Volající | Co ukládá | `doc_type` |
|---|---|---|
| `DocumentApplier` (pokyn, návrh, datové sady, generátory, import, převod záznamů) | nový doklad, `replaceConcept` | posílá (`transform()`) |
| `AssetPostingService` → `AssetPostingDocuments::create()` | nový `cmnbkp` | posílá |
| `AssetPostingDocuments::cancel()` | celý načtený doklad | z DB |
| `VatReturnAccountingService` | nový `cmnbkp` | posílá (`headData()`) |
| `MessageProposalApplier` (vrácení návrhu do koše) | celý načtený doklad | z DB |
| `FormController::applyStateTransitionViaDocument()` | celý načtený doklad | z DB |
| `FilingImportService`, seedery sad, `SetupSeeder`, `AreaConverter` | jiné tabulky než `docs_core_heads` | netýká se |

Polymorfní registraci má dál jen `docs_core_heads`.

### Co pojistka D3 nezachytí

Podvržený typ, který dopadne na **stejnou** třídu jako typ uloženého
záznamu (dva typy bez vlastní třídy → `defaultClass`). U dokladů typ
přepíše číselná řada; obecná ochrana proti změně typu je mimo rozsah.

### Testy

- `TableGatewayTest` — testovací registr s `typeColumn` a třídami, které
  si zapíšou běh `validate`. Update s jiným typem v payloadu: běžela třída
  originálu **a** uložení skončilo `document_type_mismatch` (jinak by se typ
  přepsal v DB).
- `FormControllerDocumentTypeTest` — co dostane gateway u insertu a u úpravy.
- `tests/Integration/Docs/DocumentClassByStoredTypeTest` — regrese #200 přes
  skutečný `FormController` (`FormPath`, nově `edit()` = otevření
  existujícího záznamu): pokladní a účetní doklad bez partnera V pořádku →
  Opravit → uložit → V pořádku, bez změny i se změnou textu; splatnost
  pokladního dokladu už v Konceptu; vydaná faktura ve stavu V opravě bez
  bankovního účtu spadne už při uložení dat. Bez změny gatewaye padá přesně
  na „Partner je povinný“. Mock DB potřeba nebyl.
- Integrační sada běžela nad zdroji dat třídy `free` (`kdb4-4` doklady,
  `rqhl-1` import): bez jediného `document_type_mismatch`. Na zdroji bez
  třídy `free` se testy cesty formuláře přeskakují.

## Hotovo když

- [x] Uložení existujícího záznamu polymorfní tabulky používá třídu podle
      uloženého typu (D1), nový záznam z formuláře třídu podle typu
      z těla požadavku (D2).
- [x] Nesoulad třídy a efektivního typu po validaci = `document_type_mismatch`,
      nic se neuloží (D3).
- [x] Volající, kteří zakládají doklady bez `doc_type`, jsou opravení
      (seznam v Poznámkách — žádný se nenašel).
- [x] `vendor/bin/phpunit --filter 'TableGatewayTest|DocumentRegistryTest|FormController'`
      zelené, pak celá sada (unit 16 312 testů; integrační viz Poznámky).
- [x] Ruční ověření 1–5 (zaúčtování majetku jen průchodem kódu, viz Výsledek).
- [x] Dokumentace (commit 3), `**Stav:**` tohoto tasku aktualizován,
      `python3 scripts/tasks-index.py`.
- [x] Komentář do #200.
