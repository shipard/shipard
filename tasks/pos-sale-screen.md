# Maloobchodní kasa — prodejní obrazovka a rozpracovaný prodej (#222)

**Stav:** částečně — kód, testy a dokumentace hotové 2026-12-24 (6 commitů: prodej na serveru, logika obrazovky bez DOM, obrazovka `Pos.svelte` se sdílenou `NumberPad` a tokeny dlaždic, hledání a čtečka, kasa na zařízení, dokumentace); ověřeno integračními testy a v headless prohlížeči se simulací mostu nad `8yft` (obnovení stránky, výpadek spojení, dvě okna, čtečka, kasa zařízení, šířka telefonu a tabletu, tmavý vzhled); zbývá ruční proklik, zkouška se skutečnou čtečkou v režimu klávesnice a se zařízením v nativní aplikaci

> Task pro Claude Code (6 commitů). Design: issue #222 (D1–D14). Druhý ze
> čtyř tasků kasy, navazuje na `pos-registers.md` (hotový). Další task
> přidá úhradu, prodejku a účtenku.

## Proč

Kasu jde připravit, ale není na čem prodávat. Task přidá miniaplikaci na
`/app/pos/`: obsluha vybere kasu, tlačítky, hledáním nebo čtečkou skládá
prodej a ten je průběžně uložený na serveru. Zaplatit ještě nejde.

O rychlosti rozhoduje jeden prodej, ne dlouhý košík: 73 % prodejek má jediný
řádek a žádná víc než čtyři (#222, Jak se kasa používá).

## Před implementací přečti

- `docs/mini-apps.md` (celé), vzor `modules/dev/miniAppDemo` a
  `frontend/src/miniApps/clock/`
- `modules/economy/pos/README.md` — pojmy, `ButtonAvailability`
- `docs/frontend.md` → Odběr čteček, Miniaplikace; `docs/native-bridge.md`
  § 3.1 (`deviceId`), § 4 (`shipard:scan`)
- `docs/design-system.md` § 3, § 6, § 8 (Výška ovládacího prvku,
  Responzivita, Zavírání vrstev), § 10; `scripts/check-contrast.py`
- `docs/modules.md` kap. 5 → `formTabs`, `extensions`, `cronJobs`
- `docs/time-zone.md` — čas z `$ctx->now`

## Schválená rozhodnutí (#222)

- ✓ **D1** — Miniaplikace `pos` na `/app/pos/`.
- ✓ **D4** — Kasa podle záznamu zařízení, v prohlížeči si ji pamatuje
  prohlížeč, jediná se otevře rovnou. Pokladnu určuje vždy kasa.
- ✓ **D6** — Obrazovka reaguje hned a rozpracovaný prodej se průběžně ukládá
  na server; opakovaný stisk tlačítka zvýší množství.
- ✓ **D7** — Neúspěch prodej nikdy nezahodí, částky potvrzuje server.
- ✓ **D9** — Jedno hledání pro název, kód i EAN; čtečka v režimu klávesnice
  i `shipard:scan` vedou do téhož hledání.
- ✓ **U8, U9** (`pos-registers.md`) — Prodává i kasa V opravě; neprodejné
  tlačítko prodej nenabídne.

## Upřesnění (schválená 2026-12-24)

### Prodej na serveru

- **U13 — Jeden záznam na prodej.** Tabulka `economy_pos_sales`: UUID
  prodeje, kasa, uživatel, stav (rozpracovaný / dokončený), řádky jako JSON,
  číslo revize, časy. Řádky nemají vlastní tabulku: jsou pracovní a trvalou
  podobu dostanou až na prodejce. UUID vytváří prohlížeč a příští task ho
  použije jako `source.ref`. Záznam vznikne prvním uložením, ne otevřením
  kasy.
- **U14 — Ukládá se vždy celý prodej,** ne jednotlivé kroky. Běží nejvýš
  jedno uložení; co se mezitím změní, jde dalším. Výpadek spojení prodej
  nezastaví: obrazovka ukáže „Neuloženo“, zkouší to znovu a obsluha
  pokračuje.
- **U15 — Dvě okna nad jedním prodejem.** Uložení nese revizi, ze které
  vychází. Když je na serveru novější, nepřepíše ji: okno převezme stav ze
  serveru a řekne, že prodej byl změněn jinde.
- **U16 — Cenu určuje server** při přidání řádku a do konce prodeje se
  nemění, i když se mezitím změní na položce. Ceny s DPH u plátce, u neplátce
  jediná cena — stejně jako `ButtonAvailability`. Cenu od obsluhy server
  přijme jen u tlačítka s dotazem na cenu, u položky bez ceny a na kase, kde
  obsluha smí cenu měnit; jinak uložení odmítne.
- **U17 — Který prodej se otevře.** Rozpracovaný prodej patří prohlížeči,
  který ho založil: ten si pamatuje jeho UUID. Po obnovení stránky pokračuje,
  na jiném zařízení se nenabídne. Seznam odložených prodejů je fáze 2.
- **U18 — Úklid.** Rozpracované prodeje beze změny 7 dní smaže denní úloha
  doplňku. Na dokončené nesahá, o těch rozhodne task s úhradou.

### Řádky

- **U19 — Kdy se zvýší množství.** Stisk přidá k existujícímu řádku, když
  sedí položka, text i cena; jinak vznikne nový. Dotaz na množství přičte
  zadané množství.
- **U20 — Úprava řádku.** Na řádku jsou tlačítka − a +; − u množství 1
  řádek odebere. Klepnutí na řádek otevře úpravu: množství, cena (jen kdo
  ji smí měnit) a Odebrat. Množství je kladné, nejvýš 3 desetinná místa.
  Záporné množství ne — vratka je fáze 2.
- **U21 — Zrušit prodej** vyprázdní rozpracovaný prodej po potvrzení. Maže
  ho uživatel vědomě, takže D7 neporušuje.

### Výběr kasy a zařízení

- **U22 — Kasa na zařízení.** Záznam zařízení dostane pole **Kasa**
  (rozšíření a záložka z doplňku). Je-li vyplněné, otevře se tahle kasa
  a jinou vybrat nejde.
- **U23 — Pokladna na zařízení** (#177 U16) kasu nepřebíjí. Bez vyplněné
  Kasy jen zúží nabídku na kasy té pokladny. Když jsou vyplněné obě
  a pokladna kasy je jiná, uložení zařízení to odmítne.
- **U24 — Pořadí výběru:** zařízení → naposledy použitá v prohlížeči →
  jediná kasa → obrazovka s výběrem. Kasu jde přepnout jen s prázdným
  prodejem. Bez jediné použitelné kasy obrazovka řekne, kde ji založit.
  `deviceId` z mostu je nápověda, ne oprávnění: kasu smí otevřít každý
  přihlášený uživatel.

### Hledání a čtečka

- **U25 — Hledání** najde položky podle názvu, kódu, SKU a EAN bez účetních
  položek; neprodejné ukáže neaktivní s důvodem. Kasa s vypnutým hledáním ho
  nemá a **nereaguje ani na čtečku** — prodává jen z tlačítek.
- **U26 — Čtečka.** Přesná shoda EAN, kódu nebo SKU s jedinou prodejnou
  položkou ji rovnou přidá. Víc shod nebo žádná otevře hledání s načteným
  textem, neprodejná řekne důvod. Čtečku v režimu klávesnice pozná rychlý
  sled znaků zakončený Enterem mimo textové pole. V otevřeném dialogu množství
  nebo ceny čtečka nic nepřidává.

### Obrazovka

- **U27 — Rozložení.** Na šířku vlevo řádky a celkem, vpravo záložky skupin
  s mřížkou tlačítek. Na výšku a na telefonu řádky nahoře, tlačítka dole,
  celkem a hlavní akce stále vidět. Jediná skupina záložky nemá. Množství
  a cena se zadávají vlastní číselnou klávesnicí na obrazovce, funguje
  i hardwarová. Tlačítko ukazuje text a cenu a je dost velké na prst
  (aspoň 3,5 rem na výšku).
- **U28 — Místo úhrady** ukazuje celkovou částku s neaktivním tlačítkem
  Zaplatit. Zaokrouhlení hotovosti řeší až task s úhradou.

## Rozsah

**V rozsahu:** tabulka prodejů, operace miniaplikace, prodejní obrazovka,
hledání a čtečka, barvy tlačítek, kasa na zařízení, úklid, testy,
dokumentace.

**Mimo rozsah:** úhrada, prodejka, tisk, dnešní prodeje (třetí task);
odložené prodeje, QR platba, vratka, odběratel, kalkulačka „Ostatní prodej“
(fáze 2); zákaznický displej; PWA miniaplikace; zobrazení pod zámkem a PIN
(#177); datové sady; kapitola nápovědy; změna `offer`.

## Co je potřeba udělat

### Commit 1 — prodej na serveru

- Tabulka `economy_pos_sales` (`systemManaged`, `hideFromNavigation`,
  UUID unikátní, `tableId` přes `bin/shpd-server next-table-id`). Reset
  zdroje dat ji maže.
- `miniApps[]`: id `pos`, komponenta `pos`, sekce `sales` za prodejky.
- Třída `PosApi` jen rozděluje operace; logika je ve službách bez HTTP:

| Operace | Metoda | Co dělá |
|---------|--------|---------|
| `registers` | GET | kasy k výběru podle zařízení (`deviceId`), která je pevná |
| `open` | GET | kasa, skupiny a tlačítka s cenou a prodejností, nastavení, rozpracovaný prodej podle UUID |
| `save` | POST | celý prodej s revizí → potvrzený stav, nebo novější stav ze serveru |
| `cancel` | POST | zrušení rozpracovaného prodeje |
| `search` | GET | hledání, s parametrem pro přesnou shodu kódu |

- `SaleRows` (čistá třída): vstup klienta + uložené řádky + stav položek →
  potvrzené řádky s textem, jednotkou, cenou a částkou, celkem. Drží U16
  a U20. Částka řádku je `DocRowCalculator::computePrice()`, ne vlastní
  násobení.
- Zápis s revizí je jeden podmíněný `UPDATE`; souběžné první uložení řeší
  unikátní UUID. Dokončený prodej uložit ani zrušit nejde.
- Kasa mimo V pořádku a V opravě se neotevře. Prodej patří kase, kterou
  vznikl. Rozumné meze vstupu (počet řádků, délka textu, velikost těla).
- `pos-sales-prune` ve slotu `daily` (U18), jen v aktivním zdroji dat.

### Commit 2 — logika obrazovky bez DOM

- `frontend/src/miniApps/pos/`: čisté funkce pro řádky (U19, U20), celkem,
  rozpoznání čtečky v proudu kláves (U26), výběr kasy (U24) a fronta ukládání
  (U14, U15). Testy v `frontend/tests/Unit/`.
- Částky počítat v haléřích, ne ve floatech. Místní celek je jen
  předběžný, po uložení platí server.

### Commit 3 — obrazovka

- `Pos.svelte` a dílčí komponenty; `NumberPad` jako sdílená v
  `components/ui/` — příště ji použije úhrada.
- Barvy: tokeny `--shpd-color-tile-<klíč>-bg` a `-text` pro osm klíčů palety
  ve světlém i tmavém vzhledu, dvojice do `scripts/check-contrast.py`
  (4,5 : 1). Klíče hlídá test proti `buttonColors.jsonc`.
- Obnova tlačítek a prodeje při návratu do okna a jednou za 5 minut;
  rozepsaný dialog se tím nezavře.
- Paměť prohlížeče klíčovat zdrojem dat; její selhání nesmí kasu shodit.
- Zdroj dat jen pro čtení: obrazovka to řekne místo opakovaného ukládání.

### Commit 4 — hledání a čtečka

- `search` nad `SearchCondition` a hromadné `ButtonAvailability`; ne dotaz
  na položku. `onScan()` přihlásit jen při otevřené kase s hledáním.

### Commit 5 — kasa na zařízení

- Rozšíření `core_devices_devices` o `pos_register` z doplňku, `formTabs` se
  `select` a kontrola podle U23. Kasa v archivu nebo koši = jako
  nevyplněná a výběr to řekne. Tabulka zařízení přežívá reset, kasy ne.

### Commit 6 — dokumentace a stav

- `modules/economy/pos/README.md` (životní cyklus prodeje, operace, výběr
  kasy), `docs/mini-apps.md` (první skutečná miniaplikace),
  `docs/design-system.md` a `docs/frontend.md` (tokeny dlaždic, `NumberPad`,
  čtečka v režimu klávesnice), `CLAUDE.md`. **Stav** a
  `python3 scripts/tasks-index.py`.

## Testy

- `SaleRows`: cena ze serveru, cena obsluhy povolená a odmítnutá, cena
  zůstává po změně položky, neprodejná položka, množství mimo meze, neplátce.
- Uložení: první, další, stará revize, dvě souběžná první, opakované stejné,
  dokončený prodej, cizí kasa, neznámé UUID.
- Výběr kasy: každý krok U24, zařízení neznámé a zneplatněné, U23.
- Hledání: přesná shoda EAN, víc shod, neprodejná, účetní položka vynechaná,
  počet dotazů nezávisí na počtu výsledků.
- Úklid: maže jen staré rozpracované.
- Frontend: slučování řádků, fronta při výpadku a konfliktu, čtečka × psaní
  člověka, `miniAppImports`, `npm run check:i18n`, kontrola chunků.
- Integrační nad zdrojem dat třídy `free` se zapnutým doplňkem.

## Hotovo když

- [x] cílené PHPUnit, integrační testy, `npm test`, `npm run build`, celá sada
- [x] prodej přežije obnovení stránky i výpadek spojení uprostřed prodeje
      (headless prohlížeč nad `8yft`)
- [x] dvě okna nad jedním prodejem se nepřepíšou (headless prohlížeč)
- [x] simulace mostu: `shipard:scan` přidá položku, zařízení otevře svou kasu
- [ ] ruční proklik na počítači, na šířku tabletu a na telefonu, světlý
      i tmavý vzhled
- [ ] ruční zkouška čtečky v režimu klávesnice, je-li po ruce
- [x] dokumentace aktualizovaná, **Stav** a index tasků
