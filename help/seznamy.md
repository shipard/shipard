---
title: Práce se seznamy
summary: Jak v seznamu dokladů, osob nebo účetních zápisů najít, co hledáš — stav, hledání, filtry a období v liště nad seznamem, a jak filtr napsat přímo do hledání.
keywords: [seznamy, seznamu, lišta, filtry, filtrovat, filtr napsat do hledání, klíčová slova v hledání, psát filtr, obdobi:, typ:, partner:, je:archiv, je:po-splatnosti, vyfiltrovat, zúžit seznam, hledání v seznamu, hledat doklad, období, faktury za měsíc, faktury za čtvrtletí, faktury za rok, faktury partnera, doklady partnera, podle partnera, jen firmy, fyzické osoby, typ osoby, stav, archiv, archív, koš, smazané doklady, zrušit filtr, zrušit všechny filtry, proč nevidím doklad, chybí doklad v seznamu, prázdný seznam, filtr na telefonu, tlačítko otevřít je šedé, kurzor v hledání, hned psát, klávesová zkratka, lomítko, skočit do hledání]
related: [zaciname.md, co-shipard-umi.md, co-dnes-nejde.md, uctarna/strediska.md, slovnicek.md]
---

# Práce se seznamy

Faktury, osoby, účetní deník, saldokonto i číselníky v Nastavení jsou
seznamy a všechny se ovládají stejně: nad seznamem je jedna lišta
a v ní stav, tlačítka, hledání a filtry.

## Kdy to potřebuješ

- Hledáš konkrétní doklad nebo všechny doklady jednoho partnera.
- Chceš vidět jen jedno období — měsíc, čtvrtletí, rok.
- Hledáš záznam, který není mezi aktivními — archivovaný nebo smazaný.
- Seznam je prázdný nebo v něm něco chybí a nevíš proč.

## Postup

1. **Podívej se na lištu nad seznamem.** Zleva je v ní stav (tlačítko
   **Aktivní**), tlačítka agendy (**Přidat**, **Otevřít**, …), pole
   **Hledat…** a tlačítka filtrů. Lišta je stejná, ať máš otevřený
   detail záznamu, nebo ne.
2. **Stav přepneš prvním tlačítkem.** **Aktivní** ukazuje to, s čím se
   pracuje. Klikni na něj a vyber **Archív**, **Koš** nebo **Vše**.
3. **Záznam otevřeš tlačítkem Otevřít** — nejdřív ho v seznamu vyber;
   dokud není vybraný žádný řádek, je tlačítko šedé. Rychlejší je
   dvojklik na řádek.
4. **Do pole Hledat… napiš část toho, co hledáš** — číslo dokladu,
   název partnera, text. Podle čeho se hledá, záleží na agendě.
   Když seznam otevřeš z menu, je kurzor v poli hned — stačí psát.
   Odjinud do něj skočíš klávesou **/** (lomítko).
5. **Filtr nastavíš kliknutím na jeho tlačítko.** Faktury a ostatní
   doklady mají **Období** a **Partner**, Osoby **Typ osoby**, účetní
   deník **Období**, **Účet** a **Partner**. Klikni, vyber hodnotu —
   tlačítko se podbarví a ukazuje, co je nastaveno, třeba
   **Partner: Hotel Modrý Jelen s.r.o.**
6. **Období vybíráš v mřížce**: klikni na rok (celý rok), čtvrtletí nebo
   měsíc. **Vše** období zruší. Doklady se řadí do období podle
   účetního data.
7. **Další filtry jsou pod tlačítkem + Filtr.** Jakmile některý
   nastavíš, objeví se v liště jako další podbarvené tlačítko.
8. **Filtr zrušíš** kliknutím na jeho tlačítko a volbou **Zrušit
   filtr**. Všechny najednou vrátí **Zrušit všechny filtry** pod
   tlačítkem **+ Filtr**.

## Filtr napsaný do hledání

Filtr nemusíš vyklikat — stačí ho napsat do pole **Hledat…** jako
**klíč, dvojtečka, hodnota**, bez mezery:

- `typ:firma` v Osobách nastaví **Typ osoby: Firma**,
- `obdobi:2026/4q` ve fakturách nastaví **Období: 2026 / 4Q**,
- `partner:modry` ve fakturách najde partnera a nastaví ho.

Jakmile za slovem napíšeš mezeru nebo stiskneš Enter, slovo z pole
**zmizí** a podbarví se tlačítko filtru — stejně, jako kdybys ho
nastavil kliknutím. Zrušíš ho také stejně, na jeho tlačítku. Co v poli
zůstane, se hledá jako obvykle: `servis typ:firma` hledá „servis“ mezi
firmami.

**Nemusíš si klíče pamatovat.** Klikni do prázdného pole — pod ním se
ukáže řádek **Filtry jde psát i sem:** s příklady pro tento seznam.
Jakmile začneš psát, nabídka pod polem napovídá klíče a po dvojtečce
hodnoty; vybereš šipkami a Enterem nebo kliknutím.

**Hodnotu piš, jak ti to jde.** Stačí začátek názvu, bez háčků a čárek
a na velikosti písmen nezáleží: `typ:fir` je totéž co `typ:Firma`.
Hodnotu z více slov napiš s pomlčkou, nebo do uvozovek:
`partner:"modry jelen"`.

**Stav a přepínače se píšou za `je:`** — `je:archiv`, `je:kos`,
`je:vse` a `je:aktivni` přepnou stav, `je:po-splatnosti` v Saldokontu
nebo `je:chyby` v účetním deníku zapnou filtr.

**Období** zapíšeš rokem a případně jeho částí:

| Zápis | Co nastaví |
|---|---|
| `obdobi:2026` | celý rok 2026 |
| `obdobi:2026/4q` | 4. čtvrtletí |
| `obdobi:2026/10` | říjen |
| `obdobi:vse` | zruší období — všechna |

**Nejčastější klíče:**

| Seznam | Klíče |
|---|---|
| Faktury a ostatní doklady | `obdobi`, `partner` |
| Osoby | `typ` |
| Účetní deník | `obdobi`, `ucet`, `partner`, `vs`, `stredisko`, `majetek`, `zakazka`, `je:chyby` |
| Saldokonto | `obdobi`, `partner`, `vs`, `druh`, `mena`, `splatne`, `je:po-splatnosti`, `je:uzavrene` |
| Saldo pohyby | `obdobi`, `partner`, `vs`, `ss`, `je:otevrene` |

Ostatní seznamy ti klíče ukáže nabídka pod polem. V anglickém rozhraní
jsou klíče anglicky (`period:2026/4q`, `type:company`, `is:archived`);
anglické klíče fungují i v češtině.

**Když hodnota nesedí**, slovo v poli zůstane a nad nabídkou je napsáno
proč — třeba **Typ osoby: nic neodpovídá „xyz“** nebo **Partner: víc
shod — vyberte**. Nic se nenastaví ani nehledá, dokud slovo neopravíš,
nevybereš hodnotu z nabídky nebo ho nesmažeš. Slovo s klíčem, který
seznam nezná, se bere jako obyčejný hledaný text.

## Na co narazíš

**Podbarvené tlačítko znamená, že seznam neukazuje všechno.** Když
v seznamu něco chybí, podívej se nejdřív na lištu: na stav vlevo a na
podbarvené filtry.

**Účetní deník a Saldokonto se otevírají s letošním rokem**, doklady
a osoby se vším. **Zrušit všechny filtry** vrací seznam do stavu, ve
kterém se otevírá — deník tedy zpět na letošní rok, ne na všechny roky.
Všechny roky ukáže **Vše** v mřížce období.

**Filtr, který jsi nenastavil, přišel z odkazu.** Tlačítko **Otevřít
v deníku** na kartě majetku nebo zakázky, klepnutí na číslo v **Přehledu
firmy** nebo karta na Dashboardu otevřou seznam už vyfiltrovaný a v liště
je vidět čím — třeba **Majetek: …** nebo **Zdroj: Periodická
fakturace**. Zrušíš ho jako každý jiný. Některé z těchto filtrů ručně
nastavit nejde, jen zrušit — viz
[Co Shipard dnes neumí](co-dnes-nejde.md).

**Napsaný filtr se do pole nevrací.** Slovo po použití zmizí a to, co
je nastaveno, čteš na tlačítkách v liště — ne v poli hledání. Když
filtr změníš tlačítkem, text v poli se nemění.

**Filtry se nepamatují.** Když odejdeš do jiné agendy a vrátíš se,
seznam je zase ve výchozím stavu.

**Kurzor v hledání není vždy.** Je tam po otevření seznamu z menu,
z palety příkazů nebo ze záložky. Když tě do seznamu přivede odkaz na
konkrétní záznam — karta na Dashboardu, číslo v **Přehledu firmy** —,
ukáže se ten záznam a kurzor v hledání není. Stejně tak po návratu
z Nastavení. Klávesa **/** tě do hledání dostane vždy; text, který
v poli byl, se označí a první písmeno ho přepíše.

**Klávesa / nefunguje, když zrovna píšeš** — do pole, do komentáře, do
formuláře — a když je otevřené okno formuláře nebo nabídka. Tam je
lomítko obyčejný znak.

**Doklad s datem mimo založená účetní období** v žádném roce ani měsíci
nenajdeš — ukáže ho jen období **Vše**.

**V užším okně se filtry schovají pod jedno tlačítko Filtr.** Číslo na
něm říká, kolik filtrů je nastaveno; po kliknutí najdeš uvnitř i stav.

**Na telefonu** je tlačítko filtrů vedle hledání a otevře panel zdola —
nastav, co potřebuješ, a zavři ho tlačítkem **Hotovo**. Nastavené filtry
jsou pod hledáním jako štítky, křížkem na štítku filtr zrušíš. Tlačítka
agendy jsou na telefonu v horním pruhu. Kurzor se na telefonu a tabletu
ovládaném prstem do hledání sám nedává — klávesnice by zakryla seznam;
klepni do pole.

**Tlačítka v liště patří celému seznamu.** Co se týká jednoho záznamu —
třeba **Přeúčtovat** u dokladu nebo **Znovu analyzovat** u zprávy v Došlé
poště — najdeš v jeho detailu.

## Souvisí

- [Začínáme](zaciname.md) — orientace v aplikaci po prvním přihlášení
- [Co Shipard umí](co-shipard-umi.md) — přehled agend
- [Střediska](uctarna/strediska.md) — filtr Středisko v účetním deníku
- [Co Shipard dnes neumí](co-dnes-nejde.md) — co se filtrovat zatím nedá
