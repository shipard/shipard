---
title: Pravidla účtování
summary: Jak určit, na kterou analytiku se účtuje podle druhu položky, druhu dokladu, osoby, pohybu nebo měny, jak se pravidla přebíjejí a kdy se změna projeví v deníku.
keywords: [pravidla účtování, pravidlo účtování, analytika, analytický účet, výchozí analytika, výchozí účet, účet podle druhu položky, účet podle druhu dokladu, účet podle osoby, účet podle měny, účet podle pohybu, tržby z ubytování, zálohy 315, zálohy 325, 602, 311, 321, syntetický účet, účetní skupiny, jiný účet, na jaký účet se účtuje, změnit účet zaúčtování, platnost pravidla, přednost pravidel, Pravidlo účtování v zaúčtování, účet z pravidla neplatí]
related: [uctarna/druhy-dokladu.md, uctarna/kdyz-se-doklad-nezauctuje.md, uctarna/tisk-kontace.md, co-dnes-nejde.md, slovnicek.md]
---

# Pravidla účtování

Shipard účtuje doklady sám: podle **pohybu** řádku a typu dokladu ví, na
jaký **syntetický účet** zápis patří — třeba prodej služeb na **602**,
pohledávka z vydané faktury na **311**. Na kterou **analytiku** pod
syntetikou se zapíše, říkají **pravidla účtování**. Pravidlo zní jako
věta: *Místo 602 → 602006 Tržby z ubytování, když druh položky =
Ubytování.*

Bez pravidel se účtuje na první analytiku syntetiky podle čísla.

## Kdy to potřebuješ

- Tržby chceš rozdělit na analytiky podle druhu položky — ubytování na
  jinou analytiku 602 než ostatní služby.
- Doklady jednoho druhu mají jít na jiný účet — vydané zálohy na energie
  místo 311 na analytiku 315, přijaté na 325.
- Jedna osoba (dceřiná firma, člen skupiny) má mít pohledávky a závazky
  na vlastní analytice.
- Chceš u syntetiky určit **výchozí analytiku**, a ne nechat rozhodnout
  číslo účtu.

## Postup

1. Otevři **Nastavení → Účetnictví → Pravidla účtování** a dej **Přidat**.
2. V části **Pravidlo** vyber **Syntetický účet** — účet, na který by
   Shipard účtoval bez pravidla (602, 311, 321…) — a **Účet**, na který se
   má účtovat místo něj. Nabízí se jen analytiky; účet musí mít stejnou
   povahu jako syntetický účet.
3. V části **Podmínky** vyplň, kdy pravidlo platí: **Položka**, **Druh
   položky**, **Pohyb**, **Druh dokladu**, **Osoba**, **Typ dokladu**,
   **Měna**. Prázdná podmínka znamená „cokoli“. Když nevyplníš žádnou,
   pravidlo je výchozí analytika syntetiky.
4. V části **Platnost** můžeš omezit **Platnost od** a **Platnost do** —
   rozhoduje účetní datum dokladu. Prázdné pole = bez omezení.
5. Ulož. Nahoře ve formuláři vidíš celé pravidlo jako větu, ještě než ho
   uložíš.

Seznam pravidel má dole záložky **Pohledávky a závazky** (účty 3xx),
**Náklady a výnosy** (5xx a 6xx) a **Ostatní**. V detailu pravidla vidíš,
kolik řádků deníku a kolik dokladů podle něj Shipard zaúčtoval.

Na dokladu najdeš na záložce **Zaúčtování** sloupec **Pravidlo
účtování**: u každého zápisu, jehož účet určilo pravidlo, je jeho věta.
Stejně tak v detailu řádku **Účetního deníku**.

## Příklady

- **Tržby z ubytování.** Syntetický účet **602**, účet **602006 Tržby
  z ubytování**, podmínka **Druh položky** = *Ubytování*. Řádky s položkou
  druhu Ubytování jdou na 602006, ostatní služby dál na výchozí analytiku.
- **Výchozí analytika tržeb.** Syntetický účet **602**, účet **602099**,
  žádná podmínka. Všechny služby, na které nemíří konkrétnější pravidlo,
  jdou na 602099.
- **Zálohy na energie.** Druh dokladu *Zálohy na energie* (viz [Druhy
  dokladů](druhy-dokladu.md)). Pro přijaté faktury pravidlo **321** →
  analytika **325**, podmínka **Druh dokladu** = *Zálohy na energie*.
  Pro vydané stejně **311** → **315**.
- **Tržby v eurech.** Syntetický účet **602**, účet **602100**, podmínka
  **Měna** = *EUR*.

## Na co narazíš

**Které pravidlo vyhraje, když jich platí víc.** Vyhrává to
konkrétnější. Podmínky mají pořadí důležitosti: **Položka**, **Druh
položky**, **Pohyb**, **Druh dokladu**, **Osoba**, **Typ dokladu**,
**Měna**. Pravidlo s položkou vyhraje nad pravidlem s druhem položky,
pravidlo s druhem položky nad pravidlem s pohybem a měnou dohromady. Při
stejné nejdůležitější podmínce rozhoduje další v pořadí, pak to, které
podmínek má víc. Pravidlo bez podmínek platí, jen když žádné jiné ne.

**Stejné pravidlo už existuje.** Dvě pravidla se stejnou syntetikou,
stejnými podmínkami a překrývající se platností mít nejde — Shipard by
nevěděl, které použít. Uprav to existující, nebo jednomu zkrať platnost.

**Změna pravidla se starých zápisů sama netýká.** Nové pravidlo platí pro
doklady, které se zaúčtují potom. Už zaúčtovaný doklad přepočítáš akcí
**Přeúčtovat** u dokladu.

**Pravidlo, které nechceš používat,** převeď do **Archivu**. Archivované
pravidlo se při účtování nepoužije, ale v detailu zápisů zůstane vidět,
které pravidlo účet kdysi určilo.

**Hláška *Účet … z pravidla „…“ k datu … neplatí*.** Účet, na který
pravidlo míří, je ke dni účetního data mimo platnost nebo smazaný.
Shipard v tom případě nepoužije náhradní účet a zápis označí chybou. Oprav
účet v pravidle nebo platnost účtu v **Účtovém rozvrhu** a dej
**Přeúčtovat** — viz [Když se doklad nezaúčtuje](kdyz-se-doklad-nezauctuje.md).

**Účet pravidla se archivoval.** Pravidlo platí dál a zápisy jdou dál
na archivní účet. Pravidlo dej **Opravit**, vyber nový účet, potvrď
**V pořádku** a dotčené doklady **Přeúčtovat**. Archivovat nebo smazat
takové pravidlo jde i bez opravy, vrátit ho z **Archivu** nebo z koše
ale jde, až když míří na platný účet. Stejně je to s pravidlem, jehož
podmínka míří na smazanou položku, druh nebo osobu.

**DPH se pravidly neřídí.** Účty DPH (343…) určuje kód DPH řádku. Stejně
tak řádek s pohybem *Účetní položka* (účet je na položce), pokladna (účet
pokladny) a bankovní výpisy.

**Podmínka na řádek se zápisu z hlavičky netýká.** Pohledávka 311 vzniká
z celé faktury, ne z jednoho řádku — pravidlo s podmínkou **Položka**,
**Druh položky** nebo **Pohyb** na 311 proto nikdy nezabere. Pro 311 a 321
použij **Druh dokladu**, **Osobu**, **Typ dokladu** nebo **Měnu**.

**Osoba** je ta, za kterou se zápis vede: u faktury partner, u zápisu
pohledávky nebo závazku osoba pro saldokonto (když ji doklad má).

## Souvisí

- [Druhy dokladů](druhy-dokladu.md)
- [Když se doklad nezaúčtuje](kdyz-se-doklad-nezauctuje.md)
- [Tisk Kontace](tisk-kontace.md)
- [Co Shipard dnes neumí](../co-dnes-nejde.md)
