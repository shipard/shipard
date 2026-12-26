# Varování: kód DPH řádku neodpovídá daňové skupině po změně data (#223)

**Stav:** hotovo — 2026-12-26 (2 commity: pravidlo, varování dokladu a nápověda pole; dokumentace a nápověda); zbývá `ds-upgrade` zdrojů dat (dva nové texty nápovědy pole) a ruční proklik formuláře

> Task pro Claude Code (2 commity). Design: issue #223 (D8, D10–D12).
> Navazuje na `items-vat-groups-docs.md` (hotový). Doplněk po ověření
> implementace, v původním seznamu tasků není.

## Proč

Kód DPH dostane řádek při výběru položky, k tehdejšímu datu sazby. Když
uživatel potom změní DUZP a datum přejde přes hranici platnosti daňové
skupiny, řádku zůstane starý kód a nic to neohlásí.

**Základních skupin se to dnes netýká:** jejich kódy na druhé straně hranice
nemají sazbu, takže zasáhne `vat_rate_missing` (cz-121 v letech 2015–2023,
cz-310 a cz-311 od roku 2024). Potichu to projde u **vlastní skupiny**, která
přechází mezi kódy platnými v obou obdobích — zboží přeřazené k 1. 1. ze
snížené sazby do základní. Faktura vystavená v lednu s prosincovým DUZP tak
odejde se špatnou daní.

## Před implementací přečti

- `tasks/items-vat-groups-docs.md` — U21–U25
- `docs/vat-calculation.md` § 1.1, § 1.2 a kontroly data sazby
- `docs/edit-forms.md` kap. 8 → Warningy

**Kód, kterého se to týká**

- `docs.core`: `Defaults\DocRowDefaults`, `Defaults\RowVatCode`,
  `DocDocument::validate()` (`validateVatRates()`, `isLockExempt()`),
  `DocRowsForm::vatCodeHint()`, `VatRateDates`, `DocHeadVatContext`
- `economy.items`: `VatGroupResolver`
- `world.vat`: `VatRateResolver::getItemVatGroups()`

## Upřesnění (schválená 2026-12-25)

- ✓ **U37 — Kdy se varuje.** Řádek prodeje v tuzemsku
  (`DocRowDefaults::isDomesticSale()`) s položkou, která má daňovou skupinu,
  a zároveň:
  1. skupina k datu sazby řádku dává **jiný kód**, nebo žádný;
  2. kód řádku je kód, který **tatáž skupina dává v jiném období** (stejná
     země).

  Druhá podmínka odliší zastaralý kód od ručně zvoleného: kód, který skupina
  nedává nikdy, je volba uživatele a varování nemá. Pravidlo čte jen současný
  stav dokladu, ne to, co se změnilo — varování proto trvá, dokud se řádek
  neopraví, a najde i doklad uložený dřív.
- ✓ **U38 — Bez zdvojení.** Kód bez sazby k datu hlásí dál jen
  `vat_rate_missing`, řádek bez kódu jen `vat_code_missing`.
- ✓ **U39 — Vždy varování, nikdy chyba**, i při přechodu do V pořádku: starý
  kód může být záměr. Kód nálezu `vat_code_group_changed` na
  `rows.{index}.vat_code`. Importní mód (`isLockExempt()`) ho nehlásí —
  převzatý doklad je fakt.
- ✓ **U40 — Nic se nepřepisuje samo.** Kód ani cena řádku se při změně data
  nemění: změna by potichu posunula částky dokladu, který už uživatel
  zkontroloval.
- ✓ **U41 — Řádek ukáže totéž.** Formulář řádku má stejný důvod v nápovědě pole
  Kód DPH, aby po otevření řádku bylo jasné, co vybrat. Uložení řádku
  varování navíc nepřidává.
- ✓ **U42 — Text jmenuje řádek.** Banner varování u `rows.*` popisek pole nemá,
  proto číslo řádku, jeho text a názvy kódů nese sama zpráva, například:
  „Řádek 2 (Káva): daňová skupina Nápoje dává k 20. 12. 2026 kód
  Tuzemsko/Výstup/Snížená, řádek má Tuzemsko/Výstup/Základní. Zkontroluj
  ho.“ Bez kódu k datu: „… nemá k 20. 12. 2026 kód DPH, řádek má …“.

## Rozsah

**V rozsahu:** pravidlo, varování dokladu, nápověda ve formuláři řádku,
testy, dokumentace, nápověda.

**Mimo rozsah:** hromadná oprava řádků podle skupiny; přepočet ceny; doklady
mimo prodej v tuzemsku; řádky předpisu periodické fakturace (kód se určuje
až na faktuře, U27); řádky převzaté rekapitulace; kontrola potvrzených
dokladů na pozadí.

## Kroky (commit strategie)

### Commit 1 — pravidlo, varování, nápověda pole

- `VatGroupResolver`: dotaz, zda skupina v zemi dává kód **kdykoli** (základní
  z konfigurace země, vlastní ze svých řádků). Pracuje nad pamětí instance,
  žádný dotaz navíc.
- `DocRowDefaults`: jedna metoda pravidla U37 a U38 nad řádkem a kontextem
  hlavičky; výsledek nese skupinu, datum a očekávaný kód (nebo `null`). Čte ji
  formulář řádku i dokument, vlastní podmínky nemají.
- `DocDocument::validate()`: kontrola vedle `validateVatRates()`, kontext
  z `DocHeadVatContext::fromHead()` nad **ukládanými** daty (DPPD už následuje
  DUZP). Končí hned, když doklad není prodej v tuzemsku nebo žádný řádek
  nemá položku. Položky a skupiny řádků se načtou hromadně — počet dotazů
  nezávisí na počtu řádků. Kontační a textové řádky se vynechají.
- `DocRowsForm::vatCodeHint()`: větev U41, text v `docs.core.formTexts`
  (cs, en). Dnešní nápovědy beze změny.

### Commit 2 — dokumentace a nápověda

- `docs/vat-calculation.md`: § 1.2 a tabulka kontrol; `docs/exchange-format.md`:
  výčet kódů nálezů dokladu.
- `help/uctarna/kod-dph-radku.md` → Na co narazíš: co varování znamená a co
  s ním; v `keywords` text hlášky. `python3 scripts/help-index.py`.
- **Stav** zde a `python3 scripts/tasks-index.py`.

## Testy

- `VatGroupResolverTest`: kód skupiny z jiného období, jiná země, kód, který
  skupina nedává, základní i vlastní skupina.
- `DocRowDefaultsTest`: datum přes hranici oběma směry; mezera v platnosti;
  ručně zvolený kód mimo skupinu; položka bez skupiny; přijatý doklad
  a plnění do EU; vlastní datum sazby dokladu i řádku; opravný doklad
  k datu původního plnění; kód bez sazby k datu.
- `DocDocumentValidateTest`: změna DUZP v hlavičce bez řádků v payloadu
  (řádky z databáze) → varování s číslem řádku; V pořádku projde; importní
  mód nic; po opravě kódu nic; počet dotazů u 1 a 20 řádků stejný.
- `DocRowsFormTest`: nápověda U41, ostatní nápovědy beze změny.
- Integrační: faktura s vlastní skupinou, která k 1. 1. mění kód, uložená
  s DUZP po hranici a potom před ní; varování v odpovědi uložení i přechodu
  stavu, částky dokladu se nezmění.

## Hotovo když

- [x] cílené PHPUnit, integrační testy, celá unit sada
- [x] změna DUZP přes hranici vlastní skupiny ukáže varování při uložení
      i při V pořádku a doklad jde potvrdit
- [x] ručně zvolený kód, který skupina nedává, varování nemá
- [x] základní skupina hlásí dál jen `vat_rate_missing`
- [x] prodejka z kasy a faktura z předpisu varování nemají
- [x] dokumentace a nápověda aktualizované, **Stav** a index tasků

## Provedení (2026-12-26)

- Pravidlo je `DocRowDefaults::staleGroupCode()`, kontrola dokladu
  `DocDocument::validateVatGroupCodes()`, nápověda pole
  `DocRowsForm::vatCodeHint()`; `VatGroupResolver` dostal
  `givesCodeEver()` a `name()`.
- Datum ve zprávě je ve tvaru obrazovky (`20.12.2026`, `DisplayDate`),
  ne s mezerami jako v příkladu U42.
- Testy validace dokladu jsou ve vlastní třídě
  `DocDocumentVatGroupCodeTest`, integrační v
  `tests/Integration/Docs/VatGroupCodeDateChangeTest.php`.
- Varování jde validací dokladu i do odpovědi pokynu výměnného formátu
  (`_resolve.issues`, cesta `rows.N.vat.code`). Faktura z předpisu ho
  proto dostane, jen když řádek předpisu nese **výslovný** kód, který
  skupina dává v jiném období (U37) — běh fakturace ani úhrada na kase
  varování za selhání neberou.
- Zbývá: `ds-upgrade` zdrojů dat kvůli textům `vatCode.groupChanged`
  a `vatCode.groupChangedNoCode` (do té doby anglický fallback) a ruční
  proklik formuláře.
