---
title: Kasa — prodej
summary: Jak na prodejní obrazovce kasy složit prodej z tlačítek, hledáním nebo čtečkou, zaplatit hotově nebo kartou, zobrazit a vytisknout účtenku, najít dnešní prodeje a co dělat po výpadku připojení.
keywords: [kasa, prodej na kase, prodejní obrazovka, prodávat na kase, otevřít kasu, vybrat kasu, změnit kasu, tlačítka kasy, dlaždice, hledat položku, čtečka kódů, čárový kód, EAN, množství, změna ceny, zrušit prodej, zaplatit, zaplaceno, úhrada hotově, úhrada kartou, přijato, vrátit, rychlé bankovky, zaokrouhlení hotovosti, platba na terminálu, vytisknout účtenku, zobrazit účtenku, účtenka na obrazovce, ukázat účtenku zákazníkovi, účtenka z kasy, pokladní zásuvka, nový prodej, dnešní prodeje, otevřít v Shipardu, storno prodeje z kasy, stornovat prodejku z kasy, vratka na kase, výpadek připojení, výpadek internetu, neuloženo, ověřuji zda prodejka vznikla, zaplatil dvakrát, dvojí prodejka, prodejku nejde vystavit, přihlášení vypršelo, prodej byl změněn jinde, kasa na tabletu, kasa na telefonu, POS]
related: [pokladna/kasa-nastaveni.md, pokladna/kasa-tisk-uctenky.md, pokladna/prodejka.md, evidence-trzeb/trzby-z-dokladu.md, zarizeni.md, co-dnes-nejde.md]
modules: [economy.pos]
---

# Kasa — prodej

**Kasa** je prodejní obrazovka na celé okno: tlačítky složíš prodej,
zaplatíš a Shipard z něj vystaví [prodejku](prodejka.md) ve stavu
**V pořádku** — zaúčtovanou, s DPH v přiznání a se zapnutou Evidencí tržeb
i odeslanou tržbou. Kasu připraví administrátor podle
[Kasa — nastavení](kasa-nastaveni.md).

## Kdy to potřebuješ

Stojíš u pultu a prodáváš: zákazník platí hned, hotově nebo kartou.

## Postup

**Otevření**

1. V menu **Prodej** klikni na **Kasa**. Obrazovka se otevře v novém okně
   — funguje na počítači, tabletu i telefonu.
2. Je-li kas víc, **vyber kasu**. Příště se otevře rovnou ta poslední;
   jinou zvolíš tlačítkem **Změnit kasu** (jen s prázdným prodejem). Na
   zařízení s určenou kasou se nevybírá.

**Složení prodeje**

1. Nahoře přepínáš **skupiny**, pod nimi jsou **tlačítka** položek. Stisk
   přidá jeden kus; další stisk téhož tlačítka zvýší množství. Tlačítko
   s dotazem se nejdřív zeptá na **Množství** nebo **Cenu**.
2. Položku bez tlačítka najdeš tlačítkem **Hledat** — podle názvu, kódu
   nebo EAN —, nebo ji načteš čtečkou kódů. Tlačítko **Hledat** má jen
   kasa, která hledání povoluje.
3. V řádku prodeje přidáš a ubereš kus tlačítky plus a minus (u posledního
   kusu minus řádek odebere). Klepnutí na řádek otevře zadání **Množství**
   (a **Ceny**, smí-li ji obsluha měnit) a tlačítko **Odebrat**.
4. Dole je částka **Celkem**. **Zrušit prodej** smaže všechny řádky — po
   potvrzení a nevratně.

Prodej se průběžně ukládá — u částky vidíš **Uloženo**. Když okno zavřeš
nebo stránku obnovíš, ve stejném prohlížeči v něm pokračuješ.

**Úhrada**

1. Dej **Zaplatit** (nebo rovnou **Hotově** / **Kartou**, má-li kasa
   tlačítka úhrady; k úhradě vede i klepnutí na částku).
2. Okno **Úhrada** ukáže částku **K úhradě**. Hotově se v korunách
   zaokrouhluje na celé koruny, kartou se platí na haléře — proto se
   částka při přepnutí **Způsobu úhrady** může změnit.
3. **Hotově:** do **Přijato** můžeš zadat, kolik zákazník dal — číslem
   nebo tlačítkem bankovky — a **Vrátit** ukáže, kolik vrátíš. Prázdné
   **Přijato** znamená přesnou částku.
   **Kartou:** proveď platbu na terminálu. Shipard s terminálem
   nekomunikuje — částku na něm zadáváš ty.
4. Potvrď **Zaplaceno** — u karty až ve chvíli, kdy terminál platbu
   přijal. **Zpět** tě vrátí do prodeje bez zaplacení.

**Po zaplacení**

Místo řádků je výsledek: **Zaplaceno hotově** nebo **Zaplaceno kartou**,
u hotovosti kolik vrátit, a číslo **Prodejky**.

- **Zobrazit účtenku** ukáže účtenku na obrazovce — stejnou, jaká jde na
  tiskárnu. Funguje i v prohlížeči.
- **Vytisknout účtenku** vytiskne účtenku: v aplikaci Shipardu na tiskárně
  zařízení, v prohlížeči otevře dialog tisku, kde vybereš tiskárnu — viz
  [Kasa — tisk účtenky z prohlížeče](kasa-tisk-uctenky.md). Kasa
  s tiskem **Vždy** to udělá sama; kasa s volbou **Otevřít zásuvku při
  hotovosti** po hotovosti otevře zásuvku — jen v aplikaci Shipardu.
- **Nový prodej** obrazovku vyprázdní. Nemusíš ho mačkat — stisk tlačítka
  položky rovnou začne další prodej.

**Dnešní prodeje**

Tlačítko **Dnešní prodeje** vedle názvu kasy ukáže, co se dnes na kase
prodalo: čas, číslo prodejky, částku a způsob úhrady.

- **Zobrazit účtenku** ukáže účtenku prodeje na obrazovce. Jde to
  i u stornované prodejky — účtenka má nahoře nápis **STORNO**. Prodejka
  v koši a prodejka, kterou někdo právě opravuje, účtenku nemá.
- **Vytisknout účtenku** vytiskne účtenku znovu.
- **Otevřít v Shipardu** otevře prodejku v novém okně v **Prodej →
  Prodejky**. Tam ji můžeš **Stornovat**, když se prodej neměl stát;
  stornovaný prodej zůstane v seznamu se štítkem **Storno** a přeškrtnutou
  částkou.

## Co dělat po výpadku připojení

**Během skládání prodeje.** U částky je **Neuloženo — zkouším to znovu**.
Prodávej dál, řádky zůstávají na obrazovce a uloží se, až se připojení
vrátí. Okno nezavírej.

**Po stisku Zaplaceno.** Když odpověď nepřijde, okno hlásí **Ověřuji, zda
prodejka vznikla**. Nezavírej ho a nic nemačkej — Shipard se ptá znovu,
dokud odpověď nedostane, a prodej do té doby nejde změnit ani zrušit.
Druhá prodejka tím nevznikne: za jeden prodej vystaví Shipard prodejku jen
jednou, ať se zeptá kolikrát chce.

**Okno se zavřelo nebo zařízení vypnulo uprostřed placení.** Otevři kasu
znovu ve stejném prohlížeči. Když prodejka vznikla, uvidíš výsledek
s jejím číslem; když ne, je tam prodej s řádky a zaplatíš ho znovu. Jistotu
dá i seznam **Dnešní prodeje**.

**Karta prošla na terminálu, ale prodejka nevznikla.** Peníze jsou přijaté
— prodej jen dokonči: otevři kasu a potvrď **Zaplaceno** znovu.

## Na co narazíš

**Tlačítko Zaplatit je neaktivní.** Prodej je prázdný, má řádek s chybou,
nebo zdroj dat je jen ke čtení.

**Kartou nejde vybrat.** Pokladna kasy nemá výchozí platební terminál ve
stavu **V pořádku** s osobou pro saldokonto — okno důvod řekne. Nastaví to
administrátor, viz [Kasa — nastavení](kasa-nastaveni.md).

**Prodejku nejde vystavit.** Nic se nezaplatilo a prodej zůstal
rozpracovaný; okno řekne proč a u kterého řádku. Nejčastěji položka
přestala být prodejná (u plátce DPH jí chybí daňová skupina), nebo je
uzavřené období. Řádek odeber nebo nech administrátora příčinu opravit
a zaplať znovu.

**Prodej se před zaplacením změnil.** Prodej byl upraven v jiném okně.
Nic se nezaplatilo; zkontroluj řádky a zaplať znovu.

**Prodej byl změněn jinde / zrušen jinde / dokončen jinde.** Tutéž kasu
máš ve stejném prohlížeči otevřenou ve dvou oknech. Platí stav, který
obrazovka ukáže po oznámení.

**Tlačítko na obrazovce chybí.** Položka dnes nejde prodat, nebo
administrátor tlačítka právě změnil — viz
[Kasa — nastavení](kasa-nastaveni.md).

**Cena řádku se během prodeje nemění.** Řádek drží cenu z chvíle, kdy
vznikl, i když ji mezitím někdo na položce přepsal.

**Přihlášení vypršelo.** Prodej se přestal ukládat. Řádky, které nejsou
uložené, se po novém přihlášení ztratí — poznamenej si je a pak dej
**Přihlásit se znovu**.

**Tlačítko Vytisknout účtenku tu není.** Kasa běží v aplikaci Shipardu na
zařízení bez účtenkové tiskárny — tam účtenku jen zobrazíš tlačítkem
**Zobrazit účtenku**. Tisknout jde z aplikace s účtenkovou tiskárnou, nebo
z prohlížeče.

**V prohlížeči se účtenka tiskne dialogem tisku.** Jestli se vytiskla,
Shipard neví — tlačítko proto zůstává a účtenku jde vytisknout znovu.
Pokladní zásuvku z prohlížeče otevřít nejde. Jak nastavit tiskárnu, papír
a tisk bez dotazu a co dělat s uříznutou nebo zmenšenou účtenkou, je v
[Kasa — tisk účtenky z prohlížeče](kasa-tisk-uctenky.md).

**Vratku ani storno na kase neuděláš.** Stornuješ v Shipardu (výše),
vratku zadáš jako prodejku se záporným řádkem — viz [Prodejka](prodejka.md).
Platit jde jedním způsobem, ne část hotově a část kartou.

**Rozpracovaný prodej, na který týden nikdo nesáhl, Shipard smaže.**

## Souvisí

- [Kasa — nastavení](kasa-nastaveni.md) — kasy, tlačítka, tisk a zásuvka
- [Kasa — tisk účtenky z prohlížeče](kasa-tisk-uctenky.md) — dialog tisku,
  papír a tisk bez dotazu
- [Prodejka](prodejka.md) — doklad z prodeje, storno a vratka
- [Evidence tržeb — tržby z dokladů](../evidence-trzeb/trzby-z-dokladu.md) —
  kdy se prodejka odešle jako tržba
- [Zařízení a jejich registrace](../zarizeni.md) — tiskárna účtenek
- [Co Shipard dnes neumí](../co-dnes-nejde.md)
