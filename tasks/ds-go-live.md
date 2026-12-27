# Spustit ostrý provoz: `ds-mode live` (#56 D13, etapa 1b)

**Stav:** částečně — kód, testy a dokumentace hotové 2026-12-27 (7 commitů: U20 `dataset-seed` na produkci; U12, U14 `goLiveHandlers` a handlery čtyř modulů; U18 reset s nastavením firmy; U11, U13–U17 služba `Core\DataSource\GoLive`; U10, U19 `shpd-ds ds-mode live` a `ds-conversion off` jako chyba; `docs/` a `help/`), ověřeno příkazem nad jednorázovými zdroji dat třídy `free` (převod s frontou pošty, dokončení přerušeného přechodu, zkušební s ukázkovou sadou a `--empty`); zbývá ověření člověkem na ostrém hostingu (`--dry-run` a přechod s `--keep-data` nad zkušebním zdrojem dat, `--dry-run` nad zdrojem dat v převodu)

> Zadání pro jednu session Claude Code. Design: #56 D13 (komentář
> 2026-12-27). Když se zadání a kód nebo dokumentace rozcházejí, zastav se
> a řekni to.

## Kontext

Zdroj dat v převodu dnes přechází do ostrého provozu ručně:
`ds-conversion off`, `ds-upgrade`, `ds-state cron --on` a kontrola vlastní
pojistky pošty. Zapomenutý krok se neozve: bez cronu neodchází pošta
a nevystavují se faktury.

Horší je druhá past. **Pojistka pošty se uplatní až při odesílání**
(`MailOutboxService::attemptSend()`), ne při zařazení. Zdroj dat v převodu má
vypnutý cron, takže zprávy ve frontě čekají jako `pending`. Kdo dnes režim
převodu vypne a zapne cron, odešle je skutečným příjemcům. Evidence tržeb
má stejnou frontu a stejný problém. #191 D33 přitom říká, že z převodu nic
neodejde ani po jeho skončení.

## Cíl

1. `shpd-ds ds-mode live` převede zkušební i převodní zdroj dat do ostrého
   provozu jedním příkazem.
2. Předem ukáže, co se stane, a nic nezmění bez potvrzení.
3. Nic z doby převodu neodejde ven.
4. Po chybě uprostřed jde příkaz pustit znovu a zdroj dat mezitím nic
   neposílá.

## Mimo rozsah

- Akce v aplikaci (etapa 5). Postup proto patří do služby, ne do příkazu.
- Adresy, pošta a ukončení starého zdroje dat (#191 D40).
- Hlášení do hostingu a `trial_until` (#56 D14, D15).
- Pravidlo pro čísla dokladů z historie (#185, otevřené).
- Reset z aplikace (#56 D12) — použije ale volbu z kapitoly 4.

## Před implementací přečti

- `tasks/ds-operating-mode.md` a `docs/ds-mode.md`
- `docs/ds-state.md` §3, §8; `docs/mail/outbound.md`;
  `modules/economy/salesRegistration/docs/sales-registration.md` kap. 5
- `src/Core/DataSource/DataSourceReset.php`, `ResetPlan.php`
- `src/Core/Module/ModuleDisableCheck*.php` a `docs/modules.md` →
  `disableChecks` — vzor bodu rozšíření
- `src/Core/Mail/MailOutboxService.php`, `MailServiceFactory.php`,
  `MailSafetyConfig.php`
- `modules/economy/salesRegistration/src/Queue/SaleQueue.php`,
  `Safety/MessageRouteResolver.php`, `Sales/ReconcileScanner.php`
- `modules/imports/core/src/Jobs/JobLog.php`,
  `modules/economy/periodicInvoicing/src/Command/` (`--dry-run`)
- `src/Core/Config/DataSourceState.php`, `src/Command/DataSource/DsUpgradeCommand.php`
- `modules/core/exchange/src/Export/SetupExporter.php` (`SETTINGS_PREFIXES`)

## 1. Příkaz (U10)

```
shpd-ds ds-mode live [--keep-data | --empty] [--dry-run] [--yes]
```

| Odkud | Data |
|---|---|
| `conversion` | vždy zůstanou; `--empty` je chyba (na to je Začít od začátku) |
| `trial` bez ukázkových dat | uživatel volí; bez terminálu je povinná jedna z voleb |
| `trial` s ukázkovými daty | jen `--empty`; `--keep-data` je chyba |
| `live` | nic nedělá, nebo dokončí přerušený přechod (U17) |

- **Ukázková data** pozná `DataSourceInfo::heldDataset()`, tedy i nahrání,
  které skončilo chybou. Známá mez: sada přidaná `dataset-seed --no-reset`
  se nepozná.
- Bez `--empty` se příkaz ptá `[y/N]`. S `--empty` chce na produkci opsat
  ID. `--yes` přeskočí obojí, kontroly ne.
- `ds-conversion off` od této chvíle nic nemění a skončí chybou, která
  odkáže na `ds-mode live`.

## 2. Plán a kontroly (U11, U12)

**U11 — Výpis před potvrzením:** režim odkud kam, co bude s daty (u `--empty`
počet tabulek a řádků z `DataSourceReset::plan()`), že se doplní výchozí
data, že se zapnou periodické úlohy, a **výsledná pojistka pošty po
přechodu**. Vlastní sekce `mail.safety` zdroje dat zůstane; když po přechodu
bude dál zadržovat nebo přesměrovávat poštu, je to výrazné varování
s příkazem `ds-mail-safety unset`. `--dry-run` skončí tady.

**U12 — Bod rozšíření `goLiveHandlers`** v `module.jsonc`: `{class, order?}`,
rozhraní `Core\DataSource\GoLiveHandler`. Tvar, pravidla a běh podle
`disableChecks`: třída bez argumentů, výjimka = blokující nález.

- `check()` jen čte a vrací nálezy: blok, varování, informace. Běží při
  plánu a znovu pod zámkem.
- `finishPrevious()` uzavře, co patří starému režimu, dokud ještě platí
  (kapitola 3, krok 3).

Jádro tak modul nejmenuje a stejné nálezy později ukáže aplikace.

| Modul | `check()` | `finishPrevious()` |
|---|---|---|
| `core.mailOutbound` | kolik zpráv čeká a co s nimi bude | z převodu: U14 |
| `economy.salesRegistration` | kolik tržeb čeká | z převodu: U14 |
| `imports.core` | běžící úloha převodu = blok; varování: končí Přestavět z rozhodnutí a Začít od začátku, Převést jde dál | — |
| `economy.periodicInvoicing` | varování, kolik dokladů vystaví první denní běh (stejný výpočet jako `--dry-run`) | — |

Blokuje také: poškozený `state.json`, jiný stav než `active` a údržba, kterou
nezapnul tento příkaz.

## 3. Postup (U13–U17)

Služba `Core\DataSource\GoLive`; příkaz jen vypisuje a ptá se.

1. `DataSourceUpgradeLock`, znovu načíst `main.json` a `state.json`, znovu
   všechny kontroly. Změna proti plánu = konec bez zápisu.
2. **Údržba** (`manual`, `changedBy: ds-mode`) — U13: od teď do zdroje dat
   nikdo nezapisuje, takže do fronty nic nepřibude.
3. `finishPrevious()` všech modulů, pod starým režimem.
4. S `--empty` reset včetně nastavení firmy (kapitola 4).
5. **Zápis `main.json` jedním patchem:** režim pryč, `operatingModeChanged`;
   na produkci třída dat `realCopy` s původem `ds-mode live` (`dataset-seed`
   ji i na produkci nastavil na `free`); s `--empty` po ukázkové sadě
   i účel pryč.
6. `ds-upgrade` ve stejném procesu — už v ostrém režimu, takže po převodu
   doplní výchozí data.
7. **Jedním zápisem `state.json`** cron zapnout a údržbu vypnout.

**U14 — Fronty z převodu se vyřídí pod jeho pojistkou.** Handler pošty zkusí
odeslat **každou** zprávu `pending` bez ohledu na `next_attempt` a limit
dávky; `sending` vrátí do fronty hned, v údržbě ji nikdo neposílá. Výchozí
pojistka převodu ji zahodí, vlastní `redirect` přesměruje. Evidence tržeb
udělá totéž přes `SaleQueue::attempt()`. **Zbude-li jediná zpráva nebo
tržba nevyřízená, je to blok** a přechod skončí před změnou režimu.

**U15 — Ze zkušebního režimu fronty zůstávají** a po přechodu odejdou,
protože zkušební režim poštu nezadržuje (U4 v `ds-operating-mode.md`); plán
řekne kolik. S `--empty` zmizí
s daty.

**U16 — Selhání před krokem 5** vypne údržbu a nechá starý režim. Když už
proběhl reset, příkaz řekne, že zdroj dat je prázdný a co pustit.

**U17 — Selhání od kroku 5 dál** nechá údržbu zapnutou a vypíše příkaz
k opakování. Nové spuštění `ds-mode live` nad ostrým zdrojem dat s údržbou
od `ds-mode` dokončí kroky 6 a 7. Bez ní a s vypnutým cronem jen řekne, jak
cron zapnout: mohl ho vypnout správce schválně.

## 4. Prázdný zdroj dat (U18)

`ds-reset` nechává tabulku nastavení. Po ukázkové sadě by tak v prázdném
zdroji dat zůstal název fiktivní firmy, její osnova, začátek roku i plátcovství
DPH, a průvodce nastavením by se už nezeptal.

`DataSourceReset::plan()` proto dostane volbu **smazat i nastavení firmy**:
klíče `economy.*`, `app.name` a `app.shortName`. Výčet je na jednom místě
v `Core\Settings` a `SetupExporter` ho čte odtud (vzhled a rozložení
aplikace má navíc). Zůstává, co nastavil uživatel pro sebe nebo pro provoz:
uživatelé, přihlašování, API klíče, AI, odesílatelé, pravidla pošty, texty
na tiscích, vzhled a logo. Doplňky zapnuté sadou zůstanou zapnuté.

Samotný `ds-reset` se nemění. Volbu použije `ds-mode live --empty` a později
reset z aplikace (#56 D12).

## 5. Zpětná cesta (U19)

Z ostrého režimu se do zkušebního vrací jen `ds-mode trial` v terminálu.
`ds-mode live` ho nenabízí a v nápovědě to stojí.

## 6. `dataset-seed` na ostrém zdroji dat (U20)

Nález z ověření `ds-operating-mode.md`. Na produkci `dataset-seed` nad ostrým
zdrojem dat skončí až na odmítnutém `ds-reset`. Předtím ale stihne přepsat
nastavení firmy hodnotami ze sady (`applySettingsBeforeReset()`): název,
začátek fiskálního roku, domácí měnu, osnovu i agendu DPH.
`--no-reset` reset nevolá vůbec, takže do ostrého zdroje dat přidá ukázkové
záznamy bez odporu.

- Na produkčním serveru `dataset-seed` ověří režim
  (`productionResetReason()`) **před dotazem a před jakýmkoli zápisem**, a to
  i s `--no-reset`. Ostrý zdroj dat odmítne.
- Režim ověří pod `DataSourceUpgradeLock` a zámek drží do konce nahrání.
  `ds-reset` i `ds-module` uvnitř ho vezmou znovu, je v procesu znovu
  vstupitelný.
- Na vývojovém serveru se nic nemění.

## 7. Testy

- **Unit:** tabulka z kapitoly 1, plán a nálezy, výjimka handleru = blok,
  pravidla `goLiveHandlers` nad stromem modulů, výčet nastavení firmy.
- **Fronta z převodu:** zprávy `pending` s `next_attempt` v budoucnu, přes
  limit dávky a zaseklá `sending` → po přechodu žádná `pending` a transport
  nebyl zavolán ani jednou. Nevyřízená zpráva → režim se nezměnil.
- Tržba čekající v převodu skončí Zahozeno; `sales-registration-reconcile`
  po přechodu nezaloží novou za doklad z doby převodu. Když ano, zastav se
  a řekni to.
- **`dataset-seed` na produkci** nad ostrým zdrojem dat, s `--no-reset` i bez:
  odmítne a nastavení, `main.json` ani data se nezmění; ve zkušebním režimu
  projde.
- **Selhání v každém kroku:** stav `main.json` a `state.json` odpovídá U16
  a U17 a opakování přechod dokončí.
- **Integrační** nad zdroji dat třídy `free`:
  - převod s testovacím konektorem → ostrý: výchozí data doplněná, převedené
    záznamy beze změny, Převést funguje dál, Přestavět z rozhodnutí se
    nenabízí,
  - zkušební s ukázkovou sadou → `--empty`: žádné záznamy, žádné nastavení
    firmy, uživatelé zůstali, kontroly nastavení (domácí měna, osnova) se
    zase ptají.

Zdroje dat, které při ověřování vzniknou, po sobě smaž. Na kopie reálných dat
se zápisem nesahej.

## 8. Dokumentace

- `docs/ds-mode.md` — přechod do ostrého provozu, fronty, opakování
- `docs/cli.md`, `docs/modules.md` (`goLiveHandlers`),
  `docs/mail/outbound.md` (pojistka platí při odeslání, ne při zařazení),
  `docs/import-converter.md` § 8 (konec režimu; věta o budoucí akci Dokončit
  převod), `docs/ds-state.md`, `docs/architecture.md`, `CLAUDE.md`
- `docs/hosting.md` §5.3d — co udělat po převodu
- `docs/datasets.md` §3 a `docs/ds-mode.md` § 1 — `dataset-seed` na produkci
- `help/` — co znamená štítek **Zkušební režim** (z etapy 1a chybí)
- `help/import-dat/` — jen tam, kde se mluví o skončení režimu převodu

## Kroky

0. `dataset-seed` na ostrém zdroji dat (U20).
1. Bod rozšíření `goLiveHandlers` a čtyři handlery.
2. Nastavení firmy v `DataSourceReset`.
3. Služba `GoLive`: plán a postup.
4. `ds-mode live`, konec `ds-conversion off`.
5. Dokumentace.

Každý krok = commit s testy.

## Hotovo když

- [x] zdroj dat v převodu se jedním příkazem dostane do ostrého provozu se
      zapnutým cronem a výchozími daty
- [x] z fronty převodu neodejde skutečnému příjemci ani jedna zpráva
- [x] zkušební zdroj dat s ukázkovými daty začne ostrý provoz jen prázdný
      a ptá se na nastavení firmy
- [x] přerušený přechod nechá zdroj dat zavřený a druhé spuštění ho dokončí
- [x] `--dry-run` nic nezmění
- [x] `dataset-seed` na produkci ostrý zdroj dat nijak nezmění
- [x] celá sada testů prošla, dokumentace a **Stav:** aktualizované

## Co ověří člověk

- [ ] na ostrém hostingu nad zkušebním zdrojem dat: `--dry-run`, pak přechod
      s `--keep-data`
- [ ] `--dry-run` nad jedním zdrojem dat v převodu: nálezy dávají smysl

## Odchylky od zadání a co naživo ověřené není

- **`GoLiveHandler::finishPrevious()` vrací nálezy** — zadání návratovou
  hodnotu neuvádí; bez ní by služba nepoznala, že ve frontě něco zbylo.
- **Selhané zprávy a tržby se z převodu vyřizují také** (ne jen čekající):
  `mail-outbox-retry` a Odeslat znovu by je po přechodu poslaly ven.
- **Evidence tržeb před uzavřením fronty pustí záchrannou síť** — doklad
  z posledních dní převodu bez tržby by ji jinak dostal až po přechodu.
- **Fronty se uzavírají dvakrát po sobě** kvůli požadavkům rozpracovaným
  před údržbou; okno to zmenšuje, úplně nezavírá.
- **Vyřízení fronty pod pojistkou `drop` zprávu nesestavuje** — zpráva,
  kterou sestavit nejde, by jinak přechod blokovala natrvalo. Běžný pokus
  sestavuje dál.
- **Ukázková sada bez volby dat je odmítnutí**, ne tichý reset.
- Naživo neověřeno: opsání ID a třída dat `realCopy` na produkčním
  serveru, skutečné selhání uprostřed přechodu (jen unit testy), tržba ve
  skutečné frontě a Převést po přechodu (testovací konektor na serveru
  není).
