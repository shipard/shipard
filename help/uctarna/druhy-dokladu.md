---
title: Druhy dokladů
summary: Jak si doklady jednoho typu roztřídit na druhy, jak druh založit a jak nastavit číselnou řadu, aby ho doklady dostávaly samy.
keywords: [druh dokladu, druhy dokladů, třídění dokladů, zálohy na energie, členské příspěvky, výchozí druh, pevný druh, bez druhu, uživatel vybírá, režim druhu dokladu, číselná řada, pole Druh, druh na faktuře, kód druhu, druh opravného dokladu, archivovat druh, smazat druh, druh nejde smazat]
related: [uctarna/kod-rady-a-registrace.md, uctarna/pravidla-uctovani.md, co-dnes-nejde.md, slovnicek.md]
---

# Druhy dokladů

**Druh dokladu** je tvoje vlastní třídění uvnitř jednoho typu dokladu.
Typ říká, co doklad je — faktura přijatá, faktura vydaná, pokladní doklad.
Druh říká, o jaké faktury jde: mezi přijatými fakturami třeba **Zálohy na
energie**, mezi vydanými **Členské příspěvky**. Doklad bez druhu je běžný
doklad; druhy nemusíš používat vůbec.

## Kdy to potřebuješ

- Chceš na první pohled odlišit skupinu dokladů téhož typu — v seznamu
  i v detailu dokladu je druh vidět jako štítek.
- Máš číselnou řadu vyhrazenou jedné věci (členské příspěvky, zálohy)
  a chceš, aby její doklady dostaly druh samy.

## Postup

**Založení druhu:**

1. Otevři **Nastavení → Účetnictví → Druhy dokladů** a dej **Přidat**.
2. Vyplň **Název** (například *Zálohy na energie*) a vyber **Typ dokladu**
   — druh patří vždy jednomu typu.
3. Pole **Kód** se navrhne z názvu (`zalohy-na-energie`). Návrh můžeš
   přepsat; prázdné pole se doplní při uložení.
4. Ulož.

**Nastavení číselné řady:**

1. Otevři **Nastavení → Účetnictví → Číselné řady dokladů** a otevři řadu.
2. V části **Druh dokladu** vyber **Režim druhu dokladu**:

| Režim | Co udělá nový doklad řady |
|---|---|
| **Bez druhu** | druh nemá a pole **Druh** se ve formuláři dokladu neukazuje |
| **Pevný druh** | dostane **Výchozí druh dokladu** řady a změnit ho nejde |
| **Uživatel vybírá** | dostane výchozí druh řady jako návrh, který můžeš změnit; bez výchozího druhu začíná doklad bez druhu |

3. U režimu **Pevný druh** je **Výchozí druh dokladu** povinný. Nabízejí se
   jen druhy téhož typu dokladu, jaký má řada.
4. Ulož.

**Na dokladu:** pole **Druh** najdeš v hlavičce formuláře. Ukazuje se, jen
když pro typ dokladu existuje aspoň jeden druh.

## Příklady

- **Zálohy na energie u přijatých faktur.** Založ druh *Zálohy na energie*
  s typem *Faktura přijatá*. Řadu přijatých faktur nech v režimu
  **Uživatel vybírá** bez výchozího druhu — běžná faktura zůstane bez
  druhu a u zálohy na energie druh vybereš.
- **Členské příspěvky u vydaných faktur.** Založ druh *Členské příspěvky*
  s typem *Faktura vydaná* a pro příspěvky měj vlastní číselnou řadu
  v režimu **Pevný druh**. Každá faktura z té řady je pak členský
  příspěvek, aniž bys na to musel myslet.

## Na co narazíš

**Pole Druh na dokladu nevidím.** Pro typ dokladu není založený žádný
druh, nebo má řada dokladu režim **Bez druhu**.

**Druh je jen ke čtení.** Řada dokladu má režim **Pevný druh** — druh
určuje číselná řada.

**Opravný doklad** převezme druh původního dokladu, ne výchozí druh řady.

**Změna řady na novém dokladu** druh přenastaví podle nové řady.

**Typ dokladu u druhu nejde změnit,** jakmile druh nese nějaký doklad
nebo číselná řada. Založ nový druh.

**Druh, který už nepotřebuješ,** převeď do **Archivu**. V nabídce se
přestane ukazovat a staré doklady o něj nepřijdou.

**Použitý druh nejde smazat.** Když druh nese nějaký doklad nebo číselná
řada, Shipard smazání odmítne a napíše, kolik dokladů a řad ho používá —
druh archivuj. Smazat jde jen druh, který nikde použitý není; doklady
a řady v koši se nepočítají.

**Změna nastavení řady se starých dokladů netýká.** Režim a výchozí druh
platí jen pro doklady, které teprve vzniknou.

**Druh sám zaúčtování nemění.** Doklad s druhem se účtuje stejně jako bez
něj, dokud pro druh nezaložíš **pravidlo účtování** — třeba zálohy na
energie na 315 místo 311. Pravidla druhu vidíš na kartě druhu na záložce
**Účtování**; tlačítko **Přidat pravidlo** tam otevře pravidlo s vyplněným
druhem i syntetickým účtem pohledávky nebo závazku. Viz [Pravidla
účtování](pravidla-uctovani.md).

## Souvisí

- [Kód číselné řady a registrace DPH](kod-rady-a-registrace.md)
- [Pravidla účtování](pravidla-uctovani.md)
- [Co Shipard dnes neumí](../co-dnes-nejde.md)
