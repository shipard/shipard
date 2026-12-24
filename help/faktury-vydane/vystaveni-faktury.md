---
title: Vystavení faktury
summary: Jak vystavit fakturu odběrateli — od Přidat po V pořádku.
keywords: [vystavit fakturu, vystavení faktury, vystavuji fakturu, vydaná faktura, vydané faktury, faktura odběrateli, faktura zákazníkovi, fakturovat, nová vydaná faktura, prodej služeb, prodej zboží, poslat fakturu odběrateli, odeslat fakturu e-mailem, náš bankovní účet, variabilní symbol na faktuře, způsob výpočtu, z ceny celkem, sleva na řádku, DPH na řádku, základ daně řádku, zaokrouhlení faktury, zaokrouhlení částky, zaokrouhlení na celé koruny, automatické zaokrouhlení, faktura za hotové na koruny, haléře na faktuře]
related: [uctarna/datum-sazby-dph.md, faktury-vydane/odeslani-faktury.md, faktury-vydane/tisk-faktury.md, faktury-vydane/vystavil-na-dokladu.md, faktury-vydane/opravny-doklad.md, osoby/zalozeni-osoby.md, polozky/zalozeni-polozky.md, pokladna/platba-kartou-branou-dobirkou.md, faktury-prijate/oprava-dokladu.md, co-dnes-nejde.md]
---

# Vystavení faktury

Faktura vydaná je doklad pro odběratele. Zakládá se vždy ručně — z došlé pošty,
na rozdíl od přijatých faktur, nevzniká. Najdeš ji v **Prodej → Faktury
vydané**.

Hotovou fakturu dostaneš z Shipardu jako PDF — viz
[Tisk faktury](tisk-faktury.md) — nebo ji odběrateli rovnou pošleš e-mailem,
viz [Odeslání faktury e-mailem](odeslani-faktury.md).

## Kdy to potřebuješ

Fakturuješ odběrateli a chceš mít fakturu v evidenci, v účetnictví a v přehledu
toho, kdo ti kolik dluží — a doklad, který mu pošleš.

## Postup

1. **Otevři Prodej → Faktury vydané a dej Přidat.**

2. **Vyplň hlavičku.** Vlevo je partner, způsob platby a datumy, vpravo
   DPH, měna, platební symboly a období:

   - **Partner** je odběratel. Hledá se psaním; když ho v evidenci ještě nemáš,
     založíš ho přímo odsud — viz [Založení osoby](../osoby/zalozeni-osoby.md).
   - **Adresa partnera** se dá vybrat teprve po zvolení partnera. Když ji
     nevybereš, na doklad jde **sídlo** odběratele (nemá-li ho, jeho první
     adresa). Bankovní účet odběratele se na vydané faktuře nezadává —
     platí on tobě.
   - **Způsob platby** — když zvolíš *Hotovost*, objeví se pod ním ještě
     **Pokladna**. U *Kartou* a *Platební bránou* se objeví **Platební
     terminál / brána**, u *Dobírkou* vyber **Způsob dopravy**; pole
     **Plátce** pak říká, za kým pohledávka vznikne (jinak za odběratelem)
     — viz [Platba kartou, přes bránu a dobírkou](../pokladna/platba-kartou-branou-dobirkou.md).
   - **Datum vystavení**, **Účetní datum** a **DUZP** jsou předvyplněné
     dnešním dnem. Dokud faktura není uložená, jdou Účetní datum a DUZP
     za Datem vystavení: přepiš ho, opusť pole a obě se přepíšou podle
     něj. Potřebuješ-li je jiné, nastav je až po Datu vystavení.
   - **Datum splatnosti** nechat prázdné můžeš. Doplní se po výběru
     partnera podle splatnosti u něj sjednané (bez ní 14 dní od vystavení),
     nejpozději po **Uložit**. Přepsat ho jde kdykoli. Datum povinnosti
     přiznat daň (DPPD) na vydané faktuře nevyplňuješ, Shipard ho bere z DUZP.
   - **Text dokladu** je krátký popis, pod kterým fakturu poznáš v seznamu.

   Dvě povinné věci jsou na záložce **Nastavení** — úplně vpravo, za
   **Přílohami** — protože se u tebe většinou nemění. Obě jsou u nové
   faktury předvybrané; zkontroluj je, jen když máš registrací nebo účtů víc:

   - **Registrace DPH** je u faktury s daní povinná; předvybraná je první
     z tvých registrací platných k datu vystavení. Bez ní nepůjde na řádku zvolit **Kód DPH** a doklad
     nepůjde dát do **V pořádku**.
   - **Náš bankovní účet** je u vydané faktury povinný — je to účet, na který
     má odběratel zaplatit. Předvybraný je účet označený v Nastavení jako
     **Výchozí**; bez výchozího účtu ho vyber ručně, jinak doklad nepůjde dát do **V pořádku**.

   Tam je i **Automatické zaokrouhlení**, u nové faktury zapnuté. Celková
   částka se zaokrouhlí podle způsobu platby: při *Hotovost* a *Dobírkou*
   na celé koruny, při *Převodem*, *Kartou*, *Platební bránou* a *Zápočtem*
   zůstane na haléře. Faktura v eurech se na českém zdroji dat
   nezaokrouhluje ani za hotové. **Zaokrouhlení částky** vedle toho jen
   ukazuje výsledek a nejde přepsat; po změně způsobu platby nebo měny se
   přepočítá samo. Chceš-li zaokrouhlit jinak, zaškrtnutí zruš a mód vyber
   ručně — zůstane, jak ho nastavíš. U neobvyklé kombinace (hotovost bez
   zaokrouhlení, zaokrouhlení u platby převodem) Shipard po uložení
   upozorní, doklad ale uloží.

   Na stejné záložce je pole **Vystavil** — jméno, které se vytiskne
   v zápatí faktury. Předvybraný jsi ty; viz
   [Kdo doklad vystavil](vystavil-na-dokladu.md).

3. **Dej Uložit.** Řádky se dají zadávat až u uloženého dokladu; do té doby
   na tabu **Řádky** stojí, že je potřeba záznam nejprve uložit.

4. **Zadej řádky.** Tab **Řádky** → **Přidat**. Na řádku vyplň:

   - **Pohyb** — *Prodej služeb* (předvolený) nebo *Prodej zboží*. Určuje,
     jak se řádek zaúčtuje. Po výběru položky se přepne podle jejího typu:
     u *Zásoby* na *Prodej zboží*, u *Účetní položky* na *Účetní položka*.
     Pohyb, který sis vybral jinak (třeba odpočet zálohy), zůstane.
   - **Položka** z katalogu — vytáhne popis, jednotku, prodejní cenu
     a **Kód DPH** podle své daňové skupiny. Cena jde podle **Režimu DPH**
     faktury: *Ze základu* cena bez DPH, *Z ceny celkem* cena s DPH; má-li
     položka jen druhou z nich, dopočítá se. Chybějící položku založíš
     přímo z řádku, viz [Založení položky](../polozky/zalozeni-polozky.md).
   - **Množství** a **Cena/jednotka**; **Cena celkem** se dopočítá sama
     a nejde přepsat. Znáš-li naopak jen celkovou částku, přepni **Způsob
     výpočtu** na *Z ceny celkem* — pak zadáváš **Cena celkem** a dopočítá
     se **Cena/jednotka**. Slevu zadej v sekci *Sleva* procentem, nebo
     částkou — ne obojím; cena na řádku se slevou nemění, sleva se promítne
     až do základu daně.
   - Nad polem řádku vidíš průběžně **Základ**, **DPH** a **Celkem**.
     Přepočítají se, jakmile opustíš upravené pole — nemusíš řádek ukládat,
     abys viděl, kolik dělá s daní.
   - **Kód DPH** je předvybraný na základní sazbu (*Tuzemsko/Výstup/Základní*);
     položka s daňovou skupinou ho přepíše podle skupiny. Když kód ručně
     změníš, cena na řádku se nepřepočítá — zkontroluj ji.
     Procento nezadáváš — je vidět v nabídce u každého kódu a platí k DUZP.
     Potřebuje-li řádek jinou sazbu, změň kód; má-li mít sazbu z jiného dne
     (odpočet zálohy), viz [Datum sazby DPH](../uctarna/datum-sazby-dph.md).
   - Řádek, který není prodej — odpočet zálohy, ze které se daň
     neodváděla, kauce, přeúčtovaný poplatek — dostane **Kód DPH** *Mimo
     DPH* (poslední v nabídce). Do částky faktury se počítá, do **DPH
     rekapitulace** ani do přiznání ne. Osvobozené plnění má kód
     *Osvobozeno*; rozdíl je v
     [Řádek mimo DPH a řádek bez kódu DPH](../uctarna/kod-dph-radku.md).
   - Fakturuješ-li v režimu přenesení daňové povinnosti, vyber **Kód DPH**
     s přenesením (*Tuzemsko/Výstup/Základní - přenesení DP*). Pod kódem se
     objeví pole **Předmět plnění** — vyber, co dodáváš (*4* stavební
     a montážní práce, *5* zboží z přílohy č. 5, *14* mobilní telefony
     a další). Podle něj se řádek zařadí do kontrolního hlášení; bez něj
     fakturu nepotvrdíš. Dva řádky s různým předmětem mají v **DPH
     rekapitulaci** každý svůj řádek.

   Potřebuješ-li na faktuře mezititulek nebo komentář, přepni **Typ řádku**
   na *Textový řádek*. Do součtů nevstupuje.

   Nový řádek uložíš tlačítkem **Přidat**. Když zadáváš víc řádků za
   sebou, použij **Přidat a pokračovat**: řádek se uloží a hned máš před
   sebou prázdný formulář pro další.

   Zadané řádky vidíš na tabu **Řádky** v tabulce s popisem, množstvím,
   jednotkou, cenou a DPH. Řádek otevřeš k úpravě tlačítkem **Upravit**
   (tužka) nebo dvojklikem, **Smazat** (koš) se před smazáním zeptá.
   V otevřeném řádku listuješ na sousední šipkami v záhlaví okna.
   Pořadí řádků změníš šipkami **Posunout výš** a **Posunout níž** přímo
   v tabulce; nový řádek se zařadí na konec sám. Součty dokladu se po
   každé změně řádku přepočítají.

5. **Zkontroluj tab Rekapitulace DPH.** Je to rozpis základu a daně po sazbách
   a celkový součet. Nesouhlasí-li s tím, co čekáš, oprav řádky teď — ne až
   v hotovém dokladu.

   Daň se počítá **jednou ze součtu řádků v každé sazbě**, ne po řádcích —
   tak to předepisuje zákon. U dokladu v cenách s DPH proto může být základ
   na řádku o haléř jinak, než kolik by vyšlo z ceny toho řádku samotného;
   součet za sazbu i celková částka jsou vždy správně.

6. **Dej V pořádku.** Doklad dostane **číslo** z číselné řady, jako
   **Variabilní symbol** se předplní jeho pořadové číslo a do dokladu se
   zmrazí **Fakturační údaje** — tvoje i odběratelovy údaje v podobě, v jaké
   platí teď. Zároveň se doklad uzamkne, **zaúčtuje** a **objeví se
   v saldokontu** jako nezaplacená pohledávka, kterou pak spáruješ s platbou
   z banky. Formulář se zavře. Řádky uzamčeného dokladu si dál můžeš
   prohlédnout: na tabu **Řádky** je u každého tlačítko **Zobrazit** (oko),
   měnit je ale nejde.

7. **Dej Odeslat** v detailu dokladu a faktura odejde odběrateli e-mailem
   — viz [Odeslání faktury e-mailem](odeslani-faktury.md). PDF bez odeslání
   si prohlédneš a stáhneš tlačítkem **Tisk** — viz
   [Tisk faktury](tisk-faktury.md).

## Na co narazíš

**Než vystavíš první fakturu, potřebuješ nastavené tři věci.** Vlastní firmu
v **Osobách** — bez ní Shipard při **V pořádku** napíše, že vlastní firma
není nastavená, a doklad nedokončí. Dál **Registraci DPH** a **Bankovní spojení**.
Nejrychlejší cesta je karta **Dokončit nastavení** na Dashboardu — otevře
panel **Nastavení zdroje dat**, který registraci předvyplní z údajů vlastní
firmy (doplníš jen datum a frekvence) a bankovní účty **převezme** z jejích
bankovních spojení. Ručně obojí najdeš v **Nastavení → Účetnictví**.
Číselnou řadu pro vydané faktury Shipard zakládá sám, o tu se starat
nemusíš.

**„Řádek nemá kód DPH.“** Na faktuře s DPH musí mít kód každý řádek
s částkou. Rozpracovaná faktura se bez něj uloží s upozorněním, do stavu
**V pořádku** ji Shipard nepustí. Otevři řádek a vyber kód — nebo *Mimo
DPH*, když řádek plněním není. Bez kódu zůstane i řádek s položkou, jejíž
daňová skupina k datu faktury kód nemá; pod polem **Kód DPH** je to
napsané, viz
[Řádek mimo DPH a řádek bez kódu DPH](../uctarna/kod-dph-radku.md).

**Nabídka Kód DPH je prázdná.** Řádek si bere údaje o DPH z *uloženého*
dokladu, takže musí být vybraná **Registrace DPH** (záložka **Nastavení**)
a hlavička uložená. Když jsi registraci právě doplnil, dej **Uložit**
a řádek otevři znovu.

**Číselnou řadu ve formuláři nenajdeš.** U vydaných faktur se na ni Shipard
neptá — doklad se založí do řady, která je právě vybraná v seznamu. Máš-li řad
víc, přepínají se v liště dole pod seznamem faktur a seznam přitom ukazuje jen
doklady vybrané řady. S jedinou řadou, což je běžný stav, lišta není vidět
vůbec.

**Faktura za hotové vychází na celé koruny, převodem na haléře.** To dělá
**Automatické zaokrouhlení** na záložce **Nastavení** — řídí se způsobem
platby a měnou. Když má být částka jinak, vypni ho a vyber **Zaokrouhlení
částky** ručně; při *Hotovost* bez zaokrouhlení nebo při zaokrouhlení
u *Převodem* dostaneš po uložení upozornění, protože zaokrouhlovací rozdíl
smí stát mimo základ daně jen u platby v hotovosti.

**Variabilní symbol není číslo faktury.** Předplní se pořadovým číslem v řadě,
ne celým číslem dokladu. Když potřebuješ jiný, přepiš ho — přepis se
nepřepisuje zpátky.

**Do Konceptu se vrací jen poslední faktura v řadě.** Jinak by v číslování
zůstala díra. Když potřebuješ opravit starší fakturu, použij **Storno** a
vystav novou.

**Opravy a storno fungují stejně jako u přijatých faktur.** Stavy jsou
společné všem dokladům: hotovou fakturu převedeš na **V opravě**, opravíš
a vrátíš na **V pořádku**; neplatnou fakturu **Stornuješ**, nemažeš. Přechody
a jejich pravidla popisuje [Oprava dokladu](../faktury-prijate/oprava-dokladu.md)
— je psaná pro přijaté faktury, ale přechody platí i tady. Fakturu, kterou
už odběratel má, ale neopravuješ ani nestornuješ: změnu ceny, množství
nebo vrácené zboží řeší **opravný daňový doklad** (dobropis, vrubopis) —
viz [Opravný daňový doklad](opravny-doklad.md).

**Přílohy, které mají jít odběrateli s fakturou, si označ předem.**
Na záložce **Přílohy** má každý soubor přepínač **Odeslat s dokladem** —
typicky výkaz práce nebo dodací list. Přepnout ho jde i u faktury ve stavu
**V pořádku**, bez **Opravit**. V detailu faktury pak u takové přílohy vidíš
značku **Odeslat s dokladem**. Při **Odeslat** jsou označené přílohy
předvybrané a jdou odběrateli s fakturou — viz
[Odeslání faktury e-mailem](odeslani-faktury.md). Stejný přepínač má
i zálohová faktura.

## Souvisí

- [Tisk faktury](tisk-faktury.md) — PDF pro odběratele
- [Odeslání faktury e-mailem](odeslani-faktury.md) — faktura odběrateli
  přímo z Shipardu
- [Založení osoby](../osoby/zalozeni-osoby.md) — jak dostat odběratele do
  evidence
- [Založení položky](../polozky/zalozeni-polozky.md) — co se dá dát na řádek
- [Platba kartou, přes bránu a dobírkou](../pokladna/platba-kartou-branou-dobirkou.md)
  — kdo je plátcem faktury placené kartou, bránou nebo na dobírku
- [Opravný daňový doklad](opravny-doklad.md) — dobropis nebo vrubopis
  k vystavené faktuře
- [Oprava dokladu](../faktury-prijate/oprava-dokladu.md) — přechody stavů
  (psáno pro přijaté faktury)
- [Co Shipard dnes neumí](../co-dnes-nejde.md) — hromadné odesílání a další chybějící výstupy
- [Slovníček](../slovnicek.md) — co znamenají stavy a názvy v rozhraní
