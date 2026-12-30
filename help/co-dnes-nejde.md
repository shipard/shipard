---
title: Co Shipard dnes neumí
summary: Poctivý seznam chybějících funkcí a míst, kde ještě nemusí souhlasit čísla.
keywords: [neumí, nejde, chybí, omezení, alfa, kasa, maloobchodní kasa, vratka na kase, storno na kase, rozdělená úhrada, část hotově část kartou, QR platba na kase, propojení s terminálem, uzávěrka kasy, denní uzávěrka, tisk účtenky z prohlížeče, zásuvka z prohlížeče, jiná šířka účtenky, logo na účtence, vlastní text na účtence, účtenka e-mailem, kasa bez internetu, offline kasa, sleva na kase, zákaznický displej, přehled firmy, stav firmy, přepočet měn, kurz, kurzovní lístek, kurz ČNB, hromadné odeslání faktur, automatické odesílání, odeslat upomínku, vlastní text e-mailu, doručenka, vzhled faktury, dobropis, opravný daňový doklad, daňová skupina, cena s DPH u položky, druh dokladu, účtování podle druhu dokladu, filtr podle druhu, ISDOC, přiznání k DPH, kontrolní hlášení, záloha, zálohová faktura přijatá, výzva k platbě, nefunguje, odpisy, majetek, odepisování, samovyměření, reverse charge, přenesení daňové povinnosti, dovoz zboží, celní doklad, identifikovaná osoba, neplátce DPH, pravidlo odesílatele, navrhne pravidlo, sklad, zásoby, příjemka, výdejka, zakázky, vyhodnocení zakázek, střediska, výsledovka po střediscích, účetní závěrka, uzávěrka roku, platební příkaz, napojení na banku, opakovaná fakturace, převod majetku, PDF na telefonu, náhled PDF, PDF se nezobrazí, jen první stránka, místa, strom míst, přetáhnout místo myší, umístění majetku, rezervace místností, obsazenost míst, volná místa, filtr volných míst, časová osa obsazenosti]
related: [slovnicek.md, uctarna/datum-sazby-dph.md, pokladna/kasa-prodej.md, pokladna/kasa-tisk-uctenky.md]
---

# Co Shipard dnes neumí

Shipard je ve stavu **alfa**. Tahle stránka je záměrně na jednom místě, ať
nemusíš hledat funkci, která ještě neexistuje — a ať ti ji nikdo neslibuje.

Seznam se mění. Když něco nenajdeš ani tady, ani v dokumentaci, napiš na
**podpora@shipard.cz**.

---

## Agendy, které zatím nejsou

Tyhle části účetního provozu v Shipardu zatím vůbec nenajdeš:

- **Sklad** — příjemky, výdejky, stavy a pohyby zásob.
- **Vyhodnocení zakázek** — evidence zakázek, zakázka na dokladech
  a její Deník už jsou (viz [Zakázky](zakazky/zakazky.md)); cena, předmět
  dodávky, termíny, přehled stavu se sčítáním podzakázek a přehledy po
  zakázkách zatím ne. Bankovní výpis zakázku nenese.
- **Přehledy po střediscích** — středisko na dokladech a v účetním deníku
  už je (filtr a sloupec **Středisko**, viz [Střediska](uctarna/strediska.md)),
  výsledovka nebo hlavní kniha po střediscích zatím ne. Bankovní výpis
  středisko nenese.
- **Účetní závěrka** — uzávěrka roku. Rozvahu a výsledovku za zvolené
  období ale spočítáš jako report.
- **Platební příkazy a přímé napojení na banku.** Výpisy nahráváš jako
  soubor, platby zadáváš ve svém bankovnictví.
- **Opakovaná fakturace** vystavuje vždy jen **koncepty** — automatické
  potvrzení (rovnou V pořádku) ani automatické odeslání faktury zatím
  není, a žádný přispěvatel obsahu (přefakturace spotřeby) zatím není
  k dispozici. Viz [Periodická fakturace](zakazky/periodicka-fakturace.md).

---

## Výstupy pro daně

**Podání Shipard nikam neodešle.** Soubor pro daňový portál (XML)
i tiskový opis vyrobí a uloží k podání, ale na portál nebo do datové
schránky ho odesíláš ty — viz [Podání DPH](uctarna/dph-podani.md).

**Následné souhrnné hlášení Shipard podává celé znovu**, ne přes storno
řádky. Úřad počítá s oběma způsoby; jestli ti vyhovuje jen ten druhý,
ozvi se.

**Kontrolní hlášení neumí odpověď na výzvu** správce daně (rychlá
odpověď „nemám povinnost / potvrzuji"), ani sekci A.3 (investiční zlato).

**Zvláštní režimy Shipard nevykazuje.** Cestovní služba (§ 89), použité
zboží (§ 90), oprava u nedobytné pohledávky (§ 46) a poměrný nárok na
odpočet (§ 75) se v kontrolním hlášení vyplní jako „běžné plnění" bez
příznaku. Když je používáš, soubor před odevzdáním zkontroluj.

**Zámek období je ruční a po měsících.** Podané tvrzení ani fiskální měsíc
se nezamknou samy — klikneš **Uzamknout tvrzení** u podání, nebo zaškrtneš
**Uzamčeno** u měsíce (viz [Uzamčení období](uctarna/uzamceni-obdobi.md)).
Zaškrtnutí **Uzamčeno** u celého fiskálního roku doklady zatím neblokuje,
přehled zámků přes celý rok (rok × měsíc) neexistuje a ze zamčeného dokladu
se k odemknutí musíš proklikat sám. Přeúčtovat zamčený doklad umí jen
správce z konzole.

**Úhradu finančnímu úřadu Shipard zatím nespáruje.** Účetní doklad
přiznání sice založí závazek (nebo pohledávku) vůči správci daně s
variabilním a specifickým symbolem a splatností, ale účty odvodu
a nadměrného odpočtu DPH nejsou v saldokontu — platba z výpisu proti nim
nesedne sama, přiřadíš ji ručně. Účetní doklad přiznání také vzniká vždy
jako **koncept**: zaúčtuje se, až ho uzavřeš.

**Některé řádky přiznání zatím nemají kód DPH.** Kódem na řádku dokladu
naplníš běžné řádky a nově i řádky 26, 30 a 31. Chybí řádek 42 (odpočet
při dovozu, když je správcem daně celní úřad), údaje „z toho“ na řádcích
47 a 51, opravy a úpravy odpočtu a řádky 9, 23, 24 a 32. Shipard je do
přiznání nevyplní — když je potřebuješ, doplň je do souboru před
odevzdáním.

**Starší doklady s řádkem bez kódu DPH nepotvrdíš, dokud kód nedoplníš.**
Řádek bez kódu na dokladu s DPH dřív znamenal „mimo DPH“; teď je to
nevyplněný řádek. Při opravě takového dokladu mu dej kód *Mimo DPH* —
viz [Řádek mimo DPH a řádek bez kódu DPH](uctarna/kod-dph-radku.md).

**Roční vypořádání koeficientu odpočtu (řádek 53) a úpravu odpočtu
(řádek 60) živé přiznání nespočítá.** Krácený odpočet přes zálohový
koeficient (řádek 52) funguje — koeficient per rok zadáš v Nastavení, viz
[Živé výstupy DPH](uctarna/dph-zive-vystupy.md). Vypořádací koeficient
sice můžeš uložit, ale vypořádací řádek posledního přiznání roku zatím
doplní účetní — a do účetního dokladu přiznání se rozdíl zálohového
a vypořádacího koeficientu nepromítne.

---

## Vydané faktury: odeslání po jedné, vzhled pevný

**Doklady odesíláš po jednom, ručně.** Fakturu, zálohovou fakturu, pokladní
doklad i prodejku pošleš odběrateli tlačítkem **Odeslat** — viz
[Odeslání faktury e-mailem](faktury-vydane/odeslani-faktury.md). Hromadné
odeslání víc dokladů najednou ani automatické odeslání po vystavení zatím
není.

**Posílají se jen doklady.** Upomínky, nabídky, objednávky ani přehledy
z Shipardu e-mailem neodejdou — účely kontaktů pro ně jsou připravené, ale
nic je zatím nepoužívá. Napsat samostatný e-mail bez dokladu nejde.

**Shipard neví, jestli zpráva došla.** Stav **Odesláno** znamená, že ji
převzal poštovní server. Nedoručitelnost ani přečtení se nesledují.

**Elektronická faktura (ISDOC) se k e-mailu nepřikládá.**

**Vzhled tištěného dokladu změníš jen v hlavičce a v zápatí.** Nastavíš
barvu hlavičky, stranu s logem a to, které kontakty tvé firmy jsou
v zápatí; rozvržení dokladu je jedno. Jiné písmo, barvy v těle dokladu
ani vlastní šablona zatím nejsou.

**Podpis a razítko na doklad nedostaneš.** V zápatí je jméno toho, kdo
doklad vystavil — viz
[Kdo doklad vystavil](faktury-vydane/vystavil-na-dokladu.md) —, obrázek
podpisu ani razítka ale vložit nejde. Pokladní doklad a Kontace mají jen
prázdné linky na ruční podpis.

**Kontakty v zápatí dokladu jsou jen z karty tvé firmy.** Tiskne se
e-mail, telefon, web a datová schránka tak, jak je máš v **Osobách** —
viz [Vzhled tištěných dokladů](faktury-vydane/vzhled-tisku.md). Jiný
kontakt pro jeden druh dokladu, druhý telefon ani kontaktní osobu do
zápatí nedostaneš; pomůže vlastní text s umístěním **Konec dokumentu** —
viz [Texty na tiscích](faktury-vydane/texty-na-tiscich.md). Kontace
kontakty v zápatí nemá.

**Vlastní text na doklad nejde omezit na jednoho odběratele ani na jednu
pokladnu.** Cílit jde na tisk, typ dokladu, číselnou řadu a jazyk. Text
si před uložením nevyzkoušíš na konkrétním dokladu — uvidíš ho až v náhledu
tisku. Obrázky do textu vložit nejdou; tabulka ano, ale jen jednoduchá —
bez sloučených buněk a s jedním řádkem textu v buňce.

**E-mail s dokladem nemá obrázky ani podpis s logem.** Výchozí předmět
a text si nastavíš v [Textech na tiscích](faktury-vydane/texty-na-tiscich.md),
pro jednu zprávu je přepíšeš v okně **Odeslat e-mailem**. Text jde
formátovat — tučné písmo, odrážky, odkaz, tabulka. Obrázky, barvy
a velikost písma ani podpis s logem v e-mailu nejsou; předmět je prostý
text.

**Formátovat jde jen text e-mailu a texty na tiscích.** Poznámky na
dokladech, popisy a ostatní delší texty jsou dál prostý text.

**Doklad vytiskneš jen česky, anglicky, slovensky a německy.** Jiné jazyky
nejsou — odběrateli z jiné země se tiskne anglicky.

**QR platba je jen česká.** Kód na dokladu čtou bankovní aplikace českých
bank; pro odběratele v zahraničí jiný standard zatím není.

**Fakturu pro strojové zpracování (ISDOC) Shipard nevystaví.** PDF je jen
obrázek dokladu pro člověka.

**Přijatý dobropis nemá vlastní doklad.** Vydaný dobropis vystavíš jako
fakturu vydanou s volbou **Opravný doklad** a vytiskne se s titulkem
*Opravný daňový doklad*, číslem původního dokladu a důvodem opravy — viz
[Opravný daňový doklad](faktury-vydane/opravny-doklad.md). Přijaté
dobropisy od dodavatelů jsou ale dál jen přijaté faktury se zápornými
řádky, bez příznaku a bez odkazu na původní doklad. **Vratka na prodejce**
se u plátce DPH tiskne s titulkem *Prodejka – vratka*, ne jako opravný
daňový doklad.

**Fakturu z proformy nevystavíš jedním klikem**: až zálohu dostaneš,
vystav vydanou fakturu ručně a zálohu na ní odečti řádkem *Odpočet přijaté
zálohy* s variabilním symbolem proformy. **Daňový doklad k přijaté záloze**
Shipard zatím neumí — daň z přijaté zálohy tak přiznáš až fakturou. Viz
[Zálohová faktura](faktury-vydane/zalohova-faktura.md).

**Procento DPH ručně nepřepíšeš.** Sazba jde vždy z kódu DPH a data sazby
— jinou sazbu dostaneš datem, ne číslem (viz
[Datum sazby DPH](uctarna/datum-sazby-dph.md)). Datum sazby řádku odpočtu
zálohy Shipard sám nedoplní — zadáš ho ručně. **Fakturu z pošty s odpočtem
zálohy ve staré sazbě** návrh nezvládne, takový doklad založ ručně; u faktury
z pošty přes změnu sazby si **DPPD** zkontroluj a případně doplň sám.

**Daňová skupina a cena s DPH položky se nepoužijí všude.** Řádek vydané
faktury, zálohové faktury, prodejky a faktura z periodické fakturace kód
DPH podle skupiny a cenu podle režimu DPH dostanou (viz
[Založení položky](polozky/zalozeni-polozky.md)). Zatím ne:

- **Přijaté doklady a prodej do zahraničí** skupinu nepoužijí — kód DPH
  vybíráš sám a z položky jde jen cena bez DPH.
- **Doklad v cizí měně** cenu položky nepřepočítá kurzem: na řádek se
  přenese částka v domácí měně tak, jak je. Přepiš ji.
- **Převod z jiného systému** skupinu a obě ceny přenáší, ale ne každé
  položce: bez skupiny zůstane účetní položka a všechny položky
  původního systému, který není plátce DPH nebo má jinou registraci
  k DPH než českou. Cenu, u které původní systém nevedl, zda je s DPH,
  převod nepřevezme — doplníš ji sám. Import položek a datové sady
  skupinu i obě ceny přenášejí.
- **Hotové doklady a řádky předpisů se zpětně nemění.** Změníš-li položce
  skupinu nebo cenu, platí to až pro řádky, na které ji vybereš potom.
- **Po změně data dokladu se kód DPH řádku sám nepřepíše.** Když datum
  přejde přes den, od kterého skupina položky dává jiný kód, řádek si
  nechá původní kód i cenu a doklad na to jen upozorní — opravíš ho sám
  (viz [Řádek mimo DPH a řádek bez kódu DPH](uctarna/kod-dph-radku.md)).

**Výzvu k platbě od dodavatele Shipard z pošty sám nezaloží.** AI ji
v poště pozná a dá ji na Dashboard do sekce **K vyřízení**, doklad z ní ale
nevznikne — zálohovou fakturu přijatou zadáš ručně v **Nákup → Zálohové
faktury přijaté** a zaplatíš podle ní. **Odpočet poskytnuté zálohy na
konečné faktuře přijaté** zadáš ručně řádkem *Odpočet poskytnuté zálohy*
s variabilním symbolem výzvy — Shipard zálohu k faktuře sám nenabídne
a **daňový doklad k poskytnuté záloze** zatím neumí. Viz
[Zálohová faktura přijatá](faktury-prijate/zalohova-faktura-prijata.md)
a [Příjem pošty](posta/prijem-posty.md).

---

## Pokladna: bez knihy, účtenka jen z kasy

**Pokladní knihu Shipard zatím nevede.** Pokladní doklady a prodejky se
zaúčtují na účet pokladny, ale přehled zůstatku a pohybů pokladny za období,
počáteční stav ani inventura pokladny nejsou. Zůstatek dnes zjistíš jen
z účetního deníku nebo hlavní knihy na účtu pokladny.

**Z detailu prodejky úzkou účtenku v prohlížeči nevytiskneš.** Tisk
prodejky rovnou na účtenkovou tiskárnu je připravený, ale jde jen přes
nativní aplikaci Shipardu, která ještě není vydaná — viz
[Zařízení a jejich registrace](zarizeni.md). V prohlížeči se
[prodejka](pokladna/prodejka.md) z detailu tiskne jen jako PDF na stránku
A4. Úzkou účtenku z prohlížeče umí jen doplněk **Maloobchodní kasa**
— přes dialog tisku, viz
[Kasa — tisk účtenky z prohlížeče](pokladna/kasa-tisk-uctenky.md).
[Pokladní doklad](pokladna/pokladni-doklad.md) účtenku pro pokladní tiskárnu
nemá vůbec.

**Vyúčtování od platební brány, terminálu nebo dopravce Shipard sám
nevytvoří.** Prodej kartou, přes bránu nebo na dobírku založí pohledávku
za plátcem (viz [Platba kartou, přes bránu a dobírkou](pokladna/platba-kartou-branou-dobirkou.md)),
ale souhrnné vyúčtování s poplatky, které tyhle pohledávky uzavře a
připraví připsání od brány k párování, zatím zadáváš ručně účetním
dokladem. Připsání od brány z bankovního výpisu se k dávce nepřiřadí samo.

---

## Majetek

**Majetek se účtuje jen dávkou za období.** Zařazení, odpisy i vyřazení
zaúčtuje **Odpisy za období** jedním dokladem (viz
[Zaúčtování majetku](majetek/zauctovani-majetku.md)); zaúčtovat zařazení
hned v den zařazení zatím nejde. Odložená daň a účetní metody výkonové
a zrychlené (AV / AM) zatím nejsou.

**Prodej majetku se s vyřazením nepropojí.** Fakturu vydanou za prodaný
majetek ke kartě přiřadíš (viz
[Majetek na dokladech](majetek/naklady-na-majetek.md)), ale vyřazení
z evidence uděláš sám tlačítkem **Vyřadit**. Kartu jde založit jen z řádku
pořízení na přijaté faktuře — AI při vytěžení faktury kartu nenavrhne.

**Karta nevidí pohyb věci.** Předání do užívání (kdo věc má), umístění,
příslušenství, vlastnosti podle typu a inventurní seznamy zatím nejsou —
soupis majetku proto neukazuje osobu ani místo.

**Kartu majetku ani přehledy nevytiskneš.** Tisk karty a přehledů do PDF
zatím není; přehledy stáhneš jako Excel nebo CSV a vytiskneš z tabulkového
procesoru (viz [Přehledy majetku](majetek/prehledy-majetku.md)).
Daňové odpisy pro DPPO jsou podklad po odpisových skupinách — do řádků
tiskopisu přiznání je Shipard nepřenáší.

**Majetek ze starého Shipardu převádíme my**, stejně jako ostatní data —
karty i s historií odpisů a vazbou na doklady. Když majetek ve starém
Shipardu máš a v Novém Shipardu ho nevidíš, napiš na podporu dřív, než
začneš karty zakládat ručně.

**Soubor a množstevní karta jsou zatím jen popisky.** **Způsob sledování**
na kartě vybereš, ale Shipard se podle něj ještě nechová — žádné množství,
žádné části souboru.

## Úkoly

**Úkoly žijí jen ve své agendě.** Na Dashboard nechodí, k dokladu, zprávě
ani jinému záznamu úkol nepřipojíš a AI asistent je nevidí ani nezakládá.

**O úkolu se nikdo nedozví sám.** Přiřazení, komentář ani blížící se
termín nepošlou e-mail ani upozornění — řešitel se musí podívat do Úkolů.

**Úkol ani komentář nejde smazat.** Omylem založený úkol uzavři bez
řešení; vlastní komentář jde jen přepsat a historie úprav se nevede.

**Úkoly nemají prioritu, štítky ani práva.** Každý přihlášený uživatel
vidí všechny úkoly a může kterýkoli upravit, přeřadit i uzavřít.

**Rozepsaný komentář se neukládá** a Shipard se na něj zeptá jen při
kliknutí na jiný úkol a při zavření detailu — přepnutí stavu, filtr,
hledání a odchod do jiné agendy ho zahodí bez dotazu. Hledání nečte text
komentářů. Viz [Úkoly](ukoly/ukoly.md).

## Místa

**Místo nepřetáhneš myší.** Ve stromu v **Nastavení aplikace → Místa**
místa přetahovat nejde — pod jiné nadřazené místo ho přesuneš polem
**Nadřazené místo**, pořadí změníš polem **Pořadí** (viz
[Místa a druhy míst](mista/mista-a-druhy-mist.md)).

**Stromem míst neprojdeš šipkami na klávesnici.** Rozbaluje se a vybírá
myší nebo tabulátorem a mezerníkem.

**Místa používají jen smlouvy doplňku Budovy.** Kartě majetku, zakázce
ani dokladu místo nepřiřadíš; rezervace místností, plocha a kapacita
místa nejsou. Místa z jiného systému převede jen krok **Místa** převodu
dat ([Jednotlivé oblasti převodu](import-dat/jednotlive-oblasti.md#místa)) —
a jen když je konektor původního systému umí předat.

---

## Maloobchodní kasa

Doplněk **Maloobchodní kasa** prodává z tlačítek, přijme úhradu hotově nebo
kartou a vystaví prodejku — viz [Kasa — prodej](pokladna/kasa-prodej.md)
a [Kasa — nastavení](pokladna/kasa-nastaveni.md).

**Pokladní zásuvku z prohlížeče neotevřeš a účtenka jde jen přes dialog
tisku.** Tisk rovnou na účtenkovou tiskárnu a otevření zásuvky jdou jen
přes nativní aplikaci Shipardu, a ta ještě není vydaná. V prohlížeči kasa
účtenku vytiskne dialogem tisku prohlížeče — tiskárnu a papír vybíráš
v něm a Shipard se nedozví, jestli se vytiskla; bez dotazu tiskne jen
prohlížeč, kterému to nastavíš sám. Viz
[Kasa — tisk účtenky z prohlížeče](pokladna/kasa-tisk-uctenky.md).

**Účtenka z kasy má jen dvě šířky a pevnou podobu.** Je v šířce 80 nebo
58 mm, bez loga a vlastních textů, a e-mailem ji zákazníkovi z kasy
nepošleš. Kód potvrzení Evidence tržeb na ní není.

**Vratku ani storno na kase neuděláš.** Prodejku stornuješ v Shipardu
(z okna **Dnešní prodeje** tlačítkem **Otevřít v Shipardu**), vratku zadáš
ručně jako prodejku se záporným řádkem.

**Úhradu nejde rozdělit.** Jeden prodej se platí celý hotově, nebo celý
kartou. Stravenky, poukazy, převod ani platba QR kódem na kase nejsou.

**Platební terminál není s kasou propojený.** Částku na terminálu zadáváš
sám a úhradu kartou potvrzuješ ručně; Shipard se nedozví, jestli platba
prošla.

**Uzávěrka a součty dne nejsou.** **Dnešní prodeje** ukážou seznam prodejů
dne, ne součet hotovosti a karet, a starší den v kase nenajdeš — prodejky
jsou v **Prodej → Prodejky**. Počáteční stav a počítání hotovosti chybí
stejně jako pokladní kniha.

**Bez připojení nezaplatíš.** Prodej jde skládat i při výpadku, prodejka
ale vzniká na serveru — úhradu dokončíš, až se připojení vrátí.

**Slevy, zákaznické karty a zákazník na prodejce nejsou.** Prodejka z kasy
je bez partnera; cenu jde jen přepsat, když to kasa dovolí. Zákaznický
displej kasa nemá.

**Sklad kasa neodepisuje** — Shipard sklad nevede.

**Nastavení kasy ze starého Shipardu se nepřevádí** a kasy s tlačítky
nejsou v datových sadách.

---

## Evidence tržeb

Doplněk **Evidence tržeb** (EET 2.0, povinná od 1. 1. 2027) eviduje tržby
z prodejek, pokladních dokladů a faktur placených hotově nebo kartou
a z faktur označených kontaktní platbou — viz
[Evidence tržeb — tržby z dokladů](evidence-trzeb/trzby-z-dokladu.md),
[Kontaktní platba](evidence-trzeb/kontaktni-platba.md)
a [Registrace a certifikát](evidence-trzeb/registrace-a-certifikat.md).

**Kód potvrzení není na tisku.** Stav tržby a konec kódu potvrzení vidíš
v detailu dokladu a celý kód v agendě **Evidence tržeb**; na vytištěný
doklad se nedostane.

**Kontaktní platbu neoznačíš přes API ani importem.** Příznak jde nastavit
jen v aplikaci — ve formuláři faktury nebo akcí **Kontaktní platba**.
Doklad založený přes API ji nenese.

**Kontaktní platba je vždy celá částka dokladu.** Částečnou platbu na místě
(část kartou, zbytek převodem) jako tržbu zaevidovat nejde.

**Tržby ze starého Shipardu se nepřevádějí.** Doklad převzatý importem do
evidence nevstoupí, ani když ho později stornuješ.

**Poukázky, dobíjení a pověřující poplatník** se neevidují.

**Certifikát se neobnovuje sám.** Nový si každý rok vystavíš v portálu
CA EET a nahraješ ho; Shipard na blížící se konec platnosti upozorní.

**Kam zprávy na daném serveru jdou, v aplikaci nenastavíš.** Ostrý provoz,
zkušební prostředí, nebo nikam — to nastavuje jen správce serveru.

**Jen česká evidence.** Jiné státy zatím ne.

## Budovy (doplněk)

**Fakturace smluv umí jen pravidelný nájem.** Smlouva s periodicitou
vystavuje koncepty faktur ze svých řádků (viz
[Smlouvy](budovy/smlouvy.md)); dál toho umí málo:

- Faktura vznikne vždy jako **koncept** — potvrdit a odeslat ji musíš ty.
- Text dokladu zná jen proměnnou `{období}`; názvy míst smlouvy do něj
  dosadit nejde.
- Faktura nese **Středisko** smlouvy, ale ne smlouvu samotnou — v deníku
  ani v dokladech podle smlouvy nevyfiltruješ. Faktury smlouvy najdeš na
  její záložce **Fakturace**.
- Změna šablony řádků na druhu se do existujících smluv nepropíše.

**Volná místa nevyfiltruješ a obsazenost v čase neuvidíš.** Strom míst
ukazuje štítkem, co je pronajaté dnes a co od kdy, a detail místa má
záložku **Smlouvy** (viz [Místa a obsazenost](budovy/mista.md)). Filtr
„jen volná místa“, přehled obsazenosti v čase (časová osa) a rezervace
míst nejsou. Štítek se nedědí — pronajatá kancelář neoznačí své patro ani
budovu.

**Jistota, zálohy na služby, vyúčtování, měřiče a indexace nájmu nejsou.**

**Pořadí míst na smlouvě nezměníš přetažením.** Místa se řadí tak, jak
jsi je přidal; jiné pořadí uděláš odebráním a novým přidáním. Nové místo
z formuláře smlouvy nezaložíš — založ ho v číselníku míst.

**Smlouvy ze starého Shipardu se nepřevádějí.**

---

## Import dat (doplněk)

Doplněk **Importy — surová vrstva a převodník** zatím převádí jen
**úvodní nastavení, účetní rozvrh, číselníky, osoby, položky, přípravu dokladů a doklady**: v sekci **Import dat**
rozhodneš, kam která hodnota zdroje patří, a akcí **Převést** nastavíš
první měsíc fiskálního roku, domácí měnu a agendu DPH a založíš fiskální
roky s měsíci, vlastní firmu s adresami, registrace DPH, účty, bankovní
účty, střediska, osoby s adresami a bankovními účty, položky s druhy, druhy dokladů s pravidly účtování a číselné řady dokladů; účty, saldokonta,
jednotky, druhy položek a číselné řady umí naplnit výchozími daty Shipardu (viz
[Kroky a oblasti převodu](import-dat/kroky-a-oblasti.md)
a [Jednotlivé oblasti převodu](import-dat/jednotlive-oblasti.md)).

**Mimo režim převodu nejde z rozsahu převodu ubrat to, co už je
převedené.** Co se převádí, vybereš a změníš tlačítkem **Co chci převést**
/ **Změnit výběr** na stránce **Převod dat**. Změnu, po které by ve zdroji
dat zůstaly záznamy převedené z oblasti, která se už převádět nemá,
ale průvodce mimo režim převodu odmítne — odstranit je umí jen
**Přestavět z rozhodnutí**, a to jde jen v režimu převodu. Přidat do
převodu jde vždy (viz
[Kroky a oblasti převodu](import-dat/kroky-a-oblasti.md#co-chci-převést-výběr-rozsahu)).

**Výběr v řádku je jen u účtů a cílů map.** Přímo v seznamu vybereš cíl
položky mapy (agenda **Položky map**) a účet účetní položky (seznam
**Položky** zobrazený jako tabulka, karta **Doplnit účty položek**). Jiné
pole záznamu v řádku seznamu upravit nejde — otevři záznam. **Nepřevádět**
v řádku položky mapy zvolit nejde — jen v jejím detailu.

**Závislý záznam, který ve starém systému zmizel, převod nesmaže.**
Měsíc fiskálního roku, adresu, bankovní účet osoby nebo pravidlo
účtování, které převod založil a původní systém je už nemá, nechá převod
být a oblast kvůli němu hlásí **Nejde převést**. Záznam odstraň sám
(u měsíce, adresy a účtu v záložce nadřazeného záznamu). U pravidla
účtování přesun do koše nestačí — oblast ho hlásí dál a označit ji jako
**Hotovo** nejde, dokud pravidlo ve zdroji dat je.

**Pravidla účtování se převedou jen s druhem, který převod zakládá.**
Druh položek nebo dokladů převedený na druh, který v Shipardu už je,
svá pravidla nepřenese — doplnit se dají jen ručně. **Schválit návrhy**
na to u druhů položek upozorní předem.

**Nepřevádět se ptá jen u jedné položky.** Hromadná schválení návrhů
**Nepřevádět** se neptají — co schválí, vypíše jejich potvrzení po
druzích návrhu.

**Schválit návrhy nad seznamem a záložka Konflikty chtějí zvolenou
mapu.** V agendě **Položky map** bez vybrané mapy tlačítko **Schválit
návrhy (N)** nad řádky není a záložka **Konflikty** se neukazuje —
vyber mapu filtrem **Mapa**, nebo přijdi tlačítkem ze stránky **Převod
dat**. Všechny mapy najednou schválí **Schválit návrhy** v nabídce
stránky (viz
[Rozhodování položek map](import-dat/rozhodovani-polozek.md)).

**Odemknout a rozhodnout položky samo neotevře.** Tlačítko u hotové
oblasti se štítkem **Potřebuje dorozhodnout** oblast jen odemkne; na
položky tě pak dovede její další tlačítko (**Schválit návrhy (N)**,
**Rozhodnout (N)**).

**Na sloučení upozorní převod jen u účtů.** Že víc starých hodnot míří
na jeden záznam, říká seznam položek jen v mapě účtů; u středisek, osob
nebo druhů položek si sloučení pohlídej sám ve sloupci **Cíl**.

**Co Převést změní, říká stránka jen názvy sloupců.** Věta u oblasti
a potvrzení vyjmenují nejvýš čtyři sloupce, ve kterých se záznamy liší;
původní a novou hodnotu vedle sebe neukáže ani **Ukázat rozdíly** — tam
je u záznamu jen, které sloupce se mění.

**Záznam, který drží kód, si z okna konfliktu neprohlédneš všude.**
Odkaz s náhledem je v okně **Vyřešit konflikt** u účtů, středisek, osob,
položek a dalších oblastí, jejichž záznamy mají v Shipardu vlastní
seznam; u oblasti bez něj okno řekne jen, kdo kód drží.

**Účet doplněný položce ručně nepřežije Přestavět z rozhodnutí.** Účet,
který vybereš na kartě **Doplnit účty položek** nebo v seznamu
**Položky**, je údaj položky ve zdroji dat — přestavba zdroj dat smaže
a postaví znovu z rozhodnutí map. Přežije jen účet vybraný v mapě účtů
(**Rozhodnout účty**). Přidáš-li později do převodu doklady, navrhne
Shipard ručně doplněný účet v mapě účtů sám (**Doplněno u položek**) —
schválený návrh už přestavbu přežije. Po dokončení převodu (v ostrém
provozu) už přestavba nejde a účet položky zůstává.

**Rozhodnutý parametr převod nepřepíše.** Když je první měsíc fiskálního
roku, domácí měna nebo agenda DPH už nastavená jinak, než navrhuje původní
systém, převod ji nechá být a ohlásí konflikt — hodnotu změníš jen sám
v **Nastavení zdroje dat**. Totéž platí pro účtovou osnovu a doplňování
výchozí osnovy v kroku **Účetní rozvrh**.

**Změna způsobu oblasti převedená data sama nepředělá.** Když oblast,
která už má záznamy z původního systému, přepneš na **Výchozí Shipardu**,
**Ručně** nebo **Nepřevádí se**, převod je nesmaže — oblast má stav
**Data z jiného způsobu** a do dat se změna promítne až akcí **Přestavět
z rozhodnutí**, která smaže data zdroje dat a postaví je znovu. Totéž platí ve způsobu
**Výchozí Shipardu** pro vlastní účet, kterému **Založit v cíli** po
převedení zrušíš.

**V oblasti plněné ručně se z mapy nezakládá.** Volba **Založit v cíli**
tam není — záznam založ sám a položku na něj zmapuj. Ve způsobu **Výchozí
Shipardu** jde **Založit v cíli** zvolit (vlastní účet navíc k výchozí
osnově), Shipard ho ale sám nenavrhuje a hromadně ho zvolit nejde —
položku po položce (jen skupině starých účtů, které míří na týž účet,
ho dá najednou tlačítko **Založit je zvlášť**). Účtu, jehož číslo výchozí osnova má, tak vlastní
podobu z původního systému nedáš: oblast ohlásí konflikt a akce **Vyřešit
konflikt** u položky nabídne jen **Sloučit** s účtem osnovy nebo
**Nepřevádět** — pod jiným číslem účet (ani fiskální rok) založit nejde.

**Saldokonta se z původního systému nepřevádějí.** Oblast **Saldokonta**
jde naplnit jen výchozími saldokonty Shipardu, nebo ručně.

**Z dokladů se převádějí jen faktury vydané, faktury přijaté a účetní
doklady.** Opravné daňové doklady, zálohové faktury, pokladní doklady
a bankovní výpisy převod zatím nepřevádí — na stránce **Převod dat** jsou
u oblasti **Doklady** ve skupině **Nepřevádí se** nebo mají nález
**Blokováno** s důvodem. Nepřevádějí se ani **přílohy dokladů** a převedený
doklad nemá vyplněné pole **Vystavil**. Počáteční stavy a párování úhrad
z banky přijdou s dalšími kroky převodu; plán kroků dnes končí krokem
**Doklady** (se zapnutým doplňkem **Budovy** krokem **Smlouvy**).

**Převedená smlouva nemá číslo z původního systému.** Krok **Smlouvy**
(jen s doplňkem **Budovy**) dá smlouvě nové číslo podle jejího druhu
a roku zahájení. Šablonu řádků na druhu převod nepřevádí a u smlouvy ani
druhu není štítek **Převzato převodem**. Období vyfakturovaná v původním
systému se nepřenášejí — pole **Fakturovat od** u převedené smlouvy musí
být první období, které původní systém ještě nevyfakturoval.

**Poštu ani tržby ze zdroje dat v převodu z aplikace nepovolíš.** Dokud
převod neskončí, zdroj dat neposílá poštu ani tržby do evidence tržeb.
Poštu může přesměrovat nebo omezit na vybrané adresy jen správce serveru;
evidenci tržeb během převodu zapnout nejde vůbec. Tržby zahozené během
převodu se po jeho skončení neodešlou a poslat je dodatečně nejde.

**Převedený doklad převod neopraví ani nesmaže.** Když se doklad po
převodu změní v původním systému nebo změnou rozhodnutí v mapě, dostane
v agendě **Doklady převodu** stav **Změněno ve zdroji**, doklad, který
z původního systému zmizel, stav **Zmizelo ze zdroje** — doklad ve zdroji
dat zůstává, jak vznikl. Oprav ho ručně, nebo použij **Přestavět
z rozhodnutí** (viz
[Přestavět převod z rozhodnutí](import-dat/prestavet-z-rozhodnuti.md)).

**Nálezy dokladů nejde přijmout.** Oblast **Doklady** jde označit jako
**Hotovo**, až žádný doklad nemá nález — doklad, který převést nejde
a nevadí ti to, zatím nejde odložit jako přijatou odchylku.

**Číselné řady skladů se nepřevádějí** a řady pokladen se nepřevádějí
z původního systému: pokladna převedená v oblasti **Pokladny** dostane
nové řady pokladních dokladů a prodejek se svým kódem, vzorec čísla
z původního systému se nepřebírá. Oblast **Číselné řady** převádí jen
řady, které nepatří k pokladně ani skladu. U převedené řady převod
nenastaví odesílatele e-mailu, autora automaticky vystavených dokladů ani
platnost — doplň je sám. Řadu typu dokladu, který Shipard nemá, převod
nezaloží. Řadu pro účetní doklady majetku převod nenastaví: po skončení
převodu si Shipard založí vlastní řadu **Majetek**, i když jsi z původního
systému převedl jinou — zkontroluj ji v nastavení majetku.

**Ceníky, sklad, kódy dodavatelů ani EAN se u položek nepřevádějí.**
Položka vzniká s kódem, názvem, druhem, jednotkou, daňovou skupinou,
cenou bez DPH a s DPH a u účetní položky s účtem. Do daňové skupiny ji
převod zařadí podle sazby DPH, kterou má v původním systému — vždy do
jedné ze základních skupin Shipardu; vlastní skupiny nezakládá. **Bez
skupiny zůstane** účetní položka, položka se sazbou, kterou převod
nezná, a všechny položky původního systému, který není plátce DPH nebo
má jinou registraci k DPH než českou. **Starší cenu, u které původní
systém nevedl, zda je s DPH, převod nepřevezme** — položce, která má jen
ji, cenu doplň sám. Ceny se nepřepočítávají: položka dostane cenu bez
DPH a cenu s DPH tak, jak je původní systém má, i když si sazbou
neodpovídají. Mají-li v původním systému dvě položky stejný kód, převod
druhé náhradní kód nevymyslí — položku mapy převeď na první, nebo ji
nepřeváděj.

**Kontaktní osoby partnerů se nepřevádějí.** Krok **Osoby** převádí osobu
s adresami a bankovními účty; kontakty u osoby doplníš sám. Osobě, jejíž
kód Shipard neumí přijmout (prázdný nebo delší než 10 znaků), převod náhradní kód
nevymyslí — založ ji sám a položku mapy převeď na ni.

**Druhou vlastní firmu převod nezaloží.** Když zdroj dat vlastní firmu už
má, akce **Převést** oblasti **Vlastní firma** skončí bez zápisu a detail
oblasti poradí, co dál — existující firmu převod nepřepíše ani nedoplní.
Údaje vlastní firmy převod neověřuje v registru.

**U registrace DPH převod nenastaví podací údaje.** Doplň je po převodu
sám v **Nastavení aplikace**. Správce daně nastaví jen tehdy, když ho
původní systém u registrace má jako osobu a ta je v mapě **Osoby**
rozhodnutá; jinak ho doplň také sám.

**Způsob oblasti se podle návrhu původního systému sám nezvolí.** Návrh
(například **Nepřevádí se** u středisek) je jen předvybraná hodnota
v okně **Způsob**; uložit ji musíš sám.

**Kroky a oblasti převodu nezměníš.** Které kroky převod má, v jakém pořadí
jdou a které oblasti do nich patří, je dané — vlastní krok ani oblast
nepřidáš a pořadí nepřeskočíš.

**Náhled oblasti na stránce Převod dat je jen k nahlédnutí.** Tabulka
ukazuje prvních dvacet řádků a zbytek počtem, osoby jen počty; hledat,
řadit ani upravovat v náhledu nejde — na to je agenda, kam záznamy patří.
Účtový rozvrh je ve stromu celý. Grafy ani přehled chyb převodu stránka
nemá.

**Fiskální roky se nepřevádějí samy, když je původní systém nedává.**
Oblast, pro kterou převod nemá hodnoty zdroje, jde plnit jen **Ručně**.

**Jednotlivé fiskální roky k převodu nevybereš.** Převádějí se všechny
roky od prvního převáděného roku; rok uprostřed vynechat nejde.

**Záznam, který převod jednou založil, nesmaže.** Když ho rozhodnutí mapy
už nechce, převod ho archivuje. Smazat ho musíš sám. Totéž platí pro měsíc
fiskálního roku, který v původním systému zmizel — převod na něj jen
upozorní.

**Jeden zdroj dat má nejvýš jeden otevřený zdroj převodu.** Další zdroj
převodu jde přidat, až správce serveru ten předchozí zamkne.

**Bez konektoru mapy nevzniknou.** Co zdroj má a jaké jsou jeho hodnoty,
říká konektor daného systému; ten není součástí Shipardu a doplňuje ho
správce serveru. Zdroj bez konektoru to ukáže v seznamu i v detailu.

**Zdroj nenapojíš z aplikace.** Napojení zdroje převodu na vzdálený zdroj
nastavuje správce serveru. Teprve u napojeného zdroje načteš nový snímek
sám tlačítkem **Načíst nový snímek** (viz
[Načtení nového snímku zdroje](import-dat/nacteni-snimku.md)); u zdroje bez
napojení ho načítá správce serveru z příkazové řádky.

**Po Přestavět z rozhodnutí se nezaloží samo všechno.** Akce **Přestavět
z rozhodnutí** smaže data zdroje dat, rozhodnutí v mapách i stav oblastí
nechá a záznamy oblastí plněných ze zdroje podle nich na konci sama znovu
založí (viz
[Přestavět převod z rozhodnutí](import-dat/prestavet-z-rozhodnuti.md)).
Záznamy, které jsi
založil ručně, a cíle, na které položky map jen ukazovaly, zpátky
nevzniknou; seznam **Položky map** takový cíl ukazuje červeně. Výchozí
účty a saldokonta — a k nim vlastní záznamy z voleb **Založit v cíli** —
se doplní znovu jen v oblastech plněných způsobem **Výchozí Shipardu**.

**Převod z aplikace nedokončíš.** Zdroj dat po převodu převede do ostrého
provozu správce serveru; akce **Dokončit převod** v aplikaci zatím není.
Co se při tom stane, popisuje
[Zkušební režim a ostrý provoz](zkusebni-rezim.md).

**Běžící načtení snímku nejde zrušit** a nejde ani naplánovat, aby se
snímek načítal sám v daný čas — spouští se ručně.

**Návrhy jsou jen tři:** stejný kód v cíli, nepoužito v převáděném období
a založit v cíli. AI cíl nenavrhuje a pravidla ani výjimky map zatím nejsou.

**Obnova map běží hned, ne na pozadí.** U velkého zdroje si na výsledek
akce **Obnovit mapy** a na uložení prvního převáděného roku chvíli počkáš.

**Převodní můstek účtů potřebuje konektor, který umí obraty účtů.** Bez něj
report zdroj přeskočí a napíše to. Můstek ukazuje jen **obraty** v období —
počáteční stavy ani kontrolu rozvahy nedělá — a jeden starý účet posílá
vždy na jeden nový: rozdělit účet podle obsahu pohybu zatím nejde.

---

## Druhy dokladů

[Druhy dokladů](uctarna/druhy-dokladu.md) slouží k třídění a jako
podmínka [pravidel účtování](uctarna/pravidla-uctovani.md). Co zatím
chybí:

- **Podle druhu nejde filtrovat** seznam dokladů ani přehledy.
- **AI vytěžení druh nenavrhuje.** Doklad z došlé pošty dostane druh jen
  z číselné řady; jiný vybereš ručně.
- **Zakázka ani smlouva druh dokladu neurčují** — faktura z periodické
  fakturace dostane druh podle své číselné řady.

## Pravidla účtování

[Pravidla účtování](uctarna/pravidla-uctovani.md) zatím neumí:

- **Přeúčtovat samo po uložení pravidla.** Už zaúčtované doklady
  přepočítáš tlačítkem **Přeúčtovat doklady** u pravidla.
- **Přeúčtovat zamčené doklady.** Doklady v uzavřeném období DPH nebo
  uzamčeném účetním měsíci hromadné přeúčtování přeskočí.
- **Pravidla v datových sadách.** Převod z jiného systému pravidla
  přenese jen u druhů dokladů a druhů položek, které převod zakládá;
  pravidlo bez druhu (jen podle položky, partnera nebo syntetiky)
  nepřevádí.
- **Podmínka podle číselné řady, střediska nebo zakázky.**
- **Zvlášť pro stranu MD a DAL** a **pro zaúčtování DPH** — účty DPH
  určuje kód DPH řádku.

## Kde ještě nemusí souhlasit čísla

Správnost čísel je pro nás priorita číslo jedna. Známé případy, kdy
výsledek zatím sám nesedí:

- **Doklad uložený dřív, než vznikl jeho fiskální rok** — zůstane
  nezaúčtovaný i poté, co rok založíš, a **Přeúčtovat** mu nepomůže.
  Musíš ho dát do opravy a vrátit do **V pořádku**; postup je na stránce
  [Když se doklad nezaúčtuje](uctarna/kdyz-se-doklad-nezauctuje.md).
  Shipard na něj upozorní kartou chyby účtování.

- **Vratka dobropisu z bankovního výpisu** — dobropis vydané faktury vede
  Shipard v saldokontu jako závazek a přijatý dobropis jako pohledávku.
  Když ho pak zákazník nebo dodavatel skutečně vrátí z účtu, platba
  skončí v **Nespárované platby** a případ zůstane otevřený, dokud ji
  nepřiřadíš ručně. Vratku přeplatku (zaplaceno víc, než bylo
  fakturováno) spáruje sám.

Když najdeš rozdíl, chceme ho vědět i kdyby byl o korunu. Jak ho nahlásit
je v [TESTERS.md](../TESTERS.md).

---

## AI vytěžení faktur

- **Vytěžení není zaručeně správné.** Je to návrh ke kontrole, ne hotový
  doklad. Vysoká **Jistota** znamená, že model neměl pochybnost — ne že má
  pravdu.
- **Z jednoho e-mailu vznikne nejvýše jeden návrh dokumentu.** Když zpráva
  nese víc dokumentů (dvě faktury, faktura + smlouva), AI vytěží jen ten
  hlavní; ostatní nálezy uvidíš na kartě jako poznámku a založíš je ručně.
  Je to vědomé omezení, ne chyba čtení — víc faktur pošli každou
  samostatným e-mailem.
- **Nedá se to nastavit „na dodavatele".** Zvyklosti se sice zohledňují
  z tvé dosavadní historie, ale nemáš žádnou obrazovku, kde bys pravidla
  pro konkrétního dodavatele zadal ručně.
- **Analýzu nespustíš, kdy se ti zachce.** První běží automaticky po
  doručení zprávy; ručně jde jen **Znovu analyzovat** u zprávy, která už
  je analyzovaná nebo u které analýza selhala. Zprávu v Archivu nebo
  v koši znovu analyzovat nelze.
- **Pravidlo odesílatele Shipard sám nenavrhne.** I když poštu od stejné
  adresy opakovaně odklízíš ručně, návrh pravidla nepřijde. Pravidlo si
  založíš sám v **Nastavení → Ostatní → Pošta → Pravidla odesílatelů**,
  viz [Příjem pošty](posta/prijem-posty.md).
- **Předzpracování znovu nespustíš.** Když se nepovedlo stáhnout fakturu
  z odkazu nebo převést text e-mailu do PDF (badge **Hotovo s chybami**),
  v aplikaci není tlačítko, které by to zkusilo znovu. Dokument stáhni
  ručně a nahraj ho na Dashboard; **Znovu analyzovat** předzpracování
  neopakuje.
- **Text řádku v náhledu návrhu neupravíš.** Řádek dostane text tak, jak
  ho AI přečetla — název položky a za pomlčkou případný doplňující popis
  (fakturované období, číslo služby). Přesně tento text vidíš v náhledu
  a přesně ten skončí na dokladu; opravit ho jde až v Konceptu po
  **Vystavit koncept**.
- **Kontaktní osoba z faktury zůstává jen v náhledu.** Jméno uvedené
  u dodavatele nebo odběratele („Vyřizuje“, „Attn“, jméno nad názvem
  firmy) AI přečte a náhled návrhu ho ukáže jako **Kontakt**. Na doklad
  ani k dodavateli do **Osob** se nepřenáší; potřebuješ-li ho evidovat,
  doplň ho u dodavatele ručně.
- **EAN z faktury se neukládá.** Čárový kód zboží na řádku faktury AI
  přečte, ale na doklad ani na položku se nepřenese — u položky ho
  doplníš ručně.
- **Samovyměření (reverse charge) má v návrhu své meze.** Fakturu za
  služby nebo zboží z EU, služby ze třetí země a tuzemské přenesení
  daňové povinnosti (stavební práce, odpad a šrot, mobilní telefony,
  kovy, obiloviny, povolenky a další) návrh zpracuje sám: kód DPH řádků
  určí podle údajů na dokladu a **DPH rekapitulaci** přepočítá
  s oddaňovacím řádkem. U tuzemského přenesení k tomu převezme z faktury
  **Předmět plnění**; když ho nepozná, vybereš ho v náhledu (viz
  [Kontrola vytěžení](posta/kontrola-vytezeni.md)). Sníženou sazbu
  u samovyměření sám nepozná (dá základní) — vyber ji v náhledu kliknutím
  na odznak u sazby řádku. Fakturu se zahraniční DPH (hotel nebo tankování v cizině)
  a službu ze zahraničí se zvláštním místem plnění (ubytování, jízdenky
  a letenky, stravování, nájem a služby k nemovitosti, mýto, parkování)
  návrh zpracuje jako doklad *Bez DPH* — postup je v
  [Kontrole vytěžení](posta/kontrola-vytezeni.md). Co zatím neumí:
  **dovoz zboží ze třetí země** (DPH se řeší z celního dokladu, ne
  z faktury dodavatele) a **smíšenou fakturu ze zahraničí** — část řádků
  se zahraniční DPH nebo se zvláštním místem plnění a část se
  samovyměřením. U dovozu v nabídce kódů v náhledu nic není, návrh skončí
  chybou kódu DPH a doklad založíš ručně; u smíšené faktury vyber kód
  u každého řádku, nebo dej celému dokladu **Režim DPH** *Bez DPH*.
- **Předmět plnění u přenesení daňové povinnosti si Shipard nedomyslí.**
  Řádek s kódem DPH pro tuzemské přenesení daňové povinnosti potřebuje
  **Předmět plnění** (kód pro kontrolní hlášení) a bez něj doklad nejde
  dát **V pořádku**. Výchozí hodnota podle partnera ani podle položky
  není — vybíráš ho na každém řádku. Shipard také **neposuzuje, jestli
  plnění přenesení podléhá** (například hranici 100 000 Kč u mobilních
  telefonů, kovů nebo obilovin) — řídí se tím, jaký kód DPH na řádek dáš.
  Na vytištěné faktuře předmět plnění není; text *Daň odvede zákazník*
  ano.
- **Starší doklady s přenesením daňové povinnosti nemají předmět plnění.**
  Doklad potvrzený dřív, než se předmět plnění začal evidovat, ho na
  řádcích nemá. Kontrolní hlášení u něj hlásí chybějící kód předmětu
  plnění a soubor pro portál se nevyrobí. Dej doklad do stavu **V opravě**,
  na řádcích doplň **Předmět plnění** a vrať ho **V pořádku**.
- **Periodická fakturace neumí řádek s přenesením daňové povinnosti.**
  Řádek předpisu zakázky předmět plnění nemá, takže za zakázku s kódem
  DPH pro přenesení daňové povinnosti se faktura nevystaví a běh fakturace
  u ní skončí chybou. Takovou fakturu vystav ručně.
- **Zahraniční DPH se nevrací.** Daň, kterou ti naúčtoval dodavatel v jiném
  státě, je na dokladu součástí ceny. Žádost o její vrácení z jiného
  členského státu Shipard nepřipravuje ani neeviduje.
- **Samovyměření u neplátce — identifikované osoby.** Když k datu faktury
  nemáš platnou **Registraci DPH**, návrh vznikne *Bez DPH* a daň se na
  něm nevyměří, ani když jde o fakturu s přenesením daňové povinnosti
  (služba z EU, zboží z EU). Náhled na to upozorní. Jsi-li identifikovaná
  osoba, daň z takové faktury musíš přiznat mimo tento doklad.

Když dodavatel přiloží fakturu ve formátu **ISDOC**, data se převezmou
přímo bez čtení AI — je to přesnější. AI se u něj použije jen na zařazení
řádků do kategorií, když k nim nemáš položku z historie. Vyplatí se
o ISDOC dodavatele požádat.

---

## Vnitřní AI asistent (Chat)

- **Asistent umí jen čtení.** Nezaloží ti doklad, nezmění záznam, nic
  neodešle. Poradí, najde, spočítá — provést to musíš ty.
- **Neví o všem.** Když se ptáš na postup a asistent odpoví, že to neví,
  je to správná odpověď — lepší než vymyšlený návod.
- **Test AI jen z konzole.** Tlačítko „Otestovat“ v Nastavení není —
  nastavení ověří správce příkazem `shpd-ds ai-test`; detail funkce
  ukazuje, jak by volání dopadlo, bez skutečného volání.

---

## Správa dat a provoz

- **Zpracování AI v EU jen s vlastním účtem AWS.** Doklady nechá v EU
  zpracovat připojení na platformě **Amazon Bedrock (EU)** s dlouhodobým
  klíčem z tvého účtu AWS (viz [AI — připojení, funkce a modely](nastaveni-ai.md)).
  Hostovaný Shipard s klíčem od provozovatele zatím volá Anthropic přímo
  (data v USA); krátkodobé klíče Bedrocku ani přihlášení rolí AWS Shipard
  neumí.
- **Zálohu a obnovu svého datového zdroje si sám neuděláš.** Data
  zálohujeme my; obnova ze zálohy se dnes řeší přes podporu.
- **Datový zdroj se nedá smazat z rozhraní.** Napiš na podporu.
- **Ostrý provoz z aplikace nespustíš.** Zkušební zdroj dat (štítek
  **Zkušební režim** ve stavovém řádku) i zdroj dat po převodu převede do
  ostrého provozu správce serveru. Ani zkušební data si z aplikace
  nesmažeš a ostrý zdroj dat do zkušebního režimu nevrátíš. Viz
  [Zkušební režim a ostrý provoz](zkusebni-rezim.md).
- **O doplněk, který zapíná jen správce serveru, z aplikace nepožádáš.**
  Stránka **Doplňky** ho vypnutý neukáže a žádost z ní poslat nejde —
  napiš správci serveru. Zapnutý doplněk s větou **Spravuje správce
  serveru** tam ani nevypneš. Viz [Doplňky — zapnutí a vypnutí](doplnky.md).
- **Převod dat ze starého Shipardu neděláš sám.** Import existuje, ale
  spouštíme ho my a s tebou pak porovnáme kontrolní součty.
- **Uživatele a přístupy zakládáme ručně.** Viz [TESTERS.md](../TESTERS.md).
- **Poskytovatele přihlášení nenastavíš v aplikaci.** Kterým účtem
  (například firemním) se jde do zdroje dat přihlásit, nastavuje správce
  serveru. Uživatele a pozvánky si administrátor spravuje sám — viz
  [Uživatelé a pozvánky](uzivatele.md).
- **Odkaz pozvánky se znovu nezobrazí a uživatele bez e-mailu pozvat
  nejde.** Odkaz ukáže aplikace jen jednou, při vytvoření; pozvánka
  e-mailem i odkazem chce u uživatele vyplněný e-mail. Hromadné pozvánky
  nejsou.
- **Historii připojení a odpojení účtů v aplikaci neuvidíš.** Detail
  uživatele ukazuje, čím se přihlašuje teď; kdy a kdo který účet připojil
  nebo odpojil, přečte jen správce serveru.
- **Heslo uživateli neodebereš.** Odpojit jde jen účet poskytovatele;
  přístup ukončíš zrušením zaškrtnutí **Aktivní**.
- **Uživatelé nemají role.** Je jen běžný uživatel a **Administrátor**.
- **Kurzovní lístky jen od ČNB.** Denní kurzy devizového trhu a měsíční
  kurzy ostatních měn ČNB se stahují samy (denní každý pracovní den
  odpoledne po vyhlášení, měsíční na začátku měsíce) a najdeš je
  v **Nastavení → Účetnictví → Kurzovní lístky**. Celní kurz ani kurzy
  ECB Shipard nestahuje a měny mimo jeho číselník (například XDR) z lístku
  vynechá. Když lístek za pracovní den nepřibude ani další den, objeví se
  upozornění; dokud lístek pro dané datum chybí, doklad to ohlásí u pole
  **Kurz** a kurz zadáš ručně a výpis z účtu v cizí měně bez lístku
  Shipard nenahraje. Starší lístek než z minulého účetního roku se sám
  nedoplní — to uděláme my.

---

## Rozhraní

- **Nativní aplikace pro Mac, iPad a iPhone zatím není vydaná; pro
  Android a Windows se nechystá.** V Nastavení už je pro ni sekce **Zařízení**, ale
  bez aplikace v ní zařízení nezaregistruješ — viz
  [Zařízení a jejich registrace](zarizeni.md). Rozhraní je responzivní
  a Shipard si přidáš na plochu telefonu nebo nainstaluješ do počítače
  přímo z prohlížeče — viz [Instalace aplikace](instalace-aplikace.md).
  Takto nainstalovaná aplikace ale **nefunguje bez připojení**
  a **neposílá notifikace do telefonu**.
- **Report nevytiskneš ani neuložíš do PDF přímo ze Shipardu.** Stáhneš ho
  jako sešit pro Excel nebo jako CSV a vytiskneš z tabulkového procesoru —
  viz [Export reportu do Excelu nebo CSV](uctarna/export-reportu.md).
  **Seznamy** (faktury, osoby, účetní deník…) do souboru stáhnout nejde.
- **Filtr Zdroj ve fakturách nastavíš jen odkazem, ne ručně** — otevře
  ho karta na Dashboardu. V liště ho vidíš a zrušíš, jinou hodnotu mu ale
  nevybereš — tlačítkem ani slovem napsaným do hledání. Filtry se také **nepamatují** — po
  návratu do agendy je seznam zase ve výchozím stavu. Viz
  [Práce se seznamy](seznamy.md).
- **PDF se na telefonu v náhledu nezobrazí celé.** Na Androidu zůstane
  plocha náhledu prázdná, na iPhonu uvidíš jen první stránku. Týká se
  tabu **PDF** při kontrole dokladu z pošty, velkých náhledů příloh
  a náhledu tisku. Soubor si stáhni tlačítkem **Stáhnout** a otevři
  v telefonu, nebo kontrolu udělej na počítači.
- **Náhled přílohy vedle údajů potřebuje široké okno.** V detailu záznamu
  se PDF vedle údajů ukáže jen na velkém monitoru; na notebooku a v užším
  okně zůstávají přílohy na konci **Přehledu**. Formulář má náhled vedle
  polí i na notebooku, v úzkém okně a na telefonu ne — přílohy pak najdeš
  na záložce **Přílohy** (viz
  [Dokončení dokladu](faktury-prijate/dokonceni-dokladu.md)).
- **Anglické rozhraní není úplné.** Čeština je hlavní jazyk; v angličtině
  můžeš narazit na nepřeložené popisky.
- **Narazíš na nedodělané obrazovky.** Nic tím nerozbiješ tak, abychom to
  nespravili.

---

## Souvisí

- [Slovníček](slovnicek.md)
- [Pro testery](../TESTERS.md) — jak nahlásit chybu
- [Kam projekt směřuje](../docs/roadmap.md) — v jakém pořadí se chybějící
  věci dodělávají

---

*Poznámka pro AI asistenta: když se dotaz uživatele týká něčeho z téhle
stránky, řekni, že to Shipard zatím neumí, a nabídni náhradní postup, pokud
existuje. Nevymýšlej návod k funkci, která není.*

---

## Přehled firmy

**Přehled firmy** (v levém menu pod Dashboardem) skládá čísla z toho, co
už Shipard umí spočítat — nic nového nedopočítává. Proto dnes:

- **Nepřepočítává měny.** Každá měna je samostatný řádek, domácí měna
  první; součet „všeho v korunách“ přes kurz zatím není.
- **Pohledávky a závazky bere jen z obchodních faktur** — zálohové
  faktury, zálohy, půjčky a úvěry ze saldokonta v přehledu nejsou.
- **Vidí ho jen správce.** Práva pro ostatní uživatele přijdou později.
- **Obraty po zakázkách** a termíny ze Spisovny nebo z úkolů v něm nejsou;
  upozornění na pohledávky po splatnosti na Dashboard také zatím nechodí.
- Dokud nejsou do běžného účetního období převedené počáteční stavy,
  přehled místo pokladen, pohledávek a závazků řekne, že počáteční stavy
  chybí — nezkouší hádat.
