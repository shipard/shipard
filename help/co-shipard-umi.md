---
title: Co Shipard umí
summary: Úplný přehled agend, které v aplikaci jsou — a u kterých z nich už je napsaný návod.
keywords: [umí, neumí to, jde, zvládne, dokáže, podporuje, existuje, má, obsahuje, co všechno, kurz, kurzovní lístek, kurzy ČNB, cizí měna, seznam funkcí, přehled funkcí, agendy, moduly, sekce, menu, kde najdu, co tam je, spisovna, smlouvy, úkoly, účetní deník, účtový rozvrh, bankovní výpis, saldokonto, reporty, hlavní kniha, výsledovka, rozvaha, v tisících, export do Excelu, xlsx, csv]
related: [co-dnes-nejde.md, slovnicek.md]
---

# Co Shipard umí

**Všechno v téhle tabulce v aplikaci existuje a používá se.** Sloupec *Návod*
říká jen to, jestli je k tomu napsaný postup — **„návod není" neznamená
„nejde to"**. Dokumentace vzniká postupně, aplikace je dál.

Tabulka pokrývá **všechny agendy z levého menu** — žádná v ní nechybí.
Nejbližší chybějící věci a místa, kde ještě nemusí souhlasit čísla, jsou v
[Co Shipard dnes neumí](co-dnes-nejde.md).

---

## Nad sekcemi

Položky, které jsou v menu samostatně, nad ostatními sekcemi.

| Agenda | Co s ní uděláš | Návod |
|---|---|---|
| **Dashboard** | Domovská obrazovka. Ukazuje, co je právě potřeba udělat — nová pošta k vyřízení, upozornění z kontrol, rozdělané doklady. Většina práce začíná tady | [Začínáme](zaciname.md) · [První nastavení zdroje dat](prvni-nastaveni.md) · [Práce se seznamy](seznamy.md) · [Instalace aplikace](instalace-aplikace.md) |
| **Přehled firmy** | Jak na tom firma je v číslech — peníze v bance a pokladnách, pohledávky, závazky, DPH a výsledek hospodaření. U každého čísla je datum, ke kterému platí, a proklik do zdroje. Je to stav, ne seznam úkolů; vidí ho jen správce | [Přehled firmy](uctarna/prehled-firmy.md) |
| **Chat** | Vestavěný AI asistent. Odpovídá na otázky o tvých datech i na to, jak se v Shipardu co dělá. Jen čte — nic nezaloží ani nezmění | [AI — připojení, funkce a modely](nastaveni-ai.md) |
| **Došlá pošta** | Faktury a dokumenty, které přišly na tvou adresu pro příjem pošty. AI zprávu přečte celou a připraví z ní nejvýše jeden návrh — doklad, nebo dokument do Spisovny; co našla navíc, ukáže jako poznámku | [Příjem pošty](posta/prijem-posty.md) · [Kontrola vytěženého dokladu](posta/kontrola-vytezeni.md) · [Když AI přečte fakturu špatně](posta/kdyz-ai-cte-spatne.md) |
| **Odeslaná pošta** | Zprávy, které z Shipardu odešly e-mailem — dnes doklady poslané odběratelům. U každé je příjemce, text, přílohy a stav odeslání (**Odesláno**, **Ve frontě**, **Neodesláno**); zprávu jde odeslat znovu, archivovat a smazat, upravit ne. Zprávy vznikají jen odesláním dokladu — samostatný e-mail napsat nejde. Zprávy jednoho dokladu jsou i v jeho detailu | [Odeslaná pošta](posta/odeslana-posta.md) |
| **Spisovna** | Evidence dokumentů, které nejsou doklady — smlouvy, pojistky, revize. Řadí se do **Šanonů**. AI je pozná v došlé poště a nabídne je na Dashboardu k zařazení stejně jako faktury; záznam zařazený z pošty dostane všechny přílohy zprávy. Zprávu zařadíš i ručně tlačítkem **Zařadit do Spisovny**. U dokumentů s platností Shipard hlídá datum **Platí do** a včas upozorní | — |
| **Úkoly** | Úkoly s řešitelem a termínem. Každý má číslo a v detailu časovou osu — popis, komentáře a záznamy o tom, kdo úkol přeřadil, změnil termín nebo uzavřel. Komentuje se a uzavírá přímo v detailu; úkol jde uzavřít jako vyřešený, nebo bez řešení, a znovu otevřít. Seznam jde filtrovat podle řešitele a hledat v něm i podle čísla. Na Dashboard úkoly zatím nechodí a žádná další agenda s nimi nepracuje | [Úkoly](ukoly/ukoly.md) |

---

## Základní

| Agenda | Co s ní uděláš | Návod |
|---|---|---|
| **Osoby** | Dodavatelé, odběratelé i fyzické osoby v jedné evidenci. Firmu si doplníš z veřejného registru podle IČO. Ke každé osobě vedeš kontakty, adresy a bankovní spojení; u kontaktu určíš, co se na jeho e-mail posílá | [Založení osoby](osoby/zalozeni-osoby.md) · [Kontakty a účely odesílání](osoby/kontakty-a-ucely.md) |
| **Položky** | Co se na dokladech fakturuje — jeden řádek dokladu je položka. U položky se drží i to, čím se účtuje (druhy položek a měrné jednotky se nastavují v Nastavení). Položka nese **Daňovou skupinu** a prodejní cenu bez DPH, s DPH, nebo obě: řádek vydané faktury a prodejky podle nich dostane **Kód DPH** k datu sazby a cenu podle režimu DPH dokladu. Účetní položky bez účtu najdeš filtrem **Účet: Účetní bez účtu** a účet jim doplníš výběrem přímo v řádku seznamu zobrazeného jako tabulka | [Založení položky](polozky/zalozeni-polozky.md) · [Účetní položky bez účtu](polozky/ucetni-polozky-bez-uctu.md) · [Obsahové štítky](polozky/obsahove-stitky.md) |
| **Místa** | Číselník toho, kde se co nachází — areály, budovy, podlaží, místnosti a jednotlivá místa, každé s druhem (*Kancelář*, *Sklad*) a u areálu, budovy a venkovní plochy s adresou. Zobrazují se jako **strom**, který rozbalíš po úrovních; přepnout jde i na plochý seznam. Shipard hlídá, co smí být pod čím. Najdeš je v **Nastavení aplikace → Místa**; se zapnutým doplňkem **Budovy** jsou i v levém menu **Budovy → Místa** — je to tentýž číselník na dvou místech. S doplňkem má místo, které je ve smlouvě, štítek obsazenosti (**Pronajato**, **Pronajato od …**, **Pronajato 2×**) a jeho detail záložku **Smlouvy**. Místa používají smlouvy doplňku **Budovy**; **jiné agendy je zatím nepoužívají** | [Místa a druhy míst](mista/mista-a-druhy-mist.md) · [Místa a obsazenost](budovy/mista.md) |

---

## Nákup a Prodej

| Agenda | Co s ní uděláš | Návod |
|---|---|---|
| **Faktury přijaté** | Doklad od dodavatele. Vznikne z došlé pošty nebo ho zadáš ručně, projde stavy **Koncept** → **V pořádku**, zaúčtuje se a objeví se v saldokontu Faktura v cizí měně dostane **Kurz** k účetnímu datu sama z kurzovních lístků ČNB (**Nastavení → Účetnictví → Kurzovní lístky**, jen ke čtení) — i návrh z pošty; kurz jde přepsat, a když lístek pro to datum chybí, doklad to ohlásí u pole Kurz. Denní lístky ČNB se stahují samy každý pracovní den po vyhlášení, měsíční na začátku měsíce; chybějící lístek Shipard ohlásí upozorněním | [Dokončení dokladu](faktury-prijate/dokonceni-dokladu.md) · [Oprava dokladu](faktury-prijate/oprava-dokladu.md) · [Datum sazby DPH](uctarna/datum-sazby-dph.md) · [Druhy dokladů](uctarna/druhy-dokladu.md) |
| **Zálohové faktury přijaté** | Výzva dodavatele k platbě předem — kolik a kam máš zaplatit. Není to daňový doklad: DPH je na ní jen orientačně, nemá DUZP a do přiznání DPH nevstupuje. Zadáš ji ručně, po zaúčtování ji vidíš v saldokontu ve skupině **Zálohové faktury přijaté**; platba z banky nebo z pokladny ji uzavře a založí poskytnutou zálohu, kterou odečteš na konečné faktuře | [Zálohová faktura přijatá](faktury-prijate/zalohova-faktura-prijata.md) |
| **Faktury vydané** | Doklad pro odběratele. Vystavíš ho ručně, dostane číslo z číselné řady (řady se zakládají v Nastavení), spočítá se rekapitulace DPH, zaúčtuje se a jde do saldokonta. Hotovou fakturu si stáhneš jako PDF tlačítkem **Tisk**, nebo ji tlačítkem **Odeslat** pošleš odběrateli e-mailem — po jedné, hromadné odesílání zatím není. Dobropis či vrubopis je faktura s volbou **Opravný doklad**: nese původní doklad, datum jeho plnění a důvod opravy, sazby DPH bere k původnímu plnění | [Vystavení faktury](faktury-vydane/vystaveni-faktury.md) · [Opravný daňový doklad](faktury-vydane/opravny-doklad.md) · [Datum sazby DPH](uctarna/datum-sazby-dph.md) · [Řádek mimo DPH a řádek bez kódu DPH](uctarna/kod-dph-radku.md) · [Tisk faktury](faktury-vydane/tisk-faktury.md) · [Kdo doklad vystavil](faktury-vydane/vystavil-na-dokladu.md) · [Vzhled tištěných dokladů](faktury-vydane/vzhled-tisku.md) · [Texty na tiscích](faktury-vydane/texty-na-tiscich.md) · [Odeslání faktury e-mailem](faktury-vydane/odeslani-faktury.md) · [Z jaké adresy faktury odcházejí](faktury-vydane/odesilatel-faktur.md) · [Kód číselné řady a registrace DPH](uctarna/kod-rady-a-registrace.md) · [Druhy dokladů](uctarna/druhy-dokladu.md) |
| **Zálohové faktury vydané** | Výzva k platbě předem pro odběratele — kolik a kam má zaplatit. Není to daňový doklad: DPH je na ní jen orientačně, nemá DUZP a do přiznání DPH ani hlášení nevstupuje. Vystavíš ji ručně, dostane číslo z vlastní číselné řady, povinný je náš bankovní účet. PDF pro odběratele si stáhneš tlačítkem **Tisk**, e-mailem ji pošleš tlačítkem **Odeslat** | [Zálohová faktura](faktury-vydane/zalohova-faktura.md) · [Tisk faktury](faktury-vydane/tisk-faktury.md) · [Odeslání faktury e-mailem](faktury-vydane/odeslani-faktury.md) |
| **Prodejky** | Prodej za hotové, kartou, přes platební bránu nebo na dobírku na pokladně bez faktury. Patří vždy jedné pokladně (záložky dole pod seznamem), partner je nepovinný, vratka je záporný řádek. Hotovost se zaúčtuje na pokladnu, karta, brána a dobírka jako pohledávka za plátcem (terminál, brána, dopravce — nastavují se v **Nastavení → Účetnictví**) a DPH jde do přiznání. Prodejku si stáhneš jako PDF (A4) tlačítkem **Tisk**; **účtenku z pokladní tiskárny nevytiskneš** | [Prodejka](pokladna/prodejka.md) · [Platba kartou, přes bránu a dobírkou](pokladna/platba-kartou-branou-dobirkou.md) |

---

## Zakázky

| Agenda | Co s ní uděláš | Návod |
|---|---|---|
| **Zakázky** | Evidence zakázek čtyř typů — **Periodická** (smlouva pro budoucí periodickou fakturaci), **Externí jednorázová** (projekt pro zákazníka), **Interní průběžná** (režie) a **Interní jednorázová** (vnitřní úkol, zákazníka přebírá z nadřazené). Typ dává druh zakázky, zakázka vzniká v číselné řadě druhu (záložky dole) a při **V pořádku** dostane číslo podle vzorce řady; jednorázové zakázky mohou mít **Nadřazenou zakázku**. Hotovou zakázku **Ukončíš**, nerealizovanou **Zrušíš** (obě v archivu), přílohy má na záložce **Přílohy**. Se zapnutým **Zakázka na dokladech** (Nastavení → Účetnictví → Dimenze na dokladech) má pole **Zakázka** hlavička i řádky faktur, pokladních a účetních dokladů; detail zakázky má záložku **Deník** s obraty po letech a zápisy účetního deníku, účetní deník sloupec **Zakázka**. **Periodická zakázka** nese fakturační předpis (výchozí hodnoty na druhu, přepisy a řádky s platností na zakázce, `{období}` v textu, pevný VS) a noční běh z ní za každé splatné období vystaví **koncept** faktury nebo zálohové faktury vydané; záložka **Fakturace** ukazuje období, **Vystavit dlužná období**, **Přegenerovat** a **Obnovit**, Dashboard kartu konceptů ke kontrole. **Cena, předmět dodávky a vyhodnocení projektu zatím nejsou** | [Zakázky](zakazky/zakazky.md) · [Periodická fakturace](zakazky/periodicka-fakturace.md) · [Nastavení zakázek](zakazky/nastaveni-zakazek.md) · [Zakázka na dokladech](zakazky/zakazka-na-dokladech.md) |

---

## Budovy

Sekce je vidět, jen když je zapnutý doplněk **Budovy** — zapíná ho administrátor v **Nastavení aplikace → Aplikace → Doplňky** (viz [Doplňky](doplnky.md)).

| Agenda | Co s ní uděláš | Návod |
|---|---|---|
| **Smlouvy** | Evidence pronájmů v doplňku **Budovy** — kanceláře, byty, obchodní prostory, sklady, parkování a virtuální kanceláře. Smlouva má druh (ten dává typ), nájemce, zahájení a ukončení a jedno nebo víc **míst** z číselníku míst; typ smlouvy říká, jaké typy míst smí mít. Při **V pořádku** dostane číslo podle vzorce druhu a roku zahájení (*KA-2027-0001*). Stejné místo ve dvou platných smlouvách s překrývající se dobou Shipard ohlásí varováním, uložení nezastaví (virtuální kanceláře se nepočítají — místo neobsazují). Doběhlou smlouvu **Ukončíš**, nerealizovanou **Zrušíš** (obě v archivu); seznam má filtry **Druh** a **Typ smlouvy** a hledá i podle názvu místa, detail ukazuje místa s umístěním a proklikem. Druhy smluv s číslováním jsou v **Nastavení aplikace → Budovy**. Smlouva s periodicitou vystavuje za každé období koncept faktury ze svých řádků (záložka **Fakturace**) | [Smlouvy](budovy/smlouvy.md) · [Druhy smluv a číslování](budovy/nastaveni.md) · [Místa a obsazenost](budovy/mista.md) |

---

## Majetek

| Agenda | Co s ní uděláš | Návod |
|---|---|---|
| **Majetek** | Karty majetku — drobný (evidovaný) i dlouhodobý hmotný, nehmotný a neodepisovaný. Karta nese typ, druh, účetní skupinu, cizí majetek s vlastníkem; inventární číslo dostane při potvrzení. Drobný majetek vyřadíš přes **Ukončit platnost** s datem vyřazení. Dlouhodobý majetek se z karty odepisuje: daňové (rovnoměrné, zrychlené, mimořádné, časové) i účetní odpisy, zařazení, technické zhodnocení, snížení hodnoty, přerušení, vyřazení s polovinou odpisu, počáteční stav při přechodu z jiného systému, plán na kartě a hromadné **Odpisy za období**. Účetní odpisy, zařazení, technické zhodnocení a vyřazení se zaúčtují jedním účetním dokladem za období (účty z účetní skupiny karty); deník jedné karty otevřeš z jejího detailu tlačítkem **Otevřít v deníku**. Kartu jde přiřadit dokladu: řádek pořízení na přijaté faktuře ji nese (a jde z něj rovnou založit), karta ukazuje **Pořízení** a **Zařadit** se z něj předvyplní; se zapnutým **Majetek na dokladech** (Nastavení → Účetnictví → Dimenze na dokladech) má pole **Majetek** hlavička i řádky faktur, pokladních a účetních dokladů a karta záložku **Náklady a výnosy**. Ve skupině **Reporty** je pět přehledů (sestava odpisů, přírůstky a úbytky, daňové odpisy pro DPPO, soupis majetku, kontrola evidence proti deníku) s exportem do Excelu; na nesoulad evidence s deníkem upozorní Dashboard i karta | [Evidence majetku](majetek/evidence-majetku.md) · [Odpisy majetku](majetek/odpisy-majetku.md) · [Zaúčtování majetku](majetek/zauctovani-majetku.md) · [Majetek na dokladech](majetek/naklady-na-majetek.md) · [Přehledy majetku](majetek/prehledy-majetku.md) · [Nastavení majetku](majetek/nastaveni-majetku.md) |

## Účtárna

| Agenda | Co s ní uděláš | Návod |
|---|---|---|
| **Účetní doklady** | Ruční účetní zápis pro to, co není faktura. Řádky zadáváš sám na stranu **MD** nebo **DAL** s účtem, partner je nepovinný, DPH se tu neřeší. Při přechodu do **V pořádku** Shipard kontroluje, že je doklad vyrovnaný — součet MD musí odpovídat součtu DAL. Hlavička i řádky mohou nést **Středisko**, zapíná se v **Nastavení → Účetnictví → Dimenze na dokladech** | [Střediska](uctarna/strediska.md) |
| **Pokladní doklady** | Příjem nebo výdej hotovosti a platby kartou na jedné pokladně — prodej za hotové, nákup za hotové, úhrada faktury hotově. Směr **Příjem** / **Výdej** vybíráš na dokladu, pokladna je daná záložkou seznamu. Pokladnu založíš v **Nastavení → Účetnictví → Pokladny**, terminál k ní v **Platební terminály a brány**. Hotový doklad si stáhneš jako PDF tlačítkem **Tisk**. **Pokladní kniha zatím není** | [Pokladní doklad](pokladna/pokladni-doklad.md) · [Platba kartou, přes bránu a dobírkou](pokladna/platba-kartou-branou-dobirkou.md) |
| **Účetní deník** | Účetní zápisy, které vznikly z dokladů a z bankovních transakcí. Účty nezadáváš, skládají se automaticky. Otevře se s filtrem **Období** nastaveným na aktuální rok — v mřížce období vybereš i čtvrtletí nebo měsíc, **Vše** ukáže všechny roky. Zápisy jednoho dokladu vytiskneš z jeho detailu jako **Kontaci**. Se zapnutým **Středisko na dokladech** má deník filtr a sloupec **Středisko**, s **Majetek na dokladech** sloupec **Majetek**. Na kterou analytiku se účtuje podle druhu položky, druhu dokladu, osoby, pohybu nebo měny, určují **pravidla účtování** (**Nastavení → Účetnictví → Pravidla účtování**); zápis ukáže, které pravidlo účet určilo | [Když se doklad nezaúčtuje](uctarna/kdyz-se-doklad-nezauctuje.md) · [Tisk kontace](uctarna/tisk-kontace.md) · [Střediska](uctarna/strediska.md) · [Pravidla účtování](uctarna/pravidla-uctovani.md) |
| **Účtový rozvrh** | Účty, na které se účtuje. Zakládá se z předpřipravené šablony — zvlášť pro podnikatele a zvlášť pro neziskové organizace — a můžeš ho doplňovat i účty vyřazovat | — |
| **Bankovní výpisy** | Naimportuješ výpis z banky. Podporované formáty jsou **CAMT**, **GPC** a **FIO**; jiný formát Shipard zatím nepřečte | — |
| **Bankovní transakce** | Jednotlivé pohyby z výpisů. Podle nich se páruje úhrada s fakturou; platbu, ke které se faktura nenašla, Shipard odloží na **clearing účet**. Platbu bez partnera a variabilního symbolu (výplata mezd, odvody pojištění, záloha na daň) sám nikdy nespáruje — přeúčtuješ ji interním dokladem z clearingu na účet závazku a případ v **Nespárovaných platbách** se tím uzavře. U transakce v cizí měně jde ve stavech **Nová** a **V opravě** opravit **Kurz**; uložení přepočítá částku v domácí měně | — |
| **Saldokonto** | Kdo komu kolik dluží, po partnerech. Každý řádek je jeden případ — faktura a její úhrady se stejným variabilním symbolem v jednom účetním období — se zůstatkem a splatností; dluhy po splatnosti jsou zvýrazněné. Seznam se otevře s filtrem **Období** nastaveným na aktuální rok; **Vše** ukáže všechna období. Filtr **Typ** odděluje dluhy, přeplatky a platby bez faktury, **Včetně uzavřených** ukáže i vyrovnané případy. Tlačítko **Pohyby případu** otevře jednotlivé předpisy a úhrady případu v jeho období. Vratku přeplatku nebo platby bez faktury z bankovního výpisu Shipard spáruje sám a případ uzavře | — |
| **Saldo pohyby** | Jednotlivé předpisy a úhrady saldokonta, po partnerech, se zůstatkem případu, do kterého patří. Pohyb z bankovního výpisu je označený jako **Příjem** nebo **Výdaj**; záloha přijatá nebo zaplacená z výpisu je v saldokontu záloh předpis. Stejný filtr **Období** s výchozím aktuálním rokem | — |
| **Hlavní kniha** | Report ve skupině **Reporty**: účty s počátečním stavem, obraty MD/D a konečným zůstatkem za zvolené období. Období vybíráš v mřížce měsíc / čtvrtletí / pololetí / rok, detail analyticky nebo synteticky. Tlačítkem **Export** ho stáhneš jako Excel nebo CSV | [Export reportu do Excelu nebo CSV](uctarna/export-reportu.md) |
| **Výsledovka** | Report ve skupině **Reporty**: výnosy a náklady za období a od počátku roku, dole výsledek hospodaření. Umí zobrazení v tisících. Tlačítkem **Export** ho stáhneš jako Excel nebo CSV | [Export reportu do Excelu nebo CSV](uctarna/export-reportu.md) |
| **Rozvaha** | Report ve skupině **Reporty**: aktiva a pasiva k počátku a konci období. Když aktiva nesedí na pasiva, report to červeně ohlásí pod tabulkou. Tlačítkem **Export** ho stáhneš jako Excel nebo CSV | [Export reportu do Excelu nebo CSV](uctarna/export-reportu.md) |
| **Přiznání k DPH — živě** | Report ve skupině **Reporty**: řádky přiznání spočítané z dokladů za zvolené období DPH, dole vlastní daň nebo nadměrný odpočet. Krácený odpočet násobí koeficientem roku (zadává se v **Nastavení → Účetnictví → Koeficienty odpočtu DPH**). Kontroluje se proti účetnímu deníku | [Živé výstupy DPH](uctarna/dph-zive-vystupy.md) |
| **Kontrolní hlášení — živě** | Report ve skupině **Reporty**: sekce A1–B3 s doklady nad 10 000 Kč jednotlivě a menšími v souhrnu. Chybějící DIČ nebo číslo dokladu dodavatele ohlásí pod tabulkou | [Živé výstupy DPH](uctarna/dph-zive-vystupy.md) |
| **Souhrnné hlášení — živě** | Report ve skupině **Reporty**: dodání zboží a služeb do EU sečtená po odběratelích s počtem plnění a hodnotou | [Živé výstupy DPH](uctarna/dph-zive-vystupy.md) |
| **Daňová tvrzení** | Seznam v sekci **Účtárna**: období přiznání, kontrolního a souhrnného hlášení per registrace DPH, s rozsahem dat. Doklady se do nich zařazují při uložení, chybějící tvrzení vznikne jako Koncept. Po podání jde tvrzení **uzamknout** — doklady s DPH za období pak nejde měnit; zamknout jde i celý fiskální měsíc | [Živé výstupy DPH](uctarna/dph-zive-vystupy.md) · [Uzamčení období](uctarna/uzamceni-obdobi.md) |
| **Podání DPH** | Seznam v sekci **Účtárna**: trvalý záznam toho, co bylo za období odevzdáno — řádné, opravné, dodatečné i následné podání, podané hodnoty vedle přesných a rozdíly proti předchozímu podání po dokladech. Vyrobí i **soubor pro daňový portál** (XML) a PDF opis; odesíláš ho ty | [Podání DPH](uctarna/dph-podani.md) |

---

## Import dat

Sekce je vidět, jen když je zapnutý doplněk **Importy — surová vrstva a převodník**, a jen administrátorovi. Doplněk zapíná správce serveru při zahájení převodu; na stránce **Nastavení aplikace → Aplikace → Doplňky** je pak vidět jako spravovaný správcem serveru, bez tlačítek (viz [Doplňky](doplnky.md)). Převádí data z jiného systému po krocích: zatím **účetní rozvrh, číselníky** (účty, bankovní účty, střediska) **a osoby** s adresami a bankovními účty — doklady ani počáteční stavy ještě ne (viz [Co Shipard dnes neumí](co-dnes-nejde.md)).

Dokud převod probíhá, je ve stavovém řádku dole štítek **Převod dat** — vidí ho každý přihlášený uživatel. Po kliknutí vysvětlí, že data zdroje dat se při převodu přestavují a ruční změny v nich se ztratí. Ve zdroji dat v režimu převodu je štítek vidět už před načtením prvního snímku — říká, že zdroj dat na první snímek čeká. Administrátor má u štítku tlačítko **Otevřít Převod dat**. Štítek zmizí, až správce serveru zdroj převodu zamkne.

| Agenda | Co s ní uděláš | Návod |
|---|---|---|
| **Převod dat** | Stránka, ze které převod řídíš. Tlačítkem **Co chci převést** vybereš, co se převádí (osoby, položky, místa, doklady), odkud se vezmou podklady a od kterého roku — okno hned ukazuje, co se převede, co doplní Shipard a co se vynechá; výběr později změníš tlačítkem **Změnit výběr**. Hlavička říká zdroj, snímek a co se převádí; upozornění **Další krok** řekne, co udělat teď — včetně kroku a oblasti, na které převod stojí — a hlavní tlačítko to provede. Každý krok převodu je karta se stavem: krok, na kterém převod stojí, je rozbalený, čekající kroky jsou šedé se štítkem **Čeká na: …**, hotové píšou **Dokončeno**. V kartě jsou oblasti kroku se stavem, počty a akcemi **Způsob**, **Schválit návrhy (N)**, **Rozhodnout**, **Převést** a **Hotovo**; převedená oblast předem říká, co se změní (**Převést změny (N)**, **Ukázat rozdíly**), a hotová oblast s novými hodnotami má štítek **Potřebuje dorozhodnout** a pod každou **náhled** toho, co ve zdroji dat je — tabulky číselníků, údaje vlastní firmy, počty osob a položek a účtový rozvrh jako strom se sloupcem **Staré účty**. Ostatní akce zdroje (**Načíst nový snímek**, **Převést vše**, **Přestavět z rozhodnutí**, **Začít od začátku**…) jsou v nabídce pod třemi tečkami. Kroky, ze kterých se nic nepřevádí, stránka neukazuje — vynechané oblasti jmenuje karta **Mimo rozsah**. Při převodu položek bez dokladů je před ní karta **Doplnit účty položek**: účetní položky bez účtu s výběrem účtu přímo v řádku. Dokud běží úloha na pozadí, stránka se obnovuje sama | [Kroky a oblasti převodu](import-dat/kroky-a-oblasti.md), [Jednotlivé oblasti převodu](import-dat/jednotlive-oblasti.md) |
| **Zdroje převodu** | Systémy, ze kterých se do Shipardu převádí. Zdroj vznikne načtením snímku jeho databáze, nebo už dřív spárováním se vzdáleným zdrojem, ze kterého si Shipard snímky stahuje sám (obojí dělá správce serveru). Detail popisuje zdroj: souhrn snímku, příloh, přenosu snímku, období a map, záložka **Roky** roky zdroje s počtem dokladů, záložka **Mapy** počty položek podle stavu, záložky **Snímky** a **Úlohy** historii; tlačítko **Otevřít Převod dat** vede na stránku, která převod řídí. Akce zdroje jsou tu i na stránce **Převod dat**. Akcí **Co chci převést** (později **Změnit výběr**) vybereš, co se převádí a od kterého roku — mapy se hned přepočítají. Akcí **Převést vše** založíš a srovnáš záznamy všech oblastí, které jsou k převedení. Akcí **Obnovit mapy** je přepočítáš podle aktuálního snímku a návrhy ve všech mapách najednou schválíš akcemi **Schválit návrhy „stejný kód“**, **„nepoužito“** a **„založit“**. U zdroje napojeného na vzdálený zdroj načteš nový snímek tlačítkem **Načíst nový snímek** — běží na pozadí, průběh je ve stavovém řádku pod štítkem **Načítání snímku**, výsledek ve skupině **Poslední úloha** a v záložce **Úlohy**; mapy se po novém snímku obnoví samy. **Ověřit spojení** hned řekne, jestli se Shipard se zdrojem spojí. Ve zdroji dat v režimu převodu smaže akce **Přestavět z rozhodnutí** všechna data zdroje dat a z rozhodnutí v mapách, způsobů oblastí a označení Hotovo ho postaví znovu; akce **Začít od začátku** zahodí i rozhodnutí převodu a vrátí zdroj do stavu hned po načtení snímku — snímky, uživatelé a nastavení zůstávají a převod začne znovu výběrem, co převést | [Kroky a oblasti převodu](import-dat/kroky-a-oblasti.md), [Načtení nového snímku zdroje](import-dat/nacteni-snimku.md), [Přestavět převod z rozhodnutí](import-dat/prestavet-z-rozhodnuti.md), [Začít převod od začátku](import-dat/zacit-od-zacatku.md) |
| **Oblasti převodu** | Oblasti kroků převodu — **Fiskální roky**, **Účty**, **Bankovní účty**, **Střediska** — se způsobem plnění a stavem. V detailu oblasti zvolíš akcí **Způsob**, jestli se plní **Ze zdroje**, **Ručně**, nebo se **Nepřevádí**; záložka **Plán převodu** ukáže, co se ve zdroji dat založí, aktualizuje, archivuje a obnoví a které položky jsou v konfliktu; **Otevřít položky** vede na položky mapy oblasti. Akce **Schválit návrhy (N)** schválí návrhy mapy oblasti, **Převést** záznamy podle rozhodnutí mapy zapíše (jde opakovat), **Hotovo** oblast zamkne a **Odemknout** ji znovu otevře | [Kroky a oblasti převodu](import-dat/kroky-a-oblasti.md), [Jednotlivé oblasti převodu](import-dat/jednotlive-oblasti.md) |
| **Mapy** | Mapy hodnot zdroje (střediska, bankovní účty, účty…), každá s cílovým číselníkem v Shipardu, s oblastí převodu, ke které patří, a s počty položek **Nezmapováno**, **Navrženo** a **Schváleno**. Ve formuláři zvolíš, co se stane s hodnotami bez cíle: **Nepřevést a ohlásit**, **Použít výchozí cíl**, nebo **Stejný kód, pokud existuje**; celou mapu z převodu vynecháš způsobem **Nepřevádí se** na její oblasti. Návrhy schválíš hromadně: **Schválit návrhy (N)** všechny najednou, nebo po druzích **Schválit návrhy „stejný kód“**, **„nepoužito“** a **„založit“** — potvrzení ukáže, kolika položek se to týká | [Rozhodování položek map](import-dat/rozhodovani-polozek.md) |
| **Položky map** | Jednotlivé hodnoty zdroje rozdělené do záložek podle toho, co s nimi udělat — **Konflikty**, **S návrhem**, **K výběru**, **Vybrané**, **Nepřevádí se** a **Ostatní**, každá s počtem a s větou, co s položkami. Návrhy schválíš najednou tlačítkem **Schválit návrhy (N)** — potvrzení řekne, co se stane (převést na záznam se stejným kódem, založit, nepřevádět…); cíl vybereš přímo v řádku ve sloupci **Cíl** nebo psaním do buňky (účty, osoby, položky, místa a číselníky — výběr položku rovnou schválí), hodnotu vyřadíš akcí **Nepřevádět**, rozhodnutí vrátíš akcí **Zrušit rozhodnutí**. Sloupec **Použito u** říká, kolik převáděných záznamů na položku odkazuje, sloupec **Proč** důvod návrhu. Na víc starých účtů mířících na jeden účet seznam upozorní (**Založit je zvlášť** / **Nechat sloučené**); konflikt kódu vyřešíš tlačítkem **Vyřešit** v řádku — převést pod jiným kódem, sloučit, nebo nepřevádět. Schválení návrhu **Založit v cíli** jen rozhoduje — záznam v číselníku založí až akce **Převést** na oblasti. Položky mapy oblasti označené jako **Hotovo** jdou jen číst. Co rozhodneš, další obnova map nepřepíše. Seznam má filtry **Mapa**, **Akce**, **Cíl neexistuje**, **Navrhl**, **Použito v období** a **Ve snímku** | [Rozhodování položek map](import-dat/rozhodovani-polozek.md) |
| **Doklady převodu** | Výsledek převodu po jednotlivých dokladech původního systému: číslo, skupina, datum, stav (**Připraveno**, **Převedeno**, **Nepřevádí se**, **Nevyřešený odkaz**, **Blokováno**, **Selhalo**, **Změněno ve zdroji**, **Zmizelo ze zdroje**) a první nález. Detail říká, co nález znamená a kde se řeší; u převedeného dokladu ho tlačítko **Otevřít záznam ve zdroji dat** ukáže. Seznam má filtry stavu a skupiny; s doklady s nálezem ho otevře tlačítko **Nálezy (N)** u oblasti **Doklady** | [Kroky a oblasti převodu](import-dat/kroky-a-oblasti.md) |
| **Převodní můstek účtů** | Report ve skupině **Reporty**: obraty starých účtů ve zvoleném období seskupené podle nového účtu, na který je mapa účtů posílá — se stavem položky mapy a druhem návrhu. Na konci skupiny **Nepřevádí se** a **Nezmapováno** a řádek **Celkem**. Upozorní na nezmapované účty s obratem, na účty s obratem označené „nepřevádět“ a na to, že se obraty MD a D původního systému nerovnají. Přepínač **Zobrazit → Jen k řešení** skryje schválené účty; **Export** do Excelu a CSV | [Převodní můstek účtů](import-dat/prevodni-mustek.md) |

---

## Doplňky

Agendy, které většina firem nepoužije. Nejsou zapnuté samy — zapíná
a vypíná je administrátor v **Nastavení aplikace → Aplikace → Doplňky**.
Stránka nabízí jen doplňky, které tvůj Shipard může použít — doplněk,
který potřebuje agendu, kterou nemáš, na ní není. Některé doplňky (Import
dat) zapíná jen správce serveru. Doplňkem jsou i [Budovy](#budovy) výše.

| Agenda | Co s ní uděláš | Návod |
|---|---|---|
| **Doplňky** | Stránka v **Nastavení aplikace → Aplikace**, jen pro administrátora: seznam doplňků se stavem (**Vypnuto**, **Zapnuto**, **Zapnuto jako závislost**, **Probíhá…**, **Nedokončeno**), odkazy na jejich nápovědu a **Historie změn**. **Zapnout** přidá sekce a akce doplňku, **Vypnout** je skryje — data zůstávají; doplněk s větou **Spravuje správce serveru** tlačítka nemá; před vypnutím Shipard zkontroluje, co by zůstalo viset, a buď vypnutí nepustí, nebo na to upozorní. Změna běží na pozadí a menu se po ní obnoví samo. Nepovedenou změnu jde **Dokončit** | [Doplňky — zapnutí a vypnutí](doplnky.md) |
| **Kasa** | Doplněk **Maloobchodní kasa** — prodej u pultu na obrazovce přes celé okno (**Prodej → Kasa**, počítač, tablet i telefon): tlačítka položek ve skupinách, hledání a čtečka kódů, úhrada **Hotově** (s přijatou částkou a vrácením) nebo **Kartou**; po potvrzení **Zaplaceno** vznikne prodejka ve stavu **V pořádku** — za jeden prodej vždy právě jedna, i když vypadne připojení. Rozpracovaný prodej se průběžně ukládá. **Dnešní prodeje** ukážou prodeje dne se stavem prodejky a otevřou ji v Shipardu. Kasy, jejich úhrady, tisk účtenky, zásuvku a tlačítka nastavuje administrátor v **Nastavení aplikace → Maloobchodní kasa → Kasy**; kasa patří jedné pokladně. **Účtenku** kasa zobrazí na obrazovce a vytiskne: v aplikaci Shipardu na účtenkové tiskárně zařízení, v prohlížeči přes dialog tisku v šířce 80 nebo 58 mm; pokladní zásuvku otevře jen aplikace. Vratka a storno se dělají v Shipardu | [Kasa — prodej](pokladna/kasa-prodej.md), [Kasa — nastavení](pokladna/kasa-nastaveni.md), [Kasa — tisk účtenky z prohlížeče](pokladna/kasa-tisk-uctenky.md) |
| **Evidence tržeb** | Evidence tržeb (EET 2.0, povinná od 1. 1. 2027): prodejka, pokladní doklad a faktura placená hotově nebo kartou se po potvrzení samy odešlou správci daně jako tržba, storno a oprava pošlou rozdíl; nepotvrzené tržby se posílají znovu a upozorní na ně Dashboard. Fakturu vystavenou převodem, kterou zákazník zaplatil na místě (QR kód, karta), zaeviduješ akcí **Kontaktní platba**; tržbu a její stav vidíš přímo na dokladu (záložka **Evidence tržeb**, štítek **EET** v seznamu). Po zapnutí doplňku je v sekci **Prodej → Evidence tržeb**, registrace, evidenční jednotky a pokladní certifikát v **Nastavení aplikace → Evidence tržeb** | [Evidence tržeb — tržby z dokladů](evidence-trzeb/trzby-z-dokladu.md), [Evidence tržeb — kontaktní platba](evidence-trzeb/kontaktni-platba.md), [Evidence tržeb — registrace a certifikát](evidence-trzeb/registrace-a-certifikat.md) |

---

## Systém

| Agenda | Co s ní uděláš | Návod |
|---|---|---|
| **Upozornění** | Nesrovnalosti, které našly automatické kontroly — chyba účtování, doklad dlouho v opravě, blížící se expirace dokumentu ze Spisovny. Na Dashboardu se objevují jako karty v sekci **Upozornění** | — |
| **Uživatelé** | Kdo se smí do zdroje dat přihlásit. Není v levém menu: najdeš je v **Nastavení aplikace → Ostatní → Uživatelé**, jen administrátor. Nového uživatele **Přidáš**, tlačítkem **Poslat pozvánku** mu pošleš e-mail a na stránce pozvánky si sám zvolí, čím se bude přihlašovat — heslem, nebo účtem poskytovatele přihlášení, který zdroj dat povoluje. V detailu uživatele vidíš ve skupině **Přihlášení**, čím se přihlašuje, a tlačítkem **Odpojit účet** mu účet poskytovatele odpojíš. Práva jsou jen běžný uživatel a **Administrátor**; **poskytovatele přihlášení v aplikaci nenastavíš** | [Uživatelé a pozvánky](uzivatele.md) |
| **Zařízení** | Počítače a tablety s nativní aplikací Shipardu, jejich tiskárny účtenek, čtečky a pokladna — obdoba pracoviště. Není v levém menu: najdeš je v **Nastavení aplikace → Zařízení**. Zařízení se registruje přímo na sobě v panelu **Toto zařízení**, administrátor mu pak přiřadí tiskárně roli **Účtenky** a ztracené zařízení **Zneplatní**. **Nativní aplikace zatím není vydaná**, do té doby zůstane seznam prázdný | [Zařízení a jejich registrace](zarizeni.md) |

---

## Souvisí

- [Co Shipard dnes neumí](co-dnes-nejde.md) — chybějící funkce a místa, kde
  ještě nemusí souhlasit čísla
- [Slovníček](slovnicek.md) — jak se která věc v aplikaci jmenuje
- [Informace o zdroji dat](o-zdroji-dat.md) — název firmy, ID zdroje dat,
  plátcovství DPH a velikost dat na jednom místě v **Nastavení aplikace**
- [Zkušební režim a ostrý provoz](zkusebni-rezim.md) — co znamená štítek
  **Zkušební režim** a jak zdroj dat začne pracovat naostro, i po převodu
  dat
- [AI — připojení, funkce a modely](nastaveni-ai.md) — klíč k AI, model
  per funkce, přehled modelů a ověření příkazem `ai-test`
- [Pro testery](../TESTERS.md) — jak si říct o přístup a jak nahlásit chybu

---

*Poznámka pro AI asistenta: tahle stránka je úplný seznam agend z levého menu Shipardu.
Když se uživatel ptá, jestli Shipard něco umí, rozhoduj podle ní. Řádek
existuje → funkce existuje, i když k ní není návod; pak řekni, že postup
zatím není popsaný, a aspoň uživateli řekni, kde agendu v aplikaci najde.
Řádek neexistuje a není to ani v „Co Shipard dnes neumí" → řekni, že o tom
nic nevíš, a nevymýšlej postup.*
