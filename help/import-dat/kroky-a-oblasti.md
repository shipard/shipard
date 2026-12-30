---
title: Kroky a oblasti převodu
summary: Jak projít převod z jiného systému krok za krokem ze stránky Převod dat — které kroky a oblasti převod má a v jakém pořadí se otevírají; co je rozsah převodu, jak tlačítkem Co chci převést vybrat a změnit, co se převádí, a co ukazuje karta Mimo rozsah; co říká Další krok, karty kroků, štítky a náhledy oblastí; jak u oblasti zvolit způsob plnění, schválit návrhy, rozhodnout položky mapy, akcí Převést založit záznamy a oblast označit jako hotovou; co znamenají stavy oblastí; jak stránka předem řekne, co Převést změny změní, a jak ukázat rozdíly; co dělat s nálezem, s novými hodnotami po novém snímku (Potřebuje dorozhodnout), jak oblast odemknout, změnit způsob hotové oblasti akcí Reset oblasti a co znamená stav Data z jiného způsobu.
keywords: [co chci převést, co chceš převést, změnit výběr, vybrat co převést, výběr rozsahu, průvodce převodem, uložit výběr, co se stane, odkud vzít podklady, ze starého systému, přidat do převodu, mimo rozsah, změna něco zahodí, potvrzení změny výběru, změna rozsahu, převod je hotový, stránka převod dat, převod dat, karta kroku, karty kroků, čeká na, dokončeno, náhled oblasti, řádků v cíli, otevřít převod dat, otevřít oblast, kroky převodu, oblasti převodu, plán převodu, další krok, způsob oblasti, zvolit způsob, ze zdroje, ručně, nepřevádí se, nerozhodnuto, výchozí Shipardu, převést, převést znovu, převést změny, ukázat rozdíly, co se změní, záznamy se liší ve sloupcích, zdroj dat se změní, převést vše, hotovo, hotovo i bez nich, označit hotovo, odemknout oblast, odemknout a rozhodnout, potřebuje dorozhodnout, bylo hotovo, nové, zamčená oblast, oblast je označená jako hotová, k rozhodnutí, k převedení, hotovo k převedení, hotová oblast k převedení, záznamy neodpovídají rozhodnutím, připraveno, neaktuální mapa, čeká na předchozí kroky, schválit návrhy, rozhodnout položky, rozhodnout účty, konflikt, vyřešit konflikt, nové hodnoty ve snímku, nálezy, zdroj navrhuje způsob, návrh způsobu, poslední Převést nic nezapsal, reset oblasti, znovu nerozhodnuto, změnit způsob hotové oblasti, data z jiného způsobu, záznamy převedené ze zdroje, rozsah převodu, co se převádí, používané od, první převáděný rok, potřeba položky, potřebná položka, nabízená položka, nemusíš rozhodovat, rozsah převodu ji nepotřebuje, k výběru zbývá, oblast z převodu vynechat nejde, potřebují ji převáděné oblasti, podklad převodu, převod bez dokladů, převod jen osob a položek, druh osnovy, zjistí se ze starého systému, import dat, převod z jiného systému, zdroje převodu, nic neodchází, pojistka pošty, ostrý provoz po převodu, konektor dodal hodnotu do map]
related: [import-dat/rozhodovani-polozek.md, import-dat/jednotlive-oblasti.md, import-dat/nacteni-snimku.md, import-dat/prevodni-mustek.md, import-dat/prestavet-z-rozhodnuti.md, import-dat/zacit-od-zacatku.md, zkusebni-rezim.md, co-shipard-umi.md, co-dnes-nejde.md, doplnky.md]
modules: [imports.core]
---

# Kroky a oblasti převodu

Převod z jiného systému jde po **krocích**. Každý krok má jednu nebo víc
**oblastí** — například krok **Účetní rozvrh** má oblast **Účty**. U oblasti
řekneš, jak se plní, rozhodneš položky její mapy, akcí **Převést** založíš
záznamy ve zdroji dat a nakonec ji označíš jako **hotovou**. Další krok se
otevře, až jsou hotové všechny oblasti kroků před ním.

Tahle stránka provádí celým převodem. Jak se rozhodují položky map —
záložky, **Schválit návrhy**, výběr cíle v řádku, konflikty —, popisuje
[Rozhodování položek map](rozhodovani-polozek.md). Co je zvláštního
u jednotlivých kroků (úvodní nastavení, účetní rozvrh, osoby, položky,
doklady…), najdeš na stránce
[Jednotlivé oblasti převodu](jednotlive-oblasti.md).

Sekce **Import dat** je **doplněk** a vidí ji jen administrátor. Zapíná ho
správce serveru při zahájení převodu — na stránce **Nastavení aplikace →
Aplikace → Doplňky** je pak vidět jako spravovaný správcem serveru, bez
tlačítek (viz [Doplňky — zapnutí a vypnutí](../doplnky.md)).

## Kdy to potřebuješ

Zdroj převodu má načtený snímek, vybráno, co se převádí, a obnovené
mapy. Upozornění **Další krok** na stránce **Import dat → Převod dat** teď
jmenuje krok a oblast, na které převod stojí — například **Další krok:
Účetní rozvrh — Účty: schválit návrhy (412)**.

## Kroky a jejich oblasti

| Krok | Oblasti |
|---|---|
| **Úvodní nastavení** | **Parametry zdroje dat**, **Fiskální roky**, **Vlastní firma** |
| **Účetní rozvrh** | **Parametry osnovy**, **Účty**, **Saldokonta** |
| **Číselníky** | **Bankovní účty**, **Pokladny**, **Střediska** |
| **Osoby** | **Osoby** |
| **Položky** | **Jednotky**, **Druhy položek**, **Daňové skupiny**, **Položky** |
| **Místa** | **Druhy míst**, **Místa** |
| **Příprava dokladů** | **Druhy dokladů**, **Číselné řady**, **Registrace DPH** |
| **Doklady** | **Doklady** |
| **Smlouvy** — jen se zapnutým doplňkem **Budovy** | **Druhy smluv**, **Smlouvy** |

Kroky **Číselníky** a **Položky** se otevřou oba, jakmile je hotový
**Účetní rozvrh**, a na sebe nečekají — můžeš je dělat v libovolném
pořadí. Krok **Osoby** na účetní rozvrh nečeká: otevře se hned po
**Úvodním nastavení**, takže osoby můžeš rozhodnout a převést jako první.
**Další krok** vede nejdřív číselníky, pak osoby a nakonec položky. Krok **Příprava dokladů** se otevře, až jsou hotové
**Číselníky** i **Osoby**. Poslední krok **Doklady** se otevře, až jsou
hotové **Příprava dokladů** i **Položky**. Krok **Místa** stojí stranou:
otevře se hned po **Úvodním nastavení**, na účetní rozvrh nečeká a žádný
další krok nečeká na něj — můžeš ho udělat kdykoli. Jediná výjimka je
krok **Smlouvy** doplňku **Budovy**: ten na **Místa** čeká.

Kroky a stav jejich oblastí vidíš na stránce **Import dat → Převod dat**;
seznam oblastí je i v agendě **Import dat → Oblasti převodu**.

## Rozsah převodu: co se převádí

Převod nemusí být celý. **Rozsah převodu** říká, co z původního systému
chceš: **Osoby**, **Položky**, **Místa**, **Doklady** (a se zapnutým
doplňkem **Budovy** **Smlouvy**). K dokladům jdou vybrat doplňky —
**Střediska**, **Pokladny** a **Druhy dokladů**. Z výběru plyne zbytek:

- **Parametry zdroje dat** a **Vlastní firma** se převádějí vždy.
- Ostatní oblasti jsou **podklady** — převádějí se, jen když je něco
  z výběru potřebuje. Položky potřebují jednotky, druhy položek, daňové
  skupiny a účty; doklady navíc fiskální roky, saldokonta, bankovní účty,
  číselné řady a registrace DPH.
- Co výběr nepotřebuje, má způsob **Nepřevádí se** a je hotové samo —
  nic u toho neoznačuješ.

Rozsah vybíráš a měníš sám tlačítkem **Co chci převést** na stránce
**Převod dat** (viz
[Co chci převést: výběr rozsahu](#co-chci-převést-výběr-rozsahu)); správce
serveru ho umí nastavit i z konzole. Stránka **Převod dat** ho říká pod
nadpisem (*převádí se: Osoby, Položky · používané od roku 2024…*)
a v detailu zdroje převodu ho najdeš ve skupině **Období**: **Rozsah
převodu** a **Používané od**. Zdroj, kterému rozsah nikdo nevybral
(převod rozpracovaný dřív), převádí všechno a jde dokončit i bez výběru.

**Dvě období.** **První převáděný rok** patří dokladům a fiskálním rokům
— bez dokladů v rozsahu se nevolí. **Používané od** říká, od kterého roku se osoby a položky
berou jako používané (podle toho dostávají návrh **Založit v cíli**, nebo
**Nepoužito v období**). S doklady nemůže být pozdější než první
převáděný rok.

**V podkladech rozhoduješ jen to, co je potřeba.** Převádíš-li jen
položky, nepotřebuješ rozhodnout celý účtový rozvrh původního systému —
jen účty, na které položky odkazují. Položky mapy se podle toho dělí
na tři druhy:

| Položka | Co znamená | Kde ji najdeš |
|---|---|---|
| **Potřebná** | Převod na ni čeká — oblast je **K rozhodnutí**, dokud ji nerozhodneš | záložky **S návrhem** a **K výběru** |
| **Nabízená — nemusíš rozhodovat** | Odkazuje na ni jen záznam, který vznikne i bez ní (účet položky, když se nepřevádějí doklady). Rozhodnout ji můžeš, nemusíš | tytéž záložky; u řádku je napsáno *nemusíš rozhodovat* |
| **Rozsah převodu ji nepotřebuje** | Nic z výběru na ni neodkazuje. Nepočítá se k rozhodnutí a **Schválit návrhy** ji vynechá | záložka **Ostatní** |

Řádek oblasti počty říká — **k výběru zbývá: N — nemusíš rozhodovat**
a **rozsah nepotřebuje: N**. Položka, kterou jsi rozhodl dřív, se převádí
podle rozhodnutí dál, ať je potřebná, nebo ne. Záložky popisuje
[Rozhodování položek map](rozhodovani-polozek.md).

## Co chci převést: výběr rozsahu

Dokud není vybráno, co se převádí, píše **Další krok** **vyber, co chceš
převést** a hlavním tlačítkem stránky **Převod dat** je **Co chci
převést**. Později totéž okno otevřeš tlačítkem **Změnit výběr** z nabídky
pod třemi tečkami.

1. Klikni na **Co chci převést**. Otevře se okno **Co chceš převést?** —
   vlevo vybíráš, vpravo pod nadpisem **Co se stane** hned vidíš důsledek.
2. Ve skupině **Co převést** zaškrtni, co chceš: **Osoby**, **Položky**,
   **Místa**, **Doklady**. U každé volby je vpravo, kolik záznamů původní
   systém má (například *používané: 240*). Pod **Doklady** se nabídnou
   doplňky **Střediska**, **Pokladny** a **Druhy dokladů**.
   Volbu, bez které se jiná neobejde, okno zaškrtne samo a nedovolí ji
   vypnout — s doklady jdou vždy osoby a položky; pod volbou je napsáno
   **Potřebují to Doklady**.
3. Ve skupině **Odkud vzít podklady** zvol u účtového rozvrhu, druhů
   položek a číselných řad **Výchozí Shipardu**, nebo **Ze starého
   systému**. Nabízí se jen podklady, které tvůj výběr potřebuje. Pod
   druhy položek je napsáno, co která volba znamená: výchozí jsou čtyři
   obecné druhy (služba, zásoba, účetní položka, ostatní), ze starého
   systému druhy, jak je firma vedla.
4. Ve skupině **Období** zvol **Osoby a položky používané od roku** (nebo
   **Všechny**) a s doklady i **Doklady převést od roku**.
5. Přečti si **Co se stane**: co se **převede ze starého systému**, co
   **doplní Shipard**, co **vyřešíš v průběhu převodu** a co se **vynechá**
   — u každé oblasti s důvodem (například *Druh osnovy — zjistí se ze
   starého systému*). Bez dokladů tu najdeš i upozornění, že se
   účetní položky převedou bez účtu a účty doplníš potom. Okno při
   klikání nemění velikost: delší výběr i delší souhrn se posouvají každý
   zvlášť a tlačítka zůstávají na místě.
6. Potvrď tlačítkem **Uložit výběr**. Oblasti dostanou způsob plnění podle
   výběru, mapy se obnoví a stránka ukáže jen kroky, které se převádějí.

**Změna výběru.** Přidat do převodu jde kdykoli — tlačítkem **Změnit
výběr**, nebo **Přidat do převodu** na kartě **Mimo rozsah**. Když změna
něco zahodí (oblast se přestane převádět, změní způsob nebo přestane být
**Hotovo**), okno to vpravo pod nadpisem **Změna rozsahu** vyjmenuje.
Tlačítko **Uložit výběr** se pak nejdřív zeptá: otevře okno **Změna něco
zahodí** s týmž výčtem. **Uložit výběr** v něm změnu provede, **Zrušit**
tě vrátí k výběru — nic se neuloží a co jsi zaškrtl, zůstává. Schválená
založení se u takové oblasti vrátí mezi nerozhodnutá; záznamy, které už
převod založil, ve zdroji dat zůstanou a odstraní je až
[Přestavět z rozhodnutí](prestavet-z-rozhodnuti.md).

**Přidání dokladů později.** Když k osobám a položkám přidáš **Doklady**,
začne převod čekat i na podklady, které doklady potřebují — ale jen na
hodnoty, které se v převáděném období používají (účty, na které se
účtovalo), ne na celý účtový rozvrh původního systému. Stránka **Převod
dat** to řekne jednou hláškou, například *Přibyly: Doklady. Převedené
osoby a položky zůstávají. U hotových oblastí je potřeba dorozhodnout:
Účty (12).* Přidané oblasti mají u názvu štítek **Nové**. Hotová oblast,
která má co dorozhodnout, má místo **Hotovo** štítek **Potřebuje
dorozhodnout** a tlačítko **Odemknout a rozhodnout** (odemkne se
i s navazujícími) — hodnoty pak rozhodni a oblast označ znovu jako
**Hotovo**. Hláška zmizí, až jsou přidané oblasti hotové.

**Uložit výběr nejde stisknout.** Není nic zaškrtnuto, nebo výběr nejde
nastavit — důvod je napsaný v pravé části okna (například *V rozsahu jsou
doklady — zvol první převáděný rok*, nebo že osoby a položky nejde brát
jako používané od pozdějšího roku, než kterým začínají doklady).

## Stránka Převod dat

Převod řídíš z jedné stránky — **Import dat → Převod dat**. Otevře ji
i tlačítko **Otevřít Převod dat** u štítku **Převod dat** ve stavovém řádku
a v detailu zdroje převodu.

- **Hlavička** říká, ze kterého zdroje se převádí, z kdy je snímek a co se
  převádí.
- **Další krok** je první upozornění: co udělat teď a proč. **Hlavní
  tlačítko** vpravo nahoře ten krok provede — například **Co chci
  převést**, **Obnovit mapy**, **Účty: Schválit návrhy (412)**,
  **Rozhodnout účty (38)** nebo **Účty: Převést**. Ostatní akce zdroje
  (**Načíst nový snímek**, **Převést vše**, **Přestavět z rozhodnutí**,
  **Začít od začátku**, **Schválit návrhy** ve všech mapách najednou…)
  jsou v nabídce pod třemi tečkami vedle něj; je tam i odkaz **Zdroj
  převodu …** do detailu zdroje.
- **Každý krok je karta.** Krok, na kterém převod stojí, je rozbalený
  a pod názvem má radu pro svou první nedokončenou oblast (například
  *Střediska: rozhodnout 5 středisek*) s tlačítkem, které ji provede. Krok,
  který čeká na předchozí, je šedý se štítkem **Čeká na: …**. Hotový krok
  je sbalený a píše **Dokončeno** — kdy a kdo ho dokončil. Kteroukoli kartu
  rozbalíš kliknutím.
- **V kartě jsou oblasti kroku.** U každé vidíš stav, způsob plnění
  a počty **K rozhodnutí • k zápisu • nálezy**, tlačítko pro to, co je
  u oblasti na řadě (**Způsob**, **Schválit návrhy (N)**, **Rozhodnout**,
  **Převést**, **Hotovo**), a pod třemi tečkami ostatní akce oblasti.
  Kliknutím na název oblasti otevřeš její detail s plánem převodu.
  Oblast s jediným nastavením se jmenuje po něm a říká rovnou jeho
  hodnotu — **Druh osnovy: pro podnikatele** — i před převodem, kdy jde
  o hodnotu navrženou původním systémem.
- **Oblast, která není hotová, má vždy tlačítko**, které říká, co dál.
  Když **Převést** už nemá co zapsat a něco zbývá, je to **Vyřešit
  konflikt (N)**, nebo **Ukázat, co nejde převést (N)**. Když **Převést**
  má co zapsat a zároveň zbývají konflikty, je **Vyřešit konflikt (N)**
  vedle něj a řádek píše *Konflikty k vyřešení: N — Převést je nezmění.*
- **Co se u oblasti změní, říká řádek předem.** Oblast, kterou jsi už
  jednou převedl a má znovu co zapsat, píše pod názvem, co **Převést**
  udělá — *3 záznamy se liší ve sloupcích: Telefon, E-mail.* nebo
  *Přibude 5, změní se 2, do archivu 1.* Tlačítko se jmenuje **Převést
  změny (N)** a vedle něj je **Ukázat rozdíly** (viz
  [Na co narazíš](#na-co-narazíš) → Převést jde opakovat).
- **Štítky u oblasti:** **Konflikt (N)** — **Převést** už nemá co zapsat
  a zbývají konflikty kódů, tlačítko **Vyřešit konflikt (N)** je otevře;
  **Nejde převést (N)** — zbývá něco, co **Převést** nezmění, a řádek
  u jediné takové položky rovnou píše proč (*1 položka nejde převést:
  Kopírování — jednotka: Stránka se podle mapy Jednotky nepřevádí.*);
  **Potřebuje
  dorozhodnout** — hotová oblast, do které přibyly hodnoty k rozhodnutí;
  **Nové** — oblast, kterou přidala změna výběru.
- **Pod oblastí je náhled** toho, co ve zdroji dat je: věta *Řádků v cíli:
  12, z toho ze zdroje: 10. Převést založí 2.* a pod ní řádky — fiskální
  roky, bankovní účty, střediska, saldokonta, číselné řady a registrace DPH jako tabulka
  (prvních dvacet), vlastní firma jako přehled údajů, osoby jako počty
  a **účty jako strom** (viz
  [Účetní rozvrh](jednotlive-oblasti.md#účetní-rozvrh-starý-rozvrh-nebo-výchozí-osnova)).
  Řádek, který převod založil, je odkaz — kliknutím otevřeš jeho detail;
  u fiskálních roků a účtů to říká i sloupec **Původ** (*ze zdroje*).

- **Jen to, co se převádí.** Kroky, ze kterých se nic nepřevádí, stránka
  neukazuje. Poslední karta **Mimo rozsah** vyjmenuje vynechané oblasti
  a tlačítkem **Přidat do převodu** otevře výběr rozsahu.
- **Doplnit účty položek** je karta před ní — ukáže se, když převádíš
  položky bez dokladů (viz
  [Doplnit účty položek](jednotlive-oblasti.md#doplnit-účty-položek)).
  Kolik účetních položek účet nemá, říká i řádek oblasti **Položky**.

Po každé akci se stránka načte znovu. Dokud běží úloha na pozadí (načítání
snímku, Přestavět z rozhodnutí, Začít od začátku), **Další krok** píše
**Běží úloha: …** a stránka se obnovuje sama.

## Postup

1. Otevři **Import dat → Převod dat** a přečti si **Další krok**. Hlavní
   tlačítko stránky ho provede; totéž tlačítko má i karta kroku a řádek
   oblasti. U kroku **Úvodní nastavení** uvidíš tlačítko
   **Převzít úvodní nastavení ze zdroje** — vezme celý krok najednou (viz
   [Úvodní nastavení jedním tlačítkem](jednotlive-oblasti.md#úvodní-nastavení-jedním-tlačítkem)).
2. **Zvol způsob.** U oblasti v kartě kroku (nebo v detailu oblasti)
   klikni na **Způsob** a v okně **Jak se plní oblast …** vyber:
   - **Ze zdroje** — tabulku naplní akce **Převést** podle rozhodnutí
     mapy,
   - **Ručně** — tabulku plníš sám a převod do ní nezapisuje,
   - **Výchozí Shipardu** — akce **Převést** doplní výchozí data
     Shipardu. Nabízí se jen u oblastí, které výchozí data mají
     (**Účty**, **Saldokonta**, **Jednotky**, **Druhy položek**,
     **Daňové skupiny** a další); okno
     pod výběrem napíše, co se doplní,
   - **Nepřevádí se** — oblast se vynechá a je tím hotová. Nabízí se
     u oblasti, bez které se převod obejde (**Střediska**, **Pokladny**,
     **Místa**), a u každé oblasti, kterou právě **žádná převáděná oblast
     nepotřebuje** — třeba **Doklady**, nebo **Bankovní účty**, když se
     doklady nepřevádějí. Oblast, kterou něco potřebuje, okno nenabídne;
     při pokusu napíše **Oblast … z převodu vynechat nejde — potřebují ji
     převáděné oblasti: …**. **Parametry zdroje dat** a **Vlastní firmu**
     vynechat nejde nikdy.

   U takové oblasti může původní systém způsob **navrhnout** — například
   **Nepřevádí se**, když střediska v převáděném období nenese žádný
   doklad. Návrh je v okně předvybraný a pod výběrem je napsáno **Zdroj
   navrhuje: …** s důvodem. Je to jen rada: platí, co uložíš.

   Potvrď tlačítkem **Uložit**.
3. **Rozhodni položky mapy.** Oblast plněná ze zdroje má stav
   **K rozhodnutí**, dokud některé hodnoty zdroje čekají na rozhodnutí.
   Jde to ve dvou krocích:
   - **Schválit návrhy (N)** — Shipard k většině položek navrhl, co
     s nimi. Tlačítko je schválí najednou a v potvrzení předem řekne, co
     se stane (*Převést na záznam se stejným kódem: 412. Založit: 3.
     Nepřevádět, protože se od roku 2024 nepoužily: 96.*).
   - **Rozhodnout (N)** — u účtů **Rozhodnout účty (N)** — otevře agendu
     **Položky map** na záložce **K výběru**: položky bez návrhu.
     U každé vyber cíl přímo v řádku, nebo zvol **Nepřevádět**. Věta nad
     seznamem říká, jestli na ně převod čeká, nebo to počká.

   Když převod na zbylé položky nečeká, je vedle tlačítka i **Převést**
   nebo **Hotovo i bez nich** — rozhodovat je nemusíš. Schválení návrhu
   **Založit v cíli** jen rozhoduje — záznam vznikne až akcí **Převést**.
   Podrobně [Rozhodování položek map](rozhodovani-polozek.md).
   U oblasti **Fiskální roky** tenhle
   krok odpadá — o jejích položkách rozhoduje první převáděný rok (viz
   [Fiskální roky a jejich měsíce](jednotlive-oblasti.md#fiskální-roky-a-jejich-měsíce)).
   Mapu rozhoduješ i u oblasti plněné **Ručně** nebo způsobem **Výchozí
   Shipardu**: každou položku zmapuješ na záznam, který ve zdroji dat už
   je, nebo zvolíš **Nepřevádět**. Ve způsobu **Ručně** se z mapy nic
   nezakládá. Ve způsobu **Výchozí Shipardu** můžeš položce, která ve
   výchozích datech protějšek nemá, zvolit **Založit v cíli** — vznikne
   vlastní záznam navíc (viz
   [Účetní rozvrh](jednotlive-oblasti.md#účetní-rozvrh-starý-rozvrh-nebo-výchozí-osnova)).
4. **Převeď.** Oblast ve stavu **K převedení** má u svého řádku
   i v detailu tlačítko **Převést** — u oblasti, kterou jsi už jednou
   převedl, **Převést změny (N)**. Potvrzení řekne, co se ve zdroji dat
   změní — kolik záznamů se založí, aktualizuje, archivuje a obnoví.
   Totéž píše předem věta náhledu pod oblastí; podrobnosti najdeš
   v detailu oblasti v záložce **Plán převodu**: počty a prvních dvacet
   řádků každé skupiny. Víc oblastí najednou převedeš akcí **Převést vše**
   z nabídky stránky.
5. **Označ oblast jako hotovou.** Oblast ve stavu **Připraveno** má
   tlačítko **Hotovo**. Zamkne způsob oblasti i rozhodnutí její mapy.
   Zamyká rozhodnutí, ne převod — záznamy podle nich jde založit znovu,
   i když je oblast hotová.
6. Pokračuj další oblastí. Až jsou hotové všechny, které se převádějí,
   **Další krok** napíše **Převod je hotový**. Zbývají-li účetní položky
   bez účtu, připíše *Zbývá doplnit účet u … účetních položek. Můžeš to
   udělat kdykoli.* — převod tím hotový je (viz
   [Doplnit účty položek](jednotlive-oblasti.md#doplnit-účty-položek)).


## Co znamenají stavy

| Stav oblasti | Co s tím |
|---|---|
| **Nerozhodnuto** | Zvol způsob |
| **Neaktuální mapa** | Spusť **Obnovit mapy** — tlačítko stránky **Převod dat**, nebo v detailu zdroje. U oblasti **Parametry zdroje dat** to znamená, že návrhy původního systému nejdou přečíst — detail oblasti napíše proč |
| **Data z jiného způsobu** | Oblast má záznamy převedené z původního systému, ale teď se plní jinak. Spusť **Přestavět z rozhodnutí** (nabídka stránky **Převod dat**), nebo oblasti vrať způsob **Ze zdroje** (viz [Na co narazíš](#na-co-narazíš)) |
| **K rozhodnutí** | Rozhodni položky mapy — **Schválit návrhy (N)** schválí návrhy, **Rozhodnout (N)** ukáže položky bez návrhu; položky, které míří na záznam, který ve zdroji dat už není, ukáže tlačítko **Položky bez cíle (N)** (viz [Rozhodování položek map](rozhodovani-polozek.md)); u oblasti **Parametry zdroje dat** plněné **Ručně** nastav chybějící parametry v **Nastavení zdroje dat** |
| **Konflikt** | **Převést** už nemá co zapsat a zbývají položky, jejichž kód už ve zdroji dat drží jiný záznam. Tlačítko **Vyřešit konflikt (N)** je ukáže na záložce **Konflikty**, kde má každá v řádku tlačítko **Vyřešit** (viz [Rozhodování položek map](rozhodovani-polozek.md#konflikt-kódu)). Zbývá-li vedle konfliktů i něco jiného, je vedle tlačítko **Ukázat, co nejde převést (N)** |
| **Nejde převést** | **Převést** už nemá co zapsat a zbývá něco, co nezmění — položka odkazuje na hodnotu, která se nepřevádí nebo není rozhodnutá, původní systém k ní nedal údaje, parametr je nastavený jinak. Tlačítko **Ukázat, co nejde převést (N)** otevře plán převodu oblasti s důvodem u každého řádku (viz [Na co narazíš](#na-co-narazíš) → Něco nejde převést) |
| **K převedení** | **Převést** má co zapsat. Spusť ho (podruhé **Převést změny (N)**) — založí záznamy podle mapy, nebo doplní výchozí data a vlastní záznamy k nim |
| **Hotovo, k převedení** | Oblast je hotová, ale její záznamy ve zdroji dat chybí nebo neodpovídají rozhodnutím — spusť **Převést**, nebo **Převést vše** pro všechny takové oblasti. Hlásí-li oblast položky, které míří na záznam, který už není, konflikty nebo něco, co nejde převést, **Převést** je nevyřeší — oblast **Odemkni** a rozhodni je znovu |
| **Připraveno** | Označ jako **Hotovo** |
| **Hotovo** | Nic — rozhodnutí jsou zamčená a záznamy jim odpovídají. **Hotovo** je bez označování i oblast se způsobem **Nepřevádí se**. Má-li hotová oblast štítek **Potřebuje dorozhodnout**, přibyly do ní hodnoty — viz [Na co narazíš](#na-co-narazíš) |

Oblast **Doklady** nemá mapu, a tak ani stav **K rozhodnutí**: je
**K převedení**, dokud je co zkontrolovat nebo převést nebo dokud zbývá
doklad s nálezem, a **Připraveno**, až je všechno převedené bez nálezu
(viz [Doklady](jednotlive-oblasti.md#doklady)).

Krok má stav své nejméně hotové oblasti. Krok **Čeká na předchozí kroky**,
dokud nejsou hotové všechny oblasti kroků před ním — jeho oblasti zatím
nejde převést ani označit jako hotové. Hotová je oblast, která je označená
jako **Hotovo** a zároveň převedená.


## Na co narazíš

**Ze zdroje dat v převodu nic neodchází.** Dokud převod neskončí, zdroj
dat neposílá poštu — pozvánky uživatelům, faktury e-mailem ani obnovu
hesla — a evidence tržeb neposílá tržby. Zprávy najdeš v **Odeslané
poště** se štítkem **Zachyceno — neodesláno**, tržby mají stav
**Zahozeno**; ve stavovém řádku je štítek **Pojistka pošty**. Chrání to
zákazníky a správce daně před zprávami z rozpracovaného převodu.
Potřebuješ-li během převodu posílat pozvánky, požádej správce serveru, ať
poštu tohoto zdroje dat přesměruje nebo omezí na vybrané adresy.

**Až převod skončí, převede zdroj dat do ostrého provozu správce
serveru.** Z aplikace to nejde. Data zůstanou, doplní se výchozí data
Shipardu, která převod nezaložil, a začnou běžet periodické úlohy. Zprávy
a tržby, které během převodu čekaly na odeslání, neodejdou ani potom —
zůstanou **Zachyceno — neodesláno** a **Zahozeno**. Akce **Přestavět
z rozhodnutí** a **Začít od začátku** zmizí, **Převést** funguje dál.
Přechod neproběhne, dokud běží úloha převodu (načítání snímku, převod
dokladů, přestavba). Podrobně
[Zkušební režim a ostrý provoz](../zkusebni-rezim.md).

**Převést jde opakovat.** Když změníš rozhodnutí v mapě nebo načteš nový
snímek, řádek oblasti napíše, co se změní, a tlačítko se změní na
**Převést změny (N)**. Mění-li se jen existující záznamy, věta jmenuje
sloupce (*3 záznamy se liší ve sloupcích: Telefon, E-mail.*) a číslo je
počet záznamů; jinak říká počty (*Přibude 5, změní se 2, do archivu 1.*).
Totéž zopakuje potvrzení — *Zdroj dat se změní. … Pokračovat?* Tlačítko
**Ukázat rozdíly** vedle otevře plán převodu oblasti se záznamy, kterých
se změna týká. Hodnoty věta nikdy nevypisuje, jen názvy sloupců.
Záznam, který převod založil, se podle zdroje aktualizuje; když ho
rozhodnutí už nechce (položka má nově **Nepřevádět** nebo jiný cíl),
převod ho **archivuje**, a když ho chce zpátky, **obnoví**. Záznamů,
které jsi založil sám, se převod nedotkne.

**Nálezy.** Počet **nálezy** u oblasti na stránce **Převod dat** počítá
vedle konfliktů i to, co **Převést** samo nevyřeší, a co nezapsal poslední
**Převést**. Dokud oblast nálezy má, nejde označit jako **Hotovo**; dokud
má **Převést** co zapsat, je **K převedení**, potom **Konflikt** nebo
**Nejde převést**.

**Něco nejde převést.** Oblast má stav **Nejde převést** a tlačítko
**Ukázat, co nejde převést (N)**. Otevře plán převodu oblasti: u každého
řádku je napsáno proč. Název řádku je odkaz — okno se zavře a otevře se
seznam **Položky map** rovnou s touto položkou, na záložce, kde je; tam ji
rozhodneš. Stejně vede odkaz z plánu převodu v detailu oblasti.
Nejčastější důvody:

- **Odkazuje na hodnotu, která se nepřevádí nebo není rozhodnutá** —
  *jednotka: Stránka se podle mapy Jednotky nepřevádí*. Máš dvě cesty:
  rozhodnout jinak tuhle položku (jiný cíl, nebo **Nepřevádět**), nebo
  v oblasti, na kterou odkazuje, rozhodnout jinak odkazovanou hodnotu —
  je-li ta oblast už **Hotovo**, nejdřív ji **Odemkni**. Potom spusť
  **Převést**.
- **Původní systém k záznamu nedal údaje, nebo je záznam blokovaný** —
  důvod říká řádek; položku zmapuj na existující záznam, nebo zvol
  **Nepřevádět**.
- **Parametr je nastavený jinak, než navrhuje původní systém** — převod
  ho nepřepíše; hodnotu změníš v **Nastavení zdroje dat**.
- **Závislý záznam ve zdroji už není** (měsíc fiskálního roku, adresa,
  bankovní účet osoby, pravidlo účtování) — převod ho nemaže. Smaž ho
  sám, stačí do koše; oblast ho pak přestane hlásit (viz
  [Co dnes nejde](../co-dnes-nejde.md)).

U hotové oblasti je tlačítkem **Odemknout**.

**Chci změnit způsob hotové oblasti.** Tlačítko **Reset oblasti**
v detailu oblasti ji vrátí na **Nerozhodnuto** a odemkne — a s ní
i hotové oblasti navazujících kroků, které potvrzení vyjmenuje.
Rozhodnutí v mapách ani data se nemění. Potom zvol způsob znovu.

**Oblast má stav Data z jiného způsobu.** Změnil jsi způsob oblasti,
která už měla záznamy převedené z původního systému — například **Účty**
z **Ze zdroje** na **Výchozí Shipardu** (tam jde o účty, které mají
i výchozí data, a o účty, kterým jsi **Založit v cíli** později zrušil).
Převod takové záznamy sám nemaže; **Převést** ani **Hotovo** se do té doby nenabízejí. **Další
krok** napíše **Přestavět z rozhodnutí**: akce
[Přestavět z rozhodnutí](prestavet-z-rozhodnuti.md) smaže data zdroje dat
a oblast postaví v novém způsobu. Druhá cesta je vrátit oblasti způsob
**Ze zdroje**.

**Poslední Převést nic nezapsal.** Detail oblasti píše *Poslední Převést
nic nezapsal — celá oblast se vrátila* a jmenuje položku, kterou nešlo
uložit: jejím popiskem a klíčem ve zdroji (*zdroj 17*), pod kterými ji
najdeš v agendě **Položky map**. Když záznam ve zdroji dat dostává jiný
kód, je u ní i *klíč v cíli*. Za dvojtečkou stojí, které pole záznamu
neprošlo a proč. Nejčastěji je to **Vlastní firma** ve zdroji dat, který vlastní
firmu už má — druhou založit nejde. Záznam nevznikne ani dalším
**Převést**: buď oblasti dej způsob **Ručně** (platí firma, kterou zdroj
dat má), nebo položku v agendě **Položky map** převeď na existující
záznam. Upozornění zmizí, jakmile změníš způsob nebo převod proběhne bez
chyby.

**Zdroj navrhuje způsob.** U oblasti, o které ještě nikdo nerozhodl, je
na stránce **Převod dat** pod jejím názvem napsáno, co navrhuje původní
systém — *zdroj navrhuje: Nepřevádí se* —, a v jejím detailu i proč.
Návrh se sám nezapíše; zvol způsob tlačítkem **Způsob**. Když zvolíš jiný
způsob, detail oblasti návrh dál připomíná jako informaci.

**Obnovit mapy skončí chybou „Konektor dodal hodnotu … do map … nad
stejnou tabulkou“.** Původní systém poslal tutéž hodnotu do dvou map nad
jednou tabulkou — typicky vlastní firmu i mezi osoby. Obnova v takovém
případě nic nezapíše. Je to chyba napojení na původní systém; předej ji
správci serveru.

**Tlačítko Převést není vidět.** Nabízí se, jen když je co zapsat, oblast
se plní **Ze zdroje** nebo způsobem **Výchozí Shipardu**, její krok nečeká
na předchozí, mapa oblasti plněné ze zdroje je aktuální a oblast nemá stav
**Data z jiného způsobu**.
U oblasti označené jako hotová ho uvidíš jen ve stavu **Hotovo,
k převedení**. Na zdroji převodu taky nesmí běžet úloha (načítání snímku,
Přestavět z rozhodnutí, Začít od začátku).

**Hotová oblast má stav Hotovo, k převedení.** Rozhodnutí oblasti jsou
zamčená, ale záznamy ve zdroji dat jim neodpovídají — typicky po
[Přestavět z rozhodnutí](prestavet-z-rozhodnuti.md), které skončilo bez
převodu, nebo po novém
snímku, který změnil hodnoty zdroje. Spusť **Převést**; oblast kvůli tomu
odemykat nemusíš a rozhodnutí se nezmění. Je-li takových oblastí víc,
**Další krok** napíše **Převést vše** a hlavní tlačítko stránky je postaví
jednu po druhé, krok za krokem. Navazující kroky do té
doby čekají.

**Hotová oblast má konflikt.** Převést ho nevyřeší a oblast zůstane
**Hotovo, k převedení**; **Další krok** radí **vyřešit konflikty (N)**
a jeho tlačítkem je **Odemknout**. Oblast odemkni, konflikt vyřeš
(viz [Rozhodování položek map](rozhodovani-polozek.md#konflikt-kódu)),
spusť **Převést** a označ ji znovu jako hotovou.

**Tlačítko Hotovo není vidět.** Oblast není ve stavu **Připraveno** —
nejdřív zvol způsob, rozhodni položky a převeď ji. Zbývají-li jen
položky, na které převod nečeká, jmenuje se tlačítko **Hotovo i bez
nich**.

**Odemknout hotovou oblast, na kterou navazují další.** Oblast jde
odemknout jen s hotovými oblastmi navazujících kroků — **Odemknout** je
v potvrzení vyjmenuje a odemkne je spolu s ní, od poslední k první.
Odemčením se nezmění žádné rozhodnutí ani data: oblasti se vrátí do stavu
**Připraveno** (nebo **K rozhodnutí**, mají-li co rozhodnout) a po úpravě
je znovu označíš jako **Hotovo**.

**Snímek přinesl nové hodnoty do hotové oblasti.** Oblast má místo
**Hotovo** štítek **Potřebuje dorozhodnout**, pod názvem píše **Bylo
hotovo** a stránka **Převod dat** i seznam oblastí na nové hodnoty
upozorní. Klikni na **Odemknout a rozhodnout** — oblast se odemkne
(i s navazujícími) a její tlačítko pak vede na položky, které čekají:
**Schválit návrhy (N)** a **Rozhodnout (N)**. Potom spusť **Převést
změny (N)** a označ ji znovu jako hotovou.

**Způsob nabízí jen Ručně.** Původní systém pro tuhle oblast hodnoty
nedává a Shipard pro ni nemá výchozí data, takže ji převod naplnit neumí.
Záznamy založ sám a oblast označ jako hotovou.

**Stránka Převod dat nemá karty kroků a oblast nemá stav.** Zdroj dat nemá
právě jeden otevřený zdroj převodu — stránka místo karet napíše proč
(zdroj převodu zatím není, nebo je převod ukončený). Plán kroků patří vždy
k jednomu otevřenému zdroji; zamčený zdroj převod ukončil.

**Karty kroků neradí a nemají tlačítko.** Převod stojí na něčem před
plánem kroků — chybí snímek, mapy nejsou obnovené, běží úloha. Co to je,
říká **Další krok** nahoře.

**Krok je šedý.** Čeká na kroky, které jmenuje štítek **Čeká na: …**.
Rozbalit ho jde a náhledy jeho oblastí uvidíš, akce ale dostane, až se
otevře.

Co dělat s konfliktem kódu, s položkou, která míří na záznam, který už
není, nebo se **Založit v cíli**, které nejde zvolit, najdeš v
[Rozhodování položek map](rozhodovani-polozek.md#na-co-narazíš). Nálezy
jednotlivých oblastí (fiskální roky, parametry, pravidla účtování,
nevyřešené odkazy) jsou v
[Jednotlivých oblastech převodu](jednotlive-oblasti.md#na-co-narazíš).

## Souvisí

- [Rozhodování položek map](rozhodovani-polozek.md)
- [Jednotlivé oblasti převodu](jednotlive-oblasti.md)
- [Načtení nového snímku zdroje](nacteni-snimku.md)
- [Převodní můstek účtů](prevodni-mustek.md)
- [Přestavět převod z rozhodnutí](prestavet-z-rozhodnuti.md)
- [Začít převod od začátku](zacit-od-zacatku.md)
- [Zkušební režim a ostrý provoz](../zkusebni-rezim.md)
- [Co Shipard umí](../co-shipard-umi.md)
- [Co dnes nejde](../co-dnes-nejde.md)
