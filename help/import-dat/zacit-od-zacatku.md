---
title: Začít převod od začátku
summary: Jak akcí Začít od začátku vrátit zdroj dat, do kterého převádíš z jiného systému, do stavu hned po načtení snímku — zahodit všechna rozhodnutí převodu i data zdroje dat; co zůstane, kde je vidět průběh, čím převod pokračuje a co dělat, když se akce nedokončí.
keywords: [začít od začátku, začít převod od začátku, začínám převod od začátku, začít znovu, začít převod znovu, převod od začátku, začít od nuly, úplně od začátku, zahodit rozhodnutí, zahodit rozhodnutí převodu, zahození rozhodnutí, smazat rozhodnutí, smazat mapy, zrušit všechna rozhodnutí, rozhodovat mapy znovu, zrušit mapování, vrátit převod na začátek, převod znovu od úvodního nastavení, smazat návrhy AI, návrhy AI pryč, návrhy AI stály peníze, zrušit první převáděný rok, jiný první převáděný rok, smazat parametry nastavení z převodu, zrušit způsoby oblastí, zrušit hotovo, odemknout všechny oblasti, vyčistit zdroj dat, smazat převedená data, reset zdroje dat, resetovat zdroj dat, čistý zdroj dat, opakovat převod, režim převodu, zdroj dat v režimu převodu, zůstanou snímky, snímek zůstane, nic se znovu nestahuje, začít od začátku se nedokončilo, zdroj dat může být neúplný, tlačítko začít od začátku chybí, úloha na pozadí, úloha převodu, zdroje převodu, import dat, převod dat, převod z jiného systému]
related: [import-dat/prestavet-z-rozhodnuti.md, import-dat/kroky-a-oblasti.md, import-dat/nacteni-snimku.md, co-shipard-umi.md, co-dnes-nejde.md, doplnky.md]
modules: [imports.core]
---

# Začít převod od začátku

Akce **Začít od začátku** na stránce **Převod dat** (i v detailu zdroje
převodu) vrátí zdroj převodu do stavu **hned po načtení snímku**: zahodí
**všechna rozhodnutí převodu** — mapy s položkami a návrhy, způsoby
oblastí, označení **Hotovo**, rozsah převodu, první převáděný rok i parametry
**Nastavení**, které převod nastavil — a **smaže data zdroje dat**. Tím se
liší od akce [Přestavět z rozhodnutí](prestavet-z-rozhodnuti.md), která
data smaže také, ale rozhodnutí nechá a cíl z nich postaví znovu. Snímky
a přílohy zůstávají, nic se znovu nestahuje. Převod pak začne výběrem,
co převést.

Sekce **Import dat** je **doplněk** a vidí ji jen administrátor. Zapíná ho
správce serveru při zahájení převodu — na stránce **Nastavení aplikace →
Aplikace → Doplňky** je pak vidět jako spravovaný správcem serveru, bez
tlačítek (viz [Doplňky — zapnutí a vypnutí](../doplnky.md)).

## Kdy to potřebuješ

- Rozhodnutí v mapách a způsoby oblastí jsou tak rozpracované nebo
  zkušební, že je snazší rozhodnout všechno znovu než je opravovat.
- Chceš převod postavit na jiném prvním převáděném roce nebo s jiným
  způsobem plnění od prvního kroku a dosavadní rozhodnutí ti k tomu
  nejsou k ničemu.
- Chceš si převod projít od úvodního nastavení ještě jednou, s čistými
  mapami.

Akce je jen pro zdroj dat **v režimu převodu** — tedy pro zdroj dat, který
je cílem převodu z jiného systému. Režim zapíná **správce serveru** a po
dokončení převodu zdroj dat převede do ostrého provozu; z aplikace to
nejde. V ostrém provozu už akce není — data ostrého zdroje dat smazat
nejde (viz [Zkušební režim a ostrý provoz](../zkusebni-rezim.md)).

Když chceš jen pustit převod nad prázdným zdrojem dat znovu a rozhodnutí
si nechat, použij [Přestavět z rozhodnutí](prestavet-z-rozhodnuti.md).

## Co se zahodí a co zůstane

| Zahodí se | Zůstane |
|---|---|
| všechny mapy zdroje s položkami — schválená rozhodnutí, ruční cíle i návrhy, včetně návrhů AI | snímky a přílohy — nic se znovu nestahuje |
| způsoby oblastí a označení **Hotovo** — oblasti jsou zase **Nerozhodnuto** | párování zdroje se vzdáleným zdrojem |
| **První převáděný rok** | historie úloh |
| parametry **Nastavení**, které převod nastavil z oblastí nastavení (**Parametry zdroje dat**, **Parametry osnovy**) a podle způsobu oblasti | uživatelé a jejich přihlášení |
| všechna data zdroje dat — doklady, osoby, položky, číselníky, účty i přílohy | ostatní nastavení zdroje dat a nastavení AI |

Nejde to vrátit. **Návrhy AI** jsou pryč nenávratně — jejich vytvoření
stálo peníze a akce je nevrátí.

Zdroj dat se pak založí znovu **bez výchozích dat** — jako hned po načtení
snímku: nejsou v něm jednotky, druhy položek, číselné řady, účty ani
saldokonta. Mapy se neobnovují a nic se nepřevádí; to všechno přijde až
s výběrem, co převést, a s kroky převodu.

## Postup

1. Otevři **Import dat → Převod dat**.
2. V nabídce pod třemi tečkami vpravo nahoře zvol **Začít od začátku**.
   (Stejné tlačítko má detail zdroje v **Import dat → Zdroje převodu**.)
3. V okně **Začít převod od začátku** si přečti poznámky:
   - **co se zahodí** — s počty: kolik je schválených položek map, návrhů
     AI, způsobů oblastí, označení **Hotovo** a parametrů Nastavení
     z oblastí nastavení, a že se zahodí rozsah převodu s prvním
     převáděným rokem. Jsou-li
     v mapách návrhy AI, okno dodá *Návrhy AI se zahodí také — jejich
     vytvoření stálo peníze.*;
   - **co se smaže** — kolik tabulek a přibližně kolik řádků, tedy všechna
     data zdroje dat;
   - **co zůstane** — snímky a přílohy (nic se znovu nestahuje), párování
     zdroje, historie úloh, uživatelé, ostatní nastavení zdroje dat a AI;
   - že převod pak začne výběrem, co převést, a že akce běží na pozadí
     a zdroj dat je mezitím krátce nepoužitelný.
4. Zaškrtni **Rozumím, že se data zdroje dat i rozhodnutí převodu smažou**
   a potvrď tlačítkem **Začít od začátku**.
5. Objeví se oznámení **Začít od začátku běží na pozadí** a ve stavovém
   řádku dole štítek **Začínám převod od začátku**. Kliknutím na něj
   uvidíš fázi — **zahození rozhodnutí**, **mazání dat** a **zakládání
   schématu** — a kdo a kdy akci spustil.
6. Stránka **Převod dat** se po dobu akce obnovuje sama a **Další krok**
   píše **Běží úloha: Začít od začátku**. Výsledek je v detailu zdroje:
   v záložce **Přehled** je skupina **Poslední úloha** s úlohou **Začít od
   začátku** a stavem **Hotovo**; všechny úlohy zdroje jsou v záložce
   **Úlohy**. Ve výsledku je, kolik map a položek (a z nich návrhů AI) se
   zahodilo, kolik oblastí se vrátilo na začátek, že se zrušil první rok,
   kolik parametrů Nastavení se smazalo a kolik tabulek se smazalo.
7. Pokračuj tlačítkem **Co chci převést** — **Další krok** na stránce
   **Převod dat** ho nabízí jako hlavní. Vybereš, co převést a od kterého
   roku, mapy se založí znovu a převod jde dál od prvního kroku, bez
   dřívějších rozhodnutí (viz
   [Kroky a oblasti převodu](kroky-a-oblasti.md#co-chci-převést-výběr-rozsahu)).

Akce trvá obvykle desítky sekund. **Zdroj dat je mezitím krátce
nepoužitelný** — ostatním uživatelům můžou obrazovky hlásit chybu. Spouštěj
ji, když ve zdroji dat nikdo nepracuje.

## Na co narazíš

**Akce Začít od začátku se nenabízí.** Nabízí se jen ve zdroji dat
v režimu převodu, u zdroje převodu, který není zamčený, a když pro něj
neběží jiná úloha (například načítání snímku nebo přestavba
z rozhodnutí). Režim převodu zapíná správce serveru.

**Bez zaškrtnutí se nic nestane.** Okno vrátí chybu **Potvrď, že rozumíš
tomu, že se data zdroje dat i rozhodnutí převodu smažou** a nic se
nesmaže.

**Další krok říká „spustit Začít od začátku ještě jednou“.** Akce se
nedokončila — selhala, nebo její proces zmizel (stav **Přerušeno**,
například při restartu serveru). **Zdroj dat může být neúplný.** Spusť
**Začít od začátku** ještě jednou. Co přitom je a není ztracené, záleží
na fázi, ve které se akce zastavila:

- selhalo už **zahození rozhodnutí** (první fáze) — nic se nesmazalo,
  rozhodnutí i data zůstávají, jak byly;
- selhalo **mazání dat** nebo **zakládání schématu** — rozhodnutí jsou už
  pryč a data mohou být smazaná jen zčásti; opakované spuštění doběhne
  a nic dalšího neztratíš.

Když selže i podruhé, předej hlášku ze skupiny **Poslední úloha** správci
serveru.

**Návrhy AI jsou nenávratně pryč.** Akce zahodí i návrhy, které v mapách
vytvořila AI — jejich vytvoření stálo peníze a akce je nevrátí. Okno před
spuštěním říká, kolik jich je. Když chceš rozhodnutí v mapách zachovat
a jen postavit data znovu, použij místo toho **Přestavět z rozhodnutí**
(viz [Přestavět převod z rozhodnutí](prestavet-z-rozhodnuti.md)).

**Dokud akce běží, nenačteš snímek** a naopak. Pro jeden zdroj běží nejvýš
jedna úloha; **Další krok** říká **Běží úloha: Začít od začátku**.

**Běžící akci nejde zrušit.** Počkej, až doběhne.

**Výsledek je anglicky.** Souhrn úlohy ve skupině **Poslední úloha**
a v záložce **Úlohy** (počty zahozených map, položek a návrhů, oblastí,
parametrů a smazaných tabulek) i hláška chyby jsou zatím jen anglicky.

## Souvisí

- [Přestavět převod z rozhodnutí](prestavet-z-rozhodnuti.md)
- [Kroky a oblasti převodu](kroky-a-oblasti.md)
- [Načtení nového snímku zdroje](nacteni-snimku.md)
- [Co Shipard umí](../co-shipard-umi.md)
- [Co dnes nejde](../co-dnes-nejde.md)
- [Doplňky — zapnutí a vypnutí](../doplnky.md)
