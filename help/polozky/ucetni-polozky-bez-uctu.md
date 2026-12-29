---
title: Účetní položky bez účtu
summary: Jak najít účetní položky, které nemají účet, a jak jim ho doplnit výběrem přímo v řádku seznamu, bez otevírání položky.
keywords: [účetní položky bez účtu, účetní položka bez účtu, položky bez účtu, položka bez účtu, položka nemá účet, doplnit účet položky, doplnit účty položek, nastavit účet položce, účet položky, účet účetní položky, filtr účetní bez účtu, filtr účet, položky jako tabulka, zobrazit jako tabulku, výběr účtu v řádku, vyber účet, hromadně doplnit účty, doklad se nezaúčtuje, chybí účet položky, položky po převodu bez účtu]
related: [polozky/zalozeni-polozky.md, import-dat/jednotlive-oblasti.md, import-dat/kroky-a-oblasti.md, import-dat/prestavet-z-rozhodnuti.md, co-dnes-nejde.md]
modules: [economy.accounting]
---

# Účetní položky bez účtu

Položka typu **Účetní položka** říká, na který účet se řádek dokladu
zaúčtuje. Když účet nemá, doklad s ní se nezaúčtuje správně. Položky bez
účtu najdeš jedním filtrem a účet jim doplníš přímo v seznamu.

## Kdy to potřebuješ

- Po převodu z jiného systému, když jsi převáděl položky bez dokladů —
  položky se tehdy převedou i bez účtu.
- Kdykoli chceš zkontrolovat, že každá účetní položka účet má.

## Postup

1. Otevři **Položky**.
2. Klikni na **+ Filtr**, vyber **Účet** a zvol **Účetní bez účtu**.
   V seznamu zůstanou jen účetní položky bez účtu ve stavu **Koncept**,
   **V pořádku** nebo **V opravě**.
3. Přepni seznam tlačítkem **Zobrazit jako tabulku**. Tabulka má sloupce
   **Kód**, **Název**, **Druh**, **Cena** a **Účet**.
4. Ve sloupci **Účet** klikni na **Vyber účet**, napiš číslo nebo název
   účtu a vyber ho. Účet se uloží hned — položku neotevíráš.
5. Pokračuj dalším řádkem. Řádek po výběru v seznamu zůstává, i když už
   filtru neodpovídá; zmizí, až seznam obnovíš nebo změníš filtr.

**Jen klávesnicí.** Klávesou Tab přejdi na výběr, Enter ho otevře, psaním
hledáš, šipkami vybíráš a Enter potvrdí. Po výběru skočí kurzor na další
řádek, který účet ještě nemá.

Jedné položce nastavíš účet i z jejího detailu tlačítkem **Nastavit
účet**, nebo v jejím formuláři v sekci **Účetnictví**.

## Na co narazíš

**Sloupec Účet je u některých položek jen text.** Výběr má jen účetní
položka, kterou jde uložit — ne položka v archivu nebo v koši a ne
položka jiného typu (služba, zásoba). Ty účet nenesou.

**Účet nejde vybrat.** Nabízejí se jen analytické účty. Syntetický účet
a účet v archivu Shipard odmítne — pod výběrem napíše proč a vrátí
původní hodnotu.

**Filtr Účet ani sloupec Účet nevidím.** Zdroj dat nemá zapnuté
účetnictví; položky pak účet nenesou.

**Po převodu z jiného systému.** Totéž nabízí stránka **Import dat →
Převod dat** na kartě **Doplnit účty položek** — navíc se sloupcem **Účet
ve starém systému**, podle kterého poznáš, kam položka patřila (viz
[Jednotlivé oblasti převodu](../import-dat/jednotlive-oblasti.md#doplnit-účty-položek)).
Dokud převod běží, platí: účet doplněný takhle ručně nepřežije
[Přestavět z rozhodnutí](../import-dat/prestavet-z-rozhodnuti.md).

## Souvisí

- [Založení položky](zalozeni-polozky.md)
- [Kroky a oblasti převodu](../import-dat/kroky-a-oblasti.md)
- [Co dnes nejde](../co-dnes-nejde.md)
