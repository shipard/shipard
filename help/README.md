# Uživatelská dokumentace Shipardu

Jak se v Shipardu dělají věci. Návody, ne popis vnitřností — technické
specifikace jsou v [`docs/`](../docs/README.md).

Shipard je ve stavu **alfa**, takže dokumentace vzniká postupně: nejdřív
zpracování došlé pošty a přijaté faktury, tedy to, co teď zkoušejí testeři.
Co chybí, se dozvíš na **podpora@shipard.cz** — a není hloupá otázka.

Tyhle stránky slouží dvěma čtenářům: tobě a vestavěnému AI asistentovi
(**Chat** v aplikaci). Když se zeptáš jeho, odpovídá z téhož textu.

> **Poprvé tady?** Jak si říct o přístup, co si vyzkoušet a jak nahlásit
> chybu je v [TESTERS.md](../TESTERS.md).

---

<!-- OBSAH:BEGIN — generováno scripts/help-index.py, needituj ručně -->

## Obsah

### Základy

| Stránka | Co v ní najdeš |
|---------|----------------|
| [Co Shipard dnes neumí](co-dnes-nejde.md) | Poctivý seznam chybějících funkcí a míst, kde ještě nemusí souhlasit čísla. |
| [Co Shipard umí](co-shipard-umi.md) | Úplný přehled agend, které v aplikaci jsou — a u kterých z nich už je napsaný návod. |
| [Doplňky — zapnutí a vypnutí](doplnky.md) | Kde administrátor zapne nebo vypne doplněk (Budovy, Evidence tržeb, Maloobchodní kasa), co se po zapnutí a vypnutí stane s daty a sekcemi, proč vypnutí někdy nejde, proč některý doplněk na stránce chybí nebo ho spravuje správce serveru a co dělat, když změna skončí jako Nedokončeno. |
| [Instalace aplikace na telefon nebo počítač](instalace-aplikace.md) | Jak si Shipard přidat na plochu telefonu nebo nainstalovat jako aplikaci do počítače — a co to znamená. |
| [AI — připojení, funkce a modely](nastaveni-ai.md) | Kde správce zadá klíč k AI, co je úroveň modelu, jak jedné AI funkci (třeba štítkům) nastavit jiný model, jak nechat doklady zpracovávat v EU přes Amazon Bedrock, co znamenají Úpravy požadavku a Stav volání a jak si nastavení ověřit příkazem ai-test. |
| [Informace o zdroji dat](o-zdroji-dat.md) | Kde zjistíš název a IČO vlastní firmy, adresu pro příjem pošty, plátcovství DPH, ID zdroje dat a kolik místa zabírají data a přílohy. |
| [První nastavení zdroje dat](prvni-nastaveni.md) | Jak čerstvý zdroj dat nastavit přes kartu Dokončit nastavení — vlastní firma, DPH, bankovní účet, účtová osnova, fiskální rok a domácí měna. |
| [Práce se seznamy](seznamy.md) | Jak v seznamu dokladů, osob nebo účetních zápisů najít, co hledáš — stav, hledání, filtry a období v liště nad seznamem, a jak filtr napsat přímo do hledání. |
| [Slovníček](slovnicek.md) | Co která věc v Shipardu znamená a jak se jmenuje v rozhraní. |
| [Uživatelé a pozvánky](uzivatele.md) | Jak administrátor přidá uživatele, pošle mu pozvánku e-mailem nebo mu předá odkaz pozvánky, kde vidí historii pozvánek a jak si pozvaný zvolí, čím se bude přihlašovat — heslem, nebo účtem poskytovatele. |
| [Začínáme](zaciname.md) | Co dělat po prvním přihlášení — dokončit nastavení, dostat do Shipardu první fakturu a zorientovat se v levém panelu. |
| [Zařízení a jejich registrace](zarizeni.md) | Kde v Nastavení zaregistruješ zařízení s nativní aplikací Shipardu, jak mu přiřadíš tiskárnu účtenek a pokladnu, jak z něj vytiskneš účtenku a jak ztracené zařízení zneplatníš. |
| [Zkušební režim a ostrý provoz](zkusebni-rezim.md) | Co znamená štítek Zkušební režim ve stavovém řádku, co v něm funguje stejně jako naostro a jak zdroj dat přejde do ostrého provozu. |

### Osoby

| Stránka | Co v ní najdeš |
|---------|----------------|
| [Kontakty a účely odesílání](osoby/kontakty-a-ucely.md) | Jak u odběratele nastavit, na které e-maily chodí faktury — kontakty osoby a jejich účely odesílání. |
| [Založení osoby](osoby/zalozeni-osoby.md) | Jak přidat dodavatele nebo odběratele — natažením české firmy z registru podle IČO, nebo ručně. |

### Položky

| Stránka | Co v ní najdeš |
|---------|----------------|
| [Obsahové štítky a položky k založení](polozky/obsahove-stitky.md) | Jak AI třídí náklady z faktur do kategorií, co s kartami v sekci Položky k založení na Dashboardu a kde spravovat štítky a pravidla dodavatelů. |
| [Účetní položky bez účtu](polozky/ucetni-polozky-bez-uctu.md) | Jak najít účetní položky, které nemají účet, a jak jim ho doplnit výběrem přímo v řádku seznamu, bez otevírání položky. |
| [Založení položky](polozky/zalozeni-polozky.md) | Jak přidat položku do katalogu, co je povinné, co Shipard doplní sám, jak fungují dvě ceny a daňová skupina a co na položce vědomě není. |

### Pošta

| Stránka | Co v ní najdeš |
|---------|----------------|
| [Když AI přečte fakturu špatně](posta/kdyz-ai-cte-spatne.md) | Kde se která chyba opravuje, kdy návrh spíš zamítnout a co z chyby nahlásit. |
| [Kontrola vytěženého dokladu](posta/kontrola-vytezeni.md) | Jak porovnat návrh dokladu s originálem faktury, co kontrolovat první a kdy návrh zamítnout. |
| [Odeslaná pošta](posta/odeslana-posta.md) | Kde najdeš všechno, co z Shipardu odešlo e-mailem — komu, kdy, s jakými přílohami a jak odeslání dopadlo; jak zprávu odeslat znovu, archivovat nebo smazat. |
| [Příjem pošty](posta/prijem-posty.md) | Jak dostat fakturu do Shipardu, co se s ní pak děje a jak si poradit s poštou, ve které není doklad ani dokument. |

### Úkoly

| Stránka | Co v ní najdeš |
|---------|----------------|
| [Úkoly](ukoly/ukoly.md) | Jak založit úkol a dát mu řešitele a termín, jak k úkolu psát komentáře, jak ho uzavřít nebo znovu otevřít, jak ho přeřadit jinému řešiteli a jak v úkolech hledat. |

### Faktury přijaté

| Stránka | Co v ní najdeš |
|---------|----------------|
| [Dokončení dokladu](faktury-prijate/dokonceni-dokladu.md) | Co se děje po Vystavit koncept — od Konceptu k V pořádku a co se tím spustí. |
| [Oprava dokladu](faktury-prijate/oprava-dokladu.md) | Jak opravit nebo zrušit přijatou fakturu, která už je ve stavu V pořádku, a čemu se přitom vyhnout. |
| [Zálohová faktura přijatá](faktury-prijate/zalohova-faktura-prijata.md) | Jak zadat výzvu dodavatele k platbě předem, proč není daňovým dokladem, co se stane po zaplacení a jak zálohu odečíst na konečné faktuře. |

### Faktury vydané

| Stránka | Co v ní najdeš |
|---------|----------------|
| [Z jaké adresy faktury odcházejí](faktury-vydane/odesilatel-faktur.md) | Jak nastavit adresu a jméno odesílatele e-mailů s doklady — výchozí adresu zdroje dat a jinou adresu pro doklady jedné číselné řady. |
| [Odeslání faktury e-mailem](faktury-vydane/odeslani-faktury.md) | Jak fakturu, zálohovou fakturu, pokladní doklad nebo prodejku poslat odběrateli e-mailem přímo z Shipardu — komu odejde, co je v příloze a co dělat, když odběratel nahlásí jinou adresu. |
| [Opravný daňový doklad (dobropis)](faktury-vydane/opravny-doklad.md) | Jak vystavit dobropis nebo vrubopis k vydané faktuře — tlačítko Vystavit opravný doklad v detailu faktury, ruční pořízení souhrnného dokladu, důvod opravy, sazby DPH a kurz podle původního plnění, vazba v detailu, jak vypadá vytištěný opravný doklad. |
| [Texty na tiscích](faktury-vydane/texty-na-tiscich.md) | Jak na faktury a další doklady přidat vlastní text — oznámení na pár dní nebo trvalý text na konci dokladu — a jak si přepsat předmět a text e-mailu, kterým doklad odchází. |
| [Tisk faktury](faktury-vydane/tisk-faktury.md) | Jak z hotové faktury nebo zálohové faktury dostat PDF — náhled, stažení, co na dokladu je, tisk stornovaného dokladu a proč se koncept netiskne. |
| [Vystavení faktury](faktury-vydane/vystaveni-faktury.md) | Jak vystavit fakturu odběrateli — od Přidat po V pořádku. |
| [Kdo doklad vystavil](faktury-vydane/vystavil-na-dokladu.md) | Kde se bere jméno u „Vystavil“ v zápatí dokladu, jak ho na dokladu změnit nebo vynechat a čí jméno ponesou doklady vystavené bez přihlášeného uživatele. |
| [Vzhled tištěných dokladů](faktury-vydane/vzhled-tisku.md) | Jak dát fakturám a dalším tištěným dokladům firemní barvu v hlavičce, přesunout logo vlevo nebo vpravo a vybrat, které kontakty tvé firmy budou v zápatí — jedno nastavení pro všechny tisky. |
| [Zálohová faktura](faktury-vydane/zalohova-faktura.md) | Kdy vystavit zálohovou fakturu (proformu) místo faktury, proč není daňovým dokladem a jak ji vystavit — od Přidat po V pořádku. |

### Pokladna

| Stránka | Co v ní najdeš |
|---------|----------------|
| [Kasa — nastavení](pokladna/kasa-nastaveni.md) | Jak zapnout doplněk Maloobchodní kasa, založit kasu k pokladně, nastavit jí úhrady, tisk účtenky a zásuvku, připravit skupiny s tlačítky položek a určit kasu zařízení. |
| [Kasa — prodej](pokladna/kasa-prodej.md) | Jak na prodejní obrazovce kasy složit prodej z tlačítek, hledáním nebo čtečkou, zaplatit hotově nebo kartou, zobrazit a vytisknout účtenku, najít dnešní prodeje a co dělat po výpadku připojení. |
| [Kasa — tisk účtenky z prohlížeče](pokladna/kasa-tisk-uctenky.md) | Jak z kasy otevřené v prohlížeči vytisknout účtenku na účtenkovou tiskárnu, jak nastavit papír, okraje a záhlaví v dialogu tisku a jak tisknout po zaplacení bez dotazu. |
| [Platba kartou, přes bránu a dobírkou](pokladna/platba-kartou-branou-dobirkou.md) | Jak nastavit platební terminál, platební bránu a způsob dopravy s protistranou, aby prodej kartou, přes bránu nebo na dobírku vytvořil pohledávku za tím, kdo ti peníze skutečně pošle. |
| [Pokladní doklad](pokladna/pokladni-doklad.md) | Jak zapsat příjem nebo výdej hotovosti či platbu kartou na pokladně — včetně úhrady faktury —, jak doklad vytisknout a co k tomu musí být nastavené. |
| [Prodejka](pokladna/prodejka.md) | Jak zapsat prodej za hotové, kartou, přes bránu nebo na dobírku na pokladně bez faktury, jak udělat vratku a jak prodejku vytisknout. |

### Zakázky

| Stránka | Co v ní najdeš |
|---------|----------------|
| [Nastavení zakázek](zakazky/nastaveni-zakazek.md) | Kde založíš druhy zakázek s typem a číselné řady zakázek, jak napsat vzorec čísla zakázky a co se po založení už nedá změnit. |
| [Periodická fakturace](zakazky/periodicka-fakturace.md) | Jak nastavit periodické zakázce fakturační předpis (druh, zakázka, řádky s platností), kdy a jak vznikají koncepty faktur, co s nimi udělat a jak období přegenerovat, obnovit nebo dovystavit. |
| [Zakázka na dokladech](zakazky/zakazka-na-dokladech.md) | Jak zapnout pole Zakázka na fakturách, pokladních a účetních dokladech, kdy ji dát na hlavičku a kdy jen na řádek, a kde pak zakázku najdeš v účetním deníku. |
| [Zakázky](zakazky/zakazky.md) | Jak založit zakázku, co znamenají čtyři typy zakázek, jak zakázka dostane číslo, jak funguje nadřazená zakázka a podzakázky a jak zakázku ukončit nebo zrušit. |

### Budovy

| Stránka | Co v ní najdeš |
|---------|----------------|
| [Místa a obsazenost](budovy/mista.md) | Jak v doplňku Budovy poznat ve stromu míst, co je pronajaté, od kdy a co je ve dvou smlouvách najednou, jak u místa najít jeho smlouvy a proč virtuální kancelář místo neobsazuje. |
| [Druhy smluv a číslování](budovy/nastaveni.md) | Kde upravíš druhy smluv doplňku Budovy, jak napsat vzorec čísla smlouvy, co znamená roční restart, jak druhu nastavit výchozí místo pro nové smlouvy, výchozí hodnoty fakturace a šablonu řádků pro nové smlouvy a co se u druhu po potvrzení už nedá změnit. |
| [Smlouvy](budovy/smlouvy.md) | Jak v doplňku Budovy založit nájemní smlouvu, přidat jí místa, potvrdit ji a dostat číslo, jak jí nastavit fakturaci (periodicita, řádky, přepisy hodnot druhu) a pracovat se záložkou Fakturace, co znamená varování o překryvu míst a jak smlouvu ukončit nebo zrušit. |

### Majetek

| Stránka | Co v ní najdeš |
|---------|----------------|
| [Evidence majetku](majetek/evidence-majetku.md) | Jak založit kartu majetku, kdy je věc drobný a kdy dlouhodobý majetek, co je cizí majetek, jak karta dostane inventární číslo a jak majetek vyřadit. |
| [Majetek na dokladech](majetek/naklady-na-majetek.md) | Jak přiřadit fakturu, pokladní nebo účetní doklad ke kartě majetku, jak z řádku pořízení rovnou založit kartu a kde na kartě uvidíš pořízení, náklady a výnosy. |
| [Nastavení majetku](majetek/nastaveni-majetku.md) | Kde nastavíš typy majetku, skupiny typů, účetní skupiny majetku a prefixy inventárních čísel — a co z toho karta majetku přebírá. |
| [Odpisy majetku](majetek/odpisy-majetku.md) | Jak na kartě nastavit daňové a účetní odpisy, zařadit majetek, zadat technické zhodnocení nebo snížení hodnoty, přerušit odpisy, vyřadit majetek a hromadně potvrdit odpisy za období. |
| [Přehledy majetku](majetek/prehledy-majetku.md) | Pět přehledů majetku — sestava odpisů, přírůstky a úbytky, daňové odpisy pro přiznání, soupis majetku a kontrola evidence proti účetnímu deníku — kdy který použít a co dělat, když kontrola hlásí nesoulad. |
| [Zaúčtování majetku](majetek/zauctovani-majetku.md) | Jak účetní odpisy, zařazení, technické zhodnocení a vyřazení majetku zaúčtovat jedním účetním dokladem za období, co se kam účtuje a jak zaúčtování období zrušit. |

### Místa

| Stránka | Co v ní najdeš |
|---------|----------------|
| [Místa a druhy míst](mista/mista-a-druhy-mist.md) | Jak založit strom míst od areálu po pracovní místo, jak se ve stromu pohybovat a přidat podřízené místo, co smí být pod čím, jak místo přesunout a kdy má místo adresu. |

### Evidence tržeb

| Stránka | Co v ní najdeš |
|---------|----------------|
| [Evidence tržeb — kontaktní platba](evidence-trzeb/kontaktni-platba.md) | Jak zaevidovat jako tržbu fakturu vystavenou Převodem, kterou zákazník zaplatil na místě QR kódem nebo kartou — akce Kontaktní platba, zaškrtávátko ve formuláři, zrušení a kde na dokladu tržbu uvidíš. |
| [Evidence tržeb — registrace a certifikát](evidence-trzeb/registrace-a-certifikat.md) | Jak zapnout doplněk Evidence tržeb (EET 2.0), založit registraci s evidenčními jednotkami, nahrát pokladní certifikát, zvolit režim a ověřit spojení se správcem daně. |
| [Evidence tržeb — tržby z dokladů](evidence-trzeb/trzby-z-dokladu.md) | Které doklady se evidují jako tržba, kdy a jak se tržba odesílá správci daně, co znamenají stavy tržby a upozornění, jak nastavit evidenční jednotku na číselné řadě a co udělá storno nebo oprava dokladu. |

### Účtárna

| Stránka | Co v ní najdeš |
|---------|----------------|
| [Datum sazby DPH](uctarna/datum-sazby-dph.md) | Jak dostat na doklad jinou sazbu DPH, než platí k jeho datu — DPPD u přijaté faktury přes změnu sazby, vlastní datum dokladu a data na řádcích u závěrečné faktury s odpočtem záloh. |
| [Podání DPH](uctarna/dph-podani.md) | Jak z živého výpočtu udělat podání, vyrobit soubor pro daňový portál a mít trvalý záznam toho, co jsi za období odevzdal. |
| [Živé výstupy DPH](uctarna/dph-zive-vystupy.md) | Jak si přečíst živé přiznání k DPH, kontrolní hlášení a souhrnné hlášení za zvolené období a co znamenají upozornění pod tabulkou. |
| [Druhy dokladů](uctarna/druhy-dokladu.md) | Jak si doklady jednoho typu roztřídit na druhy, jak druh založit a jak nastavit číselnou řadu, aby ho doklady dostávaly samy. |
| [Export reportu do Excelu nebo CSV](uctarna/export-reportu.md) | Jak stáhnout hlavní knihu, výsledovku, rozvahu nebo výstup DPH jako sešit pro Excel nebo jako CSV a co ve staženém souboru najdeš. |
| [Když se doklad nezaúčtuje](uctarna/kdyz-se-doklad-nezauctuje.md) | Co znamenají hlášky u chyby účtování, kde se která spravuje a proč doklad nemusíš rozebírat. |
| [Řádek mimo DPH a řádek bez kódu DPH](uctarna/kod-dph-radku.md) | Kdy dát řádku dokladu kód „Mimo DPH“, kdy „Osvobozeno“, co znamená upozornění, že řádek nemá kód DPH, a proč faktura od neplátce kódy nemá. |
| [Kód číselné řady a registrace DPH](uctarna/kod-rady-a-registrace.md) | Co je kód řady dokladů a kód registrace DPH, kde ho najdeš, kdy ho měnit a proč se neplete s kódem v čísle dokladu. |
| [Pravidla účtování](uctarna/pravidla-uctovani.md) | Jak určit, na kterou analytiku se účtuje podle druhu položky, druhu dokladu, osoby, pohybu nebo měny, jak se pravidla přebíjejí, kde je vidíš na kartě položky a druhu, na co tě Shipard upozorní a jak po změně pravidla přeúčtuješ doklady najednou. |
| [Přehled firmy](uctarna/prehled-firmy.md) | Jak na tom firma je v číslech — peníze, pohledávky, závazky, DPH a výsledek hospodaření na jedné obrazovce, s datem, ke kterému každé číslo platí. |
| [Střediska](uctarna/strediska.md) | Jak založit číselník středisek, zapnout středisko na dokladech, dát ho na hlavičku nebo jen na řádek a najít zápisy střediska v účetním deníku a na Kontaci. |
| [Tisk kontace](uctarna/tisk-kontace.md) | Jak k dokladu vytisknout Kontaci — PDF s účetními zápisy, kterými je doklad zaúčtovaný — a co na ní je. |
| [Uzamčení období](uctarna/uzamceni-obdobi.md) | Jak po podání DPH uzamknout tvrzení nebo celý fiskální měsíc, co zámek zastaví, jak vypadá zamčený doklad a jak zámek zase sundat. |

### Import dat

| Stránka | Co v ní najdeš |
|---------|----------------|
| [Kroky a oblasti převodu](import-dat/kroky-a-oblasti.md) | Jak projít převod z jiného systému krok za krokem ze stránky Převod dat — co říká Další krok, karty kroků a náhledy oblastí včetně účtového rozvrhu jako stromu; jak u každé oblasti zvolit způsob plnění, rozhodnout položky mapy, akcí Převést založit záznamy ve zdroji dat a oblast označit jako hotovou; jak jedním tlačítkem převzít úvodní nastavení ze zdroje včetně schválení návrhů a jak převod nastaví první měsíc fiskálního roku, domácí měnu a agendu DPH; jak převod založí vlastní firmu s adresami a bankovními účty a registrace DPH a co dělat, když zdroj dat vlastní firmu už má; jak převést osoby (odběratele a dodavatele) s adresami a bankovními účty, proč se navrhují jen osoby použité v převáděném období, jak návrhy schválit hromadně a co s osobou, kterou nejde založit; co znamená, že zdroj navrhuje způsob oblasti; proč se fiskální roky neschvalují po položkách a vznikají i s měsíci; co dělat s konfliktem, s nálezem (měsíc, který ve zdroji zmizel, rok, který nejde založit), s novými hodnotami po novém snímku a jak oblast odemknout; jak naplnit účetní rozvrh — převzít rozvrh z původního systému, nebo vzít výchozí osnovu Shipardu a staré účty na ni zmapovat —, jak vzniknou systémové účty a saldokonta, jak akcí Reset oblasti změnit způsob hotové oblasti a co znamená stav Data z jiného způsobu; co dělat s nevyřešeným odkazem — bankovním účtem, jehož účet v účetnictví se podle mapy účtů nepřevádí nebo ještě není rozhodnutý; jak převést pokladny — platné i ty, které původní systém vede v archivu —, jak pokladna dostane číselné řady pokladního dokladu a prodejky a jak se převede faktura placená hotově; jak převést položky — jednotky, druhy položek a základní daňové skupiny z výchozích dat Shipardu, vlastní jednotky původního systému jako mapa jednotek, typy položek původního systému jako mapa druhů, co znamená převzít druhy položek ze zdroje a které připravené druhy se pak po skončení převodu doplní, položky podle použití v převáděném období, jak položka dostane daňovou skupinu podle sazby a ceny bez DPH i s DPH a co s položkou, která čeká na jednotku, daňovou skupinu, druh nebo účet, nebo má stejný kód jako jiná; jak převést místa — druhy míst z výchozích dat Shipardu a strom míst z původního systému jedním Převést, co s místem, jehož nadřazené místo se nepřevádí, a s cyklem ve stromu; jak v kroku Příprava dokladů převést druhy dokladů s jejich pravidly účtování a jak podle nich dostanou druh číselné řady a doklady, co s řadou s pevným druhem, když se druh nepřevádí, a co dělat, když pravidlo účtování druhu dokladu nebo druhu položky nevzniklo; jak převzít číselné řady dokladů z původního systému, nebo vzít výchozí řady Shipardu a staré řady na ně zmapovat, a jak registrace DPH dostane správce daně podle mapy osob; jak v kroku Doklady doklady původního systému nejdřív zkontrolovat a pak převést na pozadí, co znamenají stavy a nálezy jednotlivých dokladů, kde se řeší a proč převedený doklad nejde opravit dalším převodem; jak se zapnutým doplňkem Budovy převést druhy smluv a smlouvy a proč převedená smlouva dostane nové číslo; co dělat, když schválená položka mapy míří na záznam, který ve zdroji dat už není; co je rozsah převodu, proč se některé oblasti nepřevádějí, které položky map převod potřebuje rozhodnout, jak se starému účtu navrhne jediný účet pod syntetikou a proč se položka bez dokladů převede i bez účtu; jak tlačítkem Co chci převést vybrat a změnit, co se převádí, co ukazuje karta Mimo rozsah, jak rozhodnout staré účty výběrem přímo v řádku a jak na kartě Doplnit účty položek doplnit účet účetním položkám převedeným bez účtu. |
| [Načtení nového snímku zdroje](import-dat/nacteni-snimku.md) | Jak na stránce Převod dat nebo v detailu zdroje převodu načíst nový snímek původního systému tlačítkem — co se děje na pozadí, kde je vidět průběh a výsledek a co dělat, když načtení selže. |
| [Přestavět převod z rozhodnutí](import-dat/prestavet-z-rozhodnuti.md) | Jak akcí Přestavět z rozhodnutí smazat data zdroje dat, do kterého převádíš z jiného systému, a nechat ho z dosavadních rozhodnutí převodu znovu postavit — co zůstane, co se smaže, co se založí samo, kde je vidět průběh a co dělat, když se akce nedokončí. |
| [Převodní můstek účtů](import-dat/prevodni-mustek.md) | Jak si před převodem z jiného systému ověřit mapu účtů — report ukáže obraty starých účtů ve zvoleném období seskupené podle nového účtu, co zůstalo nezmapované nebo se nepřevádí a jestli součty sedí se zdrojem. |
| [Začít převod od začátku](import-dat/zacit-od-zacatku.md) | Jak akcí Začít od začátku vrátit zdroj dat, do kterého převádíš z jiného systému, do stavu hned po načtení snímku — zahodit všechna rozhodnutí převodu i data zdroje dat; co zůstane, kde je vidět průběh, čím převod pokračuje a co dělat, když se akce nedokončí. |

<!-- OBSAH:END -->

---

## Když něco nejde

1. Podívej se do [Co Shipard dnes neumí](co-dnes-nejde.md) — možná to
   zatím fakt nejde a není to tvoje chyba.
2. Zkus se zeptat asistenta v **Chatu**.
3. Napiš na **podpora@shipard.cz**, nebo
   [založ hlášení na GitHubu](https://github.com/shipard/shipard/issues/new/choose)
   (pozor, hlášení jsou veřejná — pravidla jsou v [TESTERS.md](../TESTERS.md)).

---

[← README.md](../README.md) · [Pro testery](../TESTERS.md) · [Technická dokumentace](../docs/README.md)
