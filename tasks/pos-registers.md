# Maloobchodní kasa — doplněk, číselník kas, skupiny a tlačítka (#222)

**Stav:** hotovo — 2026-12-24: doplněk `economy.pos` s číselníkem kas, skupinami a tlačítky, obecná vrstva sub-tabulek (pořadí, zámek podle rodiče, vnořený dialog), převzetí tlačítek z jiné kasy a dokumentace; proklik v prohlížeči jen headless (počítač i šířka telefonu)

> Task pro Claude Code (4 commity). Design: issue #222 (D1–D14). První ze
> čtyř tasků kasy; další staví prodejní obrazovku, úhradu a účtenku 80 mm.
> Předpoklad: `items-vat-groups.md` (daňová skupina a cena s DPH na
> položce, hotové).

## Proč

Než vznikne prodejní obrazovka, musí mít odkud brát, co prodává a kam se
prodej účtuje. Task zakládá doplněk `economy.pos` a jeho nastavení: kasy,
skupiny a tlačítka. Kasa jde po něm celá připravit, prodávat na ní ještě ne.

## Před implementací přečti

- `docs/modules.md` kap. 9 → Doplňky (druh modulu, předpoklady, `offer`)
- `docs/edit-forms.md` kap. 15 (sub-tabulky, 15.5 pořadí), kap. 22 (lookup)
- `modules/economy/salesRegistration/` — vzor doplňku v `economy`: vlastní
  sekce Nastavení, sub-tabulka, akce záznamu, texty, README
- `modules/economy/items/src/VatGroupsForm.php`, `VatGroupRowDocument.php` —
  vzor číselníku s řádky v sub-tabulce
- `modules/docs/core/src/PartnerBalanceResolver.php` — výchozí terminál
- `docs/table-definitions.md` § 4 (`tableId`, `exchangeKey`)

## Schválená rozhodnutí (#222)

- ✓ **D1** — Doplněk `economy.pos`, `"kind": "addon"`.
- ✓ **D2** — Kasa: název, pokladna, povolené úhrady, zobrazení tlačítek
  úhrady, hledání položek, změna ceny, tisk účtenky Vždy / Na požádání
  (výchozí Na požádání).
- ✓ **D3** — Kasa → skupiny → tlačítka; tlačítko nese položku, vlastní text,
  pořadí, barvu a dotaz na množství nebo cenu.
- ✓ **D5** — Kasa může převzít tlačítka z jiné kasy; vazba M:N ne.
- ✓ **D13** — Cena je na položce. Položku bez daňové skupiny nejde u plátce
  dát na tlačítko, u neplátce se skupina neřeší.

## Upřesnění (schválená 2026-12-24)

- **U1 — Nabídka doplňku.** Do dokončení fáze 1 má doplněk
  `"offer": "none"` (jen konzole), aby si ho nikdo nezapnul bez prodejní
  obrazovky. Task s úhradou pole zruší. Deklarace `miniApps` přijde až
  s prodejní obrazovkou.
- **U2 — Umístění.** Vlastní sekce Nastavení **Maloobchodní kasa**
  s číselníkem **Kasy**. Skupiny a tlačítka samostatný seznam nemají,
  spravují se z formuláře kasy.
- **U3 — Kasa a pokladna.** Kasa má právě jednu pokladnu, jedna pokladna
  smí mít víc kas (dva tablety u jedné zásuvky). Pokladna musí být v domácí
  měně: ceny položek měnu nemají a berou se v domácí.
- **U4 — Úhrady fáze 1** jsou hotově a kartou, dvě zaškrtávátka, aspoň jedno
  zapnuté. Karta vyžaduje, aby pokladna měla výchozí terminál V pořádku
  s osobou pro saldokonto — jinak kasu nejde dát do V pořádku.
- **U5 — Dotaz tlačítka** je jedna volba: nic / množství / cena. Dotaz na
  cenu je nezávislý na oprávnění obsluhy cenu měnit (D2). Položka bez ceny
  jde na tlačítko jen s dotazem na cenu.
- **U6 — Text tlačítka** je nepovinný, prázdný = název položky (změna názvu
  se projeví sama). Délka nejvýš 40 znaků.
- **U7 — Barvy.** Osm klíčů palety: šedá (výchozí), modrá, tyrkysová, zelená,
  žlutá, oranžová, červená, fialová. Ukládá se klíč. Samotné odstíny pro
  světlý a tmavý vzhled přidá task prodejní obrazovky; tady je výběr podle
  názvu.
- **U8 — Stavy.** Kasa má stavy číselníku (`docStatesArchive`). Skupiny
  a tlačítka vlastní stavy nemají, řídí se kasou: změna jde jen v Konceptu
  a V opravě. V prodeji se bude nabízet kasa V pořádku i V opravě, takže
  úprava tlačítek provoz nezastaví.
- **U9 — Položka, která přestala být prodejná** (archiv, koš, prošlá
  platnost, odebraná daňová skupina nebo cena): kasa položce v ničem
  nebrání. Tlačítko zůstane, v seznamu tlačítek má štítek s důvodem
  a prodejní obrazovka ho nenabídne.
- **U10 — Převzetí tlačítek** je akce záznamu na kase v Konceptu a V opravě:
  dialog s výběrem zdrojové kasy. Skupiny s tlačítky **přidá za stávající**,
  nic nepřepisuje ani nemaže. Opakované převzetí tedy skupiny zdvojí —
  dialog to řekne, když kasa už skupiny má.
- **U11 — Stejná položka** smí být na víc tlačítkách téže kasy (kusy,
  balení s dotazem na množství).
- **U12 — Kód kasy** se nezavádí. Kasa se jinde neodkazuje, rozlišuje ji
  název, jedinečný mezi nesmazanými.

## Rozsah

**V rozsahu:** modul, tři tabulky, viewer, formuláře, Document třídy, akce
převzetí, texty, testy, dokumentace.

**Mimo rozsah:** miniaplikace a její endpointy; výběr kasy podle zařízení
(sloupec na záznamu zařízení, vztah k pokladně zařízení, #177 U16) — task
prodejní obrazovky; barevné tokeny; ESC/POS a tisk; datové sady (sekce
`setup/` je v jádru a doplněk neuvádí); převod nastavení kasy ze starého
Shipardu; kapitola nápovědy (vznikne, až půjde prodávat).

## Co je potřeba udělat

### Commit 1 — modul a tabulky

- `modules/economy/pos/`: závislosti `core.system`, `economy.codebooks`,
  `economy.items`, `docs.cashRegister`. `php scripts/modules-index.php`.
- `tableId` přes `bin/shpd-server next-table-id`.

| Tabulka | Sloupce (mimo `id`) |
|---------|---------------------|
| `economy_pos_registers` | `name`, `notice`, `cash_desk`, `pay_cash` (1), `pay_card` (0), `show_payment_buttons` (1), `allow_item_search` (1), `allow_price_change` (0), `receipt_print` (cfgItem: `always` / `onRequest`, výchozí `onRequest`), `sort_order`, `docState`, `docStateMain` |
| `economy_pos_groups` | `register`, `name`, `order_pos` |
| `economy_pos_buttons` | `button_group`, `item`, `label`, `color` (cfgItem, výchozí šedá), `ask` (cfgItem: `none` / `quantity` / `price`), `order_pos` |

- Skupiny a tlačítka `hideFromNavigation`. Smazání skupiny smaže její
  tlačítka v téže transakci.

### Commit 2 — formuláře a pravidla

- `RegistersViewer`: název, pokladna, úhrady, počet tlačítek.
- `RegistersForm`: záložka Základní údaje a záložka **Tlačítka** —
  sub-tabulka skupin s pořadím; formulář skupiny má sub-tabulku tlačítek
  s pořadím. Ověřit, že sub-tabulka v dialogu sub-tabulky funguje včetně
  přesunu, mazání a kontroly neuložených změn; dnes takové zanoření nikde
  není. Nová skupina musí po přidání nabídnout rovnou založení tlačítek, ne
  se zavřít — když to stávající dialog neumí, rozšířit ho obecně.
- Řádek tlačítka: text, položka, cena s DPH, dotaz, barva, štítek podle U9.
- `RegisterDocument`: U3, U4, U12. Kontrola terminálu nesmí opisovat dotaz —
  `PartnerBalanceResolver` dostane veřejnou metodu pro výchozí terminál
  pokladny.
- `ButtonDocument`: U5, D13 (plátce = `economy.vatAgenda` není výslovně
  vypnutá), nová položka jen prodejná; `GroupDocument` a `ButtonDocument`
  odmítnou zápis i smazání, když kasa není v Konceptu ani V opravě (dialog
  skupiny stav kasy sám nezná). Totéž musí platit pro přesun tlačítek, který
  jde mimo Document.
- `order_pos` nového řádku = konec. Je to druhá tabulka s pořadím, takže
  podle `docs/edit-forms.md` 15.5 patří mechanismus z `DocRowsDocument` do
  obecné vrstvy.
- Prodejnost položky (U9) je **jedna třída** `ButtonAvailability` vracející
  důvod — použije ji seznam tlačítek teď a prodejní obrazovka příště. Cena
  a daňová skupina se čtou hromadně, ne dotazem na tlačítko.

### Commit 3 — převzetí tlačítek (U10)

- Akce záznamu `copyButtons` nad `economy_pos_registers`; výběr nabízí
  ostatní kasy mimo koš, které mají aspoň jednu skupinu. Zápis v jedné
  transakci přes Document třídy. Tlačítko, které by dnes založit nešlo
  (U9), se nepřevezme a výsledek řekne kolik a proč.

### Commit 4 — dokumentace a stav

- `modules/economy/pos/README.md` (pojmy kasa × pokladna × prodejka,
  tabulky, pravidla), `README` tabulek podle zvyklosti, zmínka
  v `CLAUDE.md` u doplňků a v `docs/edit-forms.md` (zanoření, pořadí).
- `help/co-dnes-nejde.md` se nemění — doplněk se zatím nenabízí.
- **Stav** a `python3 scripts/tasks-index.py`.

## Testy

- `ModuleKindRules`, `ModulesIndexTest`, pravidla tabulek nad novým modulem.
- `RegisterDocument`: pokladna v cizí měně, archivovaná; karta bez výchozího
  terminálu, s terminálem bez osoby a v konceptu; žádná úhrada; shodný název.
- `ButtonDocument`: plátce a položka bez skupiny, neplátce; položka bez ceny
  s dotazem a bez; kasa V pořádku odmítne zápis, smazání i přesun.
- `ButtonAvailability`: každý důvod zvlášť, hromadné načtení.
- Převzetí: pořadí za stávajícími, neprodejné tlačítko, zdroj bez skupin,
  chyba uprostřed nic nezapíše.
- Integrační: smazání skupiny s tlačítky; zapnutí a vypnutí doplňku na
  zdroji dat třídy `free`.

## Hotovo když

- [x] cílené PHPUnit, integrační testy, `npm test`, `npm run build`, celá sada
- [x] `ds-module enable economy.pos` z konzole projde, stránka Doplňky ho
      nenabízí
- [x] proklik: kasa, skupiny, tlačítka, přesun, převzetí do druhé kasy, na
      počítači i v šířce telefonu — 2026-12-24 headless prohlížečem nad
      skutečným serverem; rukou zatím ne, mazání řádku z UI kryje jen
      integrační test
- [x] dokumentace aktualizovaná, **Stav** a index tasků
