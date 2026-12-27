---
title: Zkušební režim a ostrý provoz
summary: Co znamená štítek Zkušební režim ve stavovém řádku, co v něm funguje stejně jako naostro a jak zdroj dat přejde do ostrého provozu.
keywords: [zkušební režim, zkušebním režimu, zkušební zdroj dat, zkušební provoz, štítek zkušební režim, ostrý provoz, ostrého provozu, spustit ostrý provoz, začít naostro, jít naostro, přejít do ostrého provozu, konec zkoušení, data na zkoušku, smazat zkušební data, začít s čistými daty, prázdný zdroj dat, ukázková data, ukázkovou sadu, demo data, dokončit převod, ukončit převod, konec převodu, skončení převodu]
related: [o-zdroji-dat.md, prvni-nastaveni.md, posta/odeslana-posta.md, import-dat/kroky-a-oblasti.md, co-dnes-nejde.md]
---

# Zkušební režim a ostrý provoz

Zdroj dat je buď **zkušební**, nebo **ostrý**; třetí možnost je zdroj dat,
do kterého se právě převádějí data z jiného systému. Tahle stránka říká,
co štítek **Zkušební režim** znamená a co se stane, až zkoušení skončí.

## Kdy to potřebuješ

- Ve stavovém řádku u spodního okraje okna vidíš štítek **Zkušební režim**
  a chceš vědět, jestli na to máš brát ohled.
- Shipard sis vyzkoušel a chceš v něm začít pracovat doopravdy.
- Dokončil jsi převod dat z jiného systému a chceš vědět, co se stane, až
  převod skončí.

## Co štítek Zkušební režim znamená

Po kliknutí štítek řekne: „Zdroj dat je ve zkušebním režimu — data jsou na
zkoušku a správce je může smazat.“ Vidí ho každý přihlášený uživatel.

- **Všechno funguje jako naostro.** Doklady se účtují, upozornění chodí,
  periodické úlohy běží.
- **Pošta i tržby odcházejí doopravdy.** Zkušební režim je nezadržuje:
  fakturu odeslanou e-mailem dostane skutečný příjemce a tržba jde do
  evidence. Zkoušej s vlastními adresami. Výjimkou je zdroj dat se
  štítkem **Pojistka pošty** — tam pošta skutečným příjemcům nejde
  a štítek po kliknutí řekne proč.
- **Data nejsou trvalá.** Správce serveru může zkušební zdroj dat smazat
  a naplnit znovu — třeba ukázkovými daty. Na to, co si v něm vyzkoušíš,
  se nespoléhej jako na účetnictví.

Ostrý zdroj dat štítek nemá. Jeho data správce smazat nemůže.

## Postup — jak začít pracovat naostro

Přechod do ostrého provozu dělá **správce serveru**; z aplikace to zatím
nejde.

1. Rozhodni, co má být s daty ze zkoušení:
   - **nechat je** — pokračuješ tam, kde jsi skončil,
   - **začít s prázdným zdrojem dat** — zmizí všechny záznamy (doklady,
     osoby, položky, pošta, přílohy) i nastavení firmy.

   Je-li ve zdroji dat **ukázková sada** (firma na zkoušku s vymyšlenými
   doklady), jde jen druhá možnost — vymyšlené doklady do ostrého
   účetnictví nepatří.
2. Řekni to správci serveru. Ten ti předem ukáže, co se stane — hlavně
   jestli ve frontě nečeká pošta nebo tržby, které po přechodu odejdou.
3. Během přechodu je zdroj dat chvíli zavřený; aplikace hlásí, že je
   nedostupný. Přechod trvá obvykle desítky sekund.
4. Po přechodu štítek **Zkušební režim** zmizí.
5. Začínal-li jsi s prázdným zdrojem dat, objeví se na Dashboardu znovu
   karta **Dokončit nastavení** — vyplň vlastní firmu, DPH, účtovou osnovu
   a měnu jako poprvé (viz
   [První nastavení zdroje dat](prvni-nastaveni.md)).

## Co při prázdném začátku zůstane

Zmizí záznamy a nastavení firmy: název, účtová osnova, začátek fiskálního
roku, domácí měna a rozhodnutí o DPH. **Zůstane** všechno, co sis nastavil
pro provoz:

- uživatelé a způsob jejich přihlášení,
- připojení k AI,
- odesílatelé a pravidla pošty,
- texty na tiscích, vzhled a logo,
- zapnuté doplňky.

## Po převodu dat z jiného systému

Zdroj dat, do kterého se převádějí data, štítek **Zkušební režim** nemá —
má štítek **Převod dat** a nic z něj neodchází ven (viz
[Kroky a oblasti převodu](import-dat/kroky-a-oblasti.md)). I ten převede
do ostrého provozu správce serveru, a to vždy **s daty** — převedené
záznamy zůstávají.

- **Co čekalo na odeslání během převodu, neodejde ani potom.** Zprávy
  zůstanou v **Odeslané poště** se štítkem **Zachyceno — neodesláno**,
  tržby ve stavu **Zahozeno**. Co má příjemce opravdu dostat, pošli po
  přechodu znovu akcí **Odeslat znovu**.
- **Doplní se výchozí data Shipardu**, která převod nezaložil.
- **Začnou běžet periodické úlohy** — pošta odchází, stahují se kurzy
  a periodická fakturace vystaví koncepty za období, která jsou už
  splatná. Kolik jich bude, řekne správce předem.
- Akce **Přestavět z rozhodnutí** a **Začít od začátku** po přechodu
  zmizí; **Převést** funguje dál.

## Na co narazíš

**Štítek Zkušební režim nezmizel, i když už pracuješ naostro.** Zdroj dat
je pořád zkušební a jeho data jdou smazat. Napiš správci serveru, ať ho
převede do ostrého provozu.

**Po přechodu pošta pořád neodchází a svítí štítek Pojistka pošty.**
Zdroj dat měl vlastní pojistku pošty (typicky kvůli pozvánkám během
převodu) a ta přechodem nezaniká. Odebrat ji musí správce serveru.

**Zpátky do zkušebního režimu to z aplikace nejde.** Ostrý zdroj dat může
do zkušebního režimu vrátit jen správce serveru — a od té chvíle jdou
jeho data zase smazat.

**Po přechodu nejdou doklady potvrdit.** Začínal-li jsi s prázdným
zdrojem dat, chybí nastavení firmy — dokonči kartu **Dokončit nastavení**.

## Souvisí

- [První nastavení zdroje dat](prvni-nastaveni.md) — co vyplnit v prázdném
  zdroji dat
- [Informace o zdroji dat](o-zdroji-dat.md) — název firmy, ID zdroje dat
  a velikost dat
- [Odeslaná pošta](posta/odeslana-posta.md) — štítky **Zachyceno —
  neodesláno** a **Přesměrováno na …**
- [Kroky a oblasti převodu](import-dat/kroky-a-oblasti.md) — převod dat
  z jiného systému
- [Co Shipard dnes neumí](co-dnes-nejde.md) — přechod do ostrého provozu
  z aplikace zatím nejde
