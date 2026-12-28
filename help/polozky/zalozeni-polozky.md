---
title: Založení položky
summary: Jak přidat položku do katalogu, co je povinné, co Shipard doplní sám, jak fungují dvě ceny a daňová skupina a co na položce vědomě není.
keywords: [položky, položka, nová položka, založit položku, přidat položku, katalog položek, druh položky, typ položky, jednotka, prodejní cena, cena položky, cena s DPH, cena bez DPH, dopočtená cena, daňová skupina, daňové skupiny, snížená sazba, základní sazba, změna sazby DPH, kód položky, kód druhu položky, kód druhu, SKU, EAN, ceník, sazba DPH u položky, účet u položky, účetní položka]
related: [polozky/ucetni-polozky-bez-uctu.md, uctarna/kod-dph-radku.md, uctarna/datum-sazby-dph.md, faktury-vydane/vystaveni-faktury.md, pokladna/prodejka.md, zakazky/periodicka-fakturace.md, posta/kontrola-vytezeni.md, co-dnes-nejde.md, co-shipard-umi.md, slovnicek.md]
---

# Založení položky

Položka je to, co se fakturuje — jeden řádek dokladu je jedna položka.
Katalog najdeš v **Základní → Položky**.

## Kdy to potřebuješ

Fakturuješ nebo přijímáš na faktuře něco, co v katalogu ještě není. Nebo
ti Shipard u vytěžené faktury z pošty nabízí u řádku **Vytvořit novou**
a ty chceš vědět, co se tím vlastně založí.

## Postup

1. **Otevři Základní → Položky** a dej **Přidat**.

2. **Vyplň Název.** Jediné pole, které za tebe Shipard nedoplní — a to,
   které se pak objeví na dokladu.

3. **Zkontroluj Druh položky.** Povinný, u nové položky předvybraný na
   **Ostatní**. Zakládat nic nemusíš: Shipard má připravené čtyři druhy,
   **Služba**, **Zásoba**, **Účetní položka** a **Ostatní**, a ty na
   začátek stačí. Vlastní druhy — pojmenované kbelíky jako *Konzultace IT*,
   *Materiál* nebo *Energie* — si můžeš přidat v Nastavení, když chceš
   položky členit podrobněji. Podle druhu se sám vyplní **Typ položky**;
   ten se zadat přímo nedá.

4. **Zkontroluj Jednotku.** Povinná, u nové položky předplněná na **Kus**.

5. **Cenu vyplň, jen když ji máš.** V sekci *Cena* jsou **Prodejní cena
   bez DPH** a **Prodejní cena s DPH** — stačí jedna z nich a povinná
   není žádná. U položek, které jen přijímáš na fakturách od dodavatelů,
   cena nemá co dělat.

6. **Vyber Daňovou skupinu, pokud položka nejde v základní sazbě.**
   Skupina říká, jak se položka daní: **Základní sazba**, **Snížená
   sazba**, **Osvobozeno s nárokem na odpočet**, **Osvobozeno bez
   nároku**, **Mimo DPH** (kauce, vratný obal, poukaz — položka, která
   není plněním), nebo tvoje vlastní. Pod polem vidíš, který kód DPH a sazbu
   skupina dává dnes. Povinná není — položka bez skupiny se počítá
   základní sazbou. Podle skupiny dostane řádek vydané faktury a prodejky
   **Kód DPH** sám.

7. **Ulož.** Tlačítka jsou **Uložit jako koncept** a **V pořádku**.
   Na dokladech se položka nabízí v obou stavech, takže tě Koncept
   nezdrží.

Nepovinné věci, které se snadno přehlédnou: **Popis** má vlastní tab,
**Kód** je na tabu **Nastavení** a **Platnost od** / **Platnost do**
v sekci *Platnost* na prvním tabu.

## Na co narazíš

**Připravené druhy se jmenují stejně jako typy.** Je jeden na každý typ,
proto ta shoda — druh *Služba* má typ *Služba*. Jak si založíš vlastní
druh, název a typ se rozejdou: *Konzultace IT* může být typu *Služba*.

**Typ položky se u používaného druhu už nezmění.** Dokud druh nemá ani
jednu položku, typ mu přepsat můžeš. Jak ho jednou něco používá, Shipard
změnu odmítne — typ ovlivňuje, jak se položka chová na dokladu, a měnit
ho pod hotovými doklady by přepsalo historii. Potřebuješ-li jiný typ,
založ nový druh.

**Druh položky má kód.** Kód je krátké označení druhu, podle kterého ho
poznají importy a převod z jiného systému. Vyplňovat ho nemusíš: u nového
druhu ho Shipard navrhne z názvu (*Konzultace IT* → `konzultace-it`)
a obsazenému přidá číslo. Vlastní kód musí být mezi druhy jedinečný
a bez mezer. Čtyři připravené druhy mají kód pevný a změnit ho nejde.

**Druhou cenu Shipard jen ukáže, neuloží.** Vyplníš-li jedinou cenu, pod
prázdným polem se objeví dopočtená — třeba *Dopočteno: 31,25 při sazbě
12 % — jen se ukazuje, neukládá se*. Zadej tu cenu, kterou opravdu držíš:
kdo prodává za 35 Kč s daní, vyplní cenu s DPH a změna sazby mu ji
nepřepíše. V seznamu položek je cena s DPH, pokud ji položka má, jinak
cena bez DPH — s označením *s DPH* nebo *bez DPH*.

**Vyplníš-li obě ceny a neodpovídají si, Shipard upozorní a uloží obě.**
Hlídat si je pak musíš sám — po změně sazby se žádná nepřepočítá.

**Na položce je daňová skupina, ne sazba.** Sazby se mění, způsob zdanění
zboží většinou ne. Skupina proto drží kód DPH pro každé období zvlášť
a položky ve *Snížené sazbě* po změně sazby neupravuješ.

**Skupina někdy dnes kód nemá.** Pak se ceny nepřepočítávají a pod polem
je to napsané. Stává se to u vlastní skupiny s mezerou v platnosti.

**Na řádek dokladu jde z položky kód DPH i cena.** Když na vydané
faktuře, zálohové faktuře nebo prodejce vybereš položku, řádek dostane
**Kód DPH** podle její daňové skupiny — k datu sazby dokladu, takže po
změně sazby ten nový. Cena se vezme podle **Režimu DPH** dokladu: *Ze
základu* cena bez DPH, *Z ceny celkem* cena s DPH. Má-li položka jen
druhou z nich, Shipard cenu řádku dopočítá sazbou kódu, který řádek
dostal. Položka za 35 Kč s daní tak na prodejce v cenách s DPH stojí
přesně 35 Kč. Kód platí k datu, kdy jsi položku vybral: když datum
dokladu potom posuneš přes den, od kterého skupina dává jiný kód, řádek
se sám nezmění a doklad tě na to upozorní (viz
[Řádek mimo DPH a řádek bez kódu DPH](../uctarna/kod-dph-radku.md)).

**Položka bez skupiny kód DPH na řádku nemění.** Nový řádek má
předvybranou základní sazbu a ta zůstane; když ale položku vyměníš za
jinou bez skupiny, řádek si nechá kód té předchozí a pod polem **Kód
DPH** je na to upozornění. Zkontroluj ho.

**Skupina platí jen pro prodej v tuzemsku.** Na přijatých dokladech a při
prodeji do EU nebo mimo ni vybíráš kód DPH sám a z položky se bere jen
cena bez DPH.

**Neplátce DPH tato pole nevidí.** Když firma DPH nevede, položka má
jedinou cenu a daňová skupina ani cena s DPH se nezobrazí — leda že už
vyplněné jsou.

**Cena je jen v domácí měně.** Cena v cizí měně ani ceníky v Shipardu
nejsou — cenu na konkrétním dokladu přepíšeš přímo na řádku.

**Sekce Účetnictví se objeví jen u typu Účetní položka.** Jen u tohoto
typu má položka pole **Účet**; u ostatních typů se sekce vůbec
nezobrazí — a je to tak správně. **U běžné faktury účet neurčuje
položka, ale Pohyb řádku** (*Nákup zboží a materiálu*, *Nákup služeb*,
*Ostatní nákup*, u vydaných *Prodej služeb*, *Prodej zboží*). Účet
z položky se použije jedině u řádku s pohybem **Účetní položka**.
Pohyb se na řádku předvolí podle **typu položky**, kterou vybereš —
*Služba* dá nákup nebo prodej služeb, *Zásoba* zboží, *Účetní položka*
pohyb *Účetní položka*; změnit ho můžeš.

**Účetní položka bez účtu.** Položku jde uložit i bez účtu, ale doklad
s ní se nezaúčtuje správně. Všechny takové najdeš filtrem **Účet: Účetní
bez účtu** a účet jim doplníš přímo v seznamu (viz
[Účetní položky bez účtu](ucetni-polozky-bez-uctu.md)).

**Kód nevyplňuj, pokud nemusíš.** Necháš-li ho prázdný, Shipard
vygeneruje vlastní. Zadaný kód musí být v katalogu jedinečný; kód se
ukazuje ve výběru položky na dokladu před názvem, takže se vyplatí jen
tam, kde podle něj skutečně hledáš.

**SKU a EAN jsou pro importy.** Slouží k napárování položek při přenosu
dat odjinud. Když nic neimportuješ, nech je prázdné.

**Položku nemaž — ukonči jí platnost.** **Ukončit platnost** ji převede
do stavu **V archívu**: ve výběru na dokladu se přestane nabízet, ale
doklady, které ji už mají, zůstanou v pořádku. Smazat sice jde, ale
u položky, která je na hotovém dokladu, to nedělej.

**Položky vznikají i z došlé pošty.** Když AI na faktuře najde řádek,
který nemá v katalogu obdobu, nabídne ti u něj **Vytvořit novou** —
založí se tím položka se stejnými poli jako tady a rovnou se na doklad
připojí. Podrobnosti jsou v
[Kontrole vytěženého dokladu](../posta/kontrola-vytezeni.md).

## Vlastní daňová skupina

Pět základních skupin dodává Shipard a kódy DPH jim přiřazuje sám podle
zákona — v číselníku mají štítek **Základní** a jejich kódy změnit nejde.
Když ti nestačí, založ si vlastní:

1. Otevři **Nastavení → Položky → Daňové skupiny** a dej **Přidat**.
2. Vyplň **Název** (třeba *Knihy*); **Kód** Shipard navrhne z názvu.
   Skupinu ulož.
3. Na tabu **Kódy DPH** přidej řádky: **Kód DPH** a **Platnost od** /
   **Platnost do**. Obě data platí včetně, prázdné znamená bez omezení.

Tak zapíšeš i **změnu, která teprve přijde**. Knihy šly do konce roku
2023 ve druhé snížené sazbě a od roku 2024 jsou osvobozené: první řádek
má kód `cz-311` a *Platnost do* 31. 12. 2023, druhý kód `cz-124`
a *Platnost od* 1. 1. 2024. Položkám ve skupině se sazba změní sama —
a s nimi kód DPH na nových dokladech i na fakturách z periodické
fakturace, které mají kód na řádku předpisu prázdný.

Řádky jedné skupiny se nesmí v čase překrývat. Skupinu, kterou má některá
položka, nesmažeš — **Ukončit platnost** ji jen přestane nabízet a položky
si ji nechají. Číselník vidíš, jen když firma vede DPH.

## Souvisí

- [Účetní položky bez účtu](ucetni-polozky-bez-uctu.md) — jak je najít
  a doplnit jim účet v seznamu
- [Řádek mimo DPH a řádek bez kódu DPH](../uctarna/kod-dph-radku.md) —
  kódy DPH na řádku dokladu
- [Datum sazby DPH](../uctarna/datum-sazby-dph.md) — ke kterému datu se
  na dokladu bere sazba
- [Co dnes nejde](../co-dnes-nejde.md) — co s položkami a DPH zatím neumí
- [Kontrola vytěženého dokladu](../posta/kontrola-vytezeni.md) — kde se
  položky zakládají z vytěžené faktury
- [Co Shipard umí](../co-shipard-umi.md) — přehled ostatních agend
- [Slovníček](../slovnicek.md) — co znamenají stavy a názvy v rozhraní
