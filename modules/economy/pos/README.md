# Modul: Maloobchodní kasa (economy.pos)

**Doplněk** (`"kind": "addon"`, #170) — maloobchodní prodej přes kasu
s tlačítky položek. Fáze 1 (`tasks/pos-registers.md`, #222) zakládá jen
**nastavení**: číselník kas a jejich skupin s tlačítky. Kasa jde po ní celá
připravit, prodávat na ní ještě ne — prodejní obrazovka (miniaplikace),
úhrada a účtenka 80 mm přijdou dalšími tasky.

Dokud nejde prodávat, doplněk se **nenabízí** (`"offer": "none"`, U1):
stránka Doplňky ho neukáže a zapíná ho jen správce serveru z konzole:

```bash
shpd-ds ds-module enable economy.pos
```

Pole `offer` zruší task s úhradou. Návod pro uživatele vznikne, až půjde
prodávat; `help/co-dnes-nejde.md` doplněk neuvádí.

## Pojmy

Tři slova, která se pletou — v kódu i textech se drží takhle:

| Pojem | Co to je | Kde žije |
|---|---|---|
| **Pokladna** (cash desk) | Účetní místo hotovosti: měna, účet, číselné řady, výchozí platební terminál | `economy_codebooks_cash_desks` (jádro) |
| **Kasa** (register) | Prodejní místo — nastavení obrazovky, na které obsluha prodává: které úhrady bere, co smí obsluha, skupiny a tlačítka | `economy_pos_registers` (tento doplněk) |
| **Prodejka** | Doklad, kterým se prodej zaúčtuje (typ `cashreg`) | `docs_core_heads` (`docs.cashRegister`) |

Kasa má **právě jednu pokladnu**; jedna pokladna smí mít víc kas (dva
tablety u jedné zásuvky, U3). Kasa nemá kód — jinde se neodkazuje
a rozlišuje ji název, jedinečný mezi nesmazanými kasami (U12).

## Závislosti

- `core.system`
- `economy.codebooks` — pokladny a platební terminály
- `economy.items` — položky, jejich daňové skupiny a ceny
- `docs.cashRegister` — prodejky, kam se prodej bude účtovat
- `core.exchange` — gateway bez vlastní transakce pro převzetí tlačítek

Všechno je v `install.base`, doplněk tedy nepřinese jádro (#216). Jádro
o doplňku neví (`ModuleKindRules`).

## Tabulky

| Tabulka | Popis |
|---|---|
| [economy_pos_registers](tables/economy_pos_registers.md) | Kasy: pokladna, povolené úhrady, co smí obsluha, tisk účtenky |
| [economy_pos_groups](tables/economy_pos_groups.md) | Skupiny tlačítek kasy (záložky prodejní obrazovky) |
| [economy_pos_buttons](tables/economy_pos_buttons.md) | Tlačítka skupiny: položka, text, barva, dotaz |

Skupiny a tlačítka nemají vlastní seznam ani stavy (`hideFromNavigation`) —
spravují se z formuláře kasy a řídí se jejím stavem.

## Kde to uživatel najde

**Nastavení → Maloobchodní kasa → Kasy** (vlastní sekce doplňku, U2).

- **Seznam** (`RegistersViewer`): název, pokladna, úhrady, počet tlačítek.
- **Detail**: Přehled a záložka **Tlačítka** — skupiny s tlačítky, cenou,
  dotazem a důvodem, proč tlačítko dnes nejde prodat.
- **Formulář kasy** (`RegistersForm`): Základní údaje a záložka
  **Tlačítka** se sub-tabulkou skupin. Formulář skupiny (`GroupsForm`) má
  vlastní sub-tabulku tlačítek (`ButtonsForm`) — první vnořená sub-tabulka
  v dialogu sub-tabulky ([docs/edit-forms.md](../../../docs/edit-forms.md)
  kap. 15.4). Nová skupina po **Přidat** zůstane otevřená, aby se pod ní
  hned zakládala tlačítka; pořadí skupin i tlačítek se mění šipkami.

## Pravidla kasy (`RegisterDocument`)

Platí pro kasu v Konceptu, V opravě a V pořádku; odchod do archivu a koše
hlídá jen název.

| Pravidlo | Kód chyby |
|---|---|
| Název je povinný a jedinečný mezi nesmazanými kasami (U12) | `required`, `duplicate` |
| Pokladna je povinná, existuje a není v archivu ani v koši | `required`, `invalid`, `cash_desk_not_live` |
| Pokladna je v domácí měně — ceny položek jinou měnu nemají (U3) | `cash_desk_currency` |
| Aspoň jedna úhrada: hotově nebo kartou (U4) | `no_payment` |
| Kartou jen s výchozím terminálem pokladny V pořádku, který má osobu pro saldokonto — hlídá se **až při přechodu do V pořádku** (U4) | `card_terminal_missing`, `card_terminal_partner` |

Výchozí terminál čte `PartnerBalanceResolver::defaultCashDeskTerminal()`
(`docs.core`) — totéž pravidlo, podle kterého se úhrada kartou účtuje; kasa
dotaz neopisuje.

## Stav kasy řídí skupiny a tlačítka

Kasa má stavy číselníku (`core.system.docStatesArchive`). Skupiny
a tlačítka jdou měnit **jen u kasy v Konceptu a V opravě** (U8):
`GroupLockProvider` a `ButtonLockProvider` (potomci
`Core\Document\AbstractParentStateLockProvider`; tlačítko hledá kasu ob
jednu úroveň přes skupinu) odmítnou uložení, smazání i přesun řádku —
chyba `locked`, u přesunu 422 `DOCUMENT_LOCKED`. Prodejní obrazovka bude
nabízet kasu V pořádku i V opravě, takže úprava tlačítek provoz nezastaví.

Skupina ani tlačítko nejde přesunout pod jiného rodiče (`invalid`). Pořadí
nového řádku dává `Document::assignOrderPosition()` — na konec rodiče.
Smazání skupiny smaže její tlačítka v téže transakci (`childTables`).

## Tlačítko a prodejnost položky

Tlačítko nese **položku**; cena je na položce (D13), tlačítko ji nedrží.

- **Text** je nepovinný, nejvýš 40 znaků; prázdný = název položky, takže
  přejmenování položky se projeví samo (U6).
- **Dotaz** je jedna volba (`economy.pos.buttonAsks`): nic / množství /
  cena. Nezávisí na tom, jestli obsluha smí cenu měnit (U5).
- **Barva** je klíč z osmi (`economy.pos.buttonColors`, výchozí šedá).
  Odstíny pro světlý a tmavý vzhled přidá task prodejní obrazovky (U7).
- Stejná položka smí být na víc tlačítkách téže kasy (U11).

**Jestli tlačítko dnes jde prodat, říká jen `ButtonAvailability`** —
seznam tlačítek, uložení tlačítka, převzetí a příště prodejní obrazovka se
ptají jí, pravidlo se nikde neopisuje. Vrací `ButtonItemState` s cenou
k dnešku a nejvýš jedním důvodem (první, který platí):

| Důvod | Kdy |
|---|---|
| `itemMissing`, `itemTrashed`, `itemArchived` | položka neexistuje, je v koši, v archivu |
| `notYetValid`, `expired` | dnešek je mimo platnost položky |
| `noVatGroup` | plátce a položka nemá daňovou skupinu |
| `noVatCode`, `noVatRate` | skupina nemá k dnešku kód DPH / kód nemá sazbu |
| `noPrice` | položka nemá cenu a tlačítko se na ni neptá |

- **Plátce** je zdroj dat, kde `economy.vatAgenda` není výslovně vypnutá.
  U neplátce se daňová skupina neřeší (D13).
- **Cena**: u plátce cena s DPH — uložená, jinak dopočtená z ceny bez DPH
  sazbou skupiny k dnešku; u neplátce cena položky, jak je.
- Položky se čtou **hromadně** (`preload()` = jeden dotaz na seznam), ne
  dotazem na tlačítko.

**Při uložení** (`ButtonDocument`) se prodejnost hlídá jen u **nové nebo
změněné položky** — chyba na poli `item` s kódem `item_<důvod>`. Změna
dotazu u položky bez ceny dá `item_noPrice` na poli `ask`.

**Položka, která přestala být prodejná** (archiv, konec platnosti, odebraná
skupina nebo cena), kase v ničem nebrání (U9): tlačítko zůstane, jde dál
upravovat, v seznamu tlačítek má štítek s důvodem a prodejní obrazovka ho
nenabídne.

## Převzetí tlačítek z jiné kasy

Akce záznamu `copyButtons` (`Actions\CopyButtonsAction`, U10) — tlačítko
**Převzít tlačítka** v detailu kasy v Konceptu a V opravě, pokud existuje
jiná kasa mimo koš s aspoň jednou skupinou.

- Dialog nabídne zdrojové kasy s počty skupin a tlačítek. Má-li kasa už
  skupiny, upozorní, že opakované převzetí je zdvojí.
- Skupiny s tlačítky **přibudou za stávající** v pořadí zdroje. Nic se
  nepřepisuje ani nemaže a vazba mezi kasami nevzniká (D5) — pozdější
  změna zdroje se do cíle nepropíše.
- Zapisuje cestou dokumentů skupiny a tlačítka v **jedné transakci**
  (`NestedTransaction` + gateway bez vlastní transakce): platí pořadí,
  pravidla i zámek podle stavu kasy a chyba uprostřed nezapíše nic.
- Tlačítko, které by dnes založit nešlo, se nepřevezme; výsledek řekne
  kolik a proč („Nepřevzatých tlačítek: 2 — bez ceny (1×), položka je
  v archivu (1×)“). Skupina vznikne i bez tlačítek.

## Texty

| Katalog | Co nese | Čte |
|---|---|---|
| `economy.pos.texts` | důvody neprodejnosti (`reason.*` štítek, `refuse.*` věta chyby) a texty akce převzetí (`copy.*`) | `Texts::of()` |
| `economy.pos.viewerDetailLabels` | seznam a detail kasy | `RegistersViewer` |
| `economy.pos.formTexts` | nápovědy a popisky formulářů | `TableForm::formText()` |

`PosTextsTest` hlídá, že každý klíč `economy.pos.texts` má použití, česky
i anglicky stejné parametry a fallback v PHP shodný s holým `name`.

## Co fáze 1 neřeší

- Prodejní obrazovka a její endpointy, úhrada, prodejka, účtenka a tisk.
- Výběr kasy podle zařízení (sloupec na záznamu zařízení, vztah k pokladně
  zařízení — #177 U16).
- Barevné tokeny tlačítek.
- Datové sady a převod nastavení kasy ze starého Shipardu — kasa nemá
  přirozený klíč ani původ záznamu.

## Testy

- `tests/Unit/Module/Economy/Pos/` — modul a tabulky, dokumenty, zámky,
  prodejnost, viewer, formuláře, texty, akce převzetí.
- `tests/Integration/Pos/` — smazání skupiny s tlačítky, pořadí a přesun,
  zámek potvrzené kasy, převzetí tlačítek. Zapisují, proto jen nad zdrojem
  dat třídy `free` se zapnutým doplňkem; jinak se přeskočí.
