---
title: Načtení nového snímku zdroje
summary: Jak v detailu zdroje převodu načíst nový snímek původního systému tlačítkem — co se děje na pozadí, kde je vidět průběh a výsledek a co dělat, když načtení selže.
keywords: [načtení snímku, načíst nový snímek, nový snímek zdroje, snímek zdroje převodu, stažení snímku, stáhnout snímek, aktualizovat snímek, obnovit data ze starého systému, načíst data z původního systému, jen přílohy, stažení příloh, přílohy snímku, ověřit spojení, kontrola spojení se zdrojem, úloha na pozadí, úloha převodu, úlohy převodu, průběh načítání, stavový řádek načítání snímku, načítání snímku běží, poslední úloha, úloha selhala, načtení selhalo, úloha přerušena, přerušeno, zrušit načítání, napojení na vzdálený zdroj, párování zdroje, tlačítko načíst nový snímek chybí, zdroje převodu, import dat, převod dat, převod z jiného systému]
related: [import-dat/zacit-znovu.md, import-dat/prevodni-mustek.md, co-shipard-umi.md, co-dnes-nejde.md, doplnky.md]
modules: [imports.core]
---

# Načtení nového snímku zdroje

**Snímek** je kopie databáze původního systému, ze které Shipard při
převodu čte. Nový snímek načteš tlačítkem v detailu zdroje převodu —
bez příkazové řádky. Načtení běží na pozadí, takže můžeš mezitím
pracovat dál.

Sekce **Import dat** je **doplněk** a vidí ji jen administrátor. Zapíná se
v **Nastavení aplikace → Aplikace → Doplňky** (viz
[Doplňky — zapnutí a vypnutí](../doplnky.md)).

## Kdy to potřebuješ

- Zdroj převodu ještě žádný snímek nemá a **Další krok** v jeho detailu
  říká **načíst snímek**.
- Původní systém žije dál a chceš převod připravovat nad čerstvými daty.
- Poslední načtení selhalo, nebo snímku chybějí přílohy.

## Postup

1. Otevři **Import dat → Zdroje převodu** a vyber zdroj.
2. Chceš-li si nejdřív ověřit, že se Shipard se zdrojem spojí, klikni na
   **Ověřit spojení**. Odpověď přijde hned: buď **Spojení se zdrojem
   funguje**, nebo důvod, proč ne.
3. Klikni na **Načíst nový snímek**.
4. V poli **Co načíst** zvol:
   - **Celý snímek s přílohami** — nová kopie databáze i soubory příloh,
   - **Jen přílohy aktivního snímku** — jen dotáhne soubory příloh
     k snímku, který už máš. Tahle volba je v nabídce, jen když zdroj
     aktivní snímek se seznamem příloh má.
5. Potvrď tlačítkem **Načíst**. Objeví se oznámení **Načítání snímku běží
   na pozadí** a ve stavovém řádku dole štítek **Načítání snímku**
   (u volby jen příloh **Načítání příloh**).
6. Kliknutím na štítek uvidíš zdroj, fázi (například **stahování příloh**),
   kdo a kdy načtení spustil a při stahování i kolik je staženo. Tlačítko
   **Otevřít zdroj převodu** tě vrátí do detailu zdroje.
7. Až štítek zmizí, otevři detail zdroje znovu. V záložce **Přehled** je
   skupina **Poslední úloha** se stavem **Hotovo** a výsledkem — snímek
   a stav příloh.

Po novém snímku se **mapy obnoví samy**, akci **Obnovit mapy** spouštět
nemusíš. Co jsi v mapách už rozhodl, zůstává. U volby **Jen přílohy
aktivního snímku** se mapy neobnovují — snímek se nemění.

Načtení může trvat **desítky minut**, podle velikosti zdroje a příloh.
Stránku nemusíš nechávat otevřenou.

## Na co narazíš

**Tlačítko Načíst nový snímek v detailu není.** Nabízí se jen u zdroje,
který je napojený na vzdálený zdroj, není zamčený a právě se nenačítá.
Napojení nastavuje **správce serveru** — z aplikace to nejde. U zdroje
bez napojení to **Další krok** říká a snímek do té doby načítá správce
serveru ručně.

**Dokud načtení běží, druhé nespustíš.** Pro jeden zdroj běží nejvýš
jedna úloha. **Další krok** v detailu říká **Běží úloha: Načtení snímku**
a tlačítko se vrátí, až úloha skončí. Stejně načtení blokuje běžící akce
**Začít znovu** (viz [Začít převod znovu](zacit-znovu.md)).

**Načtení selhalo.** Štítek ze stavového řádku jen zmizí — chybu tam
nehledej. Je v detailu zdroje: **Další krok** říká **načíst snímek
znovu** a proč to nevyšlo, skupina **Poslední úloha** má stav
**Selhala**. Dosavadní snímek zůstal, jak byl. Když je důvod ve spojení
se zdrojem, zkus **Ověřit spojení** a pak načtení spusť znovu; když ne,
předej hlášku správci serveru.

**Stav Přerušeno.** Úloha neskončila — proces, který ji dělal, zmizel
(například restart serveru). Nic se tím nepokazilo, spusť načtení znovu.
Shipard to pozná až zhruba půl minuty po spuštění; do té doby úlohu
ukazuje jako běžící.

**Stav Hotovo, ale přílohy neúplné.** Nový snímek platí, jen se nestáhly
všechny soubory příloh. Spusť **Načíst nový snímek** s volbou **Jen
přílohy aktivního snímku**.

**Průběh se neposouvá plynule.** Štítek se obnovuje zhruba jednou za
minutu. Při opakovaném stahování příloh, které už na serveru jsou,
navíc k sto procentům nedojde — počítají se jen nově stažená data.

**Běžící načtení nejde zrušit.** Počkej, až doběhne.

**Historie.** Všechna načtení zdroje — i ta, která spustil správce serveru
z příkazové řádky — jsou v záložce **Úlohy**: začátek, co se načítalo,
stav, kdo to spustil, jak dlouho to trvalo a výsledek nebo chyba.

## Souvisí

- [Začít převod znovu](zacit-znovu.md)
- [Převodní můstek účtů](prevodni-mustek.md)
- [Co Shipard umí](../co-shipard-umi.md)
- [Co Shipard dnes neumí](../co-dnes-nejde.md)
- [Doplňky — zapnutí a vypnutí](../doplnky.md)
