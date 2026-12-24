# Přehled funkcí

Mapa rozsahu Nového Shipardu: co aplikace umí, co umí částečně a kam směřuje.
Odpovídá na otázku **„co všechno"** — pořadí určuje [roadmap.md](roadmap.md),
uživatelský popis existujícího drží [help/co-shipard-umi.md](../help/co-shipard-umi.md).

Legenda: `[x]` hotovo · `[ ] 🟠` částečně · `[ ]` plánováno

---

## Prostředí

- [x] Dashboard — feed práce k vyřízení (nová pošta, upozornění, rozdělané doklady)
- [x] Chat — AI asistent nad daty a nápovědou (jen čtení)
- [x] Upozornění — automatické kontroly jako karty na Dashboardu
- [x] Úkoly — s řešitelem, termínem, komentáři a časovou osou; samostatná evidence
- [ ] 🟠 Anglické rozhraní — existuje, nepřeložené popisky
- [ ] Nativní aplikace pro macOS, iPadOS a iOS — Shipard v okně aplikace, tisk na POS tiskárny, čtečky, sdílená pracoviště s PINem (#177)

## Pošta a AI vytěžení

- [x] Příjem dokumentů e-mailem na adresu datového zdroje
- [x] AI vytěžení faktury a účtenky → návrh dokladu ke kontrole
- [x] Rozpoznání dokumentu pro Spisovnu z došlé pošty
- [x] Přímý import ISDOC bez AI
- [x] Zohlednění historie partnera při vytěžení
- [ ] 🟠 Opakovaná analýza — jen u zprávy analyzované nebo selhané
- [x] Ruční nahrání dokumentu do pošty — tlačítko Nahrát a drag-n-drop na Dashboardu
- [ ] Zobrazení adresy pro příjem pošty v aplikaci

## Spisovna

- [x] Evidence dokumentů v šanonech
- [x] Zařazení z došlé pošty — AI návrh i ručně
- [x] Hlídání platnosti (Platí do + upozornění)
- [x] Ruční založení dokumentu s přílohou mimo poštu

## Osoby a položky

- [x] Osoby — dodavatelé, odběratelé i fyzické osoby v jedné evidenci
- [x] Doplnění firmy z veřejného registru podle IČO
- [x] Kontakty, adresy, bankovní spojení
- [x] Položky — evidence s druhy a měrnými jednotkami

## Nákup a prodej

### Faktury přijaté

- [x] Vznik z došlé pošty i ručně, stavy Koncept → V pořádku
- [x] Zaúčtování a promítnutí do saldokonta

### Faktury vydané

- [x] Ruční vystavení, číselné řady, rekapitulace DPH, zaúčtování
- [ ] 🟠 Odeslání odběrateli e-mailem — odchozí pošta existuje, chybí napojení z dokladu s PDF
- [ ] Zálohové faktury a zúčtování záloh

### Prodej

- [x] Prodejky

## Zásoby

- [ ] Příjemky a výdejky
- [ ] Počáteční stavy zásob
- [ ] Skladové přehledy — stavy a pohyby po položkách
- [ ] Účtování zásob metodou A i B

## Zakázky

- [ ] Evidence zakázek — periodické, externí jednorázové, interní (režie i výrobní příkazy), číselné řady, nadřazená zakázka
- [ ] Periodická fakturace — nájemné a služby od konceptu ke kontrole po automatické odeslání (nahrazuje prodejní smlouvy)
- [ ] Přiřazení dokladů a pohybů k zakázce
- [ ] Účetní vyhodnocení zakázky — náklady a výnosy po zakázkách, se sčítáním podzakázek
- [ ] Faktura ze zakázky — dílčí a konečná fakturace

## Pokladna

- [x] Pokladní doklady — příjmové a výdajové
- [ ] Pokladní kniha
- [x] Maloobchodní kasa — doplněk s nastavením kas, skupin a tlačítek položek a s prodejní obrazovkou `/app/pos/` (tlačítka, hledání, čtečka, rozpracovaný prodej na serveru, kasa na zařízení), úhradou hotově a kartou, prodejkou V pořádku za každý prodej (právě jednou i při výpadku spojení), tiskem účtenky a zásuvkou přes nativní aplikaci a přehledem dnešních prodejů (#222)
- [ ] Kasa — účtenka z prohlížeče a na displeji, vratka a storno z kasy, uzávěrka dne, rozdělená úhrada

## Účtárna

- [x] Účetní doklady — ruční zápis MD/DAL s kontrolou vyrovnanosti
- [x] Účetní deník — účty se skládají automaticky z dokladů a transakcí
- [x] Účtový rozvrh ze šablon (podnikatel / nezisková organizace) s úpravami
- [ ] 🟠 Dimenze dokladů a deníku — majetek existuje; středisko a zakázka plánované
- [ ] Účetní závěrka — uzávěrka roku, rozvaha, výsledovka

## Banka a saldokonto

- [x] Import bankovních výpisů — CAMT, GPC, FIO
- [x] Párování plateb s fakturami, clearing účet
- [x] Saldokonto — pohyby po partnerech
- [ ] Platební příkazy
- [ ] Přímé API napojení na banky

## DPH

- [x] Evidence — období DPH, analytiky per kód DPH, sazby
- [ ] 🟠 Přiznání k DPH — živý výpočet z dokladů existuje; chybí podání a XML pro daňový portál
- [ ] 🟠 Kontrolní hlášení — sekce A/B, limity spočítané; chybí podání a XML
- [ ] 🟠 Souhrnné hlášení — živý výpočet; chybí podání a XML
- [x] Instance daňových tvrzení — období per typ výstupu s denní přesností
- [ ] Uzamčení období DPH po podání

## Majetek

- [ ] Evidence majetku
- [ ] Odpisy

## Tisk a výstupy

- [ ] Tisk / PDF dokladu
- [ ] Šablony dokladů
- [ ] Logo a podpis na dokladech

## Nastavení a přístupy

- [x] Číselné řady, druhy položek, měrné jednotky
- [ ] Samoobslužná správa uživatelů a přístupových práv

## Provoz a data

- [ ] 🟠 Import ze starého Shipardu — existuje, spouští vývojář; ověření beze ztráty na ostrých datech
- [ ] Záloha a obnova datového zdroje uživatelem
- [ ] Smazání datového zdroje z rozhraní
- [ ] Rate limiting a evidence neúspěšných přihlášení

## Doplňky

Agendy, které většina firem nepoužije — nejsou součástí základní instalace
a zapínají se ve zdroji dat, kde je chtějí (`docs/modules.md` §9, #170).

- [x] Budovy — smlouvy s místy (fáze 1): doplněk `facility.buildings`, druhy smluv s typem a číslováním, smlouva s nájemcem, platností a místy z číselníku míst, varování o překryvu míst (#174, `modules/facility/buildings/README.md`)
- [x] Budovy — fakturace smluv (fáze 2): smlouvy jako druhý zdroj periodické fakturace — výchozí hodnoty fakturace a šablona řádků na druhu, periodicita, „fakturovat od“, text dokladu, měna, pevný VS, středisko a řádky předpisu na smlouvě, záložka Fakturace s akcemi; společný základ řádku předpisu v enginu (#174 D29–D38, `tasks/buildings-phase2.md`)
- [x] Budovy — napojení na Místa (fáze 3): typ smlouvy s vlastností „obsazuje místo“ (virtuální kancelář místo neobsazuje a překryv nehlásí), štítek obsazenosti u místa ve stromu, seznamu i v hlavičce detailu („Pronajato“, „Pronajato od …“, „Pronajato 2×“), záložka Smlouvy v detailu místa se smlouvami podstromu, Místa i v sekci Budovy; v jádru štítky řádků z modulů ve stromovém layoutu (#187) (#174 D39–D46, `tasks/buildings-phase3.md`)
- [ ] Budovy — časová osa rezervací, filtr volných míst, měřiče, jistota, zálohy na služby a vyúčtování, indexace nájmu, import smluv
- [x] Evidence tržeb (EET 2.0) — odeslání tržeb z dokladů s kontaktní platbou správci daně; ne pokladní systém (#171): registrace a certifikát, tržby z prodejek, pokladních dokladů a faktur placených hotově nebo kartou, Kontaktní platba na faktuře placené na místě (QR, karta), opakování a upozornění, tržba a její stav na dokladu. Ověřeno proti playgroundu, v produkci zatím ne
- [ ] Správa počítačové sítě

---

## Vědomě mimo rozsah

Rozhodnuto, že se **nedělá** — ať se k tomu nevracíme.

| Co | Proč |
|---|---|
| Jídelna, rezervace | mimo záběr účetní aplikace |
| Štítky | rozhodnuto nezavádět |
| Hromadné e-maily | mimo záběr |

---

## Jak se přehled udržuje

- Revize **po dokončení každého milníku**, společně s roadmapou; průběžné
  změny patří do tasků.
- Položka je `[x]` až když funguje celá; rozpracované a omezené věci jsou `[ ] 🟠`.
- Žádné citlivé údaje z reálných dat — dokument je ve veřejném repozitáři.

---

[← docs/README.md](README.md) · [roadmap.md](roadmap.md) · [help/co-shipard-umi.md](../help/co-shipard-umi.md)
