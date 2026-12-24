---
title: Doplňky — zapnutí a vypnutí
summary: Kde administrátor zapne nebo vypne doplněk (Budovy, Evidence tržeb, Maloobchodní kasa), co se po zapnutí a vypnutí stane s daty a sekcemi, proč vypnutí někdy nejde, proč některý doplněk na stránce chybí nebo ho spravuje správce serveru a co dělat, když změna skončí jako Nedokončeno.
keywords: [doplňky, doplněk, zapnout doplněk, zapnutí doplňku, vypnout doplněk, vypnutí doplňku, jak zapnu budovy, jak zapnu evidenci tržeb, zapnout EET, jak zapnu kasu, zapnout maloobchodní kasu, stránka Doplňky, nastavení doplňků, doplněk nejde vypnout, doplněk nejde zapnout, nedokončeno, dokončit změnu, probíhá, zapnuto jako závislost, potřebuje ho, historie změn doplňků, kdo zapnul doplněk, sekce doplňku zmizela, sekce v menu není, přijdu o data když vypnu doplněk, doplněk na stránce chybí, doplněk není povolený, povolení doplňku, spravuje správce serveru, doplněk bez tlačítek, doplněk nemá tlačítko Vypnout, doplněk potřebuje agendu, jak zapnu import dat, kdo zapíná import dat, data po vypnutí doplňku, položku Doplňky nevidím, moduly, zapnutí modulu]
related: [co-shipard-umi.md, budovy/smlouvy.md, evidence-trzeb/registrace-a-certifikat.md, pokladna/kasa-nastaveni.md, co-dnes-nejde.md]
---

# Doplňky — zapnutí a vypnutí

Doplněk je agenda, kterou většina firem nepoužije — třeba **Budovy**,
**Evidence tržeb** nebo **Maloobchodní kasa**. Není zapnutá sama: zapíná se pro celý Shipard tvé firmy
v **Nastavení aplikace → Aplikace → Doplňky**.

## Kdy to potřebuješ

Chceš začít používat agendu, která v menu není — pronajímáš prostory, nebo
musíš evidovat tržby. Nebo doplněk naopak nepoužíváš a nechceš ho mít
v menu. Nebo se zapnutí nepovedlo a u doplňku svítí **Nedokončeno**.

Stránku **Doplňky** vidí jen **administrátor**. Ostatním uživatelům
v Nastavení chybí — o zapnutí požádej administrátora své firmy.

## Postup

**Co na stránce je**

Každý doplněk má název, popis, odkazy na **Nápovědu** a stav:

| Stav | Co znamená |
|---|---|
| **Vypnuto** | Doplněk není zapnutý. Jde zapnout |
| **Zapnuto** | Doplněk běží. Jde vypnout — pokud u něj není věta **Spravuje správce serveru** (viz níže) |
| **Zapnuto jako závislost** | Doplněk zapnul jiný doplněk, který ho potřebuje — stránka řekne který. Samostatně vypnout nejde |
| **Probíhá…** | Právě se zapíná nebo vypíná |
| **Nedokončeno** | Změna se nedokončila — viz níže |

Doplněk s větou **Spravuje správce serveru — zapíná a vypíná ho on.**
nemá žádné tlačítko. Je zapnutý, používáš ho jako každý jiný, jen ho na
této stránce nevypneš ani nedokončíš jeho změnu — to dělá správce serveru.
Takový je doplněk **Importy — surová vrstva a převodník** (sekce **Import
dat**), který správce serveru zapíná při zahájení převodu.

Pod seznamem je **Historie změn**: kdy, který doplněk, jaká akce, kdo ji
udělal a jak dopadla.

**Zapnutí**

1. Otevři **Nastavení aplikace → Aplikace → Doplňky**.
2. U doplňku dej **Zapnout** a potvrď.
3. Stav se změní na **Probíhá…**. Zapnutí chvíli trvá — stránku můžeš
   nechat otevřenou, nebo odejít jinam; změna běží dál.
4. Po doběhnutí je stav **Zapnuto** a v menu jsou nové sekce doplňku.
   Stránku není potřeba obnovovat.

Co doplněk potřebuje nastavit dál, je v jeho nápovědě — odkazy jsou přímo
u doplňku.

**Vypnutí**

1. U doplňku dej **Vypnout**.
2. Shipard zkontroluje, co by vypnutím zůstalo viset, a ukáže to:
   - **červené upozornění** — doplněk teď vypnout nejde. Nejdřív vyřeš to,
     co v něm stojí (třeba neodeslané tržby v Evidenci tržeb);
   - **žluté upozornění** — vypnout jde, jen si přečti, co přestane
     fungovat (třeba že se smlouvám přestanou vystavovat faktury).
3. Potvrď **Vypnout**.

**Data doplňku zůstanou uložená.** Zmizí jen jeho sekce, akce a periodické
úlohy. Když doplněk zapneš znovu, všechno je zpátky.

**Nedokončeno**

Změna se uložila, ale aktualizace Shipardu, která k ní patří, skončila
chybou. U doplňku je červená hláška; pod **Konec výpisu** najdeš, co se
nepovedlo.

1. Dej **Dokončit** — aktualizace se spustí znovu.
2. Když skončí chybou podruhé, pošli text z **Konce výpisu** správci
   serveru. Opravit to musí on.

Do té doby s doplňkem nepracuj — některé jeho části nemusí fungovat.

## Na co narazíš

**Položku Doplňky v Nastavení nemám.** Nejsi administrátor.

**Tlačítka na stránce chybí.** Právě běží jiná změna doplňků nebo
aktualizace celého Shipardu — počkej, až doběhne. Zapínat a vypínat jde
vždy jen jeden doplněk naráz.

**Doplněk nejde vypnout.** Buď je **Zapnuto jako závislost** — pak nejdřív
vypni doplněk, který ho potřebuje. Nebo to nepustí kontrola před vypnutím
(červené upozornění v okně Vypnout). Nebo u něj tlačítko vůbec není a je
tam věta **Spravuje správce serveru** — pak o vypnutí požádej jeho.

**Upozornění se v okně Vypnout změnilo.** Mezi otevřením okna a potvrzením
se stav změnil — přibyla třeba další tržba. Přečti si ho znovu a potvrď.

**V historii je „konzole“.** Změnu neudělal uživatel v aplikaci, ale
správce serveru z příkazové řádky.

**V historii je Přerušeno.** Změna se nestihla provést, nic se nezměnilo.
Zkus to znovu.

**Zdroj dat je jen pro čtení.** Doplňky pak měnit nejde, stránka je jen
k nahlédnutí.

**Na stránce je doplněk, o kterém jsem neslyšel.** Seznam ukazuje všechny
doplňky, které server tvé firmě nabízí — i ty, které nepoužiješ.

**Doplněk, který hledám, na stránce není.** Důvody jsou tři:

- **Doplněk potřebuje agendu, kterou tvůj Shipard nemá.** Evidence tržeb
  potřebuje doklady, Budovy navíc osoby, místa a periodickou fakturaci.
  Shipard, který tyhle agendy nemá, doplněk nenabízí a zapnout ho v něm
  nejde — nezapne ho ani správce serveru.
- **Doplněk zapíná jen správce serveru.** Třeba doplněk pro **Import
  dat**, který zapíná při zahájení převodu. Vypnutý na stránce není; až ho správce
  serveru zapne, uvidíš ho s větou **Spravuje správce serveru**.
- **Doplněk je jen pro vybrané firmy** a povoluje ho správce serveru.
  Požádej ho o povolení — doplněk se pak na stránce objeví a zapneš ho
  jako každý jiný.

## Souvisí

- [Co Shipard umí](co-shipard-umi.md) — přehled agend včetně doplňků
- [Smlouvy](budovy/smlouvy.md) — doplněk Budovy
- [Evidence tržeb — registrace a certifikát](evidence-trzeb/registrace-a-certifikat.md)
- [Kasa — nastavení](pokladna/kasa-nastaveni.md) — doplněk Maloobchodní kasa
- [Co Shipard dnes neumí](co-dnes-nejde.md)
