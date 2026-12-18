---
title: Převodní můstek účtů
summary: Jak si před převodem z jiného systému ověřit mapu účtů — report ukáže obraty starých účtů ve zvoleném období seskupené podle nového účtu, co zůstalo nezmapované nebo se nepřevádí a jestli součty sedí se zdrojem.
keywords: [převodní můstek, převodní můstek účtů, můstek účtů, mapa účtů, mapování účtů, staré účty, nové účty, starý účet na nový účet, obraty účtů, obraty starých účtů, kontrola mapy účtů, schválení mapy účtů, nezmapované účty, nezmapováno, nepřevádí se, nepřevádět, účet se nepřevádí, import dat, převod dat, převod z jiného systému, převod ze starého systému, účtový rozvrh při převodu, založí se, jen k řešení, export můstku, součty nesedí, obraty MD a D se nerovnají, konektor můstek nepodporuje]
related: [import-dat/kroky-a-oblasti.md, co-shipard-umi.md, co-dnes-nejde.md, doplnky.md]
modules: [imports.core]
---

# Převodní můstek účtů

Převodní můstek je report, nad kterým zkontroluješ a schválíš **mapu
účtů** před převodem z jiného systému. Ukazuje obraty starých účtů ve
zvoleném období seskupené podle **nového** účtu, na který je mapa posílá.
Najdeš ho v sekci **Import dat → Reporty → Převodní můstek účtů**.

Sekce **Import dat** je **doplněk** a vidí ji jen administrátor. Zapíná ho
správce serveru při zahájení převodu — na stránce **Nastavení aplikace →
Aplikace → Doplňky** je pak vidět jako spravovaný správcem serveru, bez
tlačítek (viz [Doplňky — zapnutí a vypnutí](../doplnky.md)).

## Kdy to potřebuješ

Převádíš účetnictví z jiného systému a v agendě **Položky map** jsi
rozhodoval, kam který starý účet patří. Než mapu účtů schválíš, chceš
vidět, co to udělá s čísly: které staré účty se sečtou na jeden nový, jaké
mají obraty a jestli někde nezůstal účet s obratem bez cíle.

## Postup

1. Otevři **Import dat → Reporty → Převodní můstek účtů**.
2. Zvol **Období** — rok, čtvrtletí nebo měsíc. Je to období z fiskálních
   roků v Shipardu; report podle něj vybere pohyby původního systému od
   prvního do posledního dne.
3. Projdi řádky. Tučný řádek je **nový účet** s jeho názvem a součtem
   obratů, pod ním jsou **staré účty**, které na něj mapa posílá, každý
   s obratem **MD**, **D** a zůstatkem. U starého účtu je i **Stav položky
   mapy** (**Schváleno**, **Navrženo**, **Nezmapováno**) a **Návrh** — jak
   návrh vznikl.
4. Nový účet s dovětkem **(založí se)** v Shipardu ještě není: vznikne, až
   návrh **Založit v cíli** schválíš a na oblasti **Účty** spustíš akci
   **Převést** (viz [Kroky a oblasti převodu](kroky-a-oblasti.md)).
5. Na konci jsou dvě skupiny, které nikam nevedou: **Nepřevádí se** (staré
   účty s rozhodnutím **Nepřevádět**) a **Nezmapováno** (účty bez
   rozhodnutí). Pod nimi je řádek **Celkem**.
6. Kliknutím na název starého účtu přejdeš na jeho položku v agendě
   **Položky map**, kde cíl změníš nebo návrh schválíš. Pak se k reportu
   vrať — období zůstane zvolené.
7. Když chceš vidět jen to, co ještě není hotové, přepni **Zobrazit** na
   **Jen k řešení**. Zmizí účty se schváleným převodem; zůstanou navržené,
   nezmapované a ty, které se nepřevádějí. Řádek **Celkem** pak sčítá jen
   to, co je vidět.
8. Tlačítkem **Export** si report uložíš jako **Excel (XLSX)** nebo **CSV**.

## Na co narazíš

**Varování nad tabulkou** znamená, že report něco našel. Zprávy jsou pod
tabulkou:

- **Nezmapované účty s obratem** — účty bez rozhodnutí, které v období mají
  pohyb. Řekne, kolik jich je a jaký mají obrat. Dokud zůstanou, převod by
  jejich pohyby neměl kam dát.
- **Účty označené „nepřevádět“ mají v období obrat** — účet, který se
  v období používal, se převádět má. Nejspíš jde o chybu mapy.
- **Účty převáděné na cíl, který ve zdroji dat není** — položka mapy
  ukazuje na účet, který v účtovém rozvrhu Shipardu neexistuje (smazaný
  nebo přečíslovaný). Oprav cíl v položce mapy.
- **Obraty MD a D zdroje se v období nerovnají** — to není chyba mapy, ale
  vada dat v původním systému. Report ji neopravuje, jen ohlásí.

**Report je prázdný** a píše, že zdroj byl přeskočen: zdroj převodu nemá
načtený snímek, chybí mu konektor, nebo konektor převodní můstek
nepodporuje. Snímek načítá a konektor doplňuje správce serveru.

**Všechno je v Nezmapováno** s názvem **V mapě účtů chybí**: mapy ještě
nebyly obnovené. V agendě **Zdroje převodu** spusť akci **Obnovit mapy**.

**Období nejde zvolit**, dokud Shipard nemá fiskální roky za dobu, kterou
chceš zkontrolovat.

**Report nic nemění.** Jen čte — rozhodnutí děláš v agendě **Položky map**.

**Při více zdrojích převodu** začíná každý svým nadpisem a má vlastní
řádek **Celkem**.

## Souvisí

- [Kroky a oblasti převodu](kroky-a-oblasti.md)
- [Co Shipard umí — Import dat](../co-shipard-umi.md)
- [Co Shipard dnes neumí](../co-dnes-nejde.md)
- [Doplňky — zapnutí a vypnutí](../doplnky.md)
