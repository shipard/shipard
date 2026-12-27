# Režim zdroje dat: zkušební, převod, ostrý (#56 D11, etapa 1a)

**Stav:** hotovo — 2026-12-27, #56 D11 (U1–U9); ověřeno na dev serveru nad jednorázovým zdrojem dat `o2sx-w…` (`ds-create --trial`, přechody `ds-mode`, krok 0 `ds-upgrade`, `dataset-seed` → `ds-reset`, `doctor`, štítek stavového řádku); zbývá ověření člověkem na testovacím serveru a na hostingu (níže)

> Zadání pro jednu session Claude Code. Design: #56 D11–D16 (komentář
> 2026-12-27), pořadí etap #191 (komentář 2026-12-27). Když se zadání a kód
> nebo dokumentace rozcházejí, zastav se a řekni to.

## Kontext

Zdroj dat dnes neví, jestli je zkušební, nebo ostrý. Co se s ním smí dělat,
říkají dva nezávislé příznaky v `config/main.json`:

- `conversion: true` — režim převodu (#185 D65),
- `enableReset: true` — ručně zapsaná výjimka, která na produkci pustí
  `ds-reset`.

Reset z aplikace, ukázková data, mazání a přechod do ostrého provozu
(#56 D12, D13, D16) potřebují jednu odpověď. Tenhle task ji zavádí. Žádné
nové tlačítko nepřidává.

Navazuje `tasks/ds-go-live.md` (etapa 1b): příkaz `ds-mode live`.

## Cíl

1. Zdroj dat má právě jeden režim: `trial`, `conversion`, nebo `live`.
   Jádro se ptá na jednom místě.
2. Režim ukazuje a mění `shpd-ds ds-mode`; nový zdroj dat z hostingu vzniká
   jako zkušební.
3. `enableReset` zaniká.
4. Reset se nikdy nespustí nad zdrojem dat, který mezitím přešel do jiného
   režimu.

## Mimo rozsah

- Přechod do ostrého provozu (`ds-mode live`) — `tasks/ds-go-live.md`. Do té
  doby `ds-conversion off` funguje jako dnes.
- Reset a ukázková data z aplikace (#56 D12), zkušební lhůta (D14), stav
  z hostingu (D15), mazání (D16).
- `skipProvisioning` (import 1:1) zůstává samostatný příznak, beze změny.
- Třída dat `free` / `realCopy` (#126) se nemění a s režimem nesouvisí.

## Před implementací přečti

- `docs/ds-state.md` §1, §3; `docs/cli.md` → `ds-create`, `ds-reset`,
  `ds-conversion`, `ds-class`, `ds-list`
- `docs/import-converter.md` § 8, `docs/mail/outbound.md` → Pojistka zdroje
  dat, `docs/hosting.md` §5.2
- `src/Core/Config/DataSourceConfig.php` (`CORE_KEYS`, `isConversion()`,
  `provisioningMode()`, `allowsReset()`, `productionResetReason()`),
  `DataClass.php` (vzor enumu nad `main.json`)
- `src/Core/Server/MainConfigPatcher.php`, `MainConfigFile.php`,
  `DataSourceInventory.php`, `DataSourceInfo.php`, `DataSourceUpgradeLock.php`
- `src/Command/DataSource/DsConversionCommand.php`, `DsClassCommand.php`,
  `DsResetCommand.php`, `DatasetSeedCommand.php`
- `src/Command/Server/DsCreateCommand.php`, `DoctorCommand.php`
  (`checkDataSourceConnections()`)
- `src/Core/Server/HostingSyncRunner.php` (`ds-create`, krok a2)
- `modules/imports/core/src/Command/ConversionResetCommand.php`,
  `Actions/ConversionResetActionBase.php`
- `modules/core/system/src/Status/DataSourceStatusProvider.php`

## 1. Model (U1–U3)

**U1 — Jeden klíč `operatingMode`** v `config/main.json`, hodnoty `trial`
a `conversion`. Ostrý režim klíč nemá: chybějící klíč = `live`. Enum
`Core\Config\OperatingMode`, jediné čtení
`DataSourceConfig::operatingMode()`. `isConversion()` zůstává a ptá se
enumu, přibude `isTrial()`.

**U2 — Neplatná hodnota = ostrý režim** a chyba v `doctor` a `ds-mode show`.
Překlep nesmí povolit mazání dat.

**U3 — Starší zápis `conversion: true`** platí jako `conversion`, dokud
`operatingMode` chybí. Je-li obojí, platí `operatingMode`. Krok 0
`ds-upgrade` starý klíč přepíše na nový. Zápis jde jen přes nový
`MainConfigPatcher::withOperatingMode()`: vždy odebere `conversion`
i `enableReset` a zapíše `operatingModeChanged` (UTC). `withConversion()`
zaniká.

Čas změny se hodí i po přechodu do ostrého režimu: říká, odkdy zdroj dat
ostře běží. Proto `operatingModeChanged` zůstává i bez `operatingMode`.

| | `trial` | `conversion` | `live` |
|---|---|---|---|
| `ds-reset` na produkci | ano | ano | ne |
| `dataset-seed` na produkci | ano | ano, jako dnes | ne |
| výchozí data při `ds-upgrade` | ano | ne (#185 D65) | ano |
| pošta a evidence tržeb ven | beze změny (U4) | nic (#191 D33, D34) | ano |
| Přestavět z rozhodnutí, Začít od začátku | ne | ano | ne |

**U4 — Zkušební režim odchozí poštu ani evidenci tržeb nemění.** Kdo si
Shipard zkouší, chce poslat fakturu sám sobě. Ukázková data mají adresy jen
v doméně `.example`. Do ostré evidence tržeb se zkušební zdroj dat dostane
jen s vlastním certifikátem uživatele.

## 2. `shpd-ds ds-mode` (U5)

```
shpd-ds ds-mode                       show (výchozí)
shpd-ds ds-mode trial [--yes]
shpd-ds ds-mode conversion [--yes]
```

`show` vypíše režim, od kdy platí, jestli jde zdroj dat resetovat a jestli
z něj jde pošta ven. Převezme výpis `ds-conversion show`.

| Z \ Do | `trial` | `conversion` |
|---|---|---|
| `live` | ano, s potvrzením | ano, s potvrzením |
| `trial` | beze změny | ano |
| `conversion` | ne — zdroj dat nemá výchozí data, cesta vede jen do ostrého | beze změny |

- Na produkčním serveru se přechod z `live` ptá v terminálu a řekne, že od té
  chvíle jdou data smazat. Bez terminálu projde jen s `--yes` (vzor
  `ds-conversion on`).
- Přechod běží pod `DataSourceUpgradeLock` a nic dalšího nespouští.
- `ds-conversion` zůstává **jedno vydání** jako zastaralý alias: `show`
  a `on` volají totéž co `ds-mode`, `off` se chová jako dnes. Každé použití
  vypíše, čím ho nahradit.

## 3. Založení (U6)

- `ds-create --trial` vedle `--conversion`; obojí najednou je chyba. Bez volby
  vzniká ostrý zdroj dat, i ve vývoji.
- **Agent hostingu** zakládá požadavek bez sekce `conversion` s `--trial`.
  Existující adresář se přeskočí jako dnes a režim se mu nemění. Krok a2
  přejde na `ds-mode conversion --yes`.
- Zdroje dat, které už existují, zůstávají ostré. Kdo chce některý vrátit do
  zkušebního režimu, použije `ds-mode trial`.

## 4. Konec `enableReset` (U7)

`productionResetReason()` vrací důvod z režimu. `enableReset` se dál nečte
a **nepřevádí se** na zkušební režim: na testovacím serveru ho nesou i zdroje
dat s kopiemi reálných dat a zkušební režim dá později reset do rukou správci
zdroje dat. `doctor` klíč ohlásí jako varování i s příkazem `ds-mode trial`.

## 5. Reset a režim (U8, U9)

**U8 — Režim se ověřuje znovu pod zámkem.** `ConversionResetCommand` dnes
režim zkontroluje před čekáním na zámek a pak rovnou maže. Kdyby zdroj dat
mezitím přešel do ostrého provozu, smazal by ostrá data. Proto:

- `ConversionResetCommand` po získání zámku načte `main.json` znovu a mimo
  režim převodu skončí bez mazání,
- `ds-reset` drží `DataSourceUpgradeLock` od kontroly po konec `ds-upgrade`
  (dnes ho nedrží vůbec) a režim kontroluje až pod ním.

**U9 — `ds-reset` zapomene ukázkovou sadu.** Po resetu odebere z `main.json`
pole `dataset`, a pokud `origin` začíná `dataset-seed `, zapíše
`ds-reset`. Dnes zdroj dat po resetu dál tvrdí, že sadu drží. `dataset-seed`
si obojí po resetu zapíše sám jako dosud. Úlohy převodu to nepotřebují.

## 6. Viditelnost

- `ds-list` a `--json`: nový klíč `operatingMode`; klíč `conversion` v JSON
  zůstává, odvozený z režimu.
- `doctor`: neplatný režim a starý `enableReset` (výše). Zkušební režim na
  produkci je v pořádku, vypíše se jen informativně. Věta o režimu převodu
  zůstává.
- **Stavový řádek:** položka `core.trial` „Zkušební režim“ pro všechny
  přihlášené, tón info, s vysvětlením, že data jdou smazat. Vývojové zdroje
  dat režim nemají, takže se ve videích ani v průchodech neobjeví.

## 7. Testy

- **Unit:** čtení režimu (chybí, platný, neplatný, starý klíč, oba klíče),
  patcher včetně odebrání starých klíčů, tabulka přechodů, `ds-create`
  s oběma volbami, argumenty agenta s převodem a bez něj, `ds-list --json`.
- `ds-reset` na produkci: projde v `trial` a `conversion`, odmítne `live`,
  neplatnou hodnotu i samotné `enableReset`.
- Změna režimu během čekání na zámek: `ds-reset` i `ConversionResetCommand`
  skončí bez mazání.
- `ds-reset` po `dataset-seed`: `heldDataset()` vrátí `null`; po novém
  `dataset-seed` sadu.
- `ds-upgrade` přepíše `conversion: true` na nový klíč a podruhé nic nemění.

Integrační testy jen na zdrojích dat třídy `free`.

## 8. Dokumentace

- nový `docs/ds-mode.md`: tabulka režimů, přechody, vztah ke stavu
  a třídě dat; řádek v `docs/README.md` a `CLAUDE.md`
- `docs/cli.md`: `ds-mode`, `ds-create`, `ds-reset`, `ds-conversion`,
  `ds-list`
- `docs/hosting.md` §5.2, `docs/import-converter.md` § 8,
  `docs/mail/outbound.md`, `docs/datasets.md` §3, `docs/architecture.md`,
  `modules/economy/salesRegistration/docs/sales-registration.md` kap. 5,
  `docs/operations/production.md` (rámeček `enableReset`)
- zmínky o `enableReset` a `ds-conversion on` jinde najdi grepem; hotové
  tasky se nepřepisují

## Kroky

1. `OperatingMode`, čtení, patcher, krok 0 `ds-upgrade`.
2. `ds-mode`, alias `ds-conversion`, `ds-create --trial`, agent hostingu.
3. `ds-reset` a `ConversionResetCommand` pod zámkem, konec `enableReset`,
   zapomenutí sady.
4. `ds-list`, `doctor`, stavový řádek.
5. Dokumentace.

Každý krok = commit s testy.

## Hotovo když

- [x] kód se na režim ptá jen přes `operatingMode()`; `enableReset` nečte nic
      kromě `doctor` — a kromě hlášky `ds-mode` a odmítnutého `ds-reset`
      (viz Výsledek)
- [x] zdroj dat převodu založený před touto změnou funguje dál a po
      `ds-upgrade` nese nový klíč
- [x] na produkci projde `ds-reset` jen v režimu `trial` a `conversion`
      (unit testy — dev server je v režimu `development`)
- [x] zdroj dat, který během čekání na zámek změnil režim, se nesmaže
- [x] požadavek z portálu založí zkušební zdroj dat, požadavek s převodem
      převodní (argumenty agenta v unit testu; naživo ověří člověk)
- [x] celá sada testů prošla, dokumentace a **Stav:** aktualizované

## Výsledek (2026-12-27)

Pět kroků = pět commitů. Odchylky a upřesnění proti zadání:

- **`enableReset` čte i `ds-mode` a odmítnutý `ds-reset`** — jen aby
  řekly, že se příznak už nečte a nahrazuje ho `ds-mode trial`
  (`DataSourceConfig::hasLegacyEnableResetFlag()`). Nic podle něj
  nerozhoduje. `enableReset: false` se nehlásí.
- **`ds-list --json` má vedle `operatingMode` i `operatingModeInvalid`**
  (vzor `dataClassInvalid`) — neplatná hodnota by jinak v JSON vypadala
  jako běžný ostrý zdroj dat.
- **`ds-reset` zapomíná sadu hned po smazání tabulek, před `ds-upgrade`.**
  Selhaný zápis `main.json` obnovu schématu nezastaví; příkaz skončí
  chybou až po ní.
- **`ds-reset` drží zámek i během dotazu `[y/N]`** (zadání: „od
  kontroly“). `--dry-run` zámek nebere.
- **Krok 0 `ds-upgrade` zapíše `operatingModeChanged` časem přepsání**, ne
  skutečným začátkem převodu (`docs/ds-mode.md` § 2).
- **Štítek „Zkušební režim“ nemá režim převodu** — ten ukazuje položka
  Převod dat doplňku importu a pojistka pošty.
- Integrační testy úloh převodu (`RebuildJobTest`, `StartOverJobTest`,
  `RecordsJobTest`) volaly `withConversion()` — přešly na
  `withOperatingMode()` a dostaly test změny režimu při čekání na zámek.

**Mezera do etapy 1b:** `ds-mode live` zatím není. Zdroj dat v převodu jde
do ostrého režimu přes `ds-conversion off`; **zkušební zdroj dat příkazem
do ostrého režimu převést nejde**. Hosting přitom od nasazení zakládá
každý nový zdroj dat jako zkušební — etapy 1a a 1b proto nasadit spolu.

## Co ověří člověk

- [ ] na testovacím serveru: které zdroje dat s `enableReset` mají dostat
      `ds-mode trial` — do té doby na nich `ds-reset` neprojde
- [ ] na ostrém hostingu: nový zdroj dat z portálu ukazuje štítek
      Zkušební režim
