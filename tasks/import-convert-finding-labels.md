# Task: Převod — nálezy zápisu jmenují položku, ne jen klíč v cíli

**Stav:** hotovo — 2026-12-07 (nález z testování převodu 2026-12-06, #185, oblast Bankovní účty)

**Issue:** #185 (D68, D72; drobnost z ověření)

## Co se stalo

Převést oblasti Bankovní účty skončil na detailu oblasti hláškou:

> Poslední Převést nic nezapsal — celá oblast se vrátila. Záznam 18 nejde
> založit: account_number: Musí být vyplněn alespoň jeden z údajů: Číslo
> účtu nebo IBAN. Záznam 19 nejde založit: …

„18“ je **kód účtu v cíli** (přirozený klíč, `AreaDiffItem::displayKey()`),
zatímco položka mapy má klíč zdroje 17 a popisek „⏱ <banka>“. Kód se
v cíli přiděluje jinak než klíč zdroje, takže člověk položku v mapě
nedohledá. `account_number` je id sloupce, ne jeho název.

Nález (`AreaConvertFinding`) přitom popisek i klíč zdroje nese — konzole
(`ConvertTelling::findings()`) předřadí klíč zdroje, detail oblasti
(`AreasViewer::lastConvertNotices()`) jen spojí `message`.

## Co je potřeba udělat

1. **Texty nálezů zápisu** v `AreaConverter::failed()` a u nálezu
   „stále se liší“ (`convert.unsettled`) pojmenují položku **popiskem
   a klíčem zdroje**, klíč v cíli přidají jen tam, kde se od klíče zdroje
   liší:
   - `create.invalid` — „Položka „{label}“ (zdroj {sourceKey}, klíč v cíli
     {key}) nejde založit: {problems}“,
   - stejně `convert.invalidUpdate`, `convert.invalidArchive`,
     `convert.invalidRestore`, `convert.unsettled`,
   - závislé řádky (`convert.invalidChildCreate`,
     `convert.invalidChildUpdate`) jmenují nadřazenou položku a klíč
     závislého řádku: „Závislý záznam {childKey} položky „{label}“ (zdroj
     {sourceKey}) …“.

   Jazykové varianty v `config/texts.jsonc` (`name`, `name:cs`, `name:en`).
2. **Problémy názvem sloupce:** `AreaConverter::save()` / `saveRow()`
   skládají problém jako `<sloupec>: <hláška>` — místo id sloupce název
   z definice tabulky (`ConvertTelling::columnName()`, jazyk zdroje dat);
   chyba bez sloupce (`_form`) jen hláškou.
3. **Konzole** (`ConvertTelling::findings()`) klíč zdroje před zprávu
   nepředřazuje — zpráva ho nese sama; výpis se nesmí zdvojit.
4. Uložené nálezy z dřívějších běhů (`convert_findings` oblasti) se
   nepřepisují — nový text dostanou dalším Převést.

## Testy

- unit: texty nálezů (založení, aktualizace, archivace, obnova, závislý
  řádek, stále se liší) s popiskem, klíčem zdroje a klíčem v cíli jen při
  rozdílu; problém s názvem sloupce i bez sloupce; výpis konzole bez
  zdvojení,
- integrační: Převést oblasti s hodnotou, kterou dokument odmítne (vzor
  testů `AreaConverterTest`) — nález v detailu oblasti jmenuje popisek
  a klíč zdroje.

## Hotovo když

- [x] nálezy zápisu jmenují položku popiskem a klíčem zdroje, klíč v cíli
  jen při rozdílu
- [x] problémy nesou název sloupce místo id
- [x] konzole i detail oblasti ukazují totéž bez zdvojení
- [x] cílené testy procházejí, `docs/import-converter.md` (§ 6a Převést —
  nálezy) a stav tasku aktualizované

## Jak je to udělané (odchylky od zadání)

- Jméno položky skládá `ConvertTelling::itemName()` ze dvou textů
  (`convert.itemName`, `convert.itemNameKey`) a zprávy nesou `{item}` —
  katalog nemá podmínky, dvě varianty každé zprávy by byly čtrnáct textů.
- Klíč zdroje se nepředřazuje jen u nálezů `failed` a `unsettled`
  (`AreaConvertFinding::namesItem()`, výpis `ConvertTelling::findingLine()`
  — zpráva akce i `import-convert`). Nálezy plánu (konflikt, blokace,
  zmizelý závislý řádek, nevyřešený odkaz) si ho nechávají: jejich texty
  stojí i v tabulce plánu vedle položky a samy ji nejmenují.
- Řádek, který se po zápisu stále liší, může být i závislý — má vlastní
  text `convert.childUnsettled`; sloupce v `{columns}` jdou také názvem.
- `AreaDiffItem::displayKey()` zanikla (nikdo ji nečte).
- Texty jdou z kompilované konfigurace: zdroj dat je dostane až po
  `ds-upgrade`.
