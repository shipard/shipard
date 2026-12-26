# Demo sada „Prodejna“ a stránka s čárovými kódy (#224)

**Stav:** naplánováno — upřesnění U10–U17 schválená 2026-12-26, připraveno k implementaci

> Task pro Claude Code (4 commity). Design: issue #224 (D1–D3, D6). Druhý ze
> tří tasků, navazuje na `dataset-pos-registers.md` (hotový). Třetí je
> automatický průchod kasy v prohlížeči.

## Proč

Formát sady už kasu umí, chybí sada, která ji naplní. Po jejím nahrání má jít
na kase hned prodávat, bez jediného ručního kroku.

## Před implementací přečti

- `docs/datasets.md` (hlavně § 1, 5), `demo/datasets/README.md`
- `tasks/dataset-pos-registers.md` → Výsledek
- `modules/economy/pos/README.md` → prodejnost položky, Kasy v datové sadě
- `modules/economy/items/README.md` → Daňové skupiny, Cena

**Kód, kterého se to týká**

- `demo/datasets/build.py`, `tools/invoice-generator/invoicegen/`
  (`story.py`, `demo.py`, `dumpshape.py`, `datasetio.py`, `registries.py`)
- vzor příběhu: `demo/datasets/stories/it-servis/`

## Upřesnění (schválená 2026-12-26)

- ✓ **U10 — Sada vzniká generátorem, ale jednodušším.** Příběh prodejny nemá
  dodavatele, mzdy, banku ani doklady, které dnešní `load_story` vyžaduje.
  `story.jsonc` proto dostane druh: dnešní `company` (výchozí, beze změny)
  a nový `register` — vlastní firma, partneři, položky, kasy a číselníky, bez
  období a dokladů. Sdílí se identity, tvar souborů, zápis a kontroly.
  `it-servis` musí vyjít **bajtově beze změny**.
- ✓ **U11 — Vše vymyšlené, obecné názvy zboží.** Žádné značky výrobků a žádný
  export skutečné kasy jako předloha. IČO a DIČ ověří `--verify-identities`,
  domény `.example`.
- ✓ **U12 — Čárové kódy z vnitřního rozsahu.** Kódy EAN-13 začínají `20`: rozsah
  je vyhrazený pro vlastní použití v prodejně, takže nepatří skutečnému zboží.
  Příběh nese pořadové číslo, kontrolní číslici dopočítá generátor.
- ✓ **U13 — Vlastní daňová skupina mění kód k 1. 1. 2027:** do 31. 12. 2026
  snížená (cz-121), potom základní (cz-120). Datum je pevné. Varování
  z #223 U37 jde vyvolat i za pár let: u faktury stačí nastavit DUZP do roku
  2026. Je to vymyšlená změna a název ani popis nesmí vypadat jako výklad
  zákona.
- ✓ **U14 — Dvě pokladny.** Hlavní kasa patří pokladně `POK` s terminálem, malá
  pokladně `STANEK` bez terminálu. Každá pokladna má vlastní řadu prodejek
  a je vidět, že karta bez terminálu nejde zapnout.
- ✓ **U15 — Jeden odběratel, bankovní účet a provozovatel terminálu.**
  Odběratel a účet jsou kvůli vyzkoušení faktury (U13), provozovatel je osoba
  pro saldokonto terminálu.
- ✓ **U16 — Jedno tlačítko záměrně nejde prodat:** položka bez ceny a bez
  dotazu na cenu. Nahrání k němu vypíše **jediné** očekávané varování kasy;
  každé další varování o kase je chyba sady.
- ✓ **U17 — Shoda s exportem.** Sada je bajtově shodná s `dataset-dump`
  naseedovaného zdroje dat kromě `manifest.created`, jako `it-servis`.
  Číselníky proto obsahují i prázdné tabulky v pořadí
  `SetupExporter::TABLES`.

## Obsah sady

**Firma:** malý obchod s občerstvením, s.r.o., měsíční plátce DPH, registrace
od 1. 1. 2026, osnova výchozí, účetní položky z nabídky (`all`), doplněk
`economy.pos`.

**Položky** — asi 40, ceny s DPH na celé koruny nebo desetníky:

| Skupina na kase | Příklady | Co se tím ověří |
|---|---|---|
| Pečivo | rohlík, chléb, koláč, bageta | snížená sazba; rohlík s dotazem na množství |
| Nápoje | káva, čaj, minerálka, limonáda, mléko | základní i snížená sazba v jedné skupině |
| Potraviny | máslo, sýr na váhu, jablka, banány | jednotka kg, dotaz na množství s desetinami |
| Ostatní | sešit, baterie, taška, kniha | osvobozeno s nárokem (kniha), cena jen bez DPH (sešit) |
| Různé | zboží různé, potraviny různé, vratný obal | dotaz na cenu, Mimo DPH, neprodejná položka (U16) |

Dále: položka s vlastní skupinou (U13), jedna s dlouhým názvem a kratším
textem tlačítka, aspoň deset položek **bez tlačítka** (jen hledání a čtečka),
aspoň dvacet s čárovým kódem, jedna bez skupiny i ceny. Barvy podle skupin,
aby byla vidět celá paleta.

**Kasy:**

| | Hlavní kasa | Stánek |
|---|---|---|
| Pokladna | `POK` | `STANEK` |
| Úhrada | hotově i kartou | hotově |
| Tisk a šířka | Vždy, 80 mm | Na požádání, 58 mm |
| Hledání / změna ceny | ano / ano | ne / ne |
| Zásuvka | ano | ne |
| Tlačítka | všech pět skupin | dvě skupiny, část stejných položek |

Prodejka s každou prodejnou položkou musí skončit V pořádku a zaúčtovaná bez
chyby; účet vratného obalu a druh jeho položky zvol podle toho.

## Stránka s čárovými kódy

`demo/datasets/stories/prodejna/carove-kody.html` — vygenerovaná spolu se
sadou, jeden soubor bez vnějších závislostí, čáry jako SVG, tisk na A4 z
prohlížeče. Nese název, cenu a kód každé položky s čárovým kódem, zvlášť
položky bez tlačítka, a jeden neznámý kód pro ověření hlášky. Žádné PDF.

## Rozsah

**V rozsahu:** druh příběhu `register`, sada, stránka s kódy, testy
generátoru, dokumentace.

**Mimo rozsah:** historie prodejek (D6), průchod v prohlížeči (třetí task),
vratka obalu a záporné řádky (vratka je fáze 2 kasy, #151), otisk sady
v `main.json` (počítá jen poštu, očekávání a kurzy, takže změnu této sady
dashboard nepozná), oprava neshody `it-servis` (#163).

## Kroky (commit strategie)

1. **Generátor (U10, U12, U17):** druh příběhu, `item_record` s čárovým
   kódem, daňovou skupinou a cenou s DPH, `addons` v manifestu, terminály,
   vlastní daňové skupiny, sekce kas, prázdné číselníky.
2. **Příběh a sada:** `stories/prodejna/`, ověřené identity, výstup
   `demo/datasets/prodejna/`.
3. **Stránka s čárovými kódy.**
4. **Dokumentace a stav:** `demo/datasets/README.md` (sady, druhy příběhu,
   nahrání a ověření), `docs/datasets.md` § 5.

## Testy a ověření

- Unit generátoru: kontrolní číslice EAN, druh `register` bez dokladů, chyby
  příběhu (neznámá položka na tlačítku, neznámá pokladna, karta bez
  terminálu, dvě stejné čárové kódy), druhý běh nic nezapíše, `it-servis`
  beze změny.
- Čárový kód: šířky čar proti známému vzoru.
- Na jednorázovém zdroji dat `free`: nahrání z konzole **i z vývojářského
  dashboardu** (nový zdroj dat s touto sadou i nahrání do existujícího), jen
  očekávaná varování, export shodný (U17).
- Prodej na obou kasách hotově, na hlavní kartou; vyzkoušené postupně všechny
  prodejné položky; deník bez chyb.
- Faktura s položkou U13 a DUZP 2026 / 2027: varování podle #223 U37.
- Naposledy s datem po 1. 1. 2027 (test s pevným dnem): kasa prodává dál
  a ceny s DPH se nezměnily.

## Hotovo když

- [ ] testy generátoru, cílené PHPUnit, celá unit sada
- [ ] po nahrání sady jde na obou kasách prodávat bez ručního kroku,
      z konzole i z dashboardu
- [ ] sada shodná s exportem, `it-servis` beze změny
- [ ] stránka s čárovými kódy se vytiskne na A4; čtení skutečnou čtečkou
      ověří člověk
- [ ] identity ověřené v ARES, žádná značka ani skutečná firma
- [ ] dokumentace aktualizovaná, **Stav** a index tasků
