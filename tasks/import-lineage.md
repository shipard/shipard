# Task: Převod — jednotný původ záznamu v tabulkách

**Stav:** hotovo — 2026-12-01, #185 D70, D77 (etapa 2); `ds-upgrade` ověřen na dev serveru nad volným zdrojem dat se starým schématem (`vlm9-y…`): první běh přejmenoval a smazal staré sloupce a indexy, druhý nic; 2026-12-02 na zdroji převodu `54dw-o…` (`realCopy`) `ds-upgrade` a Začít znovu: dvojice a index `idx_source` v devíti tabulkách (unikátní u Odeslané pošty), Odchozí pošta `origin_*`, `import_ref`, `source_imported_at` ani `source_module` ve schématu nejsou; ostatní zdroje dat se resetují podle potřeby (D77)

**Issue:** #185 (D70, D71, D72, D75, D77)

**Cíl:** Každý řádek, který do zdroje dat převezme import nebo převodník,
nese **jednotný původ**: `source_kind` a `source_ref`. Dnes má původ tři
podoby:

- dvojice `source_kind` + `source_ref` u dokladů, osob a položek, pokaždé
  trochu jinak (typy, index, `system`, `source_imported_at`),
- `import_ref` (`oldShipard:<ndx>`) u Odeslané pošty,
- stejně pojmenované sloupce u Odchozí pošty, které ale znamenají něco
  jiného: kdo zprávu zařadil do fronty.

Task to sjednotí, doplní původ do cílových tabulek dnešních map a nechá
převodník původ zapisovat. Je to základ pro vlastnictví řádků (D71)
a pro Převést znovu (D72) v etapě 3.

Import 1:1 ze starého Shipardu se nepoužívá (D77). Proto se nepíšou
**žádné migrace dat**: sloupce se přeorganizují rovnou a zdroje dat se po
nasazení resetují.

## Před implementací přečti

- issue #185: D70–D72, D75 a komentář s D77
- `docs/table-definitions.md`: sloupce, `enumString`, indexy, `system`,
  skupiny
- `docs/exchange-format.md` § Idempotence pokynu (`source.ref`)
- `docs/mail/sent.md` § Import (#104), `docs/mail/outbound.md`
  a dokumentace tabulek `core_mail_outbox` a `core_mail_sent_messages`
- `docs/import-converter.md` § 2 (konektor, `SourceValue::$key`),
  § 6 (Založit v cíli)
- `docs/modules.md`: `detailExtensions`
- definice tabulek:
  - `docs_core_heads`, `base_persons_persons`, `economy_items`,
  - `core_mail_sent_messages`, `core_mail_outbox`,
  - `economy_codebooks_fiscal_years`, `economy_codebooks_fiscal_months`,
    `economy_codebooks_cost_centers`, `economy_codebooks_bank_accounts`,
    `economy_accounting_accounts`
- kód:
  - pošta: `src/Core/Mail/MailOutboxService.php`, `OutboundMessage.php`,
    `OutboxSourceListener.php`, `modules/core/mail/src/Sent/` (`SentMessageStore`,
    `SentMessageTransport`, `SentMessageOutboxListener`,
    `SentMessageImportService`), `src/Api/Controller/SentMessagesController.php`,
    `PasswordController.php`, `modules/core/mail/src/Command/MailSendTestCommand.php`
  - původ osob a položek: `modules/core/exchange/src/Person/PersonApplier.php`,
    `Item/ItemApplier.php`, `Export/PersonExporter.php`, `ItemExporter.php`,
    `modules/economy/items/src/AccountingItemMaterializer.php`
  - převodník: `modules/imports/core/src/Maps/TargetCreator.php`,
    `Connector/MapDefinitionRules.php`, `Maps/MapStore.php`
  - `src/Command/DataSource/DsUpgradeCommand.php` (pořadí kroků před
    srovnáním schématu), `src/Core/Database/SchemaComparator.php`
- testy: vzor kontraktního testu nad definicemi (`DetailContractTest`)

## Rozhodnutí k designu (potvrzená, #185)

- ✓ **D70** — Původ záznamu: jednotné sloupce `source_kind`
  a `source_ref` (varchar 60) přímo v definicích tabulek, do kterých
  převodník zapisuje a jejichž řádky mají vlastní identitu nebo se na ně
  odkazuje. Závislé řádky jdou se svým nadřazeným záznamem. Shodu hlídá
  kontraktní test.
  - **Upřesnění 2026-12-01:**
    - **Odeslaná pošta** (`core_mail_sent_messages`) do sjednocení patří:
      `import_ref` nahradí dvojice.
    - **Odchozí pošta** (`core_mail_outbox`) ne. Její `source_module`
      + `source_ref` říkají, kdo zprávu zařadil do fronty, proto se
      přejmenují na `origin_module` + `origin_ref`.
    - Hodnoty jsou `import.<druh zdroje>` a klíč ve zdroji, bez id
      instance zdroje (D75).
- ✓ **D71** — Přežití přestavby je vlastnost řádku: řádek s původem patří
  převodníku, řádek bez původu lidem (využije etapa 3).
- ✓ **D77** — Import 1:1 ze starého Shipardu se nepoužívá. Co kvůli němu
  vzniklo, se smí přeorganizovat nebo smazat bez migrací dat. Všechny
  zdroje dat jsou testovací a po nasazení se resetují.

## Upřesnění pro implementaci

### U1 — Kontrakt původu

| Sloupec | Typ | Vlastnosti |
|---|---|---|
| `source_kind` | `enumString(40)` | nullable, `system: true`, skupina `lineage` |
| `source_ref` | `varchar(60)` | nullable, `system: true`, skupina `lineage` |

- **Index** `idx_source` (`source_kind`, `source_ref`), neunikátní.
  Výjimka je Odeslaná pošta, kde je index unikátní kvůli idempotenci
  importu (U3).
- `cfgItem` u `source_kind` je věc tabulky (popisky druhů) a kontrakt ho
  nevyžaduje.
- **Kontraktní test** nad definicemi tabulek všech modulů repa
  (a fixture modulů): tabulka, která má `source_kind` nebo `source_ref`,
  má **oba** v kontraktním tvaru a index nad dvojicí. Jiný význam pod
  těmito jmény není dovolený.

### U2 — Hodnoty

- **Import a převod:**
  - `source_kind` = `import.<druh zdroje>`, kde druh je id konektoru,
    například `import.oldShipard`,
  - `source_ref` = klíč hodnoty ve zdroji, jak ho používá konektor
    (`SourceValue::$key`, `source_key` položky mapy): ndx, u účtů číslo
    účtu.
- Ostatní druhy (`aiExtraction`, `isdoc`, `api`, `import.ares`…) se
  nemění.
- Klíč delší než 60 znaků původ nemá kam uložit. `TargetCreator` ho
  odmítne jako `DecisionRefused` s jasnou hláškou.

### U3 — Tabulky

**Nový původ:**

- `economy_codebooks_fiscal_years`, `economy_codebooks_fiscal_months`,
- `economy_accounting_accounts`,
- `economy_codebooks_cost_centers`, `economy_codebooks_bank_accounts`.

**Sjednocení:**

- `docs_core_heads`: tvar už odpovídá, doplnit jen `system`, skupinu
  a index podle U1, pokud se liší. **`imported` zůstává** — není to
  původ, ale příznak převzatého dokladu, se kterým počítá evidence tržeb
  (`salesRegistration`).
- `base_persons_persons`, `economy_items`:
  - `source_kind` `varchar` → `enumString(40)`, `system`, index,
  - **`source_imported_at` se ruší.** Jen se zapisuje (`PersonApplier`,
    `ItemApplier`, `AccountingItemMaterializer`) a nikde se nečte;
    exportéry ho záměrně vynechávají. Zápisy i zmínky v komentářích pryč.
- **`core_mail_sent_messages` (Odeslaná pošta):**
  - `import_ref` a `unq_import_ref` se ruší a nahradí je dvojice
    s **unikátním** indexem,
  - `SentMessageImportService` a `POST /_mail/sent/import` přijímají
    místo `import_ref` blok `source: {kind, ref}` ve stejném tvaru jako
    výměnný formát dokladů,
  - idempotence funguje podle dvojice, a to i v odpovědi „už existuje“
    a u souběhu na unikátním indexu,
  - kódy chyb se upraví (`source_kind_missing` a podobně, jako ve
    výměnném formátu).
- **`core_mail_outbox` (Odchozí pošta):**
  - `source_module` → `origin_module`, `source_ref` → `origin_ref`,
    index `idx_origin_ref`,
  - v kódu `OutboundMessage::$originModule` / `$originRef`,
    `SentMessageStore::originRef()` a posluchač fronty podle nových jmen
    (`OutboxSourceListener` → `OutboxOriginListener`, i jeho volání
    v `MailOutboxService`),
  - hodnoty (`sent:<id>`, `auth:…`, `send-test`) se nemění.

### U4 — Pravidlo pro mapy

`MapDefinitionRules`: cílová tabulka mapy musí mít sloupce původu, stejně
jako dnes musí mít `exchangeKey`. Testovací konektor i konektor starého
Shipardu míří jen na tabulky z U3, takže projdou.

### U5 — Zápis převodníkem

`TargetCreator` při „založit v cíli“ zapíše:

- `source_kind` = `import.<druh zdroje>`,
- `source_ref` = klíč položky.

Když záznam se stejným přirozeným klíčem už existuje, nic se nezakládá
a původ se nezapisuje. Převzetí existujícího záznamu do správy převodníku
řeší etapa 3.

### U6 — Zobrazení původu

Doplněk `imports.core` přidá přes `detailExtensions` do detailu záznamů
tabulek z U3 (bez Odeslané pošty) **štítek „Převzato převodem“**:

- jen u řádku, jehož `source_kind` odpovídá druhu některého zdroje
  převodu ve zdroji dat,
- v Přehledu nebo ve vlastním malém tabu: zdroj převodu, klíč ve zdroji
  a odkaz na položku mapy (`open_viewer` na `imports.core.mapEntries`),
  pokud ji jde dohledat podle mapy s cílovou tabulkou a klíče,
- jádro sloupce jen nese (`system`) a nic nekreslí.

### U7 — Schéma bez migrací dat

Srovnání schématu (`SchemaComparator`) sloupce ani indexy nemaže. Proto
`ds-upgrade` dostane **jednorázový krok před srovnáním schématu**:

- přejmenuje sloupce Odchozí pošty,
- smaže zrušené sloupce a indexy (`import_ref`, `unq_import_ref`,
  `source_imported_at`),
- je idempotentní (`IF EXISTS`, kontrola existence) a na čistém zdroji
  dat nic nedělá.

Data se do dvojice nepřevádějí (D77). Krok jde po resetu všech zdrojů
dat smazat, poznamenat k němu „smazat po resetu všech zdrojů dat
(D77)“.

## Odchylky od zadání

- **Výjimky kontraktu (U1).** Čtyři tabulky nesly `source_kind` s jiným
  významem už před kontraktem: `economy_accounting_journal`,
  `economy_accbal_ledger`, `base_registry_documents`
  a `imports_core_sources`. Nepřejmenovávají se (zásah do účtování
  a saldokonta je mimo rozsah); kontraktní test je má jako vyjmenované
  výjimky s důvodem a hlídá, že seznam nezastará. Seznam je v testu, ne
  v `src/` — jádro nesmí jmenovat tabulku doplňku.
- **`cfgItem` u `source_kind` (U1).** `enumString` ho vyžaduje vždy. Pět
  nových tabulek a Odeslaná pošta sdílí nový `core.system.sourceKinds`;
  doklady, osoby a položky si nechávají vlastní. Hodnota se proti
  číselníku neověřuje.
- **Index dokladů (U3).** `idx_source_ref` → `idx_source` podle kontraktu;
  starý index přejmenuje krok U7 (zadání ho v U7 nejmenovalo).
- **Krok U7** řeší i mezistav „starý i nový sloupec zároveň“ (zdroj dat,
  na kterém proběhl `ds-upgrade` bez tohoto kroku): starý sloupec zahodí.
  Změnu typu `source_kind` osob a položek (`varchar` → `enumString`)
  neprovádí — srovná ji reset zdroje dat (tabulky nejsou v `keepOnReset`).
- **Kódy chyb importu Odeslané pošty (U3):** `source_invalid`,
  `source_kind_missing`, `source_kind_invalid`, `source_ref_missing`,
  `source_ref_too_long` (pole `source`, `source.kind`, `source.ref`).
  Validace je v modulu pošty — `core.mail` na `core.exchange` nezávisí.
- **Dlouhý klíč (U2, U5).** `TargetCreator` ho odmítá až při skutečném
  založení. Namapování na existující záznam původ nezapisuje, takže ho
  dlouhý klíč nezastaví.
- **Zobrazení původu (U6).** Rozšíření detailu neumí psát do Přehledu, proto
  vlastní záložka **Převod**. Fiskální měsíce detail nemají — rozšíření je
  nad sedmi tabulkami. Odkaz na položku mapy vidí každý, kdo vidí detail
  (kontext rozšíření přihlášeného uživatele nezná); cílová sekce je jen
  pro správce.
- **Pořadí commitů.** Odchozí pošta (krok 3) šla před kontrakt, aby žádný
  commit neměl kontraktní test červený.

## Mimo rozsah

- Převést, Převést znovu, Reset oblasti a vlastnictví řádků (etapa 3)
- odkaz podle původu ve výměnném formátu (dohledání partnera podle klíče
  ve zdroji) — etapa 3
- původ v dalších tabulkách (pokladny, řady, registrace DPH, majetek…):
  přijde s oblastmi, které je začnou plnit; vynutí ho U4
- úklid zbytku podpory importu 1:1 (`skipProvisioning` / `LegacyImport`,
  saldokonta ve variantě legacy, bezpodmínečné výjimky v `ds-upgrade`) —
  samostatně, pokud se na něm domluvíme

## Kroky (commit strategie)

1. Kontrakt (U1) a test, nový a sjednocený původ v tabulkách
   ekonomiky, osob, položek a dokladů (U3) včetně zrušení
   `source_imported_at`.
2. Odeslaná pošta: dvojice místo `import_ref`, import a jeho API (U3)
   + testy.
3. Odchozí pošta: přejmenování na `origin_*` v definici a kódu (U3)
   + testy.
4. Jednorázový krok `ds-upgrade` (U7) + test.
5. Převodník: pravidlo pro mapy, zápis původu a štítek v detailu
   (U4–U6) + testy.
6. Dokumentace: `docs/table-definitions.md` (nový oddíl Původ záznamu),
   dokumentace dotčených tabulek, `docs/mail/sent.md`,
   `docs/mail/outbound.md`, `docs/import-converter.md` § 2 a § 6, README doplňku;
   `python3 scripts/tasks-index.py`, stav tasku.

## Testy

**Unit:**

- kontraktní test nad všemi definicemi (U1), včetně negativního případu
  (fixture s jinak tvarovaným `source_ref` neprojde),
- `MapDefinitionRules`: cílová tabulka bez původu je porušení,
- import Odeslané pošty:
  - validace bloku `source` (chybí `kind`, prázdný `ref`, `ref` delší
    než 60),
  - idempotence podle dvojice,
- fronta: zprávy se zařazují a posluchač se volá podle `origin_ref`
  (upravené stávající testy),
- krok U7: na tabulce se starými sloupci je přejmenuje a smaže, na čisté
  nic neudělá, druhý běh nic neudělá.

**Integrační** (zdroj dat `free`, testovací konektor):

- schválení „založit“ zapíše původ, existující záznam se stejným klíčem
  původ nedostane,
- klíč delší než 60 znaků se odmítne,
- štítek „Převzato převodem“ v detailu s odkazem na položku mapy, záznam
  bez původu štítek nemá,
- osoba a položka z výměnného formátu dostanou dvojici bez
  `source_imported_at`.

## Nasazení

- Po `ds-upgrade` zdroje dat resetovat (D77): `free` datovou sadou,
  `realCopy` přes `ds-reset` nebo Začít znovu.
- Na `54dw-o…` stačí Začít znovu. Fiskální roky a účty se tam dnes stejně
  zakládají znovu až v etapě 3.

## Hotovo když

- [x] kontrakt původu platí ve všech tabulkách, které ho mají, a hlídá ho
  test
- [x] cílové tabulky dnešních map a fiskální měsíce mají původ, mapa bez
  něj neprojde pravidly
- [x] Odeslaná pošta používá dvojici místo `import_ref`, Odchozí pošta
  `origin_*`, `source_imported_at` je pryč
- [x] „založit v cíli“ zapisuje původ, detail ukazuje štítek „Převzato
  převodem“
- [x] `ds-upgrade` na starém schématu sloupce přejmenuje a smaže, na
  čistém nic nedělá
- [x] testy prochází, dokumentace a hlavička tasku aktualizované
