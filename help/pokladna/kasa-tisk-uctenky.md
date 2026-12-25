---
title: Kasa — tisk účtenky z prohlížeče
summary: Jak z kasy otevřené v prohlížeči vytisknout účtenku na účtenkovou tiskárnu, jak nastavit papír, okraje a záhlaví v dialogu tisku a jak tisknout po zaplacení bez dotazu.
keywords: [tisk účtenky z prohlížeče, účtenka z prohlížeče, účtenka v Chrome, účtenka ve Firefoxu, dialog tisku, účtenková tiskárna, pokladní tiskárna, termotiskárna, tiskárna účtenek v prohlížeči, šířka účtenky, účtenka 80 mm, účtenka 58 mm, velikost papíru účtenky, role papíru, okraje účtenky, záhlaví a zápatí, adresa stránky na účtence, datum na účtence, uříznutá účtenka, zmenšená účtenka, prázdný papír za účtenkou, účtenka na dvou listech, účtenka na A4, tisk bez dotazu, tichý tisk, tisk bez dialogu, kiosk printing, tisk účtenky vždy, dialog tisku se neotevřel, účtenka do PDF, zásuvka z prohlížeče, název souboru účtenky]
related: [pokladna/kasa-prodej.md, pokladna/kasa-nastaveni.md, pokladna/prodejka.md, zarizeni.md, co-dnes-nejde.md]
modules: [economy.pos]
---

# Kasa — tisk účtenky z prohlížeče

Kasa otevřená v běžném prohlížeči tiskne účtenku přes **dialog tisku
prohlížeče**. Účtenka je stejná jako na účtenkové tiskárně v aplikaci
Shipardu — stejné údaje i pořadí —, jen ji na papír dostane prohlížeč
a ovladač tiskárny v počítači.

## Kdy to potřebuješ

Prodáváš na kase v prohlížeči (počítač, tablet) a máš k němu připojenou
účtenkovou tiskárnu, kterou počítač vidí jako běžnou tiskárnu. Aplikaci
Shipardu s vlastní tiskárnou účtenek tahle stránka nepopisuje — viz
[Zařízení a jejich registrace](../zarizeni.md).

## Postup

**Příprava (jednou na počítači)**

1. Nainstaluj tiskárnu do systému podle jejího výrobce a v nastavení
   tiskárny vyber papír, který v ní je: roli šířky 80 mm, nebo 58 mm.
2. U kasy nastav stejnou **Šířku účtenky** — administrátor v **Nastavení
   aplikace → Maloobchodní kasa → Kasy**, viz
   [Kasa — nastavení](kasa-nastaveni.md). Výchozí je **80 mm**.
3. Na kase zaplať zkušební prodej, nebo otevři **Dnešní prodeje**, a dej
   **Vytisknout účtenku**. Otevře se dialog tisku.
4. V dialogu nastav — prohlížeč si volby zapamatuje:
   - **tiskárnu**: tu účtenkovou;
   - **velikost papíru**: roli v šířce účtenky; délku si účtenka říká sama
     podle obsahu;
   - **okraje**: žádné. Účtenka má vlastní okraj, aby nesahala ke kraji
     papíru;
   - **záhlaví a zápatí**: vypnout, nabízí-li je dialog;
   - **měřítko**: 100 %.
5. Vytiskni a zkontroluj, že účtenka není uříznutá ani zmenšená.

**Tisk při prodeji**

- **Vytisknout účtenku** je po zaplacení ve výsledku prodeje, v okně
  **Dnešní prodeje** a v náhledu po **Zobrazit účtenku**. Tiskne se jen
  účtenka, ne obrazovka kasy.
- Kasa s volbou **Tisk účtenky** = **Vždy** otevře dialog tisku po
  zaplacení sama — jednou za prodej, v okně, které platilo. S volbou **Na
  požádání** jen tlačítkem.
- Dokument se jmenuje číslem prodejky; pod ním ho najdeš ve frontě
  tiskárny, a tiskneš-li do PDF, je to název souboru.

**Tisk bez dotazu**

Dialog jde přeskočit jen nastavením prohlížeče, ne Shipardu:

- **Chrome a Edge** spusť s přepínačem `--kiosk-printing` (doplň ho do
  zástupce, kterým kasu otevíráš). Tiskne se rovnou na výchozí tiskárnu
  — tou musí být účtenková, s rolí nastavenou jako výchozí papír.
- **Firefox**: na stránce `about:config` zapni volbu
  `print.always_print_silent`.

Platí to pak pro **každý** tisk z toho prohlížeče, ne jen pro účtenky.
Nejdřív si tisk vyzkoušej s dialogem.

## Na co narazíš

**Shipard neví, jestli se účtenka vytiskla.** Prohlížeč to stránce
neřekne. Kasa proto po zavření dialogu nic nehlásí a tlačítko **Vytisknout
účtenku** zůstává — účtenku jde vytisknout znovu, i později z okna
**Dnešní prodeje**.

**Na účtence je adresa stránky, datum nebo číslo strany.** V dialogu tisku
vypni záhlaví a zápatí.

**Účtenka je uříznutá na kraji.** Tiskárna má užší papír, než říká kasa
— nastav u kasy **Šířku účtenky** **58 mm** —, nebo jsou v dialogu
zapnuté okraje či měřítko jiné než 100 %.

**Účtenka je malá a kolem je prázdné místo, nebo vyjede dlouhý prázdný
papír.** V dialogu je vybraný jiný papír než role (typicky A4). Vyber
papír v šířce účtenky; nabízí-li ovladač délku, zvol nejdelší roli.
Rozměr, který si účtenka řekne, je pro prohlížeč jen doporučení —
rozhoduje ovladač tiskárny a to, co vybereš v dialogu.

**Na běžné tiskárně A4 vyjde účtenka vlevo nahoře** ve své šířce. Pro
zákazníka u pultu to stačí, papíru je škoda.

**Dialog se po zaplacení neotevřel sám.** Kasa má **Tisk účtenky** = **Na
požádání**; nebo jsi stránku po zaplacení obnovil (sám se dialog otevře
jen jednou) a nebo prohlížeč tisk bez kliknutí zablokoval a zeptal se —
povol ho. Tlačítkem **Vytisknout účtenku** to jde vždy.

**Účtenku se nepodařilo načíst.** Prodej je zaplacený, nic se neztratilo
— dej **Vytisknout účtenku** znovu.

**Pokladní zásuvka se neotevře.** Zásuvku otevírá tiskárna na pokyn
aplikace Shipardu; z prohlížeče to nejde, ani s volbou **Otevřít zásuvku
při hotovosti**. Některé tiskárny umí zásuvku otevřít při každém tisku
— to se nastavuje v ovladači tiskárny.

**Stornovaná prodejka** se tiskne s nápisem **STORNO** nahoře. Prodejku
v koši a prodejku, kterou někdo právě opravuje, vytisknout nejde.

**V aplikaci Shipardu bez účtenkové tiskárny tlačítko tisku není.** Tam
jde účtenku jen zobrazit; dialog tisku je jen v běžném prohlížeči.

**Jiná šířka než 80 a 58 mm není,** stejně jako logo a vlastní texty na
účtence — viz [Co Shipard dnes neumí](../co-dnes-nejde.md).

## Souvisí

- [Kasa — prodej](kasa-prodej.md) — úhrada, výsledek prodeje a dnešní prodeje
- [Kasa — nastavení](kasa-nastaveni.md) — volby **Tisk účtenky** a **Šířka účtenky**
- [Prodejka](prodejka.md) — doklad z prodeje a jeho tisk na A4
- [Zařízení a jejich registrace](../zarizeni.md) — tiskárna účtenek v aplikaci Shipardu
- [Co Shipard dnes neumí](../co-dnes-nejde.md)
