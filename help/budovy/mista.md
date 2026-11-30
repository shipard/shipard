---
title: Místa a obsazenost
summary: Jak v doplňku Budovy poznat ve stromu míst, co je pronajaté, od kdy a co je ve dvou smlouvách najednou, jak u místa najít jeho smlouvy a proč virtuální kancelář místo neobsazuje.
keywords: [obsazenost, obsazenost míst, obsazené místo, obsazená kancelář, volné místo, volná kancelář, pronajato, pronajato od, pronajato 2×, štítek pronajato, štítek u místa, kdo má místo pronajaté, kdo má kancelář, nájemce místa, nájemci místa, smlouvy místa, smlouvy u místa, záložka smlouvy, smlouvy budovy, smlouvy podlaží, místa v menu budovy, budovy místa, strom míst, virtuální kancelář, sídlo firmy, sídla na jedné adrese, překryv míst, dvě smlouvy na jedno místo, místo je ve dvou smlouvách, budoucí nájem, ukončená smlouva u místa]
related: [budovy/smlouvy.md, budovy/nastaveni.md, mista/mista-a-druhy-mist.md, co-dnes-nejde.md, co-shipard-umi.md, doplnky.md]
modules: [facility.buildings]
---

# Místa a obsazenost

Se zapnutým doplňkem **Budovy** ukazuje strom míst, které místo je
pronajaté, a detail místa má záložku **Smlouvy** se smlouvami, které se
ho týkají.

## Kdy to potřebuješ

Chceš vědět, jestli je kancelář volná a kdo ji má. Hledáš všechny smlouvy
v budově nebo na patře. Nebo zakládáš druhou virtuální kancelář na stejné
adrese a čekáš varování, které nepřišlo.

## Postup

**Kde místa najdeš**

V levém menu **Budovy → Místa**. Je to tentýž číselník jako
**Nastavení aplikace → Místa** — stejný strom, stejný detail, stejné
úpravy; v sekci **Budovy** ho máš jen po ruce vedle **Smluv**. Jak strom
ovládat a místa zakládat, popisuje
[Místa a druhy míst](../mista/mista-a-druhy-mist.md).

**Co říká štítek u místa**

Místo, které je ve smlouvě, má za názvem štítek. Volné místo nemá žádný.

| Štítek | Co znamená |
|---|---|
| **Pronajato** | Místo má dnes jednu platnou smlouvu |
| **Pronajato od 01.03.2027** | Dnes je volné, ale má smlouvu, která začne uvedeného dne. Když je budoucích smluv víc, ukazuje se ta nejbližší |
| **Pronajato 2×** | Místo je dnes ve dvou (nebo více) platných smlouvách najednou — zkontroluj, jestli je to záměr |

Štítek vidíš ve stromu, po **Zobrazit jako seznam** i v seznamu a taky
v hlavičce detailu místa. Počítají se smlouvy **V pořádku**
a **V opravě**, jejichž **Zahájení** a **Ukončení** zahrnuje dnešek;
smlouva bez **Ukončení** platí pořád.

**Smlouvy místa**

1. Klikni ve stromu na místo — vpravo se otevře jeho detail.
2. Přepni na záložku **Smlouvy**. Uvidíš **Číslo**, **Název**,
   **Nájemce**, **Platnost** a **Stav** každé smlouvy, která místo má.
3. Kliknutím na číslo nebo název smlouvu otevřeš.

U místa, které má pod sebou další místa (budova, podlaží), ukazuje
záložka i smlouvy všech míst pod ním a přibude sloupec **Místo** — které
místo z té budovy nebo patra smlouva má.

Smlouvy jsou seřazené: nahoře ty, které platí dnes, pod nimi budoucí, pak
koncepty a dole šedě ukončené, zrušené a ty, kterým už uplynulo
**Ukončení**. Smlouvy v koši v záložce nejsou.

## Na co narazíš

**Budova má pronajaté kanceláře, ale štítek nemá.** Štítek patří jen
místu, které je přímo ve smlouvě. Pronajatá kancelář neoznačí své patro
ani budovu a smlouva na celé patro neoznačí kanceláře na něm. Co je
v budově pronajaté, zjistíš rozbalením stromu nebo na záložce **Smlouvy**
v detailu budovy.

**Virtuální kancelář místo neobsazuje.** Smlouva typu **Virtuální
kancelář** je na budově nebo areálu jen kvůli adrese — sídel na jedné
adrese může být libovolně. Budova proto kvůli ní štítek **Pronajato**
nedostane a dvě virtuální kanceláře na stejné budově ani virtuální
kancelář vedle jiné smlouvy varování o překryvu nevyvolají. V záložce
**Smlouvy** u budovy virtuální kanceláře vidíš.

**Koncept místo neobsazuje.** Dokud smlouvu nepotvrdíš (**V pořádku**),
štítek se u místa neukáže; v záložce **Smlouvy** koncept je.

**Smlouva je V pořádku, ale místo je volné.** Smlouvě už uplynulo
**Ukončení** — místo neobsazuje, i když jsi ji ještě neukončil. V záložce
**Smlouvy** je dole šedě. Doběhlou smlouvu **Ukonči** (viz
[Smlouvy](smlouvy.md)).

**Pronajato 2×.** Stejné místo mají dnes dvě platné smlouvy. Na totéž tě
Shipard upozorňuje při ukládání smlouvy větou „… je i ve smlouvě …“.
Někdy je to záměr (sdílená kancelář), jindy překlep v místě nebo datu —
obě smlouvy najdeš v záložce **Smlouvy** místa.

**Záložka Smlouvy u místa chybí.** Místo ani žádné místo pod ním není
v žádné smlouvě.

**Strom je v sekci Budovy rozbalený jinak než v Nastavení.** Co máš
rozbalené, si Shipard pamatuje zvlášť pro **Budovy → Místa** a zvlášť pro
**Nastavení aplikace → Místa**.

**Jen volná místa nevyfiltruješ.** Filtr volných míst ani přehled
obsazenosti v čase zatím nejsou (viz
[Co Shipard dnes neumí](../co-dnes-nejde.md)).

**Místa v menu Budovy nejsou.** Doplněk **Budovy** není zapnutý —
administrátor ho zapne v **Nastavení aplikace → Aplikace → Doplňky** (viz
[Doplňky](../doplnky.md)). Bez doplňku místa najdeš jen v **Nastavení
aplikace → Místa**, bez štítků a bez záložky **Smlouvy**.

## Souvisí

- [Smlouvy](smlouvy.md)
- [Druhy smluv a číslování](nastaveni.md)
- [Místa a druhy míst](../mista/mista-a-druhy-mist.md)
- [Co Shipard dnes neumí](../co-dnes-nejde.md)
