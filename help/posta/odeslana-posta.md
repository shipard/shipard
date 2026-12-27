---
title: Odeslaná pošta
summary: Kde najdeš všechno, co z Shipardu odešlo e-mailem — komu, kdy, s jakými přílohami a jak odeslání dopadlo; jak zprávu odeslat znovu, archivovat nebo smazat.
keywords: [odeslaná pošta, odeslané zprávy, odeslané e-maily, co odešlo, komu jsem poslal fakturu, kdy odešla faktura, historie odeslání, odeslat znovu, poslat znovu, zpráva ve frontě, ve frontě, neodesláno, odesláno, nezjištěno, stav odeslání, pokusy o odeslání, archivovat zprávu, smazat odeslanou zprávu, obnovit zprávu, přílohy odeslané zprávy, sekce odeslaná pošta u dokladu, zachyceno neodesláno, přesměrováno, pošta je zachycená, pošta je přesměrovaná, testovací server neposílá poštu, pojistka pošty, štítek pojistka pošty, stavový řádek, zprávy ze starého shipardu, importovaná zpráva, import odeslané pošty, spuštěno import, chybí tlačítko odeslat znovu, zpráva bez příjemce]
related: [faktury-vydane/odeslani-faktury.md, faktury-vydane/odesilatel-faktur.md, posta/prijem-posty.md, co-dnes-nejde.md]
---

# Odeslaná pošta

**Odeslaná pošta** je přehled zpráv, které z Shipardu odešly — dnes jsou to
doklady poslané odběratelům. U každé vidíš příjemce, text, přílohy a stav
odeslání.

## Kdy to potřebuješ

Chceš vědět, jestli a komu faktura odešla. Nebo ji potřebuješ poslat znovu
ve stejné podobě.

## Postup

**Zprávy jednoho dokladu:** otevři detail dokladu (třeba v **Prodej →
Faktury vydané**). Pod přehledem dokladu je sekce **Odeslaná pošta** —
u každé zprávy datum, příjemci, stav a náhledy příloh. Kliknutím na řádek
zprávy otevřeš její formulář.

**Všechny zprávy:** otevři **Odeslaná pošta** v menu, hned pod **Došlou
poštou**. V seznamu je předmět, osoba a adresy příjemce, doklad, ke kterému
zpráva patří, a stav odeslání. Hledat jde podle předmětu, adresy, dokladu
i osoby. Tlačítko **Otevřít záznam** v detailu zprávy tě dovede k dokladu.

**Odeslat znovu:** otevři zprávu a dej **Odeslat znovu**. Odejde stejná
zpráva — stejní příjemci, stejný text, stejné přílohy.

**Archivovat nebo smazat:** ve formuláři zprávy dej **Archivovat** nebo
**Smazat**. Zpráva zmizí ze sekce u dokladu; v přehledu ji najdeš na
záložce **Archiv** nebo **Koš** a tlačítkem **Obnovit** ji vrátíš.

## Stav odeslání

| Stav | Co znamená |
|---|---|
| **Odesláno** | Poštovní server zprávu převzal |
| **Ve frontě** | Zpráva čeká na odeslání; Shipard to zkouší opakovaně, několik hodin |
| **Neodesláno** | Odeslat se nepodařilo ani po opakování; důvod je u zprávy |
| **Nezjištěno** | Zpráva převzatá ze starého Shipardu, u které starý systém nezaznamenal adresu příjemce; jestli a kam odešla, Shipard neví. V poli **Komu** je „—“ |

Ve formuláři zprávy je pod stavem rozbalovací seznam **Pokusy o odeslání**
s časem a odpovědí poštovního serveru.

## Na co narazíš

**Zprávu nejde upravit.** Je to záznam o tom, co odešlo — předmět, text,
příjemce ani přílohy změnit nejde. Když potřebuješ poslat něco jiného nebo
jinam, dej u dokladu znovu **Odeslat**; vznikne nová zpráva.

**Odeslat znovu je neaktivní.** Zpráva právě čeká ve frontě, nebo je
v archivu či koši — tu nejdřív **Obnov**.

**Zprávy ze starého Shipardu.** Pošta odeslaná ze starého Shipardu se při
přechodu přenáší sem — v detailu zprávy má **Spuštěno: Import**. Vidíš
u ní předmět, text, příjemce, přílohy a čas odeslání jako u ostatních.
Odesílatele starý systém neukládal, proto je dopočítaný podle tehdejšího
nastavení. Takovou zprávu **znovu odeslat nejde** — tlačítko **Odeslat
znovu** u ní není a místo něj je poznámka; když ji potřebuješ poslat,
dej u dokladu **Odeslat** a vznikne nová zpráva. Zprávy, u kterých starý
systém nezaznamenal příjemce, mají stav **Nezjištěno**.

**V přehledu není tlačítko Přidat.** Zprávy vznikají jen odesláním dokladu.
Napsat z Shipardu samostatný e-mail zatím nejde.

**„Odesláno“ neznamená „doručeno“.** Shipard ví, že zprávu převzal
poštovní server; jestli ji příjemce dostal a přečetl, nezjistí.

**Zprávu nejde odstranit nadobro.** **Smazat** ji přesune do **Koše**,
odkud jde obnovit.

**U zprávy je štítek „Zachyceno — neodesláno“ nebo „Přesměrováno na …“.**
Pracuješ na testovacím nebo vývojovém serveru: pošta tam nejde skutečným
příjemcům, aby se při zkoušení nic neposlalo zákazníkům. Stejně se chová
zdroj dat, do kterého se právě převádějí data z jiného systému (ve
stavovém řádku je položka **Převod dat**) — dokud převod neskončí, pošta
z něj neodchází, pokud ji správce pro tento zdroj dat výslovně nenastavil.
Zpráva má stav
**Odesláno**, ale buď neodešla vůbec, nebo odešla jen na adresu ze štítku
(štítek **Příjemci omezeni pojistkou** znamená, že odešla jen části
příjemců). Upozorňuje na to i štítek **Pojistka pošty** ve stavovém řádku
u spodního okraje okna — po kliknutí řekne, co se s poštou děje a proč
(na telefonu je místo řádku ikona s tečkou v horní liště) — a žlutá hláška
v okně **Odeslat e-mailem**. V ostrém provozu se štítek ani hláška neobjeví.
Zpráva zachycená během převodu se po jeho skončení sama neodešle — ani
ta, která při skončení převodu ještě čekala na odeslání. Co má příjemce
dostat, pošli znovu akcí **Odeslat znovu**.

## Souvisí

- [Odeslání faktury e-mailem](../faktury-vydane/odeslani-faktury.md) — jak zpráva vznikne
- [Z jaké adresy faktury odcházejí](../faktury-vydane/odesilatel-faktur.md) — odesílatel
- [Příjem pošty](prijem-posty.md) — pošta, která přichází
