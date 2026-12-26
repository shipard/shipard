---
title: Kasa — nastavení
summary: Jak zapnout doplněk Maloobchodní kasa, založit kasu k pokladně, nastavit jí úhrady, tisk účtenky a zásuvku, připravit skupiny s tlačítky položek a určit kasu zařízení.
keywords: [kasa, kasy, maloobchodní kasa, nastavení kasy, založit kasu, nová kasa, zapnout kasu, doplněk kasa, tlačítka kasy, tlačítko, skupina tlačítek, skupiny tlačítek, dlaždice, barva tlačítka, dotaz na množství, dotaz na cenu, převzít tlačítka, převzít tlačítka z jiné kasy, kasa a pokladna, rozdíl kasa pokladna, úhrada kartou na kase, platební terminál kasy, zobrazit tlačítka úhrady, hledání položek, změna ceny, tisk účtenky, tisk účtenky vždy, na požádání, šířka účtenky, účtenka 80 mm, účtenka 58 mm, otevřít zásuvku, pokladní zásuvka, šuplík, kasa zařízení, záložka Kasa, tlačítko nejde prodat, položka bez daňové skupiny, položka bez ceny, kasa v opravě, kasa v pořádku, POS, prodejní místo]
related: [pokladna/kasa-prodej.md, pokladna/kasa-tisk-uctenky.md, pokladna/prodejka.md, pokladna/platba-kartou-branou-dobirkou.md, polozky/zalozeni-polozky.md, doplnky.md, zarizeni.md, co-dnes-nejde.md]
modules: [economy.pos]
---

# Kasa — nastavení

**Maloobchodní kasa** je doplněk pro prodej u pultu: obrazovka na celé okno
s tlačítky položek, úhrada hotově nebo kartou a za každý prodej
[prodejka](prodejka.md). Tahle stránka popisuje přípravu; samotný prodej
je v [Kasa — prodej](kasa-prodej.md).

**Kasa není pokladna.** *Pokladna* je místo, kde je hotovost — má číselnou
řadu prodejek a účet v účetnictví. *Kasa* je prodejní místo s vlastními
tlačítky a patří právě jedné pokladně. Jedna pokladna smí mít víc kas
(bar a terasa se společnou hotovostí).

## Kdy to potřebuješ

Prodáváš na místě stále stejný sortiment — kavárna, obchod, recepce —
a nechceš každý prodej zapisovat jako prodejku ve formuláři.

## Postup

**Zapnutí doplňku**

Doplněk zapíná administrátor: v **Nastavení aplikace → Aplikace →
Doplňky** dej u **Maloobchodní kasa** **Zapnout** a potvrď (podrobně
[Doplňky — zapnutí a vypnutí](../doplnky.md)). Potom se v **Nastavení
aplikace** objeví sekce **Maloobchodní kasa** a v menu **Prodej** položka
**Kasa**.

**Co musí být připravené**

1. **Pokladna** ve stavu **V pořádku** v domácí měně (**Nastavení →
   Účetnictví → Pokladny**). Pro úhradu kartou navíc její výchozí
   **platební terminál** ve stavu **V pořádku** s osobou pro saldokonto —
   viz [Platba kartou, přes bránu a dobírkou](platba-kartou-branou-dobirkou.md).
2. **Položky**, které budeš prodávat, s cenou. Plátce DPH potřebuje
   u položky i **daňovou skupinu** — podle ní se určí sazba. Viz
   [Založení položky](../polozky/zalozeni-polozky.md).

**Založení kasy**

1. Otevři **Nastavení aplikace → Maloobchodní kasa → Kasy** a dej
   **Přidat**.
2. Na záložce **Základní údaje** vyplň **Název** (obsluha podle něj kasu
   vybírá) a **Pokladnu**. **Kód** se navrhne z názvu — můžeš ho přepsat,
   nebo nechat prázdný a doplní se při uložení. Kód je jedinečný, pozdější
   přejmenování kasy ho nemění a odkazují jím na kasu datové sady.
   **Poznámka** a **Pořadí** jsou nepovinné.
3. V části **Úhrady** zaškrtni, čím se na kase platí: **Hotově**,
   **Kartou**, nebo obojí. **Zobrazit tlačítka úhrady** dá na prodejní
   obrazovku rovnou tlačítka **Hotově** a **Kartou**; bez nich je tam
   jedno tlačítko **Zaplatit**.
4. V části **Prodej**:
   - **Hledání položek** — obsluha smí prodat i položku, která nemá
     tlačítko (hledáním nebo čtečkou kódů);
   - **Změna ceny** — obsluha smí u řádku přepsat cenu;
   - **Tisk účtenky** — **Vždy** (po každém zaplacení se vytiskne sama;
     v prohlížeči se sám otevře dialog tisku), nebo
     **Na požádání** (jen tlačítkem);
   - **Šířka účtenky** — **80 mm**, nebo **58 mm**: jak široká je účtenka,
     kterou kasa ukazuje tlačítkem **Zobrazit účtenku** a tiskne
     z prohlížeče. Užší účtenka nese stejné údaje, jen se víc láme.
     Tiskárna v aplikaci Shipardu se touhle volbou neřídí — šířku má ve
     svém profilu;
   - **Otevřít zásuvku při hotovosti** — po zaplacení hotově se otevře
     pokladní zásuvka.
5. **Ulož.** Kasa je v **Konceptu**.

**Skupiny a tlačítka**

1. Ve formuláři kasy otevři záložku **Tlačítka** a dej **Přidat** — založíš
   skupinu (například *Káva*, *Zákusky*). Vyplň **Název**; skupina po
   přidání zůstane otevřená.
2. Na záložce **Tlačítka** skupiny dej **Přidat** a vyber **Položku**.
   - **Text tlačítka** je nepovinný — prázdný ukáže název položky.
   - **Barva** odliší tlačítka na obrazovce.
   - **Dotaz** říká, na co se tlačítko po stisku zeptá: **Nic** (přidá
     jeden kus), **Množství**, nebo **Cena**. Položka bez ceny potřebuje
     dotaz **Cena**.
3. Pořadí skupin i tlačítek změníš šipkami v seznamu. Stejná položka smí
   být na víc tlačítkách.

Máš-li už jinou kasu s tlačítky, nemusíš je zakládat znovu: v detailu kasy
(v Konceptu nebo V opravě) dej **Převzít tlačítka**, vyber kasu v poli
**Převzít z kasy** a potvrď.
Skupiny s tlačítky se přidají za stávající, nic se nepřepíše ani nesmaže.

**Spuštění**

Dej kasu do stavu **V pořádku**. Od té chvíle ji nabízí **Prodej → Kasa**.

**Kasa zařízení**

Na registrovaném zařízení s aplikací Shipardu můžeš určit, kterou kasu
otevře: **Nastavení aplikace → Zařízení**, otevři zařízení a na záložce
**Kasa** vyber kasu. Obsluha pak jinou vybrat nemůže. S prázdným polem
vybírá obsluha — má-li zařízení nastavenou **Pokladnu**, jen z jejích kas.
Viz [Zařízení a jejich registrace](../zarizeni.md).

## Na co narazíš

**Tlačítka jdou měnit jen u kasy v Konceptu nebo V opravě.** Chceš-li
upravit tlačítka běžící kasy, dej ji **V opravě** — prodávat se na ní dá
dál — a po úpravě zpět **V pořádku**. Změnu obsluha uvidí po návratu do
okna kasy, nejpozději do pěti minut.

**Kartou a kasa nejde dát V pořádku.** Pokladna kasy nemá výchozí platební
terminál ve stavu **V pořádku**, nebo terminál nemá osobu pro saldokonto.
Doplň ho u pokladny, nebo úhradu **Kartou** na kase vypni.

**Pokladna v cizí měně na kasu nejde.** Ceny položek jsou v domácí měně.

**Tlačítko má v seznamu štítek s důvodem a na obrazovce chybí.** Položka
dnes nejde prodat: je v archivu nebo v koši, ještě neplatí nebo jí platnost
skončila, nemá cenu (a tlačítko se na ni neptá), u plátce DPH nemá daňovou
skupinu nebo skupina dnes nemá kód DPH se sazbou. Tlačítko zůstává — oprav
položku a objeví se samo.

**Položku bez daňové skupiny plátce na tlačítko nedá.** Nejdřív ji vyplň
na položce.

**Zásuvka se otevírá jen v aplikaci Shipardu** na zařízení s účtenkovou
tiskárnou; ta zatím není vydaná — viz
[Co Shipard dnes neumí](../co-dnes-nejde.md). V prohlížeči se účtenka
tiskne dialogem tisku prohlížeče a zásuvku otevřít nejde — tiskárnu, papír
a tisk bez dotazu popisuje
[Kasa — tisk účtenky z prohlížeče](kasa-tisk-uctenky.md).

**Kasu, na které se prodávalo, nemaž — dej ji do archivu.** Prodejky
zůstanou, jen se na ní přestane prodávat.

**Po vypnutí doplňku** zmizí sekce **Maloobchodní kasa** a položka
**Kasa**; prodejky z kasy zůstávají v **Prodej → Prodejky** beze změny
a kasy s tlačítky se po opětovném zapnutí vrátí.

## Souvisí

- [Kasa — prodej](kasa-prodej.md) — prodejní obrazovka, úhrada a dnešní prodeje
- [Kasa — tisk účtenky z prohlížeče](kasa-tisk-uctenky.md) — tiskárna a papír
  v dialogu tisku
- [Prodejka](prodejka.md) — doklad, který z prodeje vznikne
- [Platba kartou, přes bránu a dobírkou](platba-kartou-branou-dobirkou.md) —
  platební terminál pokladny
- [Založení položky](../polozky/zalozeni-polozky.md) — cena a daňová skupina
- [Doplňky — zapnutí a vypnutí](../doplnky.md)
- [Zařízení a jejich registrace](../zarizeni.md) — tiskárna účtenek a kasa zařízení
