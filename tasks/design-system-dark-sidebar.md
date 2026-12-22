# Tmavý vzhled — sidebar odlišený od obsahu

**Stav:** hotovo — 2026-12-22 (3 commity, #221 D224–D229, U1–U9; ručně ověřeno v prohlížeči včetně opravy z ověření; odchylky v „Poznámky k implementaci“)

## Kontext / Cíl

V tmavém vzhledu má pozadí sidebaru `#2a2e38` vůči pozadí obsahu `#232730`
kontrast jen 1,10 : 1 (ve světlém vzhledu 12,8 : 1) a mezi sidebarem
a obsahem není žádná čára. Sidebar proto splývá se seznamem i detailem,
připnutý i vysunutý přes obsah.

**Cíl:** světlejší sidebar, tenká světlá hrana mezi sidebarem a obsahem
a viditelný stín vysunutého sidebaru.

**Mimo rozsah:** světlý vzhled Shipard, barvy vlastního vzhledu, pozadí
obsahu a ostatní plochy tmavého vzhledu, stíny jiných vrstev (modaly,
nabídky, bubliny, boční chat), barva aktivní položky.

## Návaznost

- **#221** — D224–D227
- **#218** — sidebar: skrytí, vysunutí, šířka (D216–D223)
- **#153** — kontrast tokenů, `scripts/check-contrast.py` (D88–D95)

## Před implementací přečti

- `frontend/src/styles/variables.css` — `:root` (Sidebar, Shadows) a blok
  `[data-theme="dark"]`
- `frontend/src/utils/themeColor.js` — `SIDEBAR_TOKEN_NAMES`,
  `deriveSidebarTokens()`; `frontend/tests/Unit/themeColor.test.mjs`
- `frontend/src/components/layout/Sidebar.svelte`,
  `components/chrome/SidebarStrip.svelte`,
  `components/shells/SidebarShell.svelte` (`.shpd-shell__sidebar--overlay`)
- `frontend/src/components/shells/ClassicShell.svelte`,
  `components/shells/wild/SectionRail.svelte`
- `scripts/check-contrast.py` — `PAIRS`
- `docs/design-system.md` §3 (*Plochy*, *Sidebar*, *Stavové*), §8 *Sidebar*,
  §9 (*Odvozované tokeny custom tématu*, *Designové principy dark módu*)

## Rozhodnutí (potvrzená v #221)

- ✓ **D224** Pozadí sidebaru v tmavém vzhledu je světlejší šedá `#363c4a`
  (dnes `#2a2e38`): 1,35 : 1 na `bg`, 1,53 na `bg-secondary`.
- ✓ **D225** Mezi sidebarem a obsahem je v tmavém vzhledu světlá hrana
  `1px` v barvě `--shpd-color-border-strong` (`#4a4f5c`, 1,83 : 1 na `bg`).
  Světlý vzhled a **vlastní vzhled hranu nemají** — sidebar tam odliší
  barva.
- ✓ **D226** Výraznější stín v tmavém vzhledu má **jen vysunutý sidebar**;
  `--shpd-shadow-md` a `-lg` se nemění.
- ✓ **D227** Tlumený text a plocha nabídky nad sidebarem se posunou
  s pozadím a tlumený text sidebaru hlídá `check-contrast.py` (dnes má
  v tmavém vzhledu 4,33 : 1, pod prahem 4,5, a kontrola ho nezná).

## Upřesnění v tasku (schválená 2026-12-22, komentář v #221)

- **U1 Hodnoty tmavého vzhledu** (blok `[data-theme="dark"]`):

  | Token | Dnes | Nově | Kontrast |
  |---|---|---|---|
  | `--shpd-color-bg-sidebar` | `#2a2e38` | `#363c4a` | 1,35 na `bg` |
  | `--shpd-color-bg-sidebar-elevated` | `#353a47` | `#424959` | 1,22 na `bg-sidebar` (dnes 1,19) |
  | `--shpd-color-text-sidebar-muted` | `#8a92a0` | `#a3abb8` | 4,77 na `bg-sidebar`, 3,90 na `-elevated` |

  `--shpd-color-text-sidebar` (8,99 : 1), `-hover` a `-border` zůstávají.
- **U2 Hrana je vlastní token** `--shpd-color-sidebar-edge`: `:root`
  `transparent`, tmavý blok `var(--shpd-color-border-strong)`.
  `deriveSidebarTokens()` vrací pro **každý** vlastní vzhled `transparent`
  (tmavá báze jinak zdědí hodnotu tmavého bloku) a token je
  v `SIDEBAR_TOKEN_NAMES`, aby ho přepnutí na vestavěný vzhled vyčistilo.
- **U3 Kde se hrana kreslí:** `border-right: 1px solid
  var(--shpd-color-sidebar-edge)` na `.shpd-sidebar` (připnutý, vysunutý
  i drawer na telefonu) a na proužku `.shpd-sidebar-strip`; stejně na
  svislém pásu classic shellu (`.shpd-classic__strip`) a railu wild shellu
  (`.shpd-rail`). **Vodorovné lišty se nemění** — horní menu, záložky wild
  shellu, lišta na telefonu a hlavička miniaplikace už mají `border-bottom`
  v `--shpd-color-bg-sidebar-border`, který na novém pozadí vyjde na
  `#464c58`, tedy skoro stejně jako hrana.
- **U4 Stín** — vysunutý sidebar má stín ve všech vzhledech, výraznější jen
  na tmavé bázi. Token `--shpd-shadow-sidebar`: `:root`
  `var(--shpd-shadow-lg)` (světlý vzhled — dnešní jemný stín), tmavý blok
  `0 0 24px rgb(0 0 0 / 0.5)`. Bere ho jen
  `.shpd-shell__sidebar--overlay`. Řídí se bází, takže platí i pro vlastní
  vzhled s tmavou bází — 10% černý stín na ní není vidět stejně.
- **U5 Kontrola kontrastu** — nové dvojice v `PAIRS`, oba vzhledy, bez
  výjimek: `text-sidebar-muted` × `bg-sidebar` práh 4,5 (světlý 5,95,
  tmavý 4,77); `text-sidebar` × `bg-sidebar-elevated` práh 4,5 (7,72 /
  7,35); `text-sidebar-muted` × `bg-sidebar-elevated` práh 3 — je tam jen
  šipka podnabídky, ne text (4,22 / 3,90).
- **U6 Dokumentace** — `docs/design-system.md`: tokeny v §3 *Sidebar*
  (hrana) a u stínů, poměry sidebaru v §3 *Stavové* (D88, D89 —
  přepočítat), hrana a stín v §8 *Sidebar*, tabulka odvozovaných tokenů
  a princip „Sidebar je SVĚTLEJŠÍ než obsah“ v §9. Komentáře v kódu
  s poměry vůči sidebaru (`NavTree.svelte`, `variables.css`) srovnat.
  Nápověda (`help/`) se nemění.

## Co je potřeba udělat

1. `variables.css`: hodnoty U1, tokeny `--shpd-color-sidebar-edge` (U2)
   a `--shpd-shadow-sidebar` (U4) v obou blocích.
2. `themeColor.js`: `--shpd-color-sidebar-edge` v `SIDEBAR_TOKEN_NAMES`
   a v mapě (U2). `themeColor.test.mjs`: počty tokenů 9 → 10 a 8 → 9,
   nový test — hrana je `transparent` pro světlou i tmavou bázi, solid
   i gradient.
3. Hrana v `Sidebar.svelte`, `SidebarStrip.svelte` (nahrazuje část
   `border: none`), `ClassicShell.svelte`, `SectionRail.svelte` (U3).
4. Stín v `SidebarShell.svelte` (U4).
5. `check-contrast.py`: dvojice (U5), hlavička skriptu.
6. Dokumentace (U6); `npm test`, `npm run build`,
   `python3 scripts/check-contrast.py`, `check-css-tokens.py`,
   `check-css-units.py`, `tasks-index.py`.

## Commity

1. `feat(frontend): tmavý vzhled — světlejší sidebar s hranou a stínem (#221, D224–D227)`
2. `docs: sidebar v tmavém vzhledu (#221)` + `**Stav:**`

## Ověření

Ručně (Firefox, Chrome), zdroj dat `free`, tmavý vzhled:

1. Připnutý sidebar vedle seznamu, detailu, dashboardu a stránky
   Nastavení — jasně odlišený, hrana po celé výšce.
2. Skrytý sidebar: proužek je vidět a má hranu; vysunutý přes obsah má
   hranu a znatelný stín.
3. Aktivní položka, položka pod kurzorem, nadpisy skupin, odznak sekce
   a chyba načtení navigace jsou čitelné.
4. Uživatelské menu i podnabídka se od sidebaru odliší.
5. Tažení hrany: zvýraznění leží přes hranu, šířka sedí na ukazatel.
6. Vlastní vzhled se světlou i tmavou bází, plná barva i přechod: bez
   hrany; přepnutí Vlastní → Tmavý → Vlastní hranu zobrazí a zase skryje.
7. Classic shell, wild shell, telefon (lišta i drawer) a miniaplikace.
8. Světlý vzhled Shipard beze změny.

## Hotovo když

- [x] Hodnoty tmavého vzhledu (D224, D227, U1)
- [x] Hrana jen v tmavém vzhledu, vlastní vzhled bez ní (D225, U2, U3)
- [x] Stín vysunutého sidebaru, ostatní stíny beze změny (D226, U4)
- [x] `check-contrast.py` s novými dvojicemi, bez nových výjimek (U5)
- [x] `npm test`, `build` a kontroly CSS zelené
- [x] Dokumentace (U6)
- [x] Ruční ověření 1–8 (výsledek v „Ověřeno ručně“; z bodu 4 vznikla oprava)
- [x] Oprava po ověření: D228, D229, U7–U9 a její ruční ověření

## Poznámky k implementaci

- **Stín v dokumentaci:** `docs/design-system.md` nemá tabulku stínů
  (U6 „u stínů“) — token `--shpd-shadow-sidebar` je popsaný v §8 *Sidebar*
  u vysunutého stavu.
- **Přepočítané poměry v §3 *Stavové*:** tečka tónu bez obrysu má vůči
  sidebaru 2,2–2,6 : 1 (dřív 2,5–2,8), text sidebaru v tmavém vzhledu
  8,99 (dřív 11,06). Pravidla D88 a D89 se nemění.
- **Aktivní položka** (mimo rozsah): plocha `primary` má vůči novému
  sidebaru 1,84 : 1 místo 2,26; světlý vzhled má 1,52.

## Ověřeno ručně (2026-12-22)

Firefox na jednom notebooku, Edge na druhém a telefon:

- body 1–3 a 5–8 v pořádku — šedá i hrana sedí na všech zařízeních, aktivní
  položka je dost odlišená, vlastní vzhled bez hrany (i Grafit na tmavé
  bázi), hrana v classic a wild shellu a v draweru na telefonu, světlý
  vzhled beze změny;
- bod 4: zvýraznění vybrané volby a položky pod kurzorem v uživatelském
  menu i hover v celém sidebaru skoro splývá s podkladem (1,19–1,20 : 1);
  menu snese o stupeň světlejší plochu → **Oprava po ověření**.

Neověřovalo se: chyba načtení navigace a hlavička miniaplikace.

## Oprava po ověření (D228, D229)

Jen tmavý vzhled. **Světlý a vlastní vzhled (i s tmavou bází) se nemění.**

- ✓ **D228** Zvýraznění v sidebaru je v tmavém vzhledu 12% bílá (dnes 6 %)
  — hover v celém sidebaru i hover a vybraná volba v uživatelském menu,
  sdílejí jeden token.
- ✓ **D229** Plocha uživatelského menu a podnabídek je `#474e5f` (dnes
  `#424959`, mění U1).

Upřesnění:

- **U7 Hodnoty** (blok `[data-theme="dark"]`):

  | Token | Dnes | Nově | Kontrast |
  |---|---|---|---|
  | `--shpd-color-bg-sidebar-hover` | `rgb(255 255 255 / 0.06)` | `rgb(255 255 255 / 0.12)` | 1,44 : 1 na sidebaru, 1,39 na ploše menu |
  | `--shpd-color-bg-sidebar-elevated` | `#424959` | `#474e5f` | 1,33 na sidebaru (dnes 1,22) |

  Text na zvýrazněném řádku má 6,24 : 1 v sidebaru a 4,88 v menu.
- **U8 Šipka podnabídky na zvýrazněném řádku** má v tmavém vzhledu barvu
  běžného textu sidebaru — tlumená by měla 2,59 : 1, pod prahem značky 3.
  Token `--shpd-color-sidebar-arrow-hover`: `:root`
  `var(--shpd-color-text-sidebar-muted)` (beze změny, 3,45), tmavý blok
  `var(--shpd-color-text-sidebar)`; `deriveSidebarTokens()` vrací vždy
  `var(--shpd-color-text-sidebar-muted)` a token je
  v `SIDEBAR_TOKEN_NAMES` — stejný vzor jako hrana (U2). Bere ho
  `.shpd-usermenu__menu-item-chevron` v řádku `:hover` a `--active`.
- **U9 Kontrola kontrastu** — `check-contrast.py` umí dvojici na pozadí
  složeném z průhledné vrstvy nad plochou (`bg-sidebar-hover` nad
  `bg-sidebar` a nad `-elevated`). Nové dvojice, oba vzhledy, bez výjimek:

  | Popředí | Podklad | Práh | Světlý / tmavý |
  |---|---|---|---|
  | `text-sidebar` | hover nad `bg-sidebar` | 4,5 | 8,66 / 6,24 |
  | `text-sidebar` | hover nad `-elevated` | 4,5 | 6,30 / 4,88 |
  | `sidebar-arrow-hover` | hover nad `-elevated` | 3 | 3,45 / 4,88 |

**Postup:** `variables.css` (hodnoty, token, poměry v komentářích) →
`themeColor.js` a `themeColor.test.mjs` (počty 10 → 11 a 9 → 10, šipka je
`var(--shpd-color-text-sidebar-muted)` pro obě báze) → `UserMenu.svelte` →
`check-contrast.py` → `docs/design-system.md` (§3 *Sidebar* včetně tmavého
vzhledu, §8 *Sidebar*, *User dropdown*, §9 odvozované tokeny). `npm test`,
`npm run build`, kontroly CSS a kontrastu, `tasks-index.py`.

**Commit:** `fix(frontend): tmavý vzhled — výraznější zvýraznění v sidebaru a menu (#221, D228, D229)`

**Ruční ověření** (dělá člověk — Claude Code ho neodškrtává, stav tasku
nechá „částečně“):

1. Tmavý vzhled: položka pod kurzorem v sidebaru, ikony v hlavičce
   a tlačítko uživatele jsou zřetelně zvýrazněné, aktivní položka zůstává
   nejvýraznější.
2. Uživatelské menu a podnabídky Vzhled, Rozložení a Jazyk: plocha se od
   sidebaru odliší, vybraná volba a položka pod kurzorem jsou znát, šipka
   na zvýrazněném řádku je čitelná.
3. Classic a wild shell, telefon (lišta, drawer, menu jako akordeon).
4. Světlý a vlastní vzhled (obě báze) beze změny.

**Mimo rozsah:** oranžové zatržítko vybrané volby (2,30 : 1 na zvýrazněném
řádku v tmavém vzhledu, 2,25 ve světlém) — volbu nese i pozadí řádku.

**Poznámky k implementaci opravy** (2026-12-22; `npm test`, `build`,
kontroly CSS a kontrastu zelené):

- **Dvojice z U1 se světlejší plochou menu posunuly:** běžný text na ploše
  menu má v tmavém vzhledu 6,78 : 1 (dřív 7,35), tlumená šipka podnabídky
  na nezvýrazněném řádku 3,60 (dřív 3,90, práh 3). Obě dál procházejí.
- **Tlumené ikony na zvýrazněném podkladu v sidebaru** (šipka u tlačítka
  uživatele pod kurzorem) mají v tmavém vzhledu 3,31 : 1 místo 3,98 — nad
  prahem značky; ikony v hlavičce a nástroje horního menu berou pod
  kurzorem barvu běžného textu.
- **`check-contrast.py`:** dvojice má nepovinnou plochu pod průhledným
  pozadím (`Pair.over`); dvojice s plochou nemůže mít výjimku
  (`EXCEPTIONS` plochu nezná).

**Ověřeno ručně (2026-12-22):** Firefox na jednom počítači, Edge na
druhém a Chrome na telefonu — uživatelské menu i podnabídky v pořádku,
zvýraznění pod kurzorem také, vše je čitelné a plochy se od sebe dobře
odliší.

## Pasti

- **`--shpd-color-state-archive-bg`** má v tmavém vzhledu náhodou stejnou
  hodnotu `#2a2e38` jako dnešní sidebar. Je to štítek, ne sidebar — nechat.
- **`BASE_BG` v `themeColor.js`** zrcadlí `--shpd-color-bg`, ne sidebar —
  nemění se.
- **Cache vlastního vzhledu** (`shpd_theme_tokens`, `shpd_ds_theme_tokens`)
  uložená před změnou hranu nemá: při prvním načtení po nasazení může
  s tmavou bází probliknout, než ji store přepočítá. Neřešit.
- **Průhledná hrana není nulová:** ve světlém a vlastním vzhledu zůstává
  `1px` v barvě sidebaru, plocha aktivní položky tak končí o 1 px dřív.
  Je to v pořádku; hranu nekreslit přes `inset` stín — aktivní položka by
  ho překryla a čára by se přerušila.
- **`overflow` a šířka:** `.shpd-sidebar` je `border-box`, hrana jde
  dovnitř a `--shpd-sidebar-width` se nemění. Rail wild shellu nesmí
  dostat `overflow: hidden` (uživatelské menu vyjíždí mimo něj).
