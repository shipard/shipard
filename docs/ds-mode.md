# Režim zdroje dat

Zdroj dat je **zkušební**, **v převodu**, nebo **ostrý**. Režim říká, co se
se zdrojem dat smí: jestli ho jde smazat a začít znovu, jestli z něj jde
pošta ven a co v něm zakládá `ds-upgrade`. Rozhodnutí #56 D11, zadání
[`tasks/ds-operating-mode.md`](../tasks/ds-operating-mode.md) (U1–U9).

Tento dokument popisuje etapu 1a: klíč, čtení, příkaz `shpd-ds ds-mode`
a kde je režim vidět. Přechod do ostrého provozu (`ds-mode live`) je
navazující [`tasks/ds-go-live.md`](../tasks/ds-go-live.md) — viz § 7.

## 1. Tři režimy

| Režim | `operatingMode` v `main.json` | Reset na produkci | Reset z aplikace | Pošta a evidence tržeb | `ds-upgrade` |
|-------|-------------------------------|-------------------|------------------|------------------------|--------------|
| **ostrý** (`live`) | klíč chybí | ne | ne | odcházejí | výchozí data Shipardu |
| **zkušební** (`trial`) | `"trial"` | ano (`ds-reset`, `dataset-seed`) | ne | odcházejí | výchozí data Shipardu |
| **převod** (`conversion`) | `"conversion"` | ano | ano (Přestavět z rozhodnutí, Začít od začátku) | nic neodchází | jen schéma a systémové věci |

- **Ostrý** zdroj dat nemá v `main.json` žádný klíč. Hodnota `"live"` se
  nezapisuje a jako hodnota klíče je neplatná.
- **Zkušební** režim nic neomezuje. Liší se od ostrého jen tím, že data jdou
  smazat i na produkčním serveru, a štítkem ve stavovém řádku. Pošta
  i zprávy evidence tržeb odcházejí (U4) — kdo je chce zadržet, nastaví
  zdroji dat pojistku pošty (`shpd-ds ds-mail-safety`).
- **Převod** je cíl převodu z jiného systému
  ([import-converter.md](import-converter.md) § 8): `ds-upgrade` nezakládá
  referenční data, zdroj dat neposílá nic ven
  ([mail/outbound.md](mail/outbound.md) § Pojistka zdroje dat) a jde
  resetovat i z aplikace.

Na vývojovém serveru jde resetovat každý zdroj dat bez ohledu na režim.

## 2. Klíč v `main.json`

```json
{
  "operatingMode": "trial",
  "operatingModeChanged": "2026-12-27T10:00:00Z"
}
```

- `operatingMode` — `trial` nebo `conversion`; chybí = ostrý.
- `operatingModeChanged` — kdy se režim naposledy zapsal (UTC). Píše ho
  každý zápis režimu, i založení ostrého zdroje dat.

Obojí jsou klíče jádra (`DataSourceConfig::CORE_KEYS`).

### Čtení

Režim čte jen `DataSourceConfig::operatingMode()` (`Core\Config\OperatingMode`).
Ostatní metody se ptají jí:

| Metoda | Vrací |
|--------|-------|
| `operatingMode()` | `OperatingMode::Trial` / `Conversion` / `Live` |
| `isTrial()`, `isConversion()` | zkratky |
| `provisioningMode()` | `conversion` v režimu převodu, jinak podle `skipProvisioning` |
| `productionResetReason()` | `trial mode` / `conversion mode` / `null` — proč smí `ds-reset` na produkci |
| `hasInvalidOperatingMode()` | klíč je v souboru a má neplatnou hodnotu |

Syrový `main.json` bez `DataSourceConfig` (přehled `ds-list`) vykládá
`OperatingMode::fromMainConfig()` — tatáž pravidla, jedno místo.

### Neplatná hodnota (U2)

Klíč s jinou hodnotou než `trial` a `conversion` (překlep, jiný typ,
`"live"`) znamená **ostrý režim**. Data tak nejde smazat omylem. Zdroj dat
se nezavírá; `shpd-server doctor` to hlásí chybou a `shpd-ds ds-mode`
končí exit 1.

Pozor na jeden důsledek: zdroj dat v převodu, kterému někdo klíč ručně
poškodí, se začne chovat jako ostrý — pošta odchází a další `ds-upgrade`
doplní výchozí data. Klíč proto zapisují jen příkazy (§ 3).

### Starý klíč `conversion: true` (U3)

Zdroj dat převodu založený před touto změnou nese `"conversion": true`.
Dokud `operatingMode` chybí, platí jako režim převodu. Krok 0 příkazu
`ds-upgrade` ho přepíše na nový klíč (řádek `[INFO] config/main.json:
"conversion": true rewritten to "operatingMode": "conversion"`); druhý běh
už nic nemění. `operatingModeChanged` pak nese čas přepsání, ne skutečný
začátek převodu.

Má-li soubor oba klíče, rozhoduje `operatingMode` — i když je neplatný.

### Zánik `enableReset` (U7)

Ručně psaný příznak `"enableReset": true` dřív pouštěl `ds-reset` na
produkci. **Už se nečte** a na zkušební režim se nepřevádí: na testovacím
serveru ho nesou i zdroje dat s kopiemi reálných dat. Kdo chce zdroj dat
resetovat, přepne ho `shpd-ds ds-mode trial`. Příznak v souboru hlásí
`doctor`, `ds-mode` a odmítnutý `ds-reset`; každý zápis režimu ho odebere.

## 3. Zápis a přechody

Režim zapisuje jen `MainConfigPatcher::withOperatingMode()` — vždy odebere
starý klíč `conversion` i `enableReset` a zapíše `operatingModeChanged`.
Volají ho:

- `shpd-server ds-create` — `--trial`, `--conversion`, bez volby ostrý
  zdroj dat (i ve vývoji); obě volby najednou jsou chyba,
- `shpd-ds ds-mode trial | conversion`,
- `shpd-ds ds-conversion off` (zastaralý alias, § 5),
- krok 0 `ds-upgrade` (přepis starého klíče).

Přechody říká `OperatingMode::transitionTo()`:

| Z režimu | Do `trial` | Do `conversion` |
|----------|------------|-----------------|
| ostrý | s potvrzením na produkci | s potvrzením na produkci |
| zkušební | beze změny | ano, bez dotazu |
| převod | **ne** | beze změny |

- **Z ostrého režimu** se příkaz na produkčním serveru zeptá — od té chvíle
  jdou data smazat. Bez terminálu projde jen s `--yes`.
- **Z převodu do zkušebního režimu cesta nevede**: cíl převodu nemá výchozí
  data Shipardu. Z převodu se jde jen do ostrého provozu.
- **Do ostrého režimu** `ds-mode` zatím nevede (§ 7).

`ds-mode` nic dalšího nespouští — `ds-upgrade`, reset ani cron. Zápis běží
pod zámkem zdroje dat (`DataSourceUpgradeLock`): pod zámkem se `main.json`
načte znovu a zapíše se jen tehdy, když se režim mezitím nezměnil.

## 4. Reset a režim

Na produkčním serveru projde `shpd-ds ds-reset` jen ve zkušebním režimu
a v převodu. Dvě pojistky proti souběhu (U8):

- `ds-reset` drží zámek zdroje dat **od kontroly režimu po konec
  `ds-upgrade`** a `main.json` čte až pod ním. Cron zdroj dat po tu dobu
  přeskakuje a změna modulů čeká. Zámek drží i během dotazu `[y/N]`;
  `--dry-run` ho nebere.
- Úlohy **Přestavět z rozhodnutí** a **Začít od začátku** (`import-rebuild`,
  `import-start-over`) po získání zámku načtou `main.json` znovu a mimo
  režim převodu skončí bez mazání — ani rozhodnutí převodu se nezahodí.

Zdroj dat, který během čekání na zámek přešel do ostrého provozu, se tak
nesmaže.

**Reset zapomene ukázkovou sadu (U9).** Po smazání tabulek odebere
`ds-reset` z `main.json` pole `dataset`, a když `origin` začíná
`dataset-seed `, zapíše `ds-reset` (`MainConfigPatcher::withDatasetForgotten()`).
Zdroj dat po resetu netvrdí, že sadu drží. `dataset-seed` si obojí po svém
resetu zapíše znovu. Úlohy převodu sadu neřeší.

## 5. Příkazy

Podrobně v [cli.md](cli.md).

| Příkaz | Co dělá |
|--------|---------|
| `shpd-ds ds-mode` | režim, od kdy platí, co dělá `ds-upgrade`, jestli projde `ds-reset`, jestli jde resetovat z aplikace, jestli jde pošta ven |
| `shpd-ds ds-mode trial [--yes]` | zkušební režim |
| `shpd-ds ds-mode conversion [--yes]` | režim převodu |
| `shpd-server ds-create --trial` | nový zkušební zdroj dat |
| `shpd-server ds-create --conversion` | nový zdroj dat v převodu |
| `shpd-ds ds-conversion` | **zastaralý alias** na jedno vydání: `show` a `on` jako `ds-mode` a `ds-mode conversion`, `off` ukončí režim převodu; každé použití vypíše náhradu |

**Hosting.** Agent `hosting-sync` zakládá požadavek z portálu jako
zkušební zdroj dat (`ds-create --trial`) a požadavek se sekcí `conversion`
v režimu převodu ([hosting.md](hosting.md) §5.2). Zdroje dat založené dřív
zůstávají ostré.

## 6. Kde je režim vidět

- **`shpd-server ds-list`** — sloupec `Mode` (`live` / `trial` /
  `conversion`, `live!` = neplatná hodnota); v `--json` klíče
  `operatingMode` a `operatingModeInvalid`. Klíč `conversion` zůstává,
  odvozený z režimu.
- **`shpd-server doctor`** — neplatný režim je chyba; `enableReset`
  varování s příkazem `ds-mode trial`; zkušební režim na produkci jen
  informativní řádek; režim převodu na produkci varování jako dosud.
- **Stavový řádek aplikace** — položka `core.trial` „Zkušební režim“ pro
  každého přihlášeného, tón info, s větou, že data jdou smazat
  (`DataSourceStatusProvider`, texty `core.system.statusTexts`). Režim
  převodu ukazuje položka Převod dat doplňku importu a pojistka pošty.

## 7. Vztah ke stavu a třídě dat

Tři nezávislé vlastnosti zdroje dat:

| Vlastnost | Kde | Co říká |
|-----------|-----|---------|
| **režim** (tento dokument) | `main.json` → `operatingMode` | zkušební / převod / ostrý — smí se smazat, jde pošta ven |
| **stav** ([ds-state.md](ds-state.md)) | `state.json` | běží / jen ke čtení / zavřený, údržba, cron |
| **třída dat** ([cli.md](cli.md) → `ds-class`) | `main.json` → `dataClass` | `free` / `realCopy` — jak s daty zachází vývojář a Claude na vývojovém serveru |

Režim nemění stav ani třídu dat a naopak. Zkušební zdroj dat s kopií
reálných dat je možný; reset se na třídu dat zeptá v potvrzovacím dotazu.

### Co zatím chybí

`ds-mode live` — přechod do ostrého provozu s kontrolami a `ds-upgrade` —
přijde s [`tasks/ds-go-live.md`](../tasks/ds-go-live.md). Do té doby:

- zdroj dat v **převodu** jde do ostrého režimu přes `shpd-ds ds-conversion
  off` a `ds-upgrade`,
- **zkušební** zdroj dat příkazem do ostrého režimu převést nejde.
