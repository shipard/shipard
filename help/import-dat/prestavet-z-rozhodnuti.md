---
title: Přestavět převod z rozhodnutí
summary: Jak akcí Přestavět z rozhodnutí smazat data zdroje dat, do kterého převádíš z jiného systému, a nechat ho z dosavadních rozhodnutí převodu znovu postavit — co zůstane, co se smaže, co se založí samo, kde je vidět průběh a co dělat, když se akce nedokončí.
keywords: [přestavět z rozhodnutí, přestavět převod, přestavět převod z rozhodnutí, přestavba z rozhodnutí, přestavba převodu, přestavuji z rozhodnutí, postavit cíl znovu z rozhodnutí, začít znovu, začít převod znovu, převod od začátku, začít od nuly, vyčistit zdroj dat, smazat převedená data, smazat data převodu, reset zdroje dat, resetovat zdroj dat, vymazat zdroj dat, čistý zdroj dat, opakovat převod, zkusit převod znovu, převést znovu všechno, promítnout změnu rozhodnutí do dokladů, režim převodu, zdroj dat v režimu převodu, co zůstane po přestavbě, zůstanou rozhodnutí, zůstanou mapy, mapy po resetu, převod oblastí, záznamy se založí znovu, hotovo k převedení, převést vše po přestavbě, položky map červeně, cíl položky neexistuje, mazání dat, zakládání schématu, přestavět se nedokončilo, zdroj dat může být neúplný, tlačítko přestavět chybí, data z jiného způsobu, změna způsobu oblasti, výchozí data se doplní znovu, výchozí Shipardu, úloha na pozadí, úloha převodu, zdroje převodu, import dat, převod dat, převod z jiného systému, cíl neexistuje, položky bez cíle, položky map po přestavbě, červené položky map, položka ztratila cíl]
related: [import-dat/zacit-od-zacatku.md, import-dat/kroky-a-oblasti.md, import-dat/jednotlive-oblasti.md, import-dat/nacteni-snimku.md, import-dat/prevodni-mustek.md, co-shipard-umi.md, co-dnes-nejde.md, doplnky.md]
modules: [imports.core]
---

# Přestavět převod z rozhodnutí

Akce **Přestavět z rozhodnutí** na stránce **Převod dat** (i v detailu
zdroje převodu) **smaže všechna data** zdroje dat, do kterého převádíš —
doklady, osoby, položky, číselníky, účty i přílohy — a z toho, co jsi
v převodu rozhodl, ho postaví znovu. Rozhodnutí v mapách, způsoby
oblastí, označení **Hotovo** i první převáděný rok zůstávají; akce podle
nich na konci sama znovu založí záznamy oblastí převodu a převede doklady.

> **Chceš začít úplně od začátku** — zahodit i rozhodnutí a rozhodovat
> mapy znovu? To dělá jiná akce:
> [Začít převod od začátku](zacit-od-zacatku.md).

Sekce **Import dat** je **doplněk** a vidí ji jen administrátor. Zapíná ho
správce serveru při zahájení převodu — na stránce **Nastavení aplikace →
Aplikace → Doplňky** je pak vidět jako spravovaný správcem serveru, bez
tlačítek (viz [Doplňky — zapnutí a vypnutí](../doplnky.md)).

## Kdy to potřebuješ

- Změnil jsi rozhodnutí (položku mapy, způsob oblasti) nebo přišel nový
  snímek a změna se má promítnout i do záznamů, které převod už založil —
  převedené doklady se jinak nepřepisují.
- Zkoušíš převod a chceš ho pustit znovu nad prázdným zdrojem dat, ale
  rozhodnutí v mapách si chceš nechat.
- Ve zdroji dat zůstala data z dřívějších pokusů nebo z ručního zkoušení
  a nechceš je do převodu míchat.

Akce je jen pro zdroj dat **v režimu převodu** — tedy pro zdroj dat, který
je cílem převodu z jiného systému. Režim zapíná **správce serveru** a po
dokončení převodu zdroj dat převede do ostrého provozu; z aplikace to
nejde. V ostrém provozu už akce není — data ostrého zdroje dat smazat
nejde (viz [Zkušební režim a ostrý provoz](../zkusebni-rezim.md)).

## Co zůstane a co se smaže

**Zůstanou:**

- **rozhodnutí převodu**: mapy s položkami a tvými rozhodnutími, způsoby
  oblastí, označení **Hotovo**, rozsah převodu, první převáděný rok
  a začátek používaného období — z nich se cíl postaví znovu, i v oblastech
  označených Hotovo,
- vše ostatní ze sekce **Import dat**: zdroje převodu, jejich snímky
  a historie úloh,
- uživatelé a jejich přihlášení,
- nastavení zdroje dat,
- nastavení AI.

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

Rozhodnutí akce **nezahazuje**. Když chceš zahodit i je, použij místo ní
**Začít od začátku** (viz [Začít převod od začátku](zacit-od-zacatku.md)).

## Postup

1. Otevři **Import dat → Převod dat**.
2. V nabídce pod třemi tečkami vpravo nahoře zvol **Přestavět
   z rozhodnutí**. (Stejné tlačítko má detail zdroje v **Import dat →
   Zdroje převodu**.)
3. V okně **Přestavět převod z rozhodnutí** si přečti poznámky — jdou
   v tomhle pořadí:
   - **co zůstane**: *Zůstanou rozhodnutí převodu* — s počtem rozhodnutí
     v mapách a oblastí označených **Hotovo**; z nich se cíl postaví
     znovu, i v oblastech označených Hotovo;
   - **co se smaže**: kolik tabulek a přibližně kolik řádků — všechna data
     zdroje dat; zůstanou uživatelé, nastavení zdroje dat, AI a snímky;
   - *Hodnoty doplněné ručně, které rozhodnutí v mapách neznají: N (účet
     položky)* — jen když takové jsou: položkám převedeným bez účtu jsi
     účet vyplnil ručně a přestavba ho nezachová. Chceš-li účty zachovat,
     rozhodni je nejdřív v mapě **Účty** (viz
     [Jednotlivé oblasti převodu](jednotlive-oblasti.md#položky));
   - *Chceš zahodit i rozhodnutí? Použij Začít od začátku.* — to je jiná
     akce, viz [Začít převod od začátku](zacit-od-zacatku.md);
   - že akce běží na pozadí a zdroj dat je mezitím krátce nepoužitelný.
4. Zaškrtni **Rozumím, že se data zdroje dat smažou** a potvrď tlačítkem
   **Přestavět**.
5. Objeví se oznámení **Přestavba z rozhodnutí běží na pozadí** a ve
   stavovém řádku dole štítek **Přestavuji z rozhodnutí**. Kliknutím na
   něj uvidíš fázi — **mazání dat**, **zakládání schématu**, **obnova
   map**, **převod oblastí** a **převod dokladů** (s počtem hotových
   dokladů) — a kdo a kdy akci spustil.
6. Stránka **Převod dat** se po dobu akce obnovuje sama a **Další krok**
   píše **Běží úloha: Přestavba z rozhodnutí**. Výsledek je v detailu
   zdroje: v záložce **Přehled** je skupina **Poslední úloha** s úlohou
   **Přestavba z rozhodnutí** a stavem **Hotovo**. Ve výsledku je počet
   smazaných tabulek, jak dopadla obnova map a kolik záznamů se v které
   oblasti založilo.
7. Zkontroluj karty kroků na stránce **Převod dat**: kroky, které byly
   hotové, mají být znovu **Hotovo**, a náhledy oblastí ukazují záznamy,
   které akce založila.

Akce trvá obvykle desítky sekund až minuty. **Zdroj dat je mezitím krátce
nepoužitelný** — ostatním uživatelům můžou obrazovky hlásit chybu. Spouštěj
ji, když ve zdroji dat nikdo nepracuje.

## Na co narazíš

**Akce Přestavět z rozhodnutí se nenabízí.** Nabízí se jen ve zdroji dat
v režimu převodu, u zdroje převodu, který není zamčený, a když pro něj
neběží jiná úloha (například načítání snímku). Režim převodu zapíná
správce serveru.

**Bez zaškrtnutí se nic nestane.** Okno vrátí chybu **Potvrď, že rozumíš
tomu, že se data zdroje dat smažou** a nic se nesmaže.

**Oblasti jsou po akci Hotovo, k převedení.** Akce doběhla, ale záznamy
některých oblastí se nezaložily — obnova map se nepovedla, nebo převod
narazil na nález (výsledek úlohy to říká varováním). Navazující kroky do té
doby čekají. **Další krok** radí **Převést vše**: spusť ji hlavním
tlačítkem stránky, případně nejdřív **Obnovit mapy**. Oblasti kvůli tomu
neodemykej — jen tu, která hlásí konflikt. Viz
[Kroky a oblasti převodu](kroky-a-oblasti.md).

**Oblast hlásí položky, které míří na cíl, který neexistuje.** Položka,
která jen ukazovala na záznam, který převod nezaložil (středisko nebo účet,
který jsi založil ručně), svůj cíl přestavbou ztratila — takový záznam sám
znovu nevznikne. Oblast to po akci hlásí sama: je **Hotovo, k převedení**,
**Další krok** radí oblast **Odemknout** a položky rozhodnout znovu
a tlačítko **Položky bez cíle (N)** je ukáže (v agendě **Položky map** mají
štítek **Cíl neexistuje**). Po odemčení spusť **Obnovit mapy** — položky
schválené podle stejného kódu dostanou nový návrh —, zbylým vyber jiný
cíl nebo **Nepřevádět**, dej **Převést** a oblast zamkni. Totéž platí pro
oblasti plněné **Ručně**. Vlastní účet k výchozí osnově proto nezakládej
ručně — ve způsobu **Výchozí Shipardu** dej jeho položce **Založit v cíli**
a převod ho postaví znovu sám. Viz
[Kroky a oblasti převodu](kroky-a-oblasti.md).

**Čekal jsi, že se zahodí i rozhodnutí.** Přestavba je nechává — mapy,
způsoby oblastí i Hotovo zůstávají a cíl se z nich postaví znovu. Když
chceš rozhodovat od nuly, použij **Začít od začátku** (viz
[Začít převod od začátku](zacit-od-zacatku.md)).

**Další krok říká „spustit Přestavět z rozhodnutí ještě jednou“.** Akce
se nedokončila — selhala, nebo její proces zmizel (stav **Přerušeno**,
například při restartu serveru). **Zdroj dat může být neúplný**: část dat
je smazaná a zbytek ještě nemusí být založený. Spusť **Přestavět
z rozhodnutí** ještě jednou. Když selže i podruhé, předej hlášku ze
skupiny **Poslední úloha** správci serveru.

**Další krok říká „obnovit mapy“.** Akce doběhla, jen se na jejím konci
nepovedlo obnovit mapy. Spusť **Obnovit mapy**. Zdroj bez snímku mapy
nemá — tam je dalším krokem načtení snímku.

**Dokud akce běží, nenačteš snímek** a naopak. Pro jeden zdroj běží nejvýš
jedna úloha; **Další krok** říká **Běží úloha: Přestavba z rozhodnutí**.

**Běžící akci nejde zrušit.** Počkej, až doběhne.

**Výsledek je anglicky.** Souhrn úlohy ve skupině **Poslední úloha**
a v záložce **Úlohy** (počet smazaných tabulek, obnova map, počty po
oblastech) i hláška chyby jsou zatím jen anglicky.

## Souvisí

- [Začít převod od začátku](zacit-od-zacatku.md)
- [Kroky a oblasti převodu](kroky-a-oblasti.md)
- [Načtení nového snímku zdroje](nacteni-snimku.md)
- [Převodní můstek účtů](prevodni-mustek.md)
- [Co Shipard umí](../co-shipard-umi.md)
- [Co dnes nejde](../co-dnes-nejde.md)
