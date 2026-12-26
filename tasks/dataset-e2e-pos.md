# Automatický průchod kasy v prohlížeči (#224)

**Stav:** naplánováno — upřesnění U18–U25 schválená 2026-12-26, připraveno k implementaci

> Task pro Claude Code (4 commity). Design: issue #224 (D5). Poslední ze tří
> tasků, navazuje na `demo-dataset-prodejna.md` (hotový).

## Proč

Ruční vyzkoušení kasy trvá dlouho a musí se opakovat po každé změně. Jeden
příkaz má naplnit zdroj dat sadou „Prodejna“, projít prodej v prohlížeči
a ověřit, co z něj vzniklo v účetnictví.

## Před implementací přečti

- `docs/test-corpus.md` § 19 (Proklikání datových sad) a § 21 (Testovací kolo)
- `tests/e2e/`, `src/Command/DataSource/DatasetE2eCommand.php`,
  `modules/core/exchange/src/Dataset/E2e/` a `Round/`
- `modules/economy/pos/README.md` → Prodejní obrazovka, Úhrada, Dnešní prodeje
- `demo/datasets/stories/prodejna/` — položky a kasy sady

## Upřesnění (schválená 2026-12-26)

- ✓ **U18 — Jeden příkaz `dataset-e2e`, průchod podle sady.** Sada s poštou jde
  dnešním průchodem karet, sada s kasami průchodem kasy. Jádro o kase nic
  neví: průchod a jeho ověření nabízí sekce doplňku jako nepovinné rozšíření
  `datasetSections` (soubor scénáře v `tests/e2e/`, třída ověření). Příkaz
  bere i demo sady; sada bez pošty i bez průchodu se odmítne jako dnes.
  Pojistky zůstávají: vývojový server, třída `free`, lokální adresa,
  krátkodobá session.
- ✓ **U19 — Ověřuje se dvakrát:** co ukazuje obrazovka, a co vzniklo na serveru.
  Scénář zapíše seznam prodejů, které provedl (kasa, položky, množství,
  částka, úhrada). Server ho porovná s databází: počet prodejek přesně
  souhlasí, žádná navíc, všechny V pořádku a zaúčtované, deník bez chybového
  řádku a vyrovnaný, kartou placené s osobou terminálu, žádný rozepsaný
  prodej nezůstal.
- ✓ **U20 — Očekávané částky jsou ve scénáři napsané ručně**, nepočítají se
  kódem aplikace.
- ✓ **U21 — Tisk se zachytí, netiskne se.** Scénář počítá volání dialogu tisku
  a čte obsah účtenky. Tisk na tiskárně, zásuvka, čtečka a nativní aplikace
  zůstávají ručním ověřením.
- ✓ **U22 — Čtečka jako rychlé psaní na klávesnici s Enterem**, tedy stejně, jak
  ji vidí prohlížeč.
- ✓ **U23 — Výpadek spojení se simuluje:** úhrada na serveru proběhne, odpověď
  se zahodí a obrazovka ji zopakuje. Musí vzniknout právě jedna prodejka.
- ✓ **U24 — Tři velikosti obrazovky:** celý scénář na počítači, zkrácený prodej
  na tabletu a na telefonu.
- ✓ **U25 — Součást testovacího kola.** `test-round` ve vrstvě sad pustí po
  testovacích sadách i průchod Prodejny, na vlastním zdroji dat s účelem
  `testovací kolo — prodejna`. Zdroje dat založené ručně se nedotkne.

## Scénář

Hlavní kasa, počítač:

1. výběr kasy ze dvou, záhlaví, skupiny a tlačítka; neprodejné tlačítko chybí;
2. prodej tlačítky: dvakrát totéž = množství 2, plus a minus, odebrání řádku,
   dotaz na množství (rohlíky), kilogramy s desetinami (sýr), dotaz na cenu;
3. změna ceny řádku; položka s cenou jen bez DPH; vratný obal;
4. hledání podle názvu; položka bez skupiny ukáže důvod a nepřidá se;
5. čtečka: položka bez tlačítka, táž podruhé, neznámý kód, kód během
   otevřeného dialogu se neuplatní;
6. obnovení stránky uprostřed prodeje: řádky zůstanou;
7. úhrada hotově s přijatou částkou: vráceno, číslo prodejky, účtenka
   (položky, celkem, rekapitulace DPH), tisk Vždy jednou, po obnovení už ne;
8. úhrada kartou s potvrzením; zavřená úhrada nic nezaplatí;
9. výpadek odpovědi (U23);
10. zrušení prodeje;
11. Dnešní prodeje: pořadí, částky, zobrazení účtenky.

Stánek: jen hotově, bez hledání a změny ceny, účtenka 58 mm, tisk jen na
požádání. Tablet a telefon: prodej dvou položek a úhrada, nic není mimo
obrazovku.

## Rozsah

**V rozsahu:** rozšíření `dataset-e2e`, scénář, ověření na serveru, zapojení
do testovacího kola, dokumentace.

**Mimo rozsah:** dva prohlížeče nad jedním prodejem, zařízení a nativní most,
vývojářský dashboard mimo výpis testovacího kola, videa.

## Kroky (commit strategie)

1. **`dataset-e2e` pro sady s vlastním průchodem (U18):** rozšíření sekce,
   seznam sad z `DatasetCatalog`, zpráva po krocích, konfigurace zdroje dat se
   po nahrání sady načte znovu (doplněk). Průchod karet beze změny výsledku.
2. **Scénář kasy (U20–U24).** Prvky se hledají přes `data-testid`, tlačítka
   a položky podle názvu z dat sady, ne podle textů rozhraní. Chybějící
   `data-testid` doplnit.
3. **Ověření na serveru (U19)** v `economy.pos`.
4. **Testovací kolo (U25), dokumentace a stav:** `docs/test-corpus.md` § 19
   a 21, `docs/cli.md`, `docs/modules.md`, `modules/economy/pos/README.md`.

## Testy

- Unit: výběr průchodu, sada bez průchodu, odmítnutí mimo `free`; ověření nad
  umělými daty (chybí prodejka, prodejka navíc, jiná částka, nezaúčtovaná,
  jiná úhrada); plán testovacího kola.
- Průchod musí selhat, když má: dočasně rozbitá cena, vypnutá pojistka proti
  dvojí úhradě a chybějící tlačítko dají srozumitelný nález se záznamem
  kroku. Rozbití se necommituje.
- Tři běhy po sobě bez jediného selhání; celý průchod do pěti minut.
- `dataset-e2e` nad `tests/datasets/cz/vat-payer` se stejným výsledkem.

## Hotovo když

- [ ] cílené PHPUnit, celá unit sada, `npm test`
- [ ] `dataset-e2e demo/datasets/prodejna` projde třikrát po sobě
- [ ] úmyslné rozbití průchod pozná
- [ ] `test-round --only=datasets` zahrne Prodejnu
- [ ] dokumentace, **Stav** a index tasků
