---
title: Rozhodování položek map
summary: Jak při převodu z jiného systému rozhodnout, co se stane s hodnotami původního systému — agenda Položky map se záložkami Konflikty, S návrhem, K výběru, Vybrané, Nepřevádí se a Ostatní a s počty; jak tlačítkem Schválit návrhy schválit všechny návrhy najednou a co řekne potvrzení; jak vybrat cíl přímo v řádku nebo psaním do buňky a jak položku nepřevádět; co znamená upozornění, že se víc starých účtů sloučí do jednoho, a co udělá Založit je zvlášť a Nechat sloučené; jak vyřešit konflikt kódu — převést pod jiným kódem, sloučit se záznamem, který kód drží, nebo nepřevádět; co dělat, když Založit v cíli nejde zvolit nebo chce doplnit údaj, když položky jdou jen číst a když schválená položka míří na záznam, který ve zdroji dat už není.
keywords: [položky map, rozhodování položek, rozhodnout položky, rozhodnout, rozhodnout účty, rozhodnout druhy položek, záložky položek map, konflikty, s návrhem, k výběru, vybrané, nepřevádí se, ostatní, počet na záložce, schválit návrhy, schválit návrhy najednou, schválit návrhy jedním tlačítkem, schválit, nepřevádět, zrušit rozhodnutí, vybrat cíl, vyber cíl, vyber účet, výběr v řádku, výběr cíle v řádku, psaní do buňky, použito u, starý údaj, starý účet, účet v Shipardu, proč, návrh, navrhl, stejný kód v cíli, jediný účet pod syntetikou, druh téhož typu, doplněno u položek, nepoužito v období, založit v cíli, převést na cíl, záznam se nezaložil, založí se, nemusíš rozhodovat, převod ji nepotřebuje, není ve snímku, chybí vstup, sloučené účty, účty se sloučí, sloučí se do, v účetnictví je nerozlišíš, založit je zvlášť, nechat sloučené, konflikt, konflikt kódu, vyřešit konflikt, vyřešit, převést pod jiným kódem, nový kód, sloučit s, kód drží jiný záznam, klíč drží jiný záznam, záznam který kód drží, převést pod kódem, cíl neexistuje, položky bez cíle, cíl položky zmizel, položka míří na cíl který neexistuje, schválená položka bez cíle, smazaný cíl položky, cíl neexistuje po přestavbě, položky jen ke čtení, z mapy se nezakládá, hromadné schválení, mapa, mapy převodu, import dat, převod dat, převod z jiného systému]
related: [import-dat/kroky-a-oblasti.md, import-dat/jednotlive-oblasti.md, import-dat/prestavet-z-rozhodnuti.md, import-dat/prevodni-mustek.md, co-shipard-umi.md, co-dnes-nejde.md]
modules: [imports.core]
---

# Rozhodování položek map

Každá hodnota původního systému — starý účet, středisko, osoba, typ
položek — je **položka mapy**. U každé řekneš, co se s ní při převodu
stane: převede se na záznam, který v Shipardu už je (**Převést na cíl**),
založí se jako nový (**Založit v cíli**), nebo se nepřevede
(**Nepřevádět**). Většinu z toho za tebe navrhne Shipard; ty návrhy
schválíš a zbytek vybereš.

Sekce **Import dat** je **doplněk** a vidí ji jen administrátor (viz
[Doplňky — zapnutí a vypnutí](../doplnky.md)).

## Kdy to potřebuješ

Oblast převodu má stav **K rozhodnutí** nebo **Konflikt**, nebo stránka
**Import dat → Převod dat** u oblasti nabízí **Schválit návrhy (N)**,
**Rozhodnout (N)** či **Vyřešit konflikt (N)**. Jak převod běží jako
celek, popisuje [Kroky a oblasti převodu](kroky-a-oblasti.md).

## Postup

1. Na stránce **Převod dat** klikni u oblasti na **Schválit návrhy (N)**.
   Potvrzení řekne, co se stane — podle druhu návrhu:

   *Převést na záznam se stejným kódem: 412. Na jediný účet pod stejnou
   syntetikou: 38. Založit: 3. Nepřevádět, protože se od roku 2024
   nepoužily: 96.*

   Potvrzením se schválí všechny najednou. Návrh, který se ti nelíbí,
   změníš před schválením i po něm (krok 3).
2. Zbydou položky **bez návrhu**. Tlačítko **Rozhodnout (N)** — u účtů
   **Rozhodnout účty (N)**, u druhů položek **Rozhodnout druhy položek
   (N)** — otevře agendu **Položky map** na záložce **K výběru**.
3. U každého řádku vyber cíl **přímo ve sloupci Cíl**: klikni na **Vyber
   cíl** (u účtů **Vyber účet**), nebo na buňce rovnou začni psát. Výběr
   položku hned schválí, řádek zůstane na místě a kurzor skočí na další
   řádek bez cíle — celý seznam projdeš klávesnicí (Tab, psaní, šipky,
   Enter). Hodnotu, kterou nechceš, otevři kliknutím na řádek a zvol
   **Nepřevádět**.
4. Vrať se tlačítkem **Převod dat** v liště seznamu a spusť **Převést**.
   Schválené **Založit v cíli** jen rozhoduje — záznam vznikne až teď.

Když převod na zbylé položky nečeká (u řádku je napsáno *nemusíš
rozhodovat*), rozhodovat je nemusíš: vedle tlačítka je rovnou **Převést**
nebo **Hotovo i bez nich**.

## Záložky: co s položkami udělat

Agenda **Import dat → Položky map** dělí položky do záložek nad seznamem.
Každá položka je právě v jedné, u názvu záložky je počet a pod záložkami
věta, co s položkami udělat. Seznam se otevře na první záložce zleva,
která něco má.

| Záložka | Co v ní je | Co s tím |
|---|---|---|
| **Konflikty** | Položky, které se mají založit, ale jejich kód už v Shipardu někdo má. Ukazuje se, jen když nějaké jsou | U každé klikni na **Vyřešit** (viz [Konflikt kódu](#konflikt-kódu)) |
| **S návrhem** | Shipard navrhl, co s nimi — i návrh nepřevádět | **Schválit návrhy (N)** nad seznamem, nebo u řádku vyber něco jiného |
| **K výběru** | Návrh k nim není | U každé vyber cíl, nebo zvol **Nepřevádět**. Věta pod záložkami říká, jestli to počká (*Nemusíš hned.*) |
| **Vybrané** | Mají cíl, nebo se založí (*… (založí se)*) | Nic; výběr můžeš kdykoli změnit |
| **Nepřevádí se** | Do Shipardu se nepřenesou | Nic; rozhodnutí vrátíš akcí **Zrušit rozhodnutí** |
| **Ostatní** | Převod je nepotřebuje, nebo už ve starém systému nejsou | Nic |

- **Vyber mapu.** Filtr **Mapa** v liště zúží seznam na jednu mapu —
  tlačítka ze stránky **Převod dat** ji vyberou sama. Se zvolenou mapou
  má seznam názvy sloupců podle oblasti (u účtů **Starý účet** a **Účet
  v Shipardu**) a nad řádky tlačítko **Schválit návrhy (N)**. Záložka
  **Konflikty** a upozornění na sloučené účty se ukazují jen se zvolenou
  mapou.
- **Sloupce.** **Starý údaj** (kód a název v původním systému), **Použito
  u** (kolik převáděných záznamů na položku odkazuje, a když převádíš
  doklady, i kolikrát je v nich — *3 · doklady 120×*), **Cíl** a **Proč**
  — důvod návrhu (*Stejný kód v cíli*, *Jediný účet pod 518*, *Nepoužito
  v převáděném období*…) nebo nález (konflikt, cíl, který není).
  Co se s položkou stane, říká sloupec **Cíl**: název záznamu, *… (založí
  se)*, nebo *Nepřevádí se*.
- **Poznámky u řádku:** *nemusíš rozhodovat* — položka je jen nabízená,
  převod na ni nečeká; *převod ji nepotřebuje* — nic z toho, co převádíš,
  na ni neodkazuje; *není ve snímku* — v původním systému už není;
  *chybí vstup* — u **Založit v cíli** chybí povinný údaj.
- **Detail položky** (kliknutím na řádek) ukáže, kolikrát a kdy se
  hodnota v převáděném období použila, kdo ji navrhl a rozhodl, a má akce
  **Schválit**, **Nepřevádět**, **Zrušit rozhodnutí** a **Vybrat cíl**.
  Akci a cíl změníš i ve formuláři položky (**Otevřít**).
- Další filtry: **Akce**, **Cíl neexistuje**, **Navrhl**, **Použito
  v období** a **Ve snímku**.

**Schválit návrhy (N)** schválí přesně to, co je na záložce **S návrhem**.
Je na stránce **Převod dat** u oblasti, nad seznamem položek jedné mapy
a v nabídce stránky pod třemi tečkami pro **všechny mapy najednou** —
potvrzení pak vypíše každou mapu na svém řádku. Chceš-li schválit jen
jeden druh návrhů, jsou v detailu mapy a v nabídce stránky akce
**Schválit návrhy „stejný kód“**, **„nepoužito“**, **„založit“** a další.

**U druhů položek čti potvrzení do konce.** Druh, který se převede na
druh, který v Shipardu už je, si nepřenese svá pravidla účtování — ta
vznikají jen s druhem, který převod zakládá. Potvrzení to řekne: *U 3
druhů se nepřevedou jejich pravidla účtování. Zachováš je volbou Ze
starého systému v Co chci převést.* Chceš-li pravidla zachovat, návrhy
neschvaluj a v průvodci **Co chci převést** zvol u druhů položek **Ze
starého systému**.

**Nepřevádět se u použité hodnoty zeptá.** Když hodnotu používají jiné
převáděné záznamy nebo doklady, akce **Nepřevádět** nejdřív řekne kolik
a co se s nimi stane — *Hodnotu Stránka používají jiné převáděné záznamy
(3) a doklady (120×). Bez ní se nepřevedou. Opravdu nepřevádět?* Kde
odkaz smí zůstat prázdný (účet u položky, když nepřevádíš doklady), píše
*Převedou se bez ní.* U hodnoty, kterou nic nepoužívá, se neptá.

## Víc starých hodnot na jeden cíl

Když víc starých účtů míří na **jeden účet v Shipardu**, po převodu je
od sebe nerozeznáš — obraty tří starých tržbových účtů budou na jednom.
Seznam položek mapy účtů na to na záložkách **S návrhem** a **Vybrané**
upozorní:

*3 účty se sloučí do 602000 Tržby z prodeje služeb. V účetnictví je pak
nerozlišíš.*

U upozornění jsou dvě tlačítka a obě platí pro celou skupinu:

- **Založit je zvlášť** — staré účty se na společný účet nezmapují; každý
  se založí jako vlastní účet. Účty vzniknou akcí **Převést**. Účet,
  který je cílem sám (má stejné číslo), zůstává. Nabízí se, jen když se
  v oblasti z mapy smí zakládat — u oblasti plněné **Ručně** ne.
- **Nechat sloučené** — tak to chceš; upozornění zmizí. Ukáže se znovu,
  až ke skupině přibude další starý účet.

Je to jen upozornění: převod sloučení nebrání a oblast jde označit jako
**Hotovo** i s ním. Tatáž tlačítka má detail každé položky skupiny.
Je-li takových skupin víc, upozornění ukáže první a připíše, kolik je
dalších.

## Konflikt kódu

Položka se má založit, ale její kód (číslo účtu, kód střediska, kód
položky) už ve zdroji dat drží jiný záznam — nebo ho mají v původním
systému dvě položky. Dokud má **Převést** co zapsat, je oblast
**K převedení**, řádek píše *Konflikty k vyřešení: N — Převést je
nezmění.* a tlačítko **Vyřešit konflikt (N)** je vedle **Převést**.
Jakmile **Převést** nemá co zapsat, má oblast stav **Konflikt**, štítek
**Konflikt (N)** a **Vyřešit konflikt (N)** je hlavní tlačítko — i když
vedle konfliktů zbývá něco dalšího, co převést nejde.

1. Klikni na **Vyřešit konflikt (N)**. Je-li konflikt jediný, otevře se
   rovnou jeho okno; jinak agenda **Položky map** na záložce
   **Konflikty**, kde má každý řádek tlačítko **Vyřešit**.
2. Okno **Vyřešit konflikt kódu …** řekne, kdo kód drží, a pod polem **Co
   s položkou udělat** nabídne volby — u každé je napsáno, co udělá:
   - **Převést pod jiným kódem** — zůstanou oba záznamy: tenhle se
     založí pod kódem z pole **Nový kód**, původní kód si nechá ten, kdo
     ho už má. Okno navrhne
     první volný kód (například `KONZ-2`) a obsazený odmítne. Nový kód je
     tvoje rozhodnutí: přežije **Obnovit mapy**
     i [Přestavět z rozhodnutí](prestavet-z-rozhodnuti.md) a doklady,
     které na položku odkazují, míří na záznam pod novým kódem.
   - **Sloučit s „…“** — nový záznam nevznikne; co na starý odkazovalo,
     povede na záznam, který kód drží. Nabízí se, jen když takový záznam ve
     zdroji dat už je. Pod poli je pak tabulka **Kód** / **Záznam, který
     ho drží** — kliknutím na záznam si ho prohlédneš, okno zůstane
     otevřené.
   - **Nepřevádět** — záznam v Shipardu nebude. Používá-li ho něco, co
     převádíš, volba to řekne.
3. Potvrď. Tlačítko říká, co se stane: **Převést pod kódem KONZ-2**,
   **Sloučit**, nebo **Nepřevádět**.
4. Spusť **Převést**.

**Účty** a **Fiskální roky** jiný kód nenabízejí — číslo účtu a název
roku jsou to, podle čeho se na ně odkazuje; tam zbývá sloučit, nebo
nepřevádět. Ostatní důvody, proč položku nejde převést (chybí povinný
údaj pro založení, původní systém nedal hodnoty), tlačítko **Vyřešit**
nemají — řeší se rozhodnutím položky a důvod je u ní ve sloupci **Proč**
a v záložce **Plán převodu** v detailu oblasti. Oblast s nimi má stav
**Nejde převést** a tlačítko **Ukázat, co nejde převést (N)** (viz
[Kroky a oblasti převodu](kroky-a-oblasti.md#na-co-narazíš)).

## Na co narazíš

**Hotová oblast má konflikt.** **Převést** ho nevyřeší a oblast zůstane
**Hotovo, k převedení**; **Další krok** radí **vyřešit konflikty (N)**
a jeho tlačítkem je **Odemknout**. Oblast odemkni, konflikt vyřeš, spusť
**Převést** a označ ji znovu jako hotovou.

**Schválit návrhy není vidět.** Oblast nemá žádný návrh ke schválení, je
označená jako **Hotovo**, nebo jí ještě chybějí výchozí data Shipardu —
ve způsobu **Výchozí Shipardu** nejdřív spusť **Převést**, návrhy přijdou
až s doplněnými záznamy. Nad seznamem položek je tlačítko jen se zvolenou
mapou.

**Návrh nesedí.** Schválení není konečné: na záložce **Vybrané** nebo
**Nepřevádí se** vyber v řádku jiný cíl, nebo v detailu položky zvol
**Zrušit rozhodnutí** — položka se vrátí k návrhu. Dokud oblast není
**Hotovo**, jde to kdykoli.

**Založit v cíli nejde zvolit.** Oblast se plní **Ručně** a z mapy se
v ní nezakládá — schválení odpoví *V oblasti plněné ručně se nezakládá —
zmapuj na existující záznam, nebo nepřeváděj.* Položku zmapuj na
existující záznam, nebo zvol **Nepřevádět**. Když oblast na **Ručně**
přepneš, dříve schválená **Založit v cíli** se vrátí mezi nerozhodnuté
položky. Při přepnutí na **Výchozí Shipardu** se vrátí jen ta, jejichž
číslo výchozí data mají — ostatní zůstávají jako vlastní záznamy navíc.

**Založit v cíli chce doplnit údaj.** U některých map původní systém
nemá všechno, co nový záznam potřebuje. Formulář položky mapy má pak pod
polem **Cíl** další pole pojmenovaná podle údaje záznamu — vyplňují se jen
u akce **Založit v cíli**. Pole s hvězdičkou je povinné: bez něj uložení
ani schválení neprojde a odpoví *Doplň u položky … — bez toho záznam
založit nejde.* **Schválit návrhy (N)** takové položky
přeskočí a napíše, kolik jich bylo a co jim chybí (*Přeskočeno 3 — chybí
…*); doplň je po jedné ve formuláři. Položka, které povinný údaj chybí,
má v agendě **Položky map** u řádku napsáno **chybí vstup** a najdeš ji
na záložce **K výběru**. Doplněné údaje jsou součást rozhodnutí: nový snímek je
nemění a po [Přestavět z rozhodnutí](prestavet-z-rozhodnuti.md) se
záznam založí se stejnými hodnotami. Když údaj později změníš, další
**Převést** záznam aktualizuje; vymazaný nepovinný údaj se v záznamu
vymaže také. **Nepřevádět** a
**Zrušit rozhodnutí** doplněné údaje zahodí.

**Položky mapy jdou jen číst.** Oblast je označená jako hotová. Chceš-li
rozhodnutí změnit, oblast **Odemkni**. Položky oblasti **Fiskální roky**
jdou jen číst vždy.

**Oblast hlásí položky, které míří na cíl, který neexistuje.** Položka
mapy byla schválená jako **Převést na cíl** na záznam ve zdroji dat, který
mezitím zmizel — někdo ho smazal, je v koši, nebo jeho kód drží dva
záznamy. Dokud oblast takovou položku má, je **K rozhodnutí** a nejde ji
označit jako **Hotovo**; stránka **Převod dat** to říká v **Dalším kroku**
a tlačítko **Položky bez cíle (N)** ukáže v agendě **Položky map** přesně
tyhle položky (filtr **Cíl neexistuje**: *Ano*; v seznamu mají cíl
červeně s poznámkou *ve zdroji dat není*, v detailu odznak **Cíl
neexistuje**). Každou rozhodni
znovu: vyber jiný cíl, dej **Nepřevádět**, nebo schval nový návrh —
položky schválené podle stejného kódu vrátí **Obnovit mapy** k rozhodnutí
sama a navrhne je znovu. Je-li oblast už **Hotovo**, nejdřív ji
**Odemkni** (odemkne se i s navazujícími) — **Převést** takovou položku
nevyřeší.
Po přestavbě platí: nejdřív **Převést**, pak rozhodovat — dokud oblasti
chybí výchozí data, hlásí **K převedení**, a položky, jejichž cíl výchozí
data založí znovu, se nevracejí.

## Souvisí

- [Kroky a oblasti převodu](kroky-a-oblasti.md)
- [Jednotlivé oblasti převodu](jednotlive-oblasti.md)
- [Přestavět převod z rozhodnutí](prestavet-z-rozhodnuti.md)
- [Převodní můstek účtů](prevodni-mustek.md)
- [Co Shipard umí](../co-shipard-umi.md)
- [Co dnes nejde](../co-dnes-nejde.md)
