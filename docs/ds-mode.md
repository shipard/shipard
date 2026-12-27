# Režim zdroje dat

Zdroj dat je **zkušební**, **v převodu**, nebo **ostrý**. Režim říká, co se
se zdrojem dat smí: jestli ho jde smazat a začít znovu, jestli z něj jde
pošta ven a co v něm zakládá `ds-upgrade`. Rozhodnutí #56 D11 a D13,
zadání [`tasks/ds-operating-mode.md`](../tasks/ds-operating-mode.md)
(U1–U9: klíč, čtení, příkaz `shpd-ds ds-mode`, kde je režim vidět)
a [`tasks/ds-go-live.md`](../tasks/ds-go-live.md) (U10–U20: přechod do
ostrého provozu, § 5).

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

**Ukázková data na produkci jen mimo ostrý provoz (U20).** `shpd-ds
dataset-seed` na produkčním serveru nahraje sadu jen do zkušebního zdroje
dat a do zdroje dat v převodu — i s `--no-reset`, které reset a jeho
pojistku vůbec nevolá. Režim ověří **před dotazem a před jakýmkoli
zápisem** (nastavení firmy ze sady se jinak zapisuje ještě před resetem),
pod zámkem zdroje dat, který drží do konce nahrání. Ostrý zdroj dat se tak
nezmění ani o nastavení firmy ([datasets.md](datasets.md) § 3).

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
- služba přechodu do ostrého provozu (`ds-mode live`, § 5),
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
- **Do ostrého režimu** vede jen `ds-mode live` — není to přepnutí klíče,
  ale celý postup (§ 5).
- **Z ostrého režimu zpět** vede jen `ds-mode trial` v terminálu (U19).

`ds-mode trial` a `ds-mode conversion` nic dalšího nespouštějí —
`ds-upgrade`, reset ani cron. Zápis běží pod zámkem zdroje dat
(`DataSourceUpgradeLock`): pod zámkem se `main.json` načte znovu a zapíše
se jen tehdy, když se režim mezitím nezměnil.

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

## 5. Přechod do ostrého provozu — `ds-mode live`

```
shpd-ds ds-mode live [--keep-data | --empty] [--dry-run] [--yes]
```

Jedním příkazem převede zkušební i převodní zdroj dat do ostrého provozu:
ukáže, co se stane, nic nezmění bez potvrzení a po chybě uprostřed jde
pustit znovu. Postup dělá služba `Core\DataSource\GoLive` — příkaz jen
vypisuje a ptá se, stejnou službu později zavolá akce v aplikaci.

### Proč to není přepnutí klíče

**Pojistka pošty se uplatní až při odesílání**, ne při zařazení do fronty
([mail/outbound.md](mail/outbound.md) → Kde se uplatní). Zdroj dat
v převodu má vypnutý cron, takže zprávy ve frontě čekají. Kdo by jen
odebral režim a zapnul cron, odeslal by je skutečným příjemcům — a totéž
platí pro frontu evidence tržeb. Z převodu přitom nesmí nic odejít ani po
jeho skončení (#191 D33). Přechod proto fronty **nejdřív uzavře pod starým
režimem** a teprve pak režim změní.

### Co se stane s daty (U10)

| Odkud | Data |
|-------|------|
| převod | vždy zůstanou; `--empty` je chyba (na to je Začít od začátku) |
| zkušební bez ukázkových dat | volí uživatel — v terminálu se příkaz zeptá, bez terminálu je `--keep-data` nebo `--empty` povinné |
| zkušební s ukázkovými daty | jen `--empty`; `--keep-data` i chybějící volba je chyba |
| ostrý | nic se nemění, nebo se dokončí přerušený přechod |

- **Ukázková data** pozná `DataSourceInfo::heldDataset()` — sada zapsaná
  v `main.json`, nebo původ `dataset-seed <sada>`. Pozná tedy i nahrání,
  které skončilo chybou. Známá mez: sada přidaná `dataset-seed --no-reset`
  se nepozná.
- **`--empty`** smaže záznamy i **nastavení firmy** (`economy.*`,
  `app.name`, `app.shortName` — výčet `Core\Settings\CompanySettings`;
  `DataSourceReset::plan(companySettings: true)`), aby v prázdném zdroji
  dat nezůstal název fiktivní firmy, její osnova a plátcovství DPH
  a průvodce nastavením se zeptal znovu. Zůstávají uživatelé, přihlašování,
  API klíče, AI, odesílatelé a pravidla pošty, texty na tiscích, vzhled
  a logo; doplňky zapnuté sadou zůstanou zapnuté. Samotný `ds-reset`
  nastavení firmy nemaže.
- **Potvrzení:** bez `--empty` se příkaz ptá `[y/N]`, s `--empty` chce na
  produkčním serveru opsat ID zdroje dat. `--yes` dotaz přeskočí, kontroly
  ne. Bez terminálu a bez `--yes` příkaz skončí chybou.

### Plán (U11)

Před potvrzením příkaz vypíše plán (`GoLive::plan()` → `GoLivePlan`),
`--dry-run` u něj skončí (s blokujícím nálezem exit 1):

- odkud kam a co bude s daty — u `--empty` počet tabulek a řádků a počet
  klíčů nastavení firmy,
- co udělá `ds-upgrade` — po převodu doplní výchozí data Shipardu, která
  převod nezaložil; se `skipProvisioning` zůstává provisioning vypnutý,
- že se zapnou periodické úlohy,
- **pojistku pošty po přechodu** (`MailSafetyConfig::resolve()`). Vlastní
  sekce `mail.safety` zdroje dat přechod přežije: když po něm dál zadržuje
  nebo přesměrovává poštu, plán na to výrazně upozorní s příkazem
  `shpd-ds ds-mail-safety unset`. Pojistka serveru je jen informace —
  sekce zdroje dat by s ní nic neudělala,
- nálezy modulů a stavu zdroje dat.

**Nálezy** jsou blok, varování, nebo informace. Moduly je dávají bodem
rozšíření `goLiveHandlers` ([modules.md](modules.md) kap. 5), jádro tak
žádný modul nejmenuje:

| Modul | Plán říká | Před změnou režimu udělá |
|-------|-----------|--------------------------|
| `core.mailOutbound` | kolik zpráv čeká a co s nimi bude | z převodu vyřídí celou frontu pod jeho pojistkou |
| `economy.salesRegistration` | kolik tržeb čeká | z převodu pustí záchrannou síť a uzavře celou frontu |
| `imports.core` | běžící úloha převodu = **blok**; varování, že končí Přestavět z rozhodnutí a Začít od začátku (Převést jde dál) | — |
| `economy.periodicInvoicing` | varování, kolik období vystaví první denní běh (stejný výpočet jako `periodic-invoicing-run --dry-run`) | — |

Jádro blokuje poškozený `state.json`, jiný stav než `active` a údržbu,
kterou nezapnul přechod sám.

### Postup (U13–U15)

`GoLive::execute()` pod zámkem zdroje dat (`DataSourceUpgradeLock`):

1. **Plán znovu** — `main.json`, `state.json` i všechny kontroly. Jiný než
   potvrzený (režim, volba dat, ukázková sada, stav zdroje dat), nebo
   s blokem = konec bez zápisu. Počty ve frontách se mezi potvrzením
   a zámkem pohnout smějí.
2. **Údržba** (`manual`, `changedBy: ds-mode`): od té chvíle je zdroj dat
   zavřený, nikdo do něj nezapisuje a do front nic nepřibude.
3. **Moduly uzavřou, co patří starému režimu** (`finishPrevious()`).
   Z převodu dostane každá zpráva i tržba pokus bez ohledu na termín a limit
   dávky, zaseknuté se vrátí do fronty hned a selhané se zkusí znovu.
   Výchozí pojistka převodu zprávy zahodí, vlastní `redirect` přesměruje;
   tržby skončí Zahozeno. **Zbude-li cokoli nevyřízené, je to blok**
   a přechod končí před změnou režimu. Uzavírá se dvakrát po sobě: druhý
   průchod zachytí, co doběhlo z požadavků rozpracovaných před údržbou.
4. S `--empty` **reset** včetně nastavení firmy.
5. **`main.json` jedním zápisem:** režim pryč a nový `operatingModeChanged`;
   na produkčním serveru třída dat `realCopy` s původem `ds-mode live`
   (`dataset-seed` ji i na produkci nastavil na `free`); s `--empty` zmizí
   sada a po ukázkové sadě i účel.
6. **`ds-upgrade`** ve stejném procesu — už v ostrém režimu, takže po
   převodu doplní výchozí data.
7. **`state.json` jedním zápisem:** cron zapnout, údržbu vypnout.

**Ze zkušebního režimu fronty zůstávají** a po přechodu odejdou — zkušební
režim poštu ani tržby nezadržuje (U4). Plán řekne kolik; s `--empty`
zmizí s daty.

**Zpráva, kterou nejde vyřídit.** Pod pojistkou `drop` se při vyřízení
celé fronty zpráva ani nesestavuje, takže se vyřídí vždy. Pod `redirect`
a `allowlist` se posílá doopravdy a selhat může (chybějící příloha,
nedostupný relay) — z bloku pak vede `shpd-ds ds-mail-safety set drop`
a nové spuštění. Tržbu, jejíž registrace není V pořádku, uzavřít nejde,
dokud se registrace neopraví.

### Když se to nepovede (U16, U17)

| Kde přechod skončil | Co platí potom |
|---------------------|----------------|
| zámek drží jiný proces, zdroj dat se od plánu změnil, blok pod zámkem | nic se nezměnilo |
| blok nebo chyba **před** změnou režimu (kroky 2–5) | starý režim, údržba zase vypnutá; po resetu je zdroj dat prázdný a příkaz řekne, co pustit (`ds-upgrade`, pak znovu `ds-mode live --empty`) |
| chyba **od** změny režimu dál (kroky 6–7) | zdroj dat je ostrý, ale zůstává v údržbě — je zavřený a nic neposílá |

**Opakování.** Nové spuštění `ds-mode live` nad ostrým zdrojem dat
s údržbou od `ds-mode` dokončí kroky 6 a 7, bez dotazu. Údržbu přechodu
pozná služba podle důvodu `manual` a `changedBy: ds-mode` v `state.json`;
kdo ho mezitím přepíše jiným příkazem, opakování tím zruší a zdroj dat
otevře sám (`ds-state maintenance --off`, `ds-state cron --on`). Ostrému
zdroji dat bez údržby a s vypnutým cronem příkaz jen řekne, jak cron
zapnout — mohl ho vypnout správce schválně.

### Třídy

| Třída (`Core\DataSource\`) | Role |
|-----------------------------|------|
| `GoLive` | plán (`plan()`) a provedení (`execute()`) |
| `GoLivePlan` | co se stane; `fingerprint()` = co uživatel potvrdil |
| `GoLiveResult` | jak to dopadlo: stav, krok, jestli se změnil režim a zůstala údržba |
| `GoLiveData`, `GoLiveRefusal` | volba dat a její odmítnutí podle tabulky výše |
| `GoLiveEnvironment`, `GoLiveRuntime` | co služba potřebuje od okolí (server, moduly, spojení, zámek, hodiny) a produkční zapojení |
| `GoLiveHandler`, `GoLiveContext`, `GoLiveFinding`, `GoLiveHandlers`, `GoLiveHandlerRules` | bod rozšíření `goLiveHandlers` |

## 6. Příkazy

Podrobně v [cli.md](cli.md).

| Příkaz | Co dělá |
|--------|---------|
| `shpd-ds ds-mode` | režim, od kdy platí, co dělá `ds-upgrade`, jestli projde `ds-reset`, jestli jde resetovat z aplikace, jestli jde pošta ven |
| `shpd-ds ds-mode trial [--yes]` | zkušební režim |
| `shpd-ds ds-mode conversion [--yes]` | režim převodu |
| `shpd-ds ds-mode live [--keep-data \| --empty] [--dry-run] [--yes]` | přechod do ostrého provozu (§ 5) |
| `shpd-server ds-create --trial` | nový zkušební zdroj dat |
| `shpd-server ds-create --conversion` | nový zdroj dat v převodu |
| `shpd-ds ds-conversion` | **zastaralý alias** na jedno vydání: `show` a `on` jako `ds-mode` a `ds-mode conversion` a vypíšou náhradu; **`off` už nic nemění** a končí chybou s odkazem na `ds-mode live` |

**Hosting.** Agent `hosting-sync` zakládá požadavek z portálu jako
zkušební zdroj dat (`ds-create --trial`) a požadavek se sekcí `conversion`
v režimu převodu ([hosting.md](hosting.md) §5.2). Zdroje dat založené dřív
zůstávají ostré.

## 7. Kde je režim vidět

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

## 8. Vztah ke stavu a třídě dat

Tři nezávislé vlastnosti zdroje dat:

| Vlastnost | Kde | Co říká |
|-----------|-----|---------|
| **režim** (tento dokument) | `main.json` → `operatingMode` | zkušební / převod / ostrý — smí se smazat, jde pošta ven |
| **stav** ([ds-state.md](ds-state.md)) | `state.json` | běží / jen ke čtení / zavřený, údržba, cron |
| **třída dat** ([cli.md](cli.md) → `ds-class`) | `main.json` → `dataClass` | `free` / `realCopy` — jak s daty zachází vývojář a Claude na vývojovém serveru |

`ds-mode trial` a `ds-mode conversion` nemění stav ani třídu dat. **Přechod
do ostrého provozu** na obojí sahá: po dobu běhu drží údržbu, nakonec
zapne cron a na produkčním serveru zapíše třídu dat `realCopy` (§ 5).
Zkušební zdroj dat s kopií reálných dat je možný; reset se na třídu dat
zeptá v potvrzovacím dotazu.

### Co zatím chybí

- **Akce v aplikaci** (Dokončit převod, Spustit ostrý provoz) — přijde nad
  stejnou službou `GoLive`.
- **Reset z aplikace** pro zkušební zdroj dat (#56 D12) — použije volbu
  resetu s nastavením firmy.
- Hlášení přechodu do hostingu a `trial_until` (#56 D14, D15); adresy,
  pošta a ukončení starého zdroje dat po převodu (#191 D40).
