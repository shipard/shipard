---
title: Začít převod znovu
summary: Jak tlačítkem Začít znovu vrátit zdroj dat, do kterého převádíš z jiného systému, do čistého stavu a nechat ho z rozhodnutí znovu postavit — co se smaže, co zůstane, co se založí samo, kde je vidět průběh a co dělat, když se akce nedokončí.
keywords: [začít znovu, začít převod znovu, převod od začátku, začít od nuly, vyčistit zdroj dat, smazat převedená data, smazat data převodu, reset zdroje dat, resetovat zdroj dat, vymazat zdroj dat, čistý zdroj dat, opakovat převod, zkusit převod znovu, režim převodu, zdroj dat v režimu převodu, co zůstane po začít znovu, zůstanou rozhodnutí, zůstanou mapy, mapy po resetu, převod oblastí, záznamy se založí znovu, hotovo k převedení, převést vše po začít znovu, položky map červeně, cíl položky neexistuje, začíná se znovu, mazání dat, zakládání schématu, začít znovu se nedokončilo, zdroj dat může být neúplný, tlačítko začít znovu chybí, data z jiného způsobu, změna způsobu oblasti, výchozí data se doplní znovu, výchozí Shipardu, úloha na pozadí, úloha převodu, zdroje převodu, import dat, převod dat, převod z jiného systému]
related: [import-dat/kroky-a-oblasti.md, import-dat/nacteni-snimku.md, import-dat/prevodni-mustek.md, co-shipard-umi.md, co-dnes-nejde.md, doplnky.md]
modules: [imports.core]
---

# Začít převod znovu

Akce **Začít znovu** na stránce **Převod dat** (i v detailu zdroje převodu) vrátí zdroj dat, do
kterého převádíš, do čistého stavu. **Smaže všechna jeho data** — doklady,
osoby, položky, číselníky, účty i přílohy — a nechá jen to, co potřebuješ
k novému začátku. Co jsi v mapách rozhodl, zůstává, a akce podle toho na
konci sama znovu založí záznamy oblastí převodu.

Sekce **Import dat** je **doplněk** a vidí ji jen administrátor. Zapíná se
v **Nastavení aplikace → Aplikace → Doplňky** (viz
[Doplňky — zapnutí a vypnutí](../doplnky.md)).

## Kdy to potřebuješ

- Zkoušíš převod a chceš ho pustit znovu nad prázdným zdrojem dat.
- Ve zdroji dat zůstala data z dřívějších pokusů nebo z ručního zkoušení
  a nechceš je do převodu míchat.

Akce je jen pro zdroj dat **v režimu převodu** — tedy pro zdroj dat, který
je cílem převodu z jiného systému. Režim zapíná a po dokončení převodu
vypíná **správce serveru**; z aplikace to nejde.

## Co zůstane a co se smaže

**Zůstanou:**

- uživatelé a jejich přihlášení,
- nastavení zdroje dat,
- nastavení AI,
- vše ze sekce **Import dat**: zdroje převodu, jejich snímky, mapy
  s položkami a tvými rozhodnutími, oblasti převodu se způsobem a stavem
  a historie úloh.

**Smaže se všechno ostatní** — veškerá data zdroje dat včetně příloh.
Nejde to vrátit.

Zdroj dat se pak založí znovu **bez výchozích dat**: nejsou v něm jednotky,
druhy položek, číselné řady, účty ani saldokonta. Ta mají vzniknout
převodem.

**Založí se znovu samo:** záznamy oblastí plněných **Ze zdroje** — podle
rozhodnutí v mapách — a výchozí data oblastí plněných způsobem **Výchozí
Shipardu** (výchozí účtový rozvrh, saldokonta) i s vlastními záznamy,
kterým jsi v mapě zvolil **Založit v cíli**, a systémové účty, krok za
krokem, i v oblastech označených jako **Hotovo**. Nakonec se znovu
převedou **doklady** — jeden po druhém, takže u většího zdroje to trvá
nejdéle. Je to totéž, co dělá akce **Převést vše**; odemykat kvůli tomu
nic nemusíš.

**Tak se do dat promítne i změna způsobu oblasti.** Oblast ve stavu
**Data z jiného způsobu** — má záznamy převedené z původního systému, ale
teď se plní jinak — akce postaví v novém způsobu: staré záznamy zmizí
s ostatními daty a oblast dostane to, co jí nový způsob dává. Položky
její mapy pak rozhodneš znovu proti novým záznamům.

## Postup

1. Otevři **Import dat → Převod dat**.
2. V nabídce pod třemi tečkami vpravo nahoře zvol **Začít znovu**. (Stejné
   tlačítko má detail zdroje v **Import dat → Zdroje převodu**.)
3. V okně **Začít převod znovu** si přečti, kolik tabulek a přibližně
   kolik řádků se smaže.
4. Zaškrtni **Rozumím, že se data zdroje dat smažou** a potvrď tlačítkem
   **Začít znovu**.
5. Objeví se oznámení **Začít znovu běží na pozadí** a ve stavovém řádku
   dole štítek **Začíná se znovu**. Kliknutím na něj uvidíš fázi —
   **mazání dat**, **zakládání schématu**, **obnova map**, **převod
   oblastí** a **převod dokladů** (s počtem hotových dokladů) — a kdo
   a kdy akci spustil.
6. Stránka **Převod dat** se po dobu akce obnovuje sama a **Další krok**
   píše **Běží úloha: Začít znovu**. Výsledek je v detailu zdroje:
   v záložce **Přehled** je skupina **Poslední úloha** s úlohou **Začít
   znovu** a stavem **Hotovo**. Ve výsledku je počet smazaných tabulek,
   jak dopadla obnova map a kolik záznamů se v které oblasti založilo.
7. Zkontroluj karty kroků na stránce **Převod dat**: kroky, které byly
   hotové, mají být znovu **Hotovo**, a náhledy oblastí ukazují záznamy,
   které akce založila.

Akce trvá obvykle desítky sekund až minuty. **Zdroj dat je mezitím krátce
nepoužitelný** — ostatním uživatelům můžou obrazovky hlásit chybu. Spouštěj
ji, když ve zdroji dat nikdo nepracuje.

## Na co narazíš

**Akce Začít znovu se nenabízí.** Nabízí se jen ve zdroji dat
v režimu převodu, u zdroje převodu, který není zamčený, a když pro něj
neběží jiná úloha (například načítání snímku). Režim převodu zapíná
správce serveru.

**Bez zaškrtnutí se nic nestane.** Okno vrátí chybu **Potvrď, že rozumíš
tomu, že se data zdroje dat smažou** a nic se nesmaže.

**Oblasti jsou po akci Hotovo, k převedení.** Akce doběhla, ale záznamy
některých oblastí se nezaložily — obnova map se nepovedla, nebo převod
narazil na nález (výsledek úlohy to říká varováním). Navazující kroky do té
doby čekají. **Další krok** radí **Převést vše**: spusť ji hlavním
tlačítkem stránky, případně nejdřív **Obnovit mapy**. Oblasti kvůli tomu neodemykej —
jen tu, která hlásí konflikt. Viz
[Kroky a oblasti převodu](kroky-a-oblasti.md).

**Některé položky map jsou po akci červené.** Položka, která jen ukazovala
na záznam, který převod nezaložil (středisko nebo účet, který jsi založil
ručně), svůj cíl ztratila — seznam **Položky map** ho ukáže červeně. Takový
záznam sám znovu nevznikne: založ ho, nebo položce vyber jiný cíl. Totéž
platí pro oblasti plněné **Ručně**. Vlastní účet k výchozí osnově proto
nezakládej ručně — ve způsobu **Výchozí Shipardu** dej jeho položce
**Založit v cíli** a převod ho postaví znovu sám.

**Další krok říká „spustit Začít znovu ještě jednou“.** Akce se nedokončila
— selhala, nebo její proces zmizel (stav **Přerušeno**, například při
restartu serveru). **Zdroj dat může být neúplný**: část dat je smazaná
a zbytek ještě nemusí být založený. Spusť **Začít znovu** ještě jednou.
Když selže i podruhé, předej hlášku ze skupiny **Poslední úloha** správci
serveru.

**Další krok říká „obnovit mapy“.** Akce doběhla, jen se na jejím konci
nepovedlo obnovit mapy. Spusť **Obnovit mapy**. Zdroj bez snímku mapy
nemá — tam je dalším krokem načtení snímku.

**Dokud akce běží, nenačteš snímek** a naopak. Pro jeden zdroj běží nejvýš
jedna úloha; **Další krok** říká **Běží úloha: Začít znovu**.

**Běžící akci nejde zrušit.** Počkej, až doběhne.

**Výsledek je anglicky.** Souhrn úlohy ve skupině **Poslední úloha**
a v záložce **Úlohy** (počet smazaných tabulek, obnova map, počty po
oblastech) i hláška chyby jsou zatím jen anglicky.

## Souvisí

- [Kroky a oblasti převodu](kroky-a-oblasti.md)
- [Načtení nového snímku zdroje](nacteni-snimku.md)
- [Převodní můstek účtů](prevodni-mustek.md)
- [Co Shipard umí](../co-shipard-umi.md)
- [Co dnes nejde](../co-dnes-nejde.md)
