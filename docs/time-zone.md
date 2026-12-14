# Časová zóna zdroje dat

Jak Shipard zachází s časem: co je v databázi, kde je zóna zdroje dat
zapsaná, kde se uplatní a co z toho plyne pro kód (#179, rozhodnutí D1–D9;
zadání `tasks/ds-timezone.md`).

Krátce: **každý zdroj dat má jednu časovou zónu a v databázi je místní čas
této zóny.** PHP běží při práci se zdrojem dat v jeho zóně, takže `date()`
a `new \DateTimeImmutable()` dávají místní čas bez dalšího převodu. SQL čas
nezná — dostává ho parametrem.

## 1. Pravidla

| | Pravidlo |
|---|---|
| D1 | V databázi je **místní čas zóny zdroje dat** ve všech sloupcích `date` a `datetime`, bez výjimek. Sloupce nesou hodnotu bez posunu. |
| D2 | Zóna je klíč **`timeZone`** (jméno IANA, `Europe/Prague`) v `config/main.json`. Chybí-li, platí výchozí zóna země. Neplatná zóna = zdroj dat se nenačte. |
| D3 | Zóna se uplatní **na jednom místě** — po určení zdroje dat v API a při startu `shpd-ds`. Procesy mimo zdroj dat běží výslovně v UTC. |
| D4 | **Žádné SQL funkce času.** Čas a dnešek jde do dotazu parametrem z PHP. |
| D5 | Data uložená před zavedením zóny se **nepřevádějí**. |
| D6 | REST, UI a MCP posílají čas bez posunu. Pole `date-time` **výměnného formátu** nesou posun zóny zdroje dat. |
| D7 | Frontend hodnoty zobrazuje bez převodu; výchozí **„dnes“ a „teď“** počítá v zóně zdroje dat. |
| D8 | `ds-list` a `doctor` ukazují zónu a odkud je. |
| D9 | Doplněk evidence tržeb se nemění — „zóna serveru“, do které převádí, je zóna zdroje dat. |

## 2. Kde je zóna zapsaná

```jsonc
// config/main.json
{
  "country": "cz",
  "timeZone": "Europe/Prague"
}
```

- **`timeZone`** je klíč jádra (`DataSourceConfig::CORE_KEYS`), hodnota je
  jméno IANA ze seznamu `DateTimeZone::listIdentifiers()` — zkratky (`CET`)
  ani posuny (`+01:00`) se nepřijímají.
- **Výchozí zóna země** je v datech zemí modulu `world.base`
  (`config/countries.jsonc`, pole `timeZone`). Mají ji země s jednou zónou
  a několik zemí, kde je hlavní zóna zřejmá (Německo, Španělsko, Portugalsko,
  Kypr, Ukrajina, Kosovo). Země s více zónami (`us`, `ca`, `au`, `br`, `ru`,
  `mx`, …) ji nemají.
- **`ds-create`** zónu do `main.json` zapíše vždy: z volby `--time-zone`,
  jinak výchozí zónu země. U země bez výchozí zóny je `--time-zone` povinné.
- **Zdroj dat bez klíče** (založený před #179) používá výchozí zónu země.
  Klíč do `main.json` doplní `shpd-ds ds-timezone set <zóna>` — na výchozí
  zónu země bez dotazu, nic se tím neposune. Dokud klíč chybí, čte se při
  každém požadavku seznam zemí (jednotky milisekund).

### Určení zóny

Zónu určuje jen `Shipard\Core\Time\DataSourceTimeZone::resolve()` a vrací
ji s původem (`ResolvedTimeZone`):

| `main.json` | Výsledek | Původ |
|---|---|---|
| `timeZone` platná | ta zóna | `config` |
| `timeZone` chybí, země má výchozí zónu | výchozí zóna země | `country` |
| `timeZone` neplatná (neznámé jméno, jiný typ než text) | `TimeZoneException` | — |
| `timeZone` chybí a země výchozí zónu nemá | `TimeZoneException` | — |

### Neplatná zóna — fail-closed

Zdroj dat s nepoužitelnou zónou se nenačte. Špatná zóna by tiše posunula
každý zapsaný čas, proto je lepší zdroj dat zavřít:

- **API** odpoví `503 DS_UNAVAILABLE` jako u zdroje dat ve stavu
  `suspended` (`DataSourceResolver::applyTimeZone()`), do logu jde chyba.
- **`shpd-ds`** odmítne každý příkaz kromě `ds-timezone`, `version`, `help`
  a doplňování příkazů (`ShipardApplication::TIME_ZONE_EXEMPT`) a poradí
  opravu.
- **`doctor`** hlásí chybu v sekci *Data source time zones*, `ds-list` má
  ve sloupci `invalid`.
- Oprava: `shpd-ds ds-timezone set <zóna>`.

## 3. Kde se zóna uplatní

Uplatnění je `date_default_timezone_set()` — jedno volání na proces:

| Proces | Zóna | Kde |
|---|---|---|
| API se zdrojem dat | zóna zdroje dat | `public/index.php` hned po určení zdroje dat |
| `shpd-ds` v adresáři zdroje dat | zóna zdroje dat | `bin/shpd-ds` při startu |
| procesy spouštěné ze zdroje dat (analýza pošty, úlohy importu, přeúčtování, změna doplňku) | zóna zdroje dat | jsou to `shpd-ds` s pracovním adresářem ve zdroji dat |
| úlohy cronu zdroje dat | zóna zdroje dat | dispatcher je pouští jako `shpd-ds` ve zdroji dat |
| `shpd-server`, dispatcher cronu, vývojářský dashboard, API bez zdroje dat | UTC | `DataSourceTimeZone::server()` |
| testy | UTC | `tests/bootstrap.php` |

`date.timezone` v `php.ini` nerozhoduje — proces si zónu nastaví vždy sám,
takže výsledek nezávisí na stroji.

Co z toho plyne:

- **`date()`, `time()` a `new \DateTimeImmutable()` se v kódu nemění.**
  Při práci se zdrojem dat vracejí jeho místní čas; `date('Y-m-d')` je
  dnešek zdroje dat.
- Kód, který převádí „do zóny serveru“ (`date_default_timezone_get()` —
  evidence tržeb, import Odeslané pošty, surová vrstva), převádí do zóny
  zdroje dat.
- Proces `shpd-server` otevírá databáze zdrojů dat jen ke čtení a čas do
  nich nezapisuje. Kdyby zapisovat měl, musí pro každý zdroj dat zónu
  uplatnit (`DataSourceTimeZone::apply()`), nebo práci předat `shpd-ds`.
- **Denní slot cronu** zůstává pevně v UTC (3:17). Úloha v něm vidí dnešek
  svého zdroje dat.

## 4. Čas v kódu

### SQL bez funkcí času (D4)

Dotaz nesmí volat `NOW()`, `CURDATE()`, `CURTIME()`, `SYSDATE()`,
`UNIX_TIMESTAMP()`, `CURRENT_TIMESTAMP`, `CURRENT_DATE`, `UTC_TIMESTAMP`
ani jejich varianty. Čas a dnešek jde parametrem:

```php
// špatně — druhé hodiny, které o zóně zdroje dat nevědí
$db->query('UPDATE [t] SET [modified_at] = NOW() WHERE [id] = %i', $id);

// správně
$db->query('UPDATE [t] SET [modified_at] = %s WHERE [id] = %i', date('Y-m-d H:i:s'), $id);
$db->query('SELECT … WHERE [valid_from] <= %s', date('Y-m-d'));
```

Hlídá to `SqlTimeFunctionsTest` nad zdroji `src/` a modulů; výchozí hodnota
sloupce funkcí času být nemůže (`SqlGenerator` ji vždy uzavře do apostrofů).

Proč: session MariaDB má vlastní zónu. Dibi ji při připojení nastaví na
posun, který má PHP v tu chvíli — v API vzniká spojení dřív, než se zóna
zdroje dat uplatní, takže session běží v UTC, v `shpd-ds` v zóně zdroje
dat. Bez funkcí času v SQL a bez sloupců `timestamp` na tom nezáleží:
tabulky mají jen typy `date` a `datetime`, které se s zónou session
nepřevádějí. Tabulky zón MariaDB ani `SET time_zone` proto nejsou potřeba.
**Sloupec typu `timestamp` do schématu nepatří.**

### Čas parametrem

Kód, jehož výsledek závisí na „teď“ a má jít otestovat nad pevným
okamžikem, bere čas parametrem s výchozím systémovým časem — žádné globální
hodiny:

- `LocalDateTime::at(?\DateTimeInterface $instant)` — okamžik v zóně zdroje
  dat; okamžik smí přijít v jakékoli zóně, hodnota do databáze se čte až
  z výsledku (`->format('Y-m-d')`).
- `DocHeadDefaults` (třetí parametr konstruktoru) — dnešek pro výchozí datum
  vystavení a platnost registrace DPH.
- `TableGateway::setNow()` → `Document::currentTime()` — čas, který dokument
  zapisuje jako „teď“ (čas změny stavu dokladu).
- Služby evidence tržeb, fronty a kontroly berou `$now` parametrem metody.

Vzor testu je `SalesFromDocumentsTest::testReceiptHalfAnHourAfterMidnight…`:
okamžik `2026-12-31T23:30:00Z` ve zdroji dat v zóně `Europe/Prague` dá
doklad s datem vystavení 1. 1. 2027 a tržbu s časem 0:30.

## 5. Výměnný formát (D6)

Pole `date-time` výměnných formátů nesou **okamžik**: zapisují se s posunem
zóny zdroje dat a vstup s posunem se do zóny zdroje dat převede. Jediné
místo převodu je `Shipard\Core\Time\LocalDateTime`:

| Funkce | Co dělá |
|---|---|
| `fromInput()` | vstup formátu → hodnota sloupce (`Y-m-d H:i:s`, místní čas); posun se převede, hodnota bez posunu je místní čas; neplatná hodnota je výjimka |
| `toIso()` | hodnota z databáze → ISO 8601 s posunem (`2026-07-01T10:00:00+02:00`) |
| `nowIso()` | teď s posunem |
| `at()` | okamžik v zóně zdroje dat (viz výše) |

Týká se `source.extractedAt` dokladu, `fetchedAt` dotaženého dokumentu
a `created` importu Odeslané pošty. **REST, UI, MCP a datové sady tudy
nejdou** — hodnotu z databáze posílají bez posunu; sada je přenosná mezi
zdroji dat a čas v ní je místní čas toho, kdo ji nahraje. Podrobnosti:
[exchange-format.md](exchange-format.md) § 12.

## 6. Frontend (D7)

- **Zobrazení:** hodnoty ze serveru jsou bez posunu a obrazovka je ukazuje,
  jak přišly — uživatel v jiné zóně vidí čas zdroje dat, ne svůj. Zápis
  tvoří jen `utils/formatDate.js` ([design-system.md](design-system.md) §11).
- **Výchozí „dnes“ a „teď“:** `GET /_app/info` nese `timeZone` zdroje dat
  (`appInfoStore.timeZone`) a čisté funkce `utils/dsClock.js` z ní počítají
  `todayIn(zone, now)` → `YYYY-MM-DD` a `nowLocalIn(zone, now)` →
  `YYYY-MM-DDTHH:MM`. Bez zóny a s neznámou zónou platí zóna prohlížeče.
  Používá je výchozí období reportu, výchozí instance tvrzení DPH
  (`utils/reportPeriodDefaults.js`) a výchozí hodnota `"now"` polí akce
  záznamu. **`new Date()` pro dnešní datum v komponentě nepatří** — dalo by
  den podle prohlížeče.
- Výchozí hodnoty formuláře dokladu počítá server, frontend je nepočítá.

## 7. Příkazy

| Příkaz | Co ukáže nebo udělá |
|---|---|
| `shpd-server ds-create … [--time-zone <zóna>]` | zapíše `timeZone` do `main.json` |
| `shpd-ds ds-timezone` | zóna, původ a místní čas zdroje dat |
| `shpd-ds ds-timezone set <zóna> [--yes]` | změní zónu; uložené časy nepřevádí |
| `shpd-server ds-list` | sloupec *Time zone* se zdrojem; `--json` klíče `timeZone`, `timeZoneSource` |
| `shpd-server doctor` | sekce *Data source time zones* — neplatná zóna je chyba |

Změna zóny je zásah do významu dat: časy v databázi zůstanou, jak jsou,
a začnou se číst v nové zóně. `ds-timezone set` se proto ptá (bez terminálu
jen s `--yes`); jen zapsání zóny, která už platí jako výchozí zóna země,
se neptá. V aplikaci nastavení zóny není. Viz [cli.md](cli.md).

## 8. Známé meze

- **Dvojznačná hodina.** Při přechodu na zimní čas nastane hodina
  `02:00`–`02:59` dvakrát a hodnota bez posunu je nerozliší. PHP ji čte
  jako **zimní čas** (`+01:00` v zóně `Europe/Prague`): tržba evidence
  tržeb z prvního (letního) průchodu té hodiny jde do zprávy s okamžikem
  o hodinu pozdějším, export pole `date-time` stejně. Hodina, která při
  přechodu na letní čas neexistuje, se posune o hodinu dopředu.
- **Data před zavedením zóny** (D5). Časy zapsané dřív vznikly v zóně, ve
  které tehdy běžel server (na serverech v UTC o 1–2 hodiny méně než místní
  čas). Nepřevádějí se; data jen s datem (`date`) se netýkají — kromě
  dokladů, které vznikly mezi půlnocí a 1:00 (v létě 2:00) místního času
  a dostaly výchozí datum o den dřív.
- **Zóna per uživatel není.** Všichni uživatelé zdroje dat vidí čas zdroje
  dat.
- **Formuláře, které zakládají zdroj dat** (hosting, vývojářský dashboard),
  volbu `--time-zone` nepředávají — nový zdroj dat dostane výchozí zónu
  země a země bez výchozí zóny z nich založit nejde.
