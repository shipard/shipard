# Task: Převod — vlastní firma, registrace DPH a návrh způsobu oblastí (etapa 3c-2)

**Stav:** hotovo — 2026-12-03 (#185 D78–D82, etapa 3c-2); ověřeno na dev serveru se zdrojem `54dw-o…` spolu s privátním taskem konektoru (viz „Výsledek ověření“)

**Issue:** #185 (D67, D70, D71, D73, D78–D83; komentář „Etapa 3c-2 — rozhodnutí D78–D83“)

**Cíl:** Krok 1 Úvodní nastavení převezme ze zdroje i **identitu firmy**
a **registrace DPH** a volitelné oblasti dostanou **návrh způsobu**:

- oblast **Vlastní firma** (`ownPerson`) založí vlastní Osobu se všemi
  adresami jako závislými záznamy (D78),
- oblast **Registrace DPH** (`vatRegistrations`) založí registrace (D80),
- oblast páruje jen řádky s původem z vlastní mapy, takže nad jednou
  tabulkou může být víc oblastí (D79),
- **Převzít úvodní nastavení ze zdroje** schválí i návrhy položek map
  kroku 1 (D81),
- konektor může navrhnout způsob volitelné oblasti („ze zdroje“ /
  „nepřevádí se“) s důvodem; potvrzuje člověk (D82).

Konektor starého Shipardu doplní souběžný privátní task
`shipard_old_import:tasks/connector-own-person-vat.md`.

## Před implementací přečti

- issue #185: D67, D70–D73, D78–D83 a komentáře k etapě 3 (3a, oprava
  upřesnění 6, 3b, 3c, 3c-1, 3c-2)
- `docs/import-converter.md`: § 2 (konektor, volitelná rozhraní), § 5
  (obnova map, návrhy), § 6 (rozhodnutí, založit v cíli, původ), § 6a
  (plán, oblasti, plán převodu oblasti, Převést, Převzít úvodní
  nastavení), § 7 (obrazovky, další krok), § 8 (Začít znovu)
- `docs/table-definitions.md` § 9 (původ záznamu)
- tabulky: `modules/base/persons/tables/base_persons_persons.md`,
  `base_persons_addresses.md`,
  `modules/economy/codebooks/tables/economy_codebooks_vat_registrations.md`
- `tasks/import-setup-params.md` (U3–U8) a `tasks/import-area-children.md`
  — vzory oblasti `settings` a závislých záznamů
- kód:
  - imports.core `Areas/` (`ConversionPlan`, `ConversionPlanRules`,
    `PlanArea`, `AreaDiff`, `AreaDiffReader`, `AreaConverter`,
    `AreaStore`, `AreaModes`, `AreaModeRules`, `SetupFromSource`,
    `PlanStatus`, `AreaFocus`), `Maps/` (`MapRefresher`, `ProposalRules`,
    `EntryDecisions`, `MapStore`), `Connector/` (`MapDefinition`,
    `SettingsSource` + `SettingsSourceRules` jako vzor rozhraní),
    `Actions/` (`AreaModeAction`, `TakeSetupFromSourceAction`),
    `Ui/` (`AreasViewer`, `SourcesViewer` tab Kroky,
    `LineageDetailExtension`)
  - `modules/base/persons/src/PersonDocument.php` (vlastní firma, adresy,
    normalizace), `AddressDocument.php`
  - `modules/economy/codebooks/src/VatRegistrationDocument.php`
  - `tests/Unit/Core/Database/RecordLineageContractTest.php`
- testy: testovací konektor `tests/Fixtures/modules/test/importConnector`

## Rozhodnutí k designu (potvrzená 2026-12-02, #185)

- **D78 — Vlastní Osoba** jako oblast `ownPerson` v kroku 1: cíl
  `base_persons_persons`, závislé záznamy všechny adresy osoby; mapa
  s jedinou hodnotou (vlastní osoba ve zdroji), klíč = klíč osoby ve
  zdroji, stejný jako v budoucí mapě osob. **Jedna cesta převodu osoby**:
  překlad osoby je v konektoru jedna třída, zápis jde cestou Document
  tříd jako u ostatních oblastí. Osoba typu Člověk se převede jako Firma.
  Vlastní firma, která v cíli už je bez původu, se nepřepíše.
- **D79 — Víc oblastí nad jednou tabulkou:** oblast páruje jen řádky
  s původem, jehož klíč je položkou její mapy. Mapy nad stejnou tabulkou
  mají disjunktní klíče (drží konektor); kontrola kolize přijde s krokem
  Osoby.
- **D80 — Registrace DPH** jako oblast `vatRegistrations` v kroku 1.
  Správce daně a podací údaje se nepřevádějí.
- **D81 — Převzít úvodní nastavení ze zdroje** schválí i návrhy položek
  map oblastí, které převezme.
- **D82 — Návrh způsobu** volitelné oblasti od konektoru; jen se
  ukazuje a předvyplní dialog, nic nezapíše.
- **D83 — Ověření v registru** se odkládá (mimo rozsah).

## Upřesnění pro implementaci

### U1 — Plán: dvě nové oblasti kroku `setup`

`config/conversionPlan.jsonc`, krok `setup`, za `fiscalYears`:

| Oblast | Název | `table` | `children` | `requiresModules` |
|---|---|---|---|---|
| `ownPerson` | Vlastní firma / Own company | `base_persons_persons` | `{ "table": "base_persons_addresses", "foreignKey": "person" }` | `base.persons` |
| `vatRegistrations` | Registrace DPH / VAT registrations | `economy_codebooks_vat_registrations` | — | `economy.codebooks` |

- Obě oblasti **nejsou volitelné**. Neplátce má mapu registrací prázdnou
  a oblast je po volbě způsobu „ze zdroje“ rovnou vyrovnaná.
- Tabulka plánu v `docs/import-converter.md` § 6a a komentář v
  `conversionPlan.jsonc` se doplní.
- **Existující převody** uvidí obě oblasti jako nerozhodnuté. Krok 1
  přestane být hotový a navazující kroky čekají, dokud oblasti nebudou
  Hotovo — stejně jako u Parametrů v 3c-1. Je to záměr.

### U2 — Sloupce původu u adres a registrací DPH

`base_persons_addresses` a `economy_codebooks_vat_registrations` dostanou
dvojici původu podle kontraktu (`docs/table-definitions.md` § 9,
`Core\Database\RecordLineage`):

- `source_kind` — `enumString(40)`, nullable, `system`, skupina `lineage`,
  cfgItem `core.system.sourceKinds`,
- `source_ref` — `varchar(60)`, nullable, `system`, skupina `lineage`,
- index `idx_source` nad dvojicí (neunikátní),
- skupina sloupců `lineage` („Původ záznamu“) v `columnGroups`.

Dále:

- obě tabulky do `WITH_LINEAGE` v `RecordLineageContractTest`,
- `economy_codebooks_vat_registrations` do `detailExtensions` doplňku
  (`LineageDetailExtension` — štítek „Převzato převodem“ a záložka
  Převod); adresy svůj detail ve vieweru nemají, štítek nepotřebují,
- `.md` obou tabulek: sloupce původu a věta, že záznam vzniká i převodem
  (registrace DPH dnes píše „Záznamy vznikají manuálně přes UI“),
- formuláře sloupce původu nezobrazují ani neukládají (`system`).

### U3 — Párování podle mapy (D79)

`AreaDiffReader::read()` dnes bere za řádky oblasti všechny řádky tabulky
s `source_kind` = druh zdroje. Nově:

- řádek s původem patří oblasti, jen když jeho `source_ref` je
  `source_key` některé položky **mapy oblasti** (i položky s
  `present = 0` — mapa položky nemaže),
- mapa bez položek = oblast nemá žádné řádky s původem,
- dotaz na řádky, které drží klíč schváleného „založit“ (`keyTaken`),
  zůstává beze změny,
- závislé řádky se dál párují pod nadřazenými řádky oblasti — tím jsou
  omezené samy.

Totéž pravidlo do `docs/import-converter.md` § 6a („Plán převodu
oblasti“) i s důvodem: dvě oblasti nad jednou tabulkou si řádky
nepletou a oblast osob vlastní firmu neuvidí jako svou k archivaci.
Kontrola, že se klíč neobjeví ve dvou mapách nad stejnou tabulkou, je
mimo rozsah (krok Osoby).

### U4 — Mapa bez návrhu „nepoužito“

Vlastní firma je „použitá“ v každém období, i když v něm zatím není
žádný doklad (přechod hned na začátku roku). `MapDefinition` dostane
`proposeUnused: bool = true`. Hodnota `false` přeskočí v
`ProposalRules::propose()` krok „nepoužito v období“ — návrh pak je
„stejný kód“, „založit“, nebo nic. Statistika se dál ukládá a ukazuje.
Mapa vlastní firmy ho má `false` (privátní task).

### U5 — Převzít úvodní nastavení ze zdroje schvaluje návrhy (D81)

`SetupFromSource::apply()`:

1. oblastem z `candidates()` nastaví způsob `source` (beze změny),
2. **nově** v mapách těchto oblastí schválí každou položku ve stavu
   `proposed` — `EntryDecisions::approve()` s `userId` toho, kdo akci
   spustil (stejná cesta jako hromadné schválení). Mapy jen ke čtení
   (`MapStore::readOnlyMaps()` — fiskální roky s odvozenými
   rozhodnutími) se přeskočí. Položky bez návrhu (`unmapped`) zůstávají
   na člověku. `DecisionRefused` u jedné položky ostatní nezastaví —
   je to varování ve výsledku,
3. převede krok (`AreaConverter::convertStep()`, beze změny).

- `SetupFromSourceResult` nese počet schválených položek a varování.
- Potvrzení akce kromě oblastí řekne, že schválí návrhy jejich map
  (s počtem, je-li levně známý z `MapStore::entryCounts()`).
- Oblasti, které už způsob mají, akce nemění ani neschvaluje jejich
  položky.
- `docs/import-converter.md` § 6a „Převzít úvodní nastavení ze zdroje“.

### U6 — Návrh způsobu volitelné oblasti (D82)

**Rozhraní** `Connector\AreaModeSource` (volitelné, vzor
`SettingsSource`):

| Metoda | Vrací |
|---|---|
| `areaModeProposals(RawSnapshotReader, ImportPeriod)` | `list<AreaModeProposal>` |

`AreaModeProposal {area, mode, reason}`; pravidla `AreaModeSourceRules`:

- `area` je oblast plánu a je **volitelná**,
- `mode` je `source`, nebo `skip`; `source` jen tehdy, když konektor
  má mapu oblasti,
- každá oblast nejvýš jednou, `reason` neprázdný (nejvýš 250 znaků).

Porušení pravidel je chyba obnovy map jako u `SourceChildrenRules`.

**Kdy se počítá:** při **obnově map** (`MapRefresher`, celá obnova, ne
`--map`), z téhož snímku a období jako statistiky položek — návrh se
opírá o použití, a to je drahé počítat při každém čtení stavu plánu.
Uloží se do evidence oblastí:

- `imports_core_areas` dostane `proposed_mode` (týž typ a cfgItem jako
  `mode`, nullable) a `proposed_reason` (`varchar(250)`, nullable),
- zapisuje jen `AreaStore` (nová metoda); oblasti, které konektor
  nenavrhl, mají návrh vymazaný; konektor bez rozhraní = žádné návrhy,
- chybí-li řádek evidence oblasti, založí ho stejně jako ostatní zápisy.

**Kde se ukáže:**

- **tab Kroky** (detail zdroje) u nerozhodnuté oblasti: „Zdroj navrhuje:
  nepřevádí se — <důvod>“,
- **detail oblasti**: upozornění s návrhem a důvodem; u rozhodnuté
  oblasti s jiným způsobem jen informace („Zdroj navrhuje …“),
- **dialog Způsob** (`AreaModeAction`): u nerozhodnuté oblasti je
  výchozí hodnota návrh a pod výběrem je důvod,
- **Další krok**: když převod stojí na nerozhodnuté oblasti s návrhem,
  rada zmíní návrh („Zvol způsob — zdroj navrhuje …“).

Návrh se **nikdy nezapíše sám** — ani Převzít úvodní nastavení, ani
Převést vše ho nepoužijí. Krok 1 volitelné oblasti nemá.

### U7 — Převést pro nové oblasti

Obecný `AreaConverter` by neměl potřebovat zvláštní kód. Ověřit testem:

- **vlastní firma** vznikne rovnou V pořádku cestou `PersonDocument`
  s `is_own = 1` a původem, adresy cestou `AddressDocument` jako závislé
  řádky (vazba `person`). Když dokument nebo zámek nedovolí založit
  adresu pod osobou V pořádku, řešit v jádru (vzor měsíců pod rokem)
  a zapsat do Upřesnění při implementaci,
- **normalizace:** `PersonDocument` a `AddressDocument` hodnoty
  normalizují (`PersonValues`). Konektor má dodat kanonický tvar; jinak
  nález `convert.unsettled` — to je správné chování,
- **vlastní firma už v cíli je** (bez původu, jiný kód): zápis selže na
  validaci `is_own_duplicate`; nález nese hlášku dokumentu a oblast
  zůstane `toConvert`. Detail oblasti u tohoto nálezu poradí způsob
  „ručně“ nebo zmapování položky na existující osobu. Stejný kód řeší
  návrh „stejný kód“ beze změny,
- **registrace DPH** vzniká cestou `VatRegistrationDocument` rovnou
  V pořádku; `tax_office_person` a `filing_profile` konektor nedodává,
  takže je převod nemění.

### U8 — Zobrazení, dokumentace, nápověda

- **Tab Kroky a detail oblasti:** nové oblasti bez zvláštního kódu;
  závislé adresy se ukážou ve sloupci Závislé záznamy.
- **Dokumentace:**
  - `docs/import-converter.md`: plán (U1), párování podle mapy (U3),
    `proposeUnused` (U4) v § 2 a § 5, Převzít (U5), `AreaModeSource`
    a návrh způsobu (U6) v § 2, § 6a a § 7,
  - `docs/table-definitions.md` § 9 — tabulky s původem, pokud je tam
    výčet,
  - `modules/imports/core/README.md`.
- **Nápověda** `help/import-dat/kroky-a-oblasti.md`: Vlastní firma,
  Registrace DPH, Převzít úvodní nastavení schvaluje návrhy, návrh
  způsobu u volitelných oblastí. Pak `python3 scripts/help-index.py`.

## Mimo rozsah

- kontrola kolize klíčů mezi mapami nad stejnou tabulkou (krok Osoby)
- `PersonApplier` přepisuje původ při aktualizaci osoby (nález 3c-2,
  oprava před krokem Osoby)
- správce daně a podací údaje registrace DPH; instance daňových tvrzení
  DPH (`economy_vat_report_periods`) v režimu převodu
- oblasti zakázek a majetku, projekty starého Shipardu, nastavení
  „Dimenze na dokladech“ podle způsobu oblasti
- ověření vlastní firmy v registru (D83)

## Kroky (commit strategie)

1. Sloupce původu u adres a registrací DPH, kontrakt, detail registrace,
   `.md` tabulek (U2) + test kontraktu.
2. Párování podle mapy (U3) a `proposeUnused` (U4) + unit testy.
3. Oblasti `ownPerson` a `vatRegistrations` v plánu (U1), mapy
   testovacího konektoru + integrační testy převodu (U7).
4. Převzít úvodní nastavení schvaluje návrhy (U5) + testy.
5. Návrh způsobu: rozhraní, pravidla, evidence, obnova, zobrazení (U6)
   + testy.
6. Dokumentace a nápověda (U8), `python3 scripts/tasks-index.py`, stav
   tasku.

## Testy

**Unit:**

- `AreaDiff` / čtení: dvě mapy nad jednou tabulkou s disjunktními klíči
  — každá oblast vidí jen své řádky, žádná nenavrhne archivovat cizí,
- `ProposalRules` s `proposeUnused = false`,
- `AreaModeSourceRules` (oblast mimo plán, nevolitelná oblast, `source`
  bez mapy, dvakrát tatáž oblast, prázdný důvod),
- `RecordLineageContractTest` s novými tabulkami.

**Integrační** (zdroj dat `free`, testovací konektor s mapami
`ownPerson` a `vatRegistrations` a s `AreaModeSource` pro volitelnou
oblast):

- **vlastní firma:** Převést založí osobu V pořádku s `is_own`, adresy
  a původ; druhý běh nic nezapíše; změněná adresa ve zdroji =
  aktualizace závislého řádku; zmizelá adresa = nález `childGone`,
- **vlastní firma už v cíli** bez původu = nález, nic se nepřepíše,
- **registrace DPH:** založení, druhý běh beze změny,
- **Převzít úvodní nastavení:** z nerozhodnutého kroku 1 (Parametry,
  fiskální roky, vlastní firma, registrace) na převedený jedním voláním
  včetně schválení návrhů; položka bez návrhu zůstane k rozhodnutí,
- **návrh způsobu:** obnova map uloží návrh, dialog Způsob ho má jako
  výchozí, zvolení jiného způsobu návrh nemaže; konektor bez rozhraní
  návrhy vymaže,
- **Začít znovu:** krok 1 se postaví znovu a oblasti jsou vyrovnané.

## Ověření na dev serveru

Dělá člověk spolu s privátním taskem; zdroj `54dw-o…` je `realCopy`.

1. `ds-upgrade` zdroje (nové sloupce a oblasti).
2. **Obnovit mapy** (nebo Načíst nový snímek) — vzniknou mapy vlastní
   firmy a registrací DPH a návrh způsobu u středisek.
3. Krok 1 ukáže dvě nerozhodnuté oblasti, kroky 2 a 3 čekají.
4. **Převzít úvodní nastavení ze zdroje** → vlastní firma s adresami
   a registrace DPH založené s původem; zamknout obě oblasti → kroky 2
   a 3 jsou znovu hotové.
5. Tab Kroky u středisek ukáže návrh zdroje (oblast je rozhodnutá, takže
   jen jako informace v detailu).

## Hotovo když

- [x] adresy osob a registrace DPH nesou původ záznamu
- [x] oblast páruje jen řádky s původem z vlastní mapy
- [x] oblasti Vlastní firma a Registrace DPH v kroku 1 převádějí
  a srovnávají cíl včetně adres
- [x] Převzít úvodní nastavení ze zdroje schválí návrhy a převede celý
  krok 1
- [x] návrh způsobu volitelné oblasti se ukládá při obnově map
  a ukazuje v tabu Kroky, detailu oblasti a dialogu Způsob
- [x] testy prochází, dokumentace, nápověda a hlavička tasku
  aktualizované
- [x] ověření na dev serveru (člověk, 2026-12-03)

## Odchylky od zadání (implementace 2026-12-02)

- **Nálezy posledního Převést se ukládají** (rozhodnuto při plánování).
  Zadání chtělo u vlastní firmy, kterou zdroj dat už má, „nález s radou“.
  Selhaný zápis ale plán převodu nezná — žil jen ve výsledku akce a po
  jeho zavření by oblast mlčky zůstala „K převedení“. Evidence oblastí
  proto nese `convert_findings`: nálezy druhu `failed` a `unsettled`
  z posledního ostrého běhu; čistý běh a změna způsobu je mažou. Detail
  oblasti je ukazuje, dokud má oblast co převádět, a tab Kroky je přičítá
  do sloupce Nálezy. Stav oblasti se dál počítá jen z plánu převodu. Rada
  u selhaného založení se neukládá — odvozuje se (nález patří položce ze
  skupiny „založit“).
- **U3 mění i výpočet, ne jen čtení.** `AreaDiff` bral za „svůj“ každý
  řádek s původem druhu zdroje; cizí řádek, který přišel jako držitel
  klíče, by šel do archivace. „Svůj“ je teď řádek, jehož `source_ref` je
  klíč položky mapy oblasti; cizí řádek s původem je jen `keyTaken`.
- **U4:** obnova map hledá kandidáta stejného kódu i u **nepoužité**
  hodnoty mapy s `proposeUnused: false` — jinak by vlastní firma (vždy
  „nepoužitá“ podle statistiky) návrh „stejný kód“ nikdy nedostala.
- **Adresy pod osobou V pořádku** jdou založit bez zásahu do jádra —
  dokument adresy stav nadřazené osoby nehlídá a zámek nemá.
- **Registrace DPH založená převodem** projde obsluhami jako uložení
  formuláře: `VatRegistrationSeedHandler` k ní založí instance daňových
  tvrzení k dnešku. Chování v režimu převodu zůstává mimo rozsah (viz
  výše); druhý běh Převést nic nepřidá.
- **U5:** mapy jen ke čtení (roky z prvního převáděného roku, zamčené
  oblasti) akce přeskakuje, takže z nich varování nevzniká. Potvrzení říká
  počet návrhů, které se schválí; odmítnuté schválení je varování výsledku
  a převod kroku proběhne dál.
- **U6:** pravidla návrhů se hlídají **před** zápisem map — porušení
  nezapíše nic (zadání říkalo jen „chyba obnovy“). Návrh shodný se
  zvoleným způsobem se neukazuje. Rada Další krok má dál hodnotu
  `ChooseMode`, návrh jen doplňuje její text. Důvod stojí v textech na
  konci („… Důvod: <věta konektoru>“), protože věta konektoru končí
  tečkou. Úvodní nastavení (obnova map) nově zakládá řádek evidence
  oblasti s návrhem — způsob zůstává nerozhodnutý.
- **Testy:** sdílený zdroj dat testů vlastní firmu má, testy oblasti ji na
  dobu běhu odznačí a v úklidu vrátí. Stávající testy mají obě nové
  oblasti „ručně“ a zamčené, aby krok 1 zůstal hotový jako dřív.
- **D83** (ověření vlastní firmy v registru) v zadání ani v kódu není —
  zůstává mimo rozsah.

## Výsledek ověření (2026-12-03)

Ověřeno na dev serveru se zdrojem dat převodu `54dw-o…` (`realCopy`);
`ds-upgrade`, obnovu map a Převzít úvodní nastavení ze zdroje dělal
člověk, kontrola čtením.

- **Plán:** všech sedm oblastí je zamčených a převedených, žádná nemá
  uložené nálezy. Mapy Vlastní firma a Registrace DPH mají po jedné
  schválené položce, žádnou blokovanou.
- **Vlastní firma:** jedna osoba typu Firma, `is_own`, V pořádku, původ
  `import.oldShipard` + klíč osoby ve zdroji; IČO, DIČ, zápis
  v obchodním rejstříku, e-mail, telefon i web vyplněné. Validací
  dokumentu prošly bez nálezu.
- **Adresa:** jedno sídlo, země `cz`, PSČ pět číslic, V pořádku, původ
  s klíčem `pc-…`.
- **Registrace DPH:** kód `cz`, region `eu`, plátce, DIČ, přiznání,
  kontrolní i souhrnné hlášení měsíčně, platnost od 1. 9. 2021 bez konce,
  původ; správce daně prázdný (doplní krok Osoby).
- **Návrh způsobu:** oblast Střediska nese návrh „nepřevádí se“ s důvodem
  konektoru (zdroj střediska nemá, volba je vypnutá).
- **Instance daňových tvrzení:** obsluha uložení registrace založila
  přiznání, kontrolní a souhrnné hlášení jen za aktuální měsíc. Za
  převáděné období před ním chybějí — nález mimo rozsah zůstává (#185).
- **Nález mimo #185:** převedená adresa nemá `display_line`
  a `display_block`. Dokumentace tabulky adres slibuje sestavení
  v `beforeSave`, ale kód ho nemá — týká se i adres uložených formulářem.
  Detail osoby proto sídlo nevypíše. Řeší se samostatně.
