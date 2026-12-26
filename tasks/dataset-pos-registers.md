# Datová sada: doplňky, platební terminály a kasy (#224)

**Stav:** hotovo — 2026-12-26 (U1–U9); z vývojářského dashboardu ověřeno sadou „Prodejna“ (`demo-dataset-prodejna.md`)

> Task pro Claude Code (5 commitů). Design: issue #224 (D4). První ze tří
> tasků; druhý je sada „Prodejna“, třetí automatický průchod v prohlížeči.

## Proč

Kasu nejde naplnit datovou sadou: sada neumí požádat o zapnutý doplněk,
nenese platební terminály ani kasy se skupinami a tlačítky. Po každém resetu
zdroje dat se proto nastavuje ručně.

## Před implementací přečti

- `docs/datasets.md` § 1–4
- `docs/modules.md` § 9 (Jádro o doplňku neví) a kap. 5 (`importRecordFormats`
  jako vzor bodu rozšíření, `provisioners`)
- `docs/cli.md` → `ds-module`, `dataset-seed`, `dataset-dump`
- `modules/economy/pos/README.md`

**Kód, kterého se to týká**

- `DatasetSeedCommand`, `DatasetDumpCommand`, `DsModuleCommand`
- `core.exchange`: `Dataset\` (`DatasetManifest`, `DatasetPreflight`,
  `DatasetWriter`, `SectionSeeder`, `RecordExporter`, `SetupReferences`,
  `Seed\SetupSeeder`), `Export\SetupExporter`
- `economy.workOrders`: `Dataset\` — vzor sekce s obálkou
- `economy.pos`: `RegisterDocument`, `GroupDocument`, `ButtonDocument`,
  formulář a viewer kas
- `docs.core`: `DocKindCodeGenerator`; `Core\Database\RecordCode`,
  `RecordCodeBackfill` — vzor kódu

## Upřesnění (schválená 2026-12-26)

- ✓ **U1 — Kasa má Kód.** Nový sloupec `code` (nejvýš 40 znaků), jedinečný
  i proti koši, `exchangeKey` tabulky kas. Ve formuláři nepovinný: prázdný se
  složí z názvu (`Hlavní kasa` → `hlavni-kasa`, obsazený dostane `-2`).
  Přejmenování kasy kód nemění. Existujícím kasám ho doplní `ds-upgrade`
  provisionerem doplňku (rozhodnuto 2026-12-26).
- ✓ **U2 — Doplňky zapne nahrání sady.** Manifest nese `addons` (seznam id).
  Zdroji dat s třídou `free` je `dataset-seed` zapne po potvrzení a před
  resetem, u ostatních skončí v kontrole před nahráním a vypíše, co zapnout;
  nic se nezmění (rozhodnuto 2026-12-26). Platí pravidla `ds-module` pro
  konzoli: doplněk, který zapnout nejde (politika serveru, chybějící
  předpoklad, neznámé id), je chyba kontroly. Nahrání sady doplněk nikdy
  nevypíná.
- ✓ **U3 — Sekci doplňku přidává doplněk sám.** Jádro o kase vědět nesmí, proto
  vznikne obecný bod rozšíření `datasetSections` v `module.jsonc`
  (`{id, class}`): třída dává schéma, exportér a seeder. Sekce doplňků se
  nahrávají **za všemi sekcemi jádra**, v pořadí modulů. Kontrola před
  nahráním je čte z definic modulů, ne ze zkompilované konfigurace — doplněk
  tou dobou ještě zapnutý být nemusí. Sekce v sadě, jejíž doplněk manifest
  neuvádí a zdroj dat ho zapnutý nemá, je chyba kontroly.
- ✓ **U4 — Export uvede jen doplňky, jejichž data nese.** `dataset-dump` zapíše
  do `addons` doplněk, jehož sekce má aspoň jeden záznam. Zapnutý doplněk bez
  dat v sadě se neuvádí.
- ✓ **U5 — Platební terminály a brány** jdou do `setup/payment_terminals.jsonc`
  (klíč `code`, nový `exchangeKey` tabulky). Terminál odkazuje na osobu, která
  v sekci `setup/` ještě neexistuje, proto položka `SetupExporter::TABLES`
  dostane příznak a soubor se nahraje **druhým průchodem za osobami
  a položkami**. Osoba se odkazuje číslem osoby, pokladna kódem. Osoba bez
  čísla: terminál se přenese bez ní jako Koncept a export varuje.
- ✓ **U6 — Kasa je jeden soubor** `posRegisters/NNNN-<kód>.jsonc`, obálka
  `shpd.dataset.posRegister.v1` se skupinami a tlačítky uvnitř. Pokladna
  kódem, položka kódem; pořadí skupin a tlačítek je pořadí v poli. Stav
  `draft` / `confirmed` / `archived`, V opravě se přenáší jako V pořádku.
- ✓ **U7 — Zápis jen přes dokumenty** v pořadí kasa v Konceptu → skupiny →
  tlačítka → cílový stav, jedna transakce na kasu. Zámek skupin a tlačítek
  u potvrzené kasy se neobchází. Kasa s kódem, který už na zdroji dat je,
  se přeskočí. Neznámá pokladna nebo položka je chyba souboru.
- ✓ **U8 — Neprodejná položka tlačítku nebrání.** Uložení tlačítka dnes odmítne
  položku bez ceny nebo daňové skupiny k dnešku. Na skutečné kase ale taková
  tlačítka jsou (položka přestala být prodejná později) a sada se nahrává
  i po letech, kdy skupina už kód mít nemusí. Nahrání sady proto tlačítko
  založí a vypíše varování s důvodem. Ve formuláři kasy se nemění nic.
- ✓ **U9 — Nepřenáší se** prodeje kasy (`economy_pos_sales`), kasa přiřazená
  zařízení ani nastavení zařízení.

### Obálka kasy

```jsonc
{
  "format": "shpd.dataset.posRegister.v1",
  "register": {
    "code": "hlavni-kasa",
    "name": "Hlavní kasa",
    "cashDesk": "POK",                 // kód pokladny
    "state": "confirmed",
    "payCash": true, "payCard": true, "showPaymentButtons": true,
    "allowItemSearch": true, "allowPriceChange": false,
    "receiptPrint": "always", "receiptWidth": 80, "openDrawer": true
  },
  "groups": [
    {
      "name": "Nápoje",
      "buttons": [
        { "item": "KAVA", "color": "blue" },
        { "item": "ROHLIK", "label": "Rohlík", "ask": "quantity" }
      ]
    }
  ]
}
```

Pole odpovídají sloupcům tabulek; hodnoty barev, dotazů, tisku a šířky hlídají
dokumenty. Chybějící pole = výchozí hodnota sloupce, export píše kasu celou
a u tlačítek vynechává výchozí barvu a dotaz.

## Rozsah

**V rozsahu:** kód kasy, `addons` v manifestu, `datasetSections`, terminály,
sekce kas, testy, dokumentace, nápověda k poli Kód.

**Mimo rozsah:** obsah sady „Prodejna“ a průchod v prohlížeči (další tasky);
způsoby dopravy v sadě; převod kas ze starého Shipardu; neshoda sady
`it-servis` s exportem (#163 — nový soubor `payment_terminals.jsonc` ji
rozšíří o další prázdnou tabulku); otisk sady v `main.json`, který dál počítá
jen poštu, očekávání a kurzy.

## Kroky (commit strategie)

1. **Kód kasy (U1).** Sloupec, index, `exchangeKey`, generátor podle
   `RecordCode`, provisioner s `RecordCodeBackfill`, formulář, viewer, detail.
2. **Doplňky a sekce doplňků (U2–U4).** `addons` v manifestu, `datasetSections`
   v `ModuleDefinition`, kontrola před nahráním, zapnutí doplňku přes
   `ds-module enable --no-upgrade` ve stejném procesu — schéma dokončí
   `ds-upgrade` uvnitř resetu; při `--no-reset` běžné zapnutí s upgradem.
   Čerstvý zdroj dat bez schématu se nejdřív povýší jako dnes.
   `DataSourceConfig` se po zápisu `main.json` načte znovu. `DatasetWriter`
   při přepisu složky uklidí i sekce doplňků.
3. **Terminály (U5).** Druhý průchod `SetupSeeder`, odkaz na osobu číslem jen
   pro tabulky druhého průchodu. `counts.setup` dál počítá soubory.
4. **Sekce kas (U6–U9)** v `modules/economy/pos/src/Dataset/`, schéma
   v `modules/economy/pos/schemas/`.
5. **Dokumentace a stav:** `docs/datasets.md`, `docs/modules.md` (pole
   `datasetSections`, výčet bodů rozšíření), `docs/cli.md`,
   `modules/economy/pos/README.md`, `help/pokladna/kasa-nastaveni.md` (Kód).

## Testy

- Kód: složení z názvu, kolize i s košem, ruční kód, přejmenování kód
  nemění, doplnění starým kasám, druhý běh nic.
- Manifest: neplatný tvar `addons`; kontrola: neznámý, zakázaný a neaktivní
  doplněk u `free` a u `realCopy`; nic se nezmění; sekce bez doplňku.
- `ModuleKindRules` zůstává zelené; modul jádra ani příkazy v `src/`
  nejmenují třídu doplňku.
- Terminál: s osobou, bez čísla osoby, brána bez pokladny; opakované nahrání.
- Kasa: round-trip export → nahrání → export beze změny; neznámá položka
  a pokladna; neprodejná položka = varování; kasa s kartou bez terminálu =
  chyba; existující kód = přeskočeno; pořadí skupin a tlačítek.
- Integrační: volný zdroj dat bez doplňku → nahrání malé syntetické sady →
  doplněk zapnutý, kasa V pořádku, operace `open` miniaplikace vrátí tlačítka
  a prodejka hotově i kartou vznikne.
- Dnešní sady (`tests/datasets/cz/*`, `it-servis`) se nahrají beze změny.

## Hotovo když

- [x] cílené PHPUnit, integrační testy, celá unit sada
- [x] nahrání sady na čerstvý zdroj dat zapne doplněk a založí kasu bez
      ručního kroku — **z konzole**; z vývojářského dashboardu neověřeno
      (viz níže)
- [x] zdroj dat `realCopy` bez doplňku nahrání odmítne beze změny — unit
      testem příkazu, naživo ne (viz níže)
- [x] kasa nastavená ručně projde export → nahrání → export beze změny
- [x] dokumentace a nápověda aktualizované, **Stav** a index tasků

## Výsledek (2026-12-26)

Pět commitů podle kroků. Odchylky a rozhodnutí při implementaci:

- **Registr sekcí se čte z definic modulů**, ne z kompilované konfigurace:
  kontrola před nahráním musí znát sekci doplňku, který sada teprve zapne.
  `ConfigCompiler` se nemění.
- **Obálka kasy nese i `notice` a `sortOrder`** — pole odpovídají sloupcům,
  bez nich by round-trip ztratil pořadí kas. Test nad definicí tabulky
  hlídá, že nový sloupec kasy nebo tlačítka v obálce nechybí.
- **Neprodejná položka (U8)**: dokument tlačítka čte značku `_dataset`
  (`ButtonDocument::DATASET_KEY`); formulář ji poslat nemůže (klíč
  s podtržítkem pustí jen jako vyjmenované virtuální pole).
- **Seeder kas píše přes gateway bez vlastní transakce** — běžná gateway
  by svým `begin` transakci souboru potvrdila a selhaná kasa (karta bez
  terminálu) by po sobě nechala Koncept se skupinami. Odhalil to až
  integrační test.
- Nápověda k poli Kód šla s commitem 1 (funkce a nápověda v jednom
  commitu), ne s commitem 5.

**Ověření naživo** na dvou jednorázových zdrojích dat třídy `free`
(`ds-create` → … → `ds-delete`, oba smazané):

1. Syntetická sada (manifest s `addons`, pokladna, terminál a brána
   s provozovatelem, tři položky, dvě kasy) na čerstvý zdroj dat bez
   doplňku: nahrání doplněk zapnulo, změna je v evidenci jako dokončená
   pozdějším upgradem, vznikly terminály i kasy; tlačítko položky bez ceny
   dalo jediné varování. Operace `registers` nabídla jen kasu V pořádku,
   `open` vrátila tlačítka bez neprodejného, prodej hotově i kartou skončil
   prodejkou V pořádku (karta s výchozím terminálem). Export → nahrání →
   export shodný kromě `name` a `created` manifestu; po druhém nahrání kasa
   prodávala dál.
2. Zdroj dat `060z-b` s kasou založenou ve formuláři: export → nahrání na
   čerstvý zdroj dat → export shodný kromě `name`, `title` a `created`.

Dnešní sady se nahrály beze změny výsledku: `tests/datasets/cz/non-payer`
(`im3v-h`), `tests/datasets/cz/association` (`gsbg-b`),
`demo/datasets/it-servis` (`360b-n`).

**Co ověřené není:**

- **Vývojářský dashboard.** Argv úlohy se nemění (`dataset-seed <sada>
  --yes`), ale syntetická sada není v katalogu sad dashboardu — skutečný
  běh ověří až sada „Prodejna“ (další task). **Ověřeno 2026-12-26** sadou
  `prodejna`: formulář Nový zdroj dat i Nahrát datovou sadu doplněk
  zapnou a kasy založí (`demo-dataset-prodejna.md`).
- **`realCopy` naživo.** Odmítnutí před jakoukoli změnou kryje unit test
  příkazu; jednorázový zdroj dat `--real-copy` by bez `ds-class set free`
  v terminálu nešel smazat.
- Zdroj dat `btpg-p` (kopie reálných dat s kasou) čeká na `ds-upgrade`
  člověkem — teprve ten dá jeho kasám kód.
- `DatasetE2eCommand` a `VideoRunCommand` si po nahrání drží původní
  `DataSourceConfig`; dnes ji čtou jen pro spojení. Řeší task s průchodem
  v prohlížeči.
- Mezipaměť sady videí `/opt/shipard/run/video-datasets/it-servis/2026-10-27`
  je starší než formát dokladu (#166) a kontrola před nahráním ji odmítá —
  s tímto taskem nesouvisí; `video-run` staví sadu pro dnešní kotvu
  vždy znovu.
