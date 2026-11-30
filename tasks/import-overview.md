# Task: Převodník — přehled převodu a úvodní nastavení (`imports.core`)

**Stav:** naplánováno — #185 etapa 2, část 3 (D33, D40, D41)

**Issue:** #185

**Cíl:** Detail zdroje převodu se stane **přehledem převodu**. Uživatel v něm na
první pohled vidí, v jakém stavu převod je a **jaký je další krok**. Dále:

- **Úvodní nastavení** je akce s dialogem: první převáděný rok a volitelné mapy (dimenze).
- Hromadná schválení návrhů jdou udělat **napříč všemi mapami** zdroje jedním krokem.

Všechno ze serveru, standardním detailem, akcemi a dialogy, bez vlastního
Svelte a bez nových endpointů (D40). Pruh převodu se řeší v #128 (D42),
převodní můstek je samostatný task (D43).

## Před implementací přečti

- issue #185: komentář s D40–D43
- `tasks/import-maps-core.md`, `docs/import-converter.md`, `docs/raw-layer.md`,
  `modules/imports/core/README.md`
- `modules/imports/core/src/Ui/SourcesViewer.php`: dnešní `detailTabs()`,
  `snapshotsTable()`, `mapsTable()`
- `modules/imports/core/src/Actions/`: `RefreshMapsAction`,
  `ApproveProposalsAction` a potomci, `ImportActionBase`
- `modules/imports/core/src/Maps/`: `MapRefresher`, `MapStore`,
  `EntryDecisions`, `SourceYears`
- `docs/frontend.md`: „Formát detail panelu (`renderDetail()`)“, sdílené
  typy obsahu (`DetailContent::SHARED_TYPES`)
- `docs/modules.md`: pole `recordActions`, rozhraní `RecordAction`, pole
  dialogu (`RecordActionField`)
- `tests/Fixtures/modules/test/importConnector/`: testovací konektor

## Rozhodnutí k designu (potvrzená, #185)

- ✓ **D33** — Úvodní nastavení: první převáděný rok, politiky map („dimenzi nepoužívat“ = `skip`).
- ✓ **D40** — Přehled převodu = detail zdroje převodu: taby Přehled, Roky, Mapy a akce. Vlastní panel s grafy až s diagnostikou a AI.
- ✓ **D41** — Úvodní nastavení = akce s dialogem. `MapDefinition` dostane `optional`: mapy, které jde vypnout.

## Upřesnění pro implementaci

- **U1 — `MapDefinition::$optional`** (výchozí `false`): mapu jde v úvodním
  nastavení vypnout. Typicky jsou to dimenze, tedy střediska a později zakázky
  a projekty. Účty ani fiskální roky volitelné nejsou.
  - Testovací konektor ho nastaví u středisek.
  - `MapDefinitionRules`: volitelná mapa nesmí mít výchozí politiku `skip`. Vypnutí je rozhodnutí člověka, ne výchozí stav.
  - Popsat v `docs/import-converter.md` (rozhraní konektoru).

- **U2 — Tab Přehled: další krok.** Nahoře **jedno upozornění „Další krok“**,
  pod ním souhrn. Další krok je první nesplněná podmínka v tomto pořadí:
  1. zdroj nemá aktivní snímek → načíst snímek (`shpd-ds raw-load`, odkaz na postup v dokumentaci),
  2. chybí konektor druhu zdroje → zapnout modul konektoru,
  3. snímek neprošel vymazáním tajemství (snímek před D39) → načíst nový balík,
  4. není zvolený první rok → akce **Úvodní nastavení**,
  5. mapy nejsou obnovené, nebo jsou spočítané pro jiné období (`period_from` ≠ `convert_from`) → akce **Obnovit mapy**,
  6. existují položky ve stavu `unmapped` nebo `proposed` → „Rozhodnout N položek“, s počty podle druhu návrhu a nabídkou hromadných akcí (U5),
  7. nic z toho → „Mapy jsou rozhodnuté“. Úroveň upozornění `success`. Další krok převodu přijde s přestavbou.

  Úroveň upozornění podle povahy: blokující kroky 1–3 `warning`, ostatní
  `info`. Texty cs/en v katalogu modulu.

  Pod upozorněním **souhrn** (vlastnosti, sdílené typy obsahu):
  - **snímek**: čas snímku, čas načtení, tabulky, řádky, velikost,
  - **přílohy**: stav a čas kontroly,
  - **tajemství**: vymazáno N sloupců v M tabulkách, nebo „neproběhlo“, plus počet podezřelých sloupců,
  - **konektor**: druh, a „chybí“, pokud není,
  - **období**: první rok, `convert_from` → konec snímku,
  - **mapy**: počet map, poslední obnova.

  Seznam snímků zůstává jako dnes.

- **U3 — Tab Roky.** Tabulka let zdroje z `fiscalYears()` konektoru: název,
  od–do, počet dokladů a sloupec „Převádí se“ (ano od prvního roku dál).
  - Rok zvolený jako první je zvýrazněný (štítek).
  - Bez aktivního snímku nebo konektoru tab ukáže upozornění místo tabulky.
  - Chyba konektoru se zaloguje a v tabu se ukáže jako upozornění. Detail kvůli ní nesmí spadnout.

- **U4 — Tab Mapy.** Pro každou mapu jeden řádek:
  - název, cílová tabulka, politika (štítek; u volitelné mapy „vypnuto“, je-li `skip`),
  - počty: celkem, nezmapováno, navrženo (stejný kód / nepoužito / založit / AI), schváleno, nepřevádět, chybí ve snímku (`present = 0`),
  - čas obnovy, s upozorněním, když je spočítaná pro jiné období.

  Počty jedním agregačním dotazem nad položkami (seskupit podle mapy, stavu,
  akce a `proposed_by`), ne dotazem na každou mapu.

- **U5 — Hromadné akce na zdroji** (`recordActions` nad `imports_core_sources`,
  `admin: true`): **Schválit návrhy „stejný kód“**, **Schválit návrhy
  „nepoužito“** a **Schválit návrhy „založit“** ve všech mapách zdroje.
  - Používají stejnou logiku jako akce na mapě (`EntryDecisions`). Mapy s politikou `skip` vynechají.
  - Potvrzení ukáže počet podle map.
  - U „založit“ se pokračuje po chybě jedné položky. Souhrn chyb je ve výsledku akce (které položky a proč).
  - Akce jsou dostupné jen tehdy, když mají co dělat (`available()`).

- **U6 — Úvodní nastavení** (akce `setup` nad `imports_core_sources`,
  `admin: true`, dialog):
  - **první převáděný rok**: `select` z `fiscalYears()`. Popisek „2025 (1. 1. – 31. 12. 2025, 1 234 dokladů)“, výchozí je dnešní volba, jinak nic,
  - pro každou **volitelnou mapu** (U1) `checkbox` „Převádět: <název mapy>“. Výchozí stav: zaškrtnuto, pokud politika mapy není `skip`,
  - `notice` s vysvětlením (D33): vynechané roky nic neztratí, protože první převáděný rok začíná počátečními stavy včetně otevřených položek.

  Provedení v jedné transakci:
  1. uloží `first_fiscal_year` a `convert_from`,
  2. založí chybějící řádky map z definic konektoru,
  3. nastaví politiku volitelných map: odškrtnutá → `skip`, zaškrtnutá a dnes `skip` → výchozí politika mapy. Jiné politiky beze změny,
  4. **hned obnoví mapy** (`MapRefresher`) pro nové období.

  Výsledek akce: krátký souhrn obnovy. Bez aktivního snímku nebo konektoru
  není akce dostupná (další krok to vysvětlí). Formulář zdroje (výběr roku
  z `import-maps-core.md` U4) zůstává pro ruční úpravu.

- **U7 — Testy:**
  - unit: pořadí kroků „Další krok“ (každá podmínka zvlášť), `optional` v `MapDefinitionRules`,
  - integrační (testovací konektor, syntetický snímek):
    - tab Přehled ukazuje správný další krok v jednotlivých stavech (bez roku → Úvodní nastavení; po nastavení a obnově → Rozhodnout N položek; po schválení všeho → rozhodnuto),
    - tab Roky a Mapy s očekávanými počty,
    - úvodní nastavení s vypnutím volitelné mapy (politika `skip`, obnova proběhla, položky bez návrhů) a opětovným zapnutím,
    - hromadné akce na zdroji napříč mapami včetně souhrnu chyb u „založit“,
    - detail se nerozbije bez snímku a bez konektoru.

- **U8 — Dokumentace:**
  - `docs/import-converter.md`: přehled převodu, další krok, úvodní nastavení, hromadné akce, `optional`,
  - README modulu,
  - nápověda (`help/`) u agendy Import dat, pokud tam už je popis převodníku.

## Mimo rozsah

- Pruh převodu (#128, D42), karta na Přehledu firmy, převodní můstek (D43).
- Doporučený první rok z diagnostiky (AI), vlastní panel s grafy.
- Úprava konektoru starého Shipardu (`optional` u středisek): task v privátním repu.

## Kroky (commit strategie)

1. `MapDefinition::$optional` + pravidla + testovací konektor (U1).
2. Tab Přehled s dalším krokem a souhrnem (U2), taby Roky a Mapy (U3, U4).
3. Hromadné akce na zdroji (U5).
4. Úvodní nastavení (U6).
5. Dokumentace (U8), `python3 scripts/tasks-index.py`, stav tasku.

## Hotovo když

- [ ] detail zdroje převodu ukazuje další krok podle pořadí v U2 a souhrn stavu
- [ ] taby Roky a Mapy ukazují roky s počty dokladů a mapy s počty podle stavu a návrhu, bez dotazu na každou mapu
- [ ] úvodní nastavení uloží první rok, vypne nebo zapne volitelné mapy a hned obnoví mapy
- [ ] hromadná schválení na zdroji fungují napříč mapami, se souhrnem chyb
- [ ] detail se nerozbije bez snímku, bez konektoru ani při chybě konektoru
- [ ] dokumentace podle U8, cílené testy prochází, hlavička tasku aktualizovaná
