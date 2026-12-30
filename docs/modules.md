# Shipard — Modulový systém

## 1. Přehled

Shipard je rozdělen do modulů. Modul je logická jednotka, která zapouzdřuje databázové tabulky, konfigurační soubory a business logiku pro určitou oblast systému (evidence osob, fakturace, smluvní agenda atd.).

Moduly jsou organizovány do **skupin** (groups) pro přehlednost. Skupina je čistě organizační složka bez vlastních metadat.

Na jednom serveru běží stovky modulů. Každý zdroj dat (data source) má v konfiguraci seznam aktivovaných modulů. Existují speciální instalační moduly (např. `install.base`), které nemají vlastní tabulky, ale přes závislosti aktivují sadu potřebných modulů.

### Druhy modulů

Moduly jsou tří druhů (#170 D1). O místě rozhoduje, **komu kód patří**, ne kolik zákazníků ho použije:

| Druh | Kde leží | Jak se dostane do zdroje dat |
|------|----------|------------------------------|
| **jádro** | `modules/` | závislost `install.base` |
| **doplněk** | `modules/`, v `module.jsonc` má `"kind": "addon"` | zapne se ve zdroji dat (`shpd-ds ds-module enable`); případně ho přinese vlastní instalační modul dedikovaného zdroje dat (jako `install.hosting`) |
| **privátní** | vlastní repozitář, `extraModulesPath` (kapitola 10) | zapne se ve zdroji dat |

Obecné a veřejné patří do hlavního repozitáře — jako jádro, nebo jako doplněk, když ho většina firem nepoužije (správa budovy, správa počítačové sítě). Logika jedné firmy nebo neveřejný kód je privátní modul mimo repozitář. Doplňky popisuje kapitola 9, přehled všech modulů po druzích je v generovaném rozcestníku [`modules/README.md`](../modules/README.md).

---

## 2. Formát konfiguračních souborů — JSONC

Všechny ručně psané konfigurační a definiční soubory v Shipard používají formát **JSONC** (JSON with Comments).

### Co JSONC přidává oproti JSON

- Jednořádkové komentáře: `// komentář`
- Víceřádkové komentáře: `/* komentář */`
- Trailing čárky: `{"a": 1, "b": 2,}` (čárka za posledním prvkem)

### Přípony souborů

| Typ souboru | Přípona | Formát | Příklad |
|-------------|---------|--------|---------|
| Ručně psané definiční soubory | `.jsonc` | JSONC | `module.jsonc`, `core_system_users.jsonc` |
| Generované / kompilované soubory | `.json` | Čistý JSON | `compiled.cs.json`, `compiled.en.json` |

### PHP implementace

PHP nemá nativní JSONC parser. Shipard implementuje vlastní utilitu `JsoncParser`, která:

1. Odstraní jednořádkové komentáře (`// ...`)
2. Odstraní víceřádkové komentáře (`/* ... */`)
3. Odstraní trailing čárky
4. Předá výsledek standardnímu `json_decode()`

Komentáře uvnitř řetězců (v uvozovkách) se zachovávají beze změny.

### Příklad JSONC souboru

```jsonc
{
    // Identifikace modulu
    "id": "economy.docs",
    "name": "Documents",
    "name:cs": "Doklady",

    /*
     * Závislosti na dalších modulech.
     * Musí být aktivovány před tímto modulem.
     */
    "dependencies": [
        "core.system",
        "base.persons",
    ],

    "tables": [
        "economy_docs_heads",
        "economy_docs_rows",  // trailing čárka je povolena
    ]
}
```

---

## 3. Vícejazyčnost (i18n)

Shipard podporuje vícejazyčnost přímo v definičních souborech. Překlady se uvádějí pomocí suffixu `:jazyk` u příslušných polí.

### Jazykové kódy

Dvoupísmenné kódy dle ISO 639-1: `cs`, `en`, `de`, `sk`, `pl` atd.

### Podporované jazyky (počáteční)

- `cs` — čeština
- `en` — angličtina

Další jazyky lze přidat bez změny formátu.

### Formát

Vícejazyčné pole se uvádí ve třech variantách:

```jsonc
{
    // Holé pole — povinné, slouží jako fallback / vývojový popisek
    "name": "Column Name",

    // Jazykové varianty — volitelné
    "name:cs": "Název sloupce",
    "name:en": "Column Name"
}
```

### Pravidla

1. **Holé pole (bez suffixu) je vždy povinné** — slouží jako záchytná síť, když překlad chybí
2. Jazykové varianty jsou volitelné — systém funguje i bez nich
3. Vícejazyčnost se vztahuje na **metadata i obsahová data** — názvy modulů, sloupců, popisky, ale i názvy sazeb DPH, typů dokladů atd.

### Fallback logika

Při vyhodnocování vícejazyčného pole pro jazyk `XX`:

1. Hledej `pole:XX` (požadovaný jazyk, např. `name:cs`)
2. Pokud neexistuje → použij `pole:en` (angličtina jako univerzální fallback)
3. Pokud ani to neexistuje → použij `pole` (holé pole bez suffixu)

### Která pole jsou vícejazyčná

Vícejazyčná jsou všechna pole, která se zobrazují uživateli v UI:

| Kontext | Vícejazyčná pole |
|---------|-----------------|
| `module.jsonc` | `name`, `description` |
| Definice tabulky | `name` (název tabulky pro UI) |
| Definice sloupce | `name` (název sloupce pro formuláře a seznamy) |
| Konfigurační soubory | Jakékoliv pole s lidsky čitelným textem (např. `name` u sazeb DPH) |

Technická pole (`id`, `type`, `length`, `dependencies` atd.) nejsou vícejazyčná.

Název a popis **modulu** v jazyce čte kód jen přes
`ModuleDefinition::localizedName($jazyk)` / `localizedDescription($jazyk)`
(#178 U13) — definice si varianty `name:<jazyk>` a `description:<jazyk>`
nese sama a fallback je ten z této kapitoly. Staví na nich rozcestník
`modules/README.md`, seznam instalačních modulů i poznámka asistenta
u stránky nápovědy nezapnutého doplňku; surový `module.jsonc` se kvůli
názvu znovu nečte.

### Příklady

**module.jsonc:**
```jsonc
{
    "id": "economy.docs",
    "name": "Documents",
    "name:cs": "Doklady",
    "name:en": "Documents",
    "description": "Invoices, orders and other documents",
    "description:cs": "Faktury, objednávky a další účetní doklady",
    "description:en": "Invoices, orders and other accounting documents"
}
```

**Konfigurační soubor (vatRates.jsonc):**
```jsonc
{
    "rates": [
        {
            "id": "standard",
            "rate": 21,
            "name": "Standard rate",
            "name:cs": "Základní sazba",
            "name:en": "Standard rate"
        },
        {
            "id": "reduced1",
            "rate": 12,
            "name": "Reduced rate",
            "name:cs": "Snížená sazba",
            "name:en": "Reduced rate"
        }
    ]
}
```

### Kompilace — jazykové varianty

Kompilátor konfigurace generuje **jeden soubor na jazyk**:

```
config/configuration/compiled.cs.json    — česká varianta
config/configuration/compiled.en.json    — anglická varianta
config/configuration/compiled.sk.json    — jazyky dokumentů (sk, de)
config/configuration/compiled.de.json
```

Jazyky kompilace = jazyky rozhraní (`cs`, `en`) ∪ klíče cfgItemu
`world.base.documentLanguages` (`ConfigCompiler::languages()`). Rozhraní
zůstává `cs` / `en`; kompilát v jazyce dokumentů čte tisk dokladu
([prints.md](prints.md) §3). Bez modulu `world.base` se kompilují jen
jazyky rozhraní.

Při kompilaci se pro každý jazyk:

1. Pro každé vícejazyčné pole aplikuje fallback logika
2. Výsledné `name` obsahuje vždy jeden řetězec (pro daný jazyk)
3. Jazykové suffixy (`name:cs`, `name:en`) se z kompilovaného souboru odstraní

**Zdrojový soubor (vatRates.jsonc):**
```jsonc
{
    "rates": [
        {"id": "standard", "rate": 21, "name": "Standard rate", "name:cs": "Základní sazba", "name:en": "Standard rate"}
    ]
}
```

**Kompilovaný (compiled.cs.json):**
```json
{
    "rates": [
        {"id": "standard", "rate": 21, "name": "Základní sazba"}
    ]
}
```

**Kompilovaný (compiled.en.json):**
```json
{
    "rates": [
        {"id": "standard", "rate": 21, "name": "Standard rate"}
    ]
}
```

### ICU vzory v katalozích textů

Lokalizované pole nemusí být jen hotový řetězec — katalogy textů, které
skládá server s parametry nebo plurálem, nesou **vzor ICU MessageFormat**
(stejná syntaxe jako frontend, `frontend/src/i18n/cs.js`). Kompilace
s ním zachází jako s každým jiným polem (`text`, `text:cs`, `text:en` →
jedno `text` per jazyk); formátování dělá až čtenář katalogu přes
`\MessageFormatter` s locale uživatele. První katalog tohoto druhu jsou
texty karet feedu (`*.feedTexts`, `Shipard\Core\Feed\FeedTexts`,
[dashboard.md](dashboard.md) §5).

```jsonc
"digest.title": {
    "text": "{n, plural, one {# message auto-archived} other {# messages auto-archived}}",
    "text:cs": "{n, plural, one {# zpráva automaticky archivována} few {# zprávy automaticky archivovány} other {# zpráv automaticky archivováno}}",
    "text:en": "{n, plural, one {# message auto-archived} other {# messages auto-archived}}"
}
```

Pravidla pro vzory (omezení PHP `ext-intl`):

- uvnitř plurálu **vždy `#`**, ne `{n}` — PHP předá netypovaný `{n}` jako
  řetězec a plurálový selektor jako číslo, tentýž argument v obou rolích
  skončí `U_ARGUMENT_TYPE_MISMATCH`; `#` je číslo formátované v locale
  (v `cs` s nezlomitelnou mezerou u tisíců);
- apostrof je escape znak ICU — v anglických textech `''`;
- české plurály: `one` = 1, `few` = 2–4, `other` = 5+ (i 21, 22…),
  `many` jen pro desetinná čísla;
- holé pole je anglický fallback a musí se shodovat s fallbackem v PHP,
  který čtenář použije bez compiled configu; test úplnosti katalogu
  (vzor `FeedTextsCatalogTest`) hlídá cs/en, parsovatelnost a shodné
  parametry obou jazyků.

### Runtime

Při startu aplikace se načte kompilovaný soubor pro jazyk přihlášeného uživatele:

```php
$lang = $user->getLanguage(); // "cs"
$config = ConfigRuntime::load($dataSourcePath, $lang);
$vatRates = $config->cfgItem('economy.docs.vatRates');
// $vatRates['rates'][0]['name'] === "Základní sazba"
```

### Výchozí jazyk

V `config/main.json` zdroje dat se nastavuje výchozí jazyk volitelným polem `defaultLanguage` (ISO 639-1, lowercase):

```json
{
    "id": "a3f2-b8c1-d4e7-f9a0",
    "name": "Naše firma s.r.o.",
    "defaultLanguage": "cs",
    "modules": ["install.base"]
}
```

Výchozí jazyk se použije jako fallback, pokud informace o jazyce uživatele chybí (chybějící hlavička `Accept-Language`, API volání bez jazykového kontextu atd.).

Backend čte volbu z `Accept-Language`. Pokud hlavička chybí, použije se `DataSourceConfig::getDefaultLanguage()` — vrací hodnotu z `main.json`, fallback `'en'` když pole chybí. Frontend odesílá `Accept-Language: {language.current}` z `language` storu (viz `docs/frontend.md` sekce *Internacionalizace*).

**Jazyk výchozích dat** (#223 U28) je jiná otázka než jazyk rozhraní: v jakém jazyce `ds-upgrade` zakládá záznamy, jejichž název jde z konfigurace modulů (provisionery modulů, druhy míst). Říká to jen `Shipard\Core\Config\ProvisioningLanguage`: `defaultLanguage`, je-li v `main.json` uvedený; jinak hlavní jazyk země zdroje dat (první položka `languages` v `world.base.countries`), je-li to jazyk rozhraní (`ConfigCompiler::UI_LANGUAGES`); jinak `en`. Starší český zdroj dat bez klíče tak dostane názvy česky, ne podle fallbacku `'en'`. `getDefaultLanguage()` se tím nemění — čtou ho tisky, sestavy i datové sady. Existující řádky provisionery nepřepisují; názvy založené dřív anglicky opraví člověk.

---

## 4. Identifikace modulu

### ID modulu

Formát: `{skupina}.{modul}` — tečková notace.

Příklady:
- `base.persons` — evidence dodavatelů/odběratelů
- `economy.docs` — doklady (faktury, objednávky)
- `economy.contracts` — smlouvy
- `install.base` — instalační profil se základními moduly
- `core.system` — systémové tabulky (uživatelé, sessions, nastavení)

Pravidla:
- Skupina: jedno slovo malými písmeny, bez diakritiky a podtržítek — `[a-z][a-z0-9]*`
- Modul: camelCase s malým počátečním písmenem, bez diakritiky a podtržítek — `[a-z][a-zA-Z0-9]*` (např. `workOrders`, `invoicesOut`)
- Vždy právě dvě úrovně (skupina.modul)
- ID modulu je globálně unikátní
- ID je trvalé — určuje názvy tabulek, namespace PHP tříd a klíče konfigurace. Druh modulu (jádro × doplněk) trvalý není, mění se jedním polem

Adresář s `module.jsonc`, jehož jméno skupiny nebo modulu tvaru neodpovídá, je **chyba při načtení modulů** (`RuntimeException` s cestou a očekávaným tvarem), ne tiché přeskočení — modul by se jinak nikdy nenačetl a nic by neřeklo proč. Adresáře bez `module.jsonc` se ignorují.

### Adresářová struktura

ID modulu přímo odpovídá cestě v souborovém systému:

```
/opt/shipard/shpd/modules/
├── core/
│   └── system/
│       ├── module.jsonc
│       ├── tables/
│       │   ├── core_system_users.jsonc
│       │   ├── core_system_sessions.jsonc
│       │   └── core_system_settings.jsonc
│       └── config/
│           └── systemSettings.jsonc
├── base/
│   └── persons/
│       ├── module.jsonc
│       ├── tables/
│       │   └── base_persons_contacts.jsonc
│       ├── config/
│       │   └── virtualGroups.jsonc
│       └── extensions/
│           └── ext-some-table.jsonc
├── economy/
│   ├── docs/
│   │   ├── module.jsonc
│   │   ├── tables/
│   │   │   ├── economy_docs_heads.jsonc
│   │   │   └── economy_docs_rows.jsonc
│   │   └── config/
│   │       └── vatRates.jsonc
│   └── contracts/
│       ├── module.jsonc
│       └── tables/
│           └── economy_contracts_main.jsonc
└── install/
    ├── base/
    │   └── module.jsonc
    └── full/
        └── module.jsonc
```

> Adresářová struktura se vztahuje na **jakýkoliv root**, ne jen na hlavní `modules/`. Stejné pravidlo platí pro externí rooty z `extraModulesPath` (viz sekce 10). Cesta k modulu se vždy odvozuje z jeho ID jako `{root}/{group}/{module}/`.

---

## 5. Definiční soubor modulu — `module.jsonc`

### Struktura

```jsonc
{
    // Identifikace
    "id": "economy.docs",
    "name": "Documents",
    "name:cs": "Doklady",
    "name:en": "Documents",
    "description": "Invoices, orders and other documents",
    "description:cs": "Faktury, objednávky a další účetní doklady",
    "description:en": "Invoices, orders and other accounting documents",

    // Závislosti
    "dependencies": [
        "core.system",
        "base.persons"
    ],

    // Tabulky vlastněné tímto modulem
    "tables": [
        "economy_docs_heads",
        "economy_docs_rows"
    ],

    // Rozšíření tabulek jiných modulů — seznam názvů cílových tabulek;
    // definice je v extensions/<tabulka>.jsonc
    "extensions": ["base_persons_contacts"],

    // Konfigurační položky
    "config": [
        {
            "id": "economy.docs.vatRates",
            "file": "config/vatRates.jsonc"
        },
        {
            "id": "economy.docs.docTypes",
            "file": "config/docTypes.jsonc"
        }
    ]
}
```

### Pole

| Pole | Typ | Povinné | Vícejazyčné | Popis |
|------|-----|---------|-------------|-------|
| `id` | string | Ano | Ne | ID modulu v tečkové notaci |
| `name` | string | Ano | Ano | Lidsky čitelný název modulu |
| `description` | string | Ne | Ano | Popis modulu |
| `kind` | string | Ne | Ne | Druh modulu: jediná povolená hodnota `"addon"` = doplněk; bez pole je modul jádro. Instalační modul (skupina `install`) pole mít nesmí. Jiná hodnota nebo typ je chyba načtení modulu (kapitola 9 → Doplňky) |
| `dependencies` | string[] | Ne | Ne | Seznam ID modulů, na kterých tento modul závisí |
| `tables` | string[] | Ne | Ne | Seznam ID tabulek (odpovídá názvům souborů v `tables/`) |
| `extensions` | object[] | Ne | Ne | Rozšíření tabulek jiných modulů |
| `extensions[].table` | string | Ano | Ne | ID cílové tabulky |
| `extensions[].file` | string | Ano | Ne | Relativní cesta k JSONC souboru s definicí rozšíření |
| `config` | object[] | Ne | Ne | Konfigurační položky modulu |
| `config[].id` | string | Ano | Ne | Globální identifikátor konfigurace |
| `config[].file` | string | Ano | Ne | Relativní cesta ke konfiguračnímu JSONC souboru |
| `keepOnReset` | string[] | Ne | Ne | Vlastní tabulky modulu, které `shpd-ds ds-reset` nesmaže |
| `clearSettingsOnReset` | object[] | Ne | Ne | Nastavení v `core_system_settings` s id řádku tabulky, které `ds-reset` smaže spolu s ní (viz níže) |
| `clearSettingsOnReset[].key` | string | Ano | Ne | Klíč nastavení (vlastní klíč modulu) |
| `clearSettingsOnReset[].table` | string | Ano | Ne | Tabulka, jejíž id řádku klíč nese (smí být cizí) |
| `settingsItems` | object[] | Ne | Ne | Položky v navigaci režimu Nastavení (viz níže) |
| `navSections` | object[] | Ne | Ano (`name`) | Vlastní sekce hlavního sidebaru (#170 D13): `id` (`[a-z][a-zA-Z0-9]*`), `name`, `order` (int) povinné, `icon` volitelný. `ConfigCompiler` je připojí k sekcím instalačního modulu v cfgItem `global.navSections`; shodné `id` je chyba kompilace (viz Sekce hlavního sidebaru) |
| `settingsSections` | object[] | Ne | Ano (`name`) | Vlastní sekce Nastavení (#170 D13): tvar jako `navSections`, navíc volitelné `subsections` (`id` ve tvaru `<id sekce>.<název>`, `name`, `order`). Připojí se k cfgItem `global.settingsSections` ([app-settings.md](app-settings.md)) |
| `settingsPages` | object[] | Ne | Ano | Server-driven stránky vlastností v Nastavení (viz níže) |
| `documentEventHandlers` | object[] | Ne | Ne | Hooky na události dokumentů cizích tabulek (viz níže) |
| `documentEventHandlers[].table` | string | Ano | Ne | ID cílové tabulky |
| `documentEventHandlers[].class` | string | Ano | Ne | FQCN handleru (implements `DocumentEventHandler`) |
| `documentEventHandlers[].events` | string[] | Ne | Ne | `beforeSave`, `afterSave`, `stateChanged`, `beforeDelete`; default všechny |
| `attachmentGuards` | object[] | Ne | Ne | Ochrana příloh záznamu před změnou (viz níže) |
| `attachmentGuards[].table` | string | Ano | Ne | ID cílové tabulky |
| `attachmentGuards[].class` | string | Ano | Ne | FQCN guardu (implements `AttachmentGuard`) |
| `documentLockProviders` | object[] | Ne | Ne | Zámek záznamů cizí tabulky — providery důvodů (viz níže) |
| `documentLockProviders[].table` | string | Ano | Ne | ID cílové tabulky |
| `documentLockProviders[].class` | string | Ano | Ne | FQCN providera (implements `DocumentLockProvider`) |
| `journalEventHandlers` | object[] | Ne | Ne | Hooky na (pře)zápis účetního deníku (viz níže) |
| `journalEventHandlers[].class` | string | Ano | Ne | FQCN handleru (implements `JournalEventHandler`) |
| `journalEventHandlers[].events` | string[] | Ne | Ne | `journalWritten`; default všechny |
| `openItemLookup` | string | Ne | Ne | FQCN poskytovatele dohledání otevřeného předpisu (implements `OpenItemLookup`); jeden per DS (viz níže) |
| `journalContributors` | string[] | Ne | Ne | FQCN contributorů deníku (implements `JournalContributor`) — příspěvky do deníku zdroje před zápisem; víc modulů smí přispívat (viz níže) |
| `journalDimensions` | object[] | Ne | Ano (`name`) | Analytické dimenze deníku: `id`, `rowColumn`, `journalColumn`, `table`, `name` povinné, `headColumn`, `rowFlag`, `forms` volitelné (přirozený klíč pro výměnný formát říká `exchangeKey` v definici cílové tabulky, ne dimenze — #166 D8). Standardní dimenze jádra (#110 D20): sloupce leží v definicích `docs_core_heads`, `docs_core_rows` a `economy_accounting_journal`, deklaraci nese `economy.accounting`; `ConfigCompiler` je skládá do cfgItem `core.accounting.journalDimensions` (`docs/accounting.md` §6 Dimenze deníku) |
| `sendPurposes` | object[] | Ne | Ano (`name`) | Účely odesílání: `id`, `name` povinné, `order` volitelné (default 1000). `ConfigCompiler` je skládá do cfgItem `base.persons.sendPurposes` (viz níže) |
| `recordSenderProviders` | object[] | Ne | Ne | Odesílatel podle záznamu (#90 D39): `{table, class}`, třída implementuje `RecordSenderProvider`. Jeden poskytovatel na tabulku — druhá registrace téže tabulky je chyba. Čte `RecordSenderProviderLoader`, ptá se `SenderResolver` (`docs/mail/outbound.md`) |
| `mailOutboxListeners` | object[] | Ne | Ne | Posluchač výsledku transportu odchozí pošty: `{prefix, class}` — `prefix` je začátek `origin_ref` zpráv, které modul do fronty zařazuje, třída implementuje `OutboxOriginListener`, leží v namespace modulu a vytváří se `new $class($db)` (jediný povinný argument konstruktoru je `DataSourceConnection`). Jeden posluchač na prefix — stejný prefix v druhém aktivním modulu je chyba při skládání služby. Čte a registruje `Core\Mail\OutboxListeners` z `MailServiceFactory` jen pro aktivní moduly zdroje dat; pravidla nad stromem `OutboxListeners::violations()` (`docs/mail/outbound.md` → Posluchač výsledku transportu) |
| `accountingRuleConditions` | object[] | Ne | Ano (`name`) | Podmínky pravidel účtování (#197 U10): `{id, ruleColumn, source, priority, table \| cfgItem, name}`, volitelně `lookup` (jen u `table`) a `labelField` (jen u `cfgItem`). `ConfigCompiler` je skládá do cfgItem `economy.accounting.ruleConditions` seřazený podle priority (viz níže, `docs/accounting.md` § 5a) |
| `periodicInvoicingSources` | object[] | Ne | Ne | Zdroje periodické fakturace (#175 D3): `{id, class}`, třída implementuje `PeriodicInvoicingSource`. `ConfigCompiler` je skládá do cfgItem `economy.periodicInvoicing.sources`; instance staví `InvoicingSources::fromConfig` (viz níže) |
| `periodicInvoicingContributors` | object[] | Ne | Ano (`name`) | Přispěvatelé obsahu faktury periodické fakturace, společní pro všechny zdroje (#110 D7, D10; #175 D5): `id`, `class`, `name` povinné. `ConfigCompiler` je skládá do cfgItem `economy.periodicInvoicing.contributors` (id → název, třída); instance staví `InvoiceContributorRegistry::fromConfig` (viz níže) |
| `importConnectors` | object[] | Ne | Ne | Konektory cizích systémů pro převod dat (#185 U1): `{id, class}`, `id` = druh zdroje (`source.kind` balíku surové vrstvy), třída implementuje `ImportConnector` doplňku `imports.core`. `ConfigCompiler` je skládá do cfgItem `core.imports.connectors`; instance staví `ImportConnectors::fromConfig` (viz níže) |
| `importPlanSteps` | object[] | Ne | Ne | Kroky, které modul přidává do plánu převodu dat (#185 D125): krok ve tvaru kroků plánu doplňku `imports.core` (`id`, `order`, `name`, `requires`, `areas`). Jádro kontroluje jen obálku; `ConfigCompiler` je skládá do cfgItem `core.imports.planSteps` (seznam, každý krok s polem `module`), pravidla plánu patří doplňku (viz níže) |
| `importRecordFormats` | object[] | Ne | Ne | Formáty oblastí záznamů převodu dat (#185 D126): `{id, class}`, `id` = id výměnného formátu (`shpd.<oblast>.<název>.v<N>`), třída implementuje `RecordFormat` z `core.exchange`. `ConfigCompiler` je skládá do cfgItem `core.imports.recordFormats`; instance staví registr doplňku `imports.core` (viz níže) |
| `datasetSections` | object[] | Ne | Ne | Sekce datové sady, které modul přidává (#224 U4): `{id, class}`, `id` = jméno složky sekce v sadě (`[a-z][a-zA-Z0-9]*`, jedinečné napříč moduly, ne sekce jádra sad ani `expected`), třída implementuje `DatasetSection` z `core.exchange`. Čte se z definic modulů, ne z kompilované konfigurace (viz níže) |
| `importTransports` | object[] | Ne | Ne | Druhy přenosu snímku cizího systému do surové vrstvy (#185 D50): `{id, class}`, `id` = druh přenosu, třída implementuje `ImportTransport` doplňku `imports.core`. `ConfigCompiler` je skládá do cfgItem `core.imports.transports`; instance staví `ImportTransports::fromConfig` (viz níže) |
| `hostingAddressKeyOwners` | object[] | Ne | Ne | Vlastníci adresních klíčů hostingu (#191 D29): `{id, class}`, třída implementuje `AddressKeyOwner` modulu `hosting.core`. `ConfigCompiler` je skládá do cfgItem `hosting.core.addressKeyOwners`; instance staví `AddressKeyOwners::fromConfig` (viz níže) |
| `hostingMailLookupSources` | object[] | Ne | Ne | Zdroje záznamů lookupu mail-routeru (#191 D30): `{id, class}`, třída implementuje `MailLookupSource` modulu `hosting.core`. `ConfigCompiler` je skládá do cfgItem `hosting.core.mailLookupSources`; instance staví `MailLookupSources::fromConfig` (viz níže) |
| `overviewBlocks` | object[] | Ne | Ne | Bloky Přehledu firmy (#120): `id`, `section`, `class` povinné, `order` volitelné (default 1000). `ConfigCompiler` je skládá do cfgItem `core.overview.blocks` (seřazeno `[order, id]`); instance staví `OverviewBlockRegistry::fromConfig` (viz níže, `docs/overview.md`) |
| `statusItems` | object[] | Ne | Ne | Poskytovatelé položek stavového řádku (#128 D6): `id`, `class` povinné, `order` volitelné (default 1000). `ConfigCompiler` je skládá do cfgItem `core.status.providers` (seřazeno `[order, id]`); instance staví `StatusItemRegistry::fromConfig` (viz níže) |
| `aiFunctions` | object[] | Ne | Ano (`name`, `description`) | AI funkce modulu (#85 D36): `id` (`oblast.nazev`), `name`, `tier` (`fast` / `balanced` / `strong`), `defaults.maxTokens` povinné; `defaults.temperature`, `requires` (`tools`, `pdf`), `description` volitelné. `ConfigCompiler` je skládá do cfgItem `core.ai.functions`; čte `AiFunctionRegistry`, volání skládá `AiFunctionResolver` (viz níže, `docs/ai.md` §5.3) |
| `commands` | string[] | Ne | Ne | Příkazy `shpd-ds`, které patří jen tomuto modulu (#172 D2): FQCN tříd odvozených od `Symfony\Component\Console\Command\Command` v namespace `Shipard\Module\<Skupina>\<Modul>\Command\` (viz níže) |
| `serverCommands` | string[] | Ne | Ne | Příkazy `shpd-server` modulu — stejný tvar jako `commands` (viz níže) |
| `cronJobs` | object[] | Ne | Ne | Úlohy cronu modulu (#172 D6, viz níže) |
| `cronJobs[].command` | string | Ano | Ne | Jméno příkazu z `commands` téhož modulu, případně s volbami oddělenými mezerou (`mail-preprocess --sweep`) |
| `cronJobs[].slot` | string | Ano | Ne | Slot cronu: `minute`, `two-minutes`, `five-minutes`, `daily`, `weekly` (`CronProvisioner::SLOTS`) |
| `cronJobs[].order` | int | Ne | Ne | Pořadí ve slotu, výchozí 500; řadí se `order` vzestupně, pak id modulu, pak pořadí deklarace |
| `cronJobs[].states` | string[] | Ne | Ne | Lifecycle stavy zdroje dat (`active`, `read_only`, `suspended`, `pending_deletion`), ve kterých úloha běží; výchozí `["active"]` |
| `serverConfig` | object[] | Ne | Ne | Sekce `/etc/shipard/server.json`, které čte jen kód tohoto modulu (#172 D7, D10, viz níže) |
| `serverConfig[].key` | string | Ano | Ne | Cesta sekce — segmenty `[a-z][a-zA-Z0-9]*` oddělené tečkou (`exchangeRates`, `ai.analysis`) |
| `serverConfig[].class` | string | Ano | Ne | FQCN třídy v namespace modulu, která sekci načte a zkontroluje (implements `ServerConfigSection`) |
| `detailExtensions` | object[] | Ne | Ne | Taby a štítky detailu záznamu cizí tabulky (#172 D16, viz níže): `{table, class, order?}`, třída implementuje `Shipard\Core\Viewer\DetailExtension` |
| `formTabs` | object[] | Ne | Ne | Záložka formuláře cizí tabulky (#172 D17, viz níže): `{table, class, order?}`, třída dědí `Shipard\Core\Form\ModuleFormTab` |
| `rowDecorators` | object[] | Ne | Ne | Štítky řádku seznamu a stromu cizí tabulky (#172 D18, #187, viz níže): `{table, class, order?}`, třída implementuje `Shipard\Core\Viewer\RowDecorator` |
| `attachmentGroups` | object[] | Ne | Ne | Skupiny příloh záznamu pro detail a náhled ve formuláři (#202 U7, viz níže): `{table, class, order?}`, třída implementuje `Shipard\Core\Viewer\Detail\AttachmentGroupProvider` |
| `recordActions` | object[] | Ne | Ne | Akce záznamu s obsluhou v modulu (#172 D12–D15, viz níže): `{id, table, class, admin?, order?}`, třída implementuje `Shipard\Core\RecordAction\RecordAction` |
| `pages` | object[] | Ne | Ano (`name`) | Stránky modulu skládané serverem (#194 D1–D5, viz níže): `{id, name, icon?, navSection, navOrder?, adminOnly?, class}`, třída implementuje `Shipard\Core\Page\ContentPage`. `ConfigCompiler` je skládá do cfgItem `core.pages` (klíč = globální id `<id modulu>.<id>`) |
| `miniApps` | object[] | Ne | Ano (`name`) | Miniaplikace modulu — rozhraní na celou obrazovku mimo hlavní aplikaci (#184, viz níže): `{id, name, icon?, component, api?, adminOnly?, navSection?, navOrder?}`, třída `api` implementuje `Shipard\Core\MiniApp\MiniAppApi`. `ConfigCompiler` je skládá do cfgItem `core.miniApps` (klíč = id miniaplikace, jedinečné napříč moduly) |
| `provisioners` | object[] | Ne | Ne | Výchozí data modulu zakládaná v `ds-upgrade` (#174 D28, viz níže): `{class, order?}`, třída implementuje `Shipard\Core\Module\ModuleProvisioner` |
| `disableChecks` | object[] | Ne | Ne | Kontroly před vypnutím modulu (#178 D10, viz níže): `{class, order?}`, třída implementuje `Shipard\Core\Module\ModuleDisableCheck` |
| `goLiveHandlers` | object[] | Ne | Ne | Handlery přechodu zdroje dat do ostrého provozu (#56 D13, viz níže): `{class, order?}`, třída implementuje `Shipard\Core\DataSource\GoLiveHandler` |

### Pole `commands`, `serverCommands` a `cronJobs`

Co patří jen modulu, žije v modulu (#172 D1): příkaz CLI i úloha cronu se
deklarují v `module.jsonc`, třídy leží v `modules/<skupina>/<modul>/src/Command/`.
Jádro nese mechanismus (registraci, dispatcher) a příkazy společné všem
zdrojům dat.

```jsonc
"commands": [
    "Shipard\\Module\\Economy\\Vat\\Command\\VatPeriodsEnsureCommand"
],
"serverCommands": [],
"cronJobs": [
    {"command": "vat-periods-ensure", "slot": "daily"}
    // volitelně: "order": 500 (výchozí), "states": ["active"] (výchozí)
]
```

- **`commands`** — příkazy `shpd-ds`. Třída je `Command` z Symfony Console,
  jde vytvořit bez argumentů a leží v namespace
  `Shipard\Module\<Skupina>\<Modul>\Command\`.
- **`serverCommands`** — příkazy `shpd-server`, stejná pravidla.
- **`cronJobs`** — `command` je jméno příkazu z `commands` **téhož** modulu,
  volby se oddělují mezerou; `slot` je jeden ze slotů cronu; `order` určuje
  pořadí ve slotu (úloha, která má běžet až po ostatních, dostane vyšší
  číslo); `states` říká, ve kterých stavech zdroje dat úloha běží — bez pole
  jen v `active` (fail-closed, `docs/ds-state.md`).

Tvar deklarace hlídá `ModuleDefinition::fromArray()` — špatný typ, neznámý
slot, neznámý stav, `order` jiného typu než celé číslo, prázdný `command`
nebo neznámý klíč úlohy je chyba při načtení modulu. Třídy se při načtení
nenačítají. Co potřebuje vidět třídy nebo víc modulů najednou, hlídá
`ModuleCommandRules` testem nad celým stromem `modules/`:

- každá třída existuje, je `Command` a leží v namespace svého modulu;
- jména příkazů (i aliasy) jsou unikátní v rámci binárky — mezi moduly
  navzájem i proti příkazům jádra;
- první slovo `cronJobs[].command` je příkaz z `commands` téhož modulu
  a tentýž řetězec příkazu není ve slotu dvakrát.

### Pole `serverConfig`

Sekce `/etc/shipard/server.json` patří tam, kde žije kód, který ji čte
(#172 D7, D10). Co čte jádro (databáze, režim, logy, `mail`, `render`,
`devAi`, `hosting`), má typovaný getter v `ServerConfig`. Co čte jen modul,
modul deklaruje a načte si sám — `ServerConfig` mu dává jen surová data.

```jsonc
"serverConfig": [
    {
        "key": "exchangeRates",
        "class": "Shipard\\Module\\Economy\\ExchangeRates\\ExchangeRatesServerConfig"
    }
]
```

- **`key`** — cesta sekce v `server.json`: segmenty `[a-z][a-zA-Z0-9]*`
  oddělené tečkou. Jednosegmentová cesta je klíč nejvyšší úrovně
  (`exchangeRates`), vícesegmentová vnořený objekt (`ai.analysis` =
  `{"ai": {"analysis": {…}}}`). Modul smí deklarovat víc sekcí.
- **`class`** — třída modulu, která implementuje
  `Shipard\Core\Config\ServerConfigSection`:

  ```php
  public static function key(): string;                                   // tatáž cesta jako v deklaraci
  public static function fromServerConfig(ServerConfig $config): static;  // načte a zkontroluje
  ```

  Sekci čte přes `ServerConfig::getSection(string $path): mixed` — surová
  hodnota na cestě, `null`, když cesta chybí (i když segment uprostřed
  není objekt). Typ hodnoty, výchozí stav a chybové hlášky jsou věc třídy;
  `ServerConfig` dostává celý, aby mohla číst i režim serveru. Chybná
  sekce vyhazuje `\RuntimeException` **při `fromServerConfig()`**, ne při
  `ServerConfig::load()` — chybná sekce jednoho modulu nesmí rozbít
  načtení konfigurace ostatním.

Kód modulu pak nevolá getter `ServerConfig`, ale třídu sekce:

```php
$url = ExchangeRatesServerConfig::fromServerConfig($serverConfig)->serviceUrl();
```

Tvar deklarace hlídá `ModuleDefinition::fromArray()` — špatný typ, neznámý
klíč položky, cesta mimo vzor nebo prázdná třída je chyba při načtení
modulu. Ostatní hlídá `ModuleServerConfigRules` testem nad celým stromem
`modules/`:

- třída existuje, implementuje `ServerConfigSection`, leží v namespace
  svého modulu (`Shipard\Module\<Skupina>\<Modul>\`, kdekoli pod ním)
  a její `key()` se shoduje s deklarací;
- žádné dvě deklarace nekolidují — stejná cesta, nebo jedna je prefixem
  druhé **po segmentech**: `ai` × `ai.analysis` kolidují, `ai.analysis`
  × `ai.chat` ne (sekci tak čte vždy právě jedna třída);
- první segment cesty není klíč, který čte jádro
  (`ServerConfig::CORE_KEYS` — `host`, `port`, `admin_user`,
  `admin_password`, `mode`, `domainsFile`, `dataSources`, `logFile`,
  `logLevel`, `extraModulesPath`, `mail`, `render`, `devAi`, `hosting`).

Neznámé klíče v `server.json` se tolerují: sekce neaktivního nebo
odebraného modulu načtení konfigurace nerozbije a nikdo ji nečte.

### Pole `detailExtensions`, `formTabs` a `rowDecorators`

Body rozšíření v UI tabulky, kterou modul nevlastní (#172 D16–D19). Modul
(typicky doplněk) jimi přispívá do detailu záznamu, do formuláře a do
seznamu a stromu, aniž by viewer nebo formulář jádra o modulu věděl — a bez změny
frontendu: všechno jde existujícími kontrakty.

```jsonc
"detailExtensions": [
    {"table": "docs_core_heads", "class": "Shipard\\Module\\Economy\\SalesRegistration\\DocDetailExtension"}
],
"formTabs": [
    {"table": "docs_core_heads", "class": "Shipard\\Module\\Economy\\SalesRegistration\\DocFormTab", "order": 500}
],
"rowDecorators": [
    {"table": "docs_core_heads", "class": "Shipard\\Module\\Economy\\SalesRegistration\\DocRowDecorator"}
]
```

| Pole | Co přidává | Třída |
|------|------------|-------|
| `detailExtensions` | taby (sdílené typy obsahu) a štítky hlavičky detailu, za taby a štítky vieweru | implementuje `Shipard\Core\Viewer\DetailExtension` — `tabs()`, `badges()` |
| `formTabs` | celou záložku se sloupci tabulky na konec formuláře; ukládá se běžným uložením | dědí `Shipard\Core\Form\ModuleFormTab` — `build()`, `null` = bez záložky |
| `rowDecorators` | spany na konec pole `t2` řádku seznamu (layout `list`) a na konec stromové buňky řádku stromu (layout `tree`, #187); grid štítky nemá | implementuje `Shipard\Core\Viewer\RowDecorator` — `decorate()`, jedno volání na odpověď: stránka řádků v seznamu, celý strom včetně předků v kontextu ve stromu |

Položka je `{table, class, order?}`:

- **`table`** — tabulka, do které modul přispívá: vlastní, nebo tabulka
  modulu, na kterém modul (tranzitivně) závisí. Sloupce, které záložka
  formuláře edituje, tabulce přidá týž modul přes `extensions`.
- **`class`** — třída v namespace modulu
  (`Shipard\Module\<Skupina>\<Modul>\`, kdekoli pod ním). Vzniká **bez
  argumentů konstruktoru**; kontext dostává v parametru metody.
- **`order`** — celé číslo, výchozí 500. Pořadí poskytovatelů: `order`
  vzestupně, pak id modulu, pak pořadí deklarace.

**Kontext** je jeden objekt pro všechny tři druhy —
`Shipard\Core\Module\ModuleExtensionContext`: `table`, `tableDef` (definice
tabulky včetně sloupců z rozšíření), `db` (`DataSourceConnection`), `config`
(`ConfigRuntime`), `dsConfig` (`DataSourceConfig`) a `language`.

**Jen aktivní moduly.** Registrace se čtou z modulů zapnutých ve zdroji dat
— `ModuleUiExtensions::fromModules()` nad týmž `ModuleResolver::resolve`
jako viewery a formuláře (`ViewerLoader`, `FormLoader`). Rozšíření
vypnutého doplňku tak ve zdroji dat neexistuje.

**Izolace poskytovatele.** Výjimka z poskytovatele, chybějící třída, třída
bez správného rozhraní i výsledek mimo kontrakt se zaloguje
(`ErrorLogger::error` „Module UI extension failed“ s id modulu, třídou,
tabulkou a druhem rozšíření) a poskytovatel se přeskočí — detail, formulář
i seznam se vykreslí bez něj. Jediné místo izolace je
`ModuleUiExtensions::call()`.

**Polymorfní tabulky.** Registrace je per tabulka (`docs_core_heads` pro
všechny typy dokladů). Jestli se rozšíření záznamu týká — typ dokladu,
stav —, rozhoduje poskytovatel sám a vrátí prázdný výsledek (`[]`, u
záložky `null`).

Příklad výše je ilustrační (taby a štítky na dokladu přinese fáze 3
evidence tržeb). První skutečná záložka z modulu je
`Series\SeriesUnitFormTab` doplňku `economy.salesRegistration` — select
evidenční jednotky ve formuláři číselné řady nad sloupcem z rozšíření
`extensions/docs_core_number_series.jsonc`; lookup záložka z modulu nést
nesmí, nabídku proto skládá z databáze sama.

Co přesně každý druh smí vrátit a kde se výsledek přidá:
[frontend.md](frontend.md) → Formát detail panelu (taby a štítky z modulů)
a Formát řádku (štítky řádku z modulů), [edit-forms.md](edit-forms.md)
kap. 27 (záložka formuláře z modulu).

Tvar deklarace hlídá `ModuleDefinition::fromArray()` — špatný typ, neznámý
klíč položky, chybějící tabulka nebo třída a `order` jiného typu než celé
číslo je chyba při načtení modulu. Ostatní hlídá `ModuleUiExtensionRules`
testem nad celým stromem `modules/`:

- třída existuje, implementuje rozhraní svého druhu, jde vytvořit bez
  argumentů konstruktoru a leží v namespace svého modulu **nebo modulu, na
  kterém modul tranzitivně závisí** (#175) — společnou třídu tak modul
  deklaruje nad svou tabulkou (akce periodické fakturace: třídy enginu
  `economy.periodicInvoicing`, deklarace u zdroje). Třída modulu, na
  kterém deklarující modul nezávisí, je dál porušení;
- tabulka je vlastní tabulka modulu nebo tabulka modulu, na kterém modul
  tranzitivně závisí;
- tatáž třída není pro tabulku v jednom druhu registrovaná dvakrát.

### Pole `attachmentGroups`

Přílohy, které k záznamu patří, ale nejsou jeho vlastní — a vlastní
přílohy, které se ukazovat nemají (#202 D165, U7). Pátý druh rozšíření UI:
položka `{table, class, order?}`, kontext, aktivní moduly, izolace
poskytovatele i pravidla nad stromem jsou stejné jako u `detailExtensions`
(předchozí sekce).

```jsonc
"attachmentGroups": [
    {"table": "docs_core_heads", "class": "Shipard\\Module\\Docs\\Core\\DocSourceMailAttachmentGroups"}
]
```

Třída implementuje `Shipard\Core\Viewer\Detail\AttachmentGroupProvider`:

| Metoda | Vrací |
|--------|-------|
| `groups(string $table, int $recordId, ModuleExtensionContext $context)` | skupiny **před** vlastními přílohami záznamu, v pořadí kreslení — `kind` (neprázdný text, např. `mail`), `attachments` (položky jako `RecordAttachments::item()`) a údaje nadpisu podle druhu; tvar v [frontend.md](frontend.md) → `detail.attachments` |
| `excludedAttachmentIds(…)` | id vlastních příloh záznamu, které do skupiny `record` nepatří |

**Skládá je jedna služba** —
`Core\Viewer\Detail\RecordAttachmentSection::forRecord()`: skupiny
poskytovatelů v pořadí registru (`order` → id modulu → deklarace), pak
skupina `record` s vlastními přílohami bez vyloučených; prázdná skupina se
nevrací. Volají ji builder detailu (`detail.attachments.groups`)
i endpoint náhledu ve formuláři (`GET /_ui/form/{table}/attachment-preview/{id}`,
[edit-forms.md](edit-forms.md) kap. 29) — detail a formulář proto ukazují
tytéž přílohy a nový zdroj příloh se přidává jen registrací.

Registrace je per tabulka; jestli se záznamu týká, rozhoduje poskytovatel
sám a vrátí `[]`. Výsledek mimo kontrakt (skupina bez `kind`, příloha bez
celočíselného `id`, vyloučené id jiného typu) je selhání poskytovatele jako
výjimka: zaloguje se a poskytovatel se přeskočí **celý** — skupiny i jeho
vyloučení; ostatní skupiny a vlastní přílohy se ukážou.

Dnešní poskytovatelé:

| Modul | Tabulka | Co dává |
|-------|---------|---------|
| `docs.core` | `docs_core_heads` | `DocSourceMailAttachmentGroups` — přílohy zdrojové zprávy došlé pošty u dokladu, který z ní vznikl (skupina `mail` s kódem zprávy a datem přijetí; bez původního `.eml`) |
| `core.mail` | `core_mail_incoming_messages` | `IncomingMessageAttachmentGroups` — žádnou skupinu, jen vyloučí původní `.eml` zprávy z jejích vlastních příloh |

Viewer háček na skupiny příloh nemá (někdejší
`TableViewer::detailAttachmentGroups()` zanikl) — kdo chce k záznamu přidat
přílohy odjinud, registruje poskytovatele.

### Pole `recordActions`

Akce záznamu s obsluhou v modulu (#172 D12–D15, D19) — tlačítko v detailu
záznamu tabulky, kterou modul vlastní i nevlastní. Modul řekne, kdy je akce
dostupná, jak vypadá (popisek, potvrzení, nepovinný dialog) a co udělá;
jádro má pro všechny akce **jeden endpoint, jednu obsluhu ve frontendu
a jeden obecný dialog**. Nová akce detailu se už nepřidává do pevného
seznamu id ve `Viewer.svelte` — jde jen touto cestou.

```jsonc
"recordActions": [
    {
        "id": "uploadCertificate",
        "table": "economy_sales_registration_registrations",
        "class": "Shipard\\Module\\Economy\\SalesRegistration\\Actions\\UploadCertificateAction",
        "admin": true,      // volitelné, výchozí false — jen pro správce
        "order": 500        // volitelné, výchozí 500
    }
]
```

- **`id`** — `[a-z][a-zA-Z0-9]*`, jedinečné v modulu. **Globální id akce**
  je `<id modulu>.<id>` (`economy.salesRegistration.uploadCertificate`) —
  jde do detailu (`detail.actions[].id`) i do URL endpointu.
- **`table`**, **`class`**, **`order`** — jako u `detailExtensions`: tabulka
  vlastní nebo modulu, na kterém modul závisí; třída v namespace modulu bez
  argumentů konstruktoru; pořadí `order`, id modulu, deklarace.
- **`admin`** — akci vidí a smí provést jen správce.

Akce jsou čtvrtým druhem registru `ModuleUiExtensions`: platí pro ně totéž
načtení **jen z aktivních modulů**, tatáž izolace (`call()`) a pravidla
`ModuleUiExtensionRules` (navíc jedinečné `id` v modulu).

**Rozhraní** `Shipard\Core\RecordAction\RecordAction`:

```php
public function available(string $table, array $record, RecordActionContext $context): bool;
public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor;
public function execute(string $table, array $record, RecordActionInput $input, RecordActionContext $context): RecordActionResult;
```

- **`available()`** — volá se při každém vykreslení detailu (má být levná)
  a znovu těsně před provedením. Registrace je per tabulka; jestli se akce
  záznamu týká (typ dokladu, stav, zámek), rozhoduje tady.
- **`describe()`** — `RecordActionDescriptor`: popisek, varianta (`primary`
  / `secondary` / `danger`), volitelně ikona (klíč z `icons.js`), text
  potvrzení, nebo dialog (`RecordActionDialog`: titulek, úvodní text,
  popisek tlačítka, pole). Texty z katalogu modulu přes `CatalogText`
  v jazyce `$context->language`. Akce s dialogem se potvrzuje odesláním
  dialogu — `confirm` a dialog zároveň nejdou.
- **`execute()`** — vrací `RecordActionResult` (`message` + `level`
  `success` / `info` / `warning`). Chybu vstupu, kterou pozná až akce
  (heslo nesedí k certifikátu), hlásí `RecordActionValidationException`
  s chybami polí; klíč `_form` je chyba bez vazby na pole. Jiná výjimka je
  chyba serveru. Transakci si řídí akce sama.

**Obsah výsledku** (#220 D7). Výsledek smí nést seznam bloků sdíleného
obsahu (`DetailContent::SHARED_TYPES`, stejné bloky jako detail a stránka
modulu) — `RecordActionResult::success($zpráva)->withContent([...])` nebo
argument `content`. Frontend pak výsledek **neoznámí**, ale ukáže v okně:
titulek je popisek akce, zpráva hláška podle úrovně, pod ní bloky (blok
`code` s `copy: true` má tlačítko Kopírovat) a tlačítko Zavřít. Je to
místo pro to, co se ukazuje jednou — odkaz pozvánky, vygenerovaný klíč:

- obsah drží jen okno, po zavření zmizí; frontend ho neukládá a server ho
  **neloguje** (do logu jde z výsledku jen úroveň, zpráva ne);
- blok mimo kontrakt (typ vázaný na viewer, `code.copy` jiné než boolean)
  je **výjimka při složení výsledku**, tedy 500 `RECORD_ACTION_FAILED` —
  obsah se nikdy tiše nezahodí. Text výjimky obsah bloku nenese;
- blok `actions` do výsledku nepatří — výsledek další akci nespouští;
- výsledek bez obsahu se chová jako dřív (oznámení).

**Záznam je holý řádek tabulky** (`SELECT *` podle id, včetně sloupců
z rozšíření) — stejný v detailu i při provedení, bez JOINů vieweru:
endpoint viewer nemá a `available()` musí pokaždé vidět totéž.

**Kontext** `RecordActionContext` rozšiřuje `ModuleExtensionContext`
o `userId`, `isAdmin` a `serverConfig` — sekci `server.json` modulu čte
akce přes `ServerConfig::getSection()` a svou třídu `ServerConfigSection`.
Pro akce, které zakládají nebo mění doklady, nese navíc nepovinné
`documents` (`DocumentRegistry`), `tables` (definice tabulek zdroje dat)
a `dispatcher` (`DocumentEventDispatcher`) — z nich akce složí ukládací
služby (`DocumentApplier::create()`, #175 U3). Vyplňuje je endpoint akce
při provedení; při vykreslení detailu jsou prázdné, takže `available()`
a `describe()` na nich nesmí záviset.

Totéž platí pro **`baseUrl`** (#220 D7) — základní adresu zdroje dat, jak
ji vidí prohlížeč (`Api\RequestBaseUrl`: schéma a host požadavku, při
adresování cestou i `/<ID>`; bez lomítka na konci). Akce, která skládá
odkaz do aplikace, ho bere odtud — jádro akcí `Request` nezná. Vyplňuje ho
jen endpoint akce; v detailu vieweru a na stránce modulu je `null`.

**Pole dialogu** (D13) vznikají továrnami `RecordActionField`:

| Továrna | Hodnota v `RecordActionInput` | Volby |
|---------|-------------------------------|-------|
| `text()`, `textarea()` | `string`, nevyplněné `null` | `required`, `default`, `hint` |
| `password()` | `string` bez ořezu | `required`, `hint`; bez výchozí hodnoty |
| `number()` | `int\|float` | `min`, `max`, `step` |
| `date()`, `datetime()` | `\DateTimeImmutable` (místní čas serveru) | `default: "now"` = okamžik otevření dialogu (doplní frontend) |
| `checkbox()` | `bool` | `default` |
| `select()` | hodnota z nabídky v deklarovaném typu | `options` `[{value, label, description?}]` — pevná nabídka; `description` je věta pod volbou (kreslí se u `radio()`) |
| `file()` | `RecordActionInput::file()` → `RecordActionFile` | `maxBytes` povinné (strop 10 MB), `accept`; jeden soubor |
| `lookup()` | `RecordActionInput::int()` — id vybraného záznamu (celé kladné číslo) | `table` (tabulka s registrovaným lookupem), `filter` (jako u pole formuláře), `default` + `resolved` (`{primary, secondary?}` předvyplněné hodnoty); hledá týž `TableLookup` jako formulář (#225 D9) |
| `notice()` | — (jen text) | |

Pole jde doplnit metodami (#225 D1): `inGroup(název)` — pole pod společným
nadpisem (pole téže skupiny jdou za sebou), `indented()` — odsazené pod
předchozím polem, `withMeta(text)` — tlumený text vpravo od pole,
`segmented()` — `select` jako přepínač, `radio()` — `select` jako řádky
voleb pod sebou, každá s nepovinnou větou `description` (#225 D12; pro
volbu, u které má být vidět, co udělá — obojí jen u `select`),
a `disabledWith(hodnota, důvod)` —
pole je vidět, ale změnit nejde, platí hodnota serveru a důvod se ukáže
u pole.

Tvar pole i popisu hlídají konstruktory — pole mimo kontrakt je výjimka
z `describe()`, tedy vynechaná akce. **Heslo a soubor jdou jen do
`execute()`**: jádro je neloguje a nevrací. Soubor je dočasná cesta
(`RecordActionFile::$path`), kterou PHP po požadavku smaže — co chce akce
zachovat, uloží si sama; `mimeType` je z obsahu, ne z hlavičky prohlížeče.

**Oprávnění a provoz** (D15): přístup k tabulce jako u vieweru
(`TableAccessGuard`), `admin: true` jen pro správce. Akce je mutace — ve
zdroji dat jen pro čtení ji `ReadOnlyPolicy` odmítne 403. **Zámky záznamu
(`documentLockProviders`) endpoint neuplatňuje**: jestli akce smí běžet nad
zamčeným nebo potvrzeným záznamem, rozhodují `available()` a `execute()`
(Kontaktní platba nad dokladem V pořádku je záměr). Každý pokus jde do
logu `ErrorLogger::info('Record action')` — uživatel, akce, tabulka,
záznam, výsledek; hodnoty polí nikdy.

**Potvrzení před odesláním** (#225 D23, `tasks/import-dialog-confirm.md`).
Dialog smí nést potvrzení — `new RecordActionDialog(…, confirm: new
RecordActionConfirm(jméno, titulek, text, řádky, popisek tlačítka))`,
v popisu `dialog.confirm`. Tlačítko odeslání pak nejdřív otevře okno
s titulkem, textem a řádky (co přesně se stane) a dialog se odešle až po
potvrzení; **Zrušit** se vrací k rozepsaným hodnotám. Je pro změnu, která
něco zahodí — **zaškrtávací pole na konci dlouhého dialogu k tomu
nepoužívej**, člověk ho nevidí.

- Frontend po potvrzení pošle **jméno potvrzení vedle hodnot** (`confirm`
  v těle požadavku) a akce se ptá `RecordActionInput::confirmed(jméno)`.
  Platí jen jméno, které nese popis složený pro poslané hodnoty —
  u živého dialogu tedy `describeFor()` těch hodnot.
- **Pravidlo drží akce**, jádro nic nevynucuje: bez platného potvrzení
  vrátí `execute()` chybu dialogu (`RecordActionValidationException::form()`).
- Jméno má nést **otisk toho, co potvrzení kryje** (`confirm_<otisk>`,
  tvar id pole, nesmí se shodovat s polem dialogu): jiná změna = jiné
  jméno. Když se stav mezi otevřením okna a odesláním změní, akce
  potvrzení staré změny odmítne, živý dialog si řekne o nový popis
  a s jiným jménem se zeptá znovu — s novým textem.
- Krátký dialog s jedním výslovným „rozumím“ smí zaškrtávátko mít dál
  (Přestavět z rozhodnutí, Začít od začátku) — chyba u něj je vidět
  a dialog na ni odroluje (`docs/frontend.md` → Akce detailu).

První uživatel je průvodce rozsahem převodu (`imports.core.scope`).

**Živý dialog** (#225 D1, `tasks/import-scope-wizard.md`). Akce, jejíž
dialog závisí na tom, co uživatel právě vyplnil (které pole je vidět,
které je zakázané, co se stane), implementuje
`Shipard\Core\RecordAction\LiveRecordAction` — `RecordAction` s metodou
navíc:

```php
public function describeFor(string $table, array $record, array $values, RecordActionContext $context): RecordActionDescriptor;
```

- **Závislosti počítá jen server.** Frontend při každé změně pole pošle
  rozepsané hodnoty na `POST /_ui/record-action/{table}/{id}/{akce}/describe`
  a dialog překreslí podle odpovědi — žádné pravidlo akce se ve frontendu
  nepíše podruhé. Popis v detailu nese `dialog.live: true`.
- `describeFor()` **nic nezapisuje** a běží při každé změně, má být levná.
  `$values` jsou hodnoty z prohlížeče podle id pole — skaláry a `null`,
  nezvalidované a nepřetypované (i pro pole, které dialog nemá); akce je
  čte shovívavě a nesmysl bere jako výchozí hodnotu. Heslo ani soubor mezi
  nimi nejsou.
- **Provedení** skládá popis znovu přes `describeFor()` s poslanými
  hodnotami a vstup validuje proti němu: pole, které dialog pro tyto
  hodnoty nemá, akce nedostane, a u zakázaného pole platí hodnota serveru.
- Dialog (`RecordActionDialog`) má pro živé akce další klíče: `size:
  "wide"` (široký dialog — pole vlevo, obsah vpravo), `side` (bloky
  sdíleného obsahu vedle polí, bez `actions`; kontrola je jednou
  v `RecordActionContent`, stejně jako u obsahu výsledku; v úzkém dialogu
  se kreslí pod poli), `deferred`
  (popis v detailu je jen zástupný — titulek a velikost — a skutečný si
  dialog vyžádá voláním `describe` při otevření; pro akci, jejíž popis
  něco stojí, aby ho detail a stránka neplatily při každém vykreslení)
  a `submitDisabled` (s rozepsanými hodnotami odeslat nejde — tlačítko je
  zakázané; **akce týž stav odmítne i při provedení**, příznak je jen
  pohodlí dialogu). Potvrzení před odesláním (`confirm`, výše) dostává
  živý dialog s každým popisem znovu.
- `describe()` běží při každém vykreslení detailu a výjimka v ní akci
  tiše vynechá — nesmí být pomalá ani záviset na tom, že odpoví cizí zdroj.
- **Široký živý dialog má pevnou výšku** (#225 D17) — při přepočtu se
  nemění velikost; pole a obsah `side` rolují každý zvlášť. Akce pro to
  nic nedělá, je to vlastnost dialogu (`docs/frontend.md` → Živý dialog
  akce).
- **Náhled jiného záznamu z obsahu** (#225 D12): řádek bloku `table`
  v obsahu akce smí nést `_action` — **jen** druhu `open_detail` s cílem
  `{viewerId, recordId}`; v obsahu dialogu (`side`) je pak sloupec s
  `link: true` odkaz, který otevře náhled záznamu jen ke čtení nad
  dialogem (okno výsledku akce odkazy nekreslí, bloky jsou tam jen text).
  Jiný druh akce v řádku odmítne `RecordActionContent::assert()` — obsah
  akce další akci nespouští a nikam nenaviguje.
- **Akce z řádku seznamu**: viewer smí živou akci nabídnout tlačítkem
  v řádku gridu (`TableViewer::rowRecordAction()`, `rowAction` řádku —
  `docs/viewer-grid.md` § 3.3). Popis v řádku je vždy zástupný
  (`deferred`), skutečný vzniká při otevření dialogu.

První živá akce je průvodce rozsahem převodu (`imports.core.scope`,
`docs/import-converter.md` § 6a → Rozsah převodu), druhá řešení konfliktu
kódu položky mapy (`imports.core.resolveConflict` — volby řádky, náhled
držitele kódu, tlačítko v řádku seznamu); fixtura
`tests/Fixtures/modules/test/uiExtensions/src/FixtureLiveAction.php`.

**Výběr v buňce** (#225 D9). Buňka gridu vieweru a buňka bloku `table`
(detail, stránka modulu) smí místo textu nést výběr záznamu z velké
tabulky — rozhodnutí jde udělat v řádku, bez detailu a klávesnicí:

```php
// viewer — v renderGridRow():
$cells['account'] = $this->choiceCell($recordId, 'economy.accounting.setAccount', 'account',
    ['table' => 'economy_accounting_accounts', 'filter' => ['account_level' => 4]],
    $value, $resolved, $placeholder) ?? $text;

// stránka modulu — buňka řádku bloku `table`:
$row['account'] = $ctx->choiceCell($table, $recordId, $actionId, 'account', $lookup, placeholder: $placeholder) ?? '';
```

- Výběr **nic nezapisuje sám**: zavolá akci záznamu (`recordActions` výše)
  s hodnotami `{<pole>: <id>}` — práva, validace i log jsou tytéž jako
  u akce z detailu. Akce má pro totéž pole `RecordActionField::lookup()`,
  takže ji jde spustit i z detailu dialogem.
- Tvar buňky (`Core\Viewer\ChoiceCell`): `{choice: {action: {id, target:
  {table, recordId}}, field, lookup: {table, filter?, prefer?}, value,
  resolved, placeholder}}`. `filter` platí vždy, `prefer` jen pro prázdné
  hledání (co nabídnout po otevření).
- **Kdo výběr nedostane**, dostane prostý text — `choiceCell()` vrací
  `null` ve zdroji dat jen ke čtení, bez přihlášeného uživatele, když akce
  není mezi akcemi aktivních modulů a u akce `admin` pro ne-správce
  (`ChoiceCell::offered()`). Viewer proto vždy píše `?? <text>`. Modul,
  který akci nedeklaruje sám (viewer Položek × akce účetnictví), tak bez
  druhého modulu ukáže text a o akci ví jen její id.
- Viewer s výběrem přepíše `TableViewer::gridRecord(int $id)` — jeden
  záznam v podobě, v jaké ho dává `selectRows()`, **bez ohledu na filtry**:
  frontend jím po výběru překreslí řádek na místě
  (`GET /_ui/viewer/{id}/rows/{recordId}?layout=grid`), takže řádek ze
  seznamu „bez účtu“ po výběru nezmizí pod rukama.
- U bloku `table` se stránka po výběru nepřekresluje — buňka ukáže
  vybranou položku nabídky; akce smí ve výsledku vrátit její novou podobu
  (`RecordActionResult::withChoice()`), když se má lišit.
- Výběr bez akce, pole nebo lookupu odmítne kontrola řádku gridu
  i kontrola bloků obsahu (`ChoiceCell::problems()` /
  `tableProblems()`).

Endpoint a tvar chyb: [rest-api.md](rest-api.md) → `POST
/_ui/record-action/…`; detail a frontend: [frontend.md](frontend.md) → Akce
detailu / Živý dialog akce / Výběr v buňce.

### Pole `pages`

**Stránky modulu skládané serverem** (#194 D1–D5, `tasks/content-pages.md`):
modul dodá stránku jen třídou v PHP — jádro ji zařadí do hlavní navigace,
vystaví endpoint a nakreslí ji jednou obecnou komponentou. Stránka má
hlavičku, hlášky, akce a karty na plnou šířku s položkami; obsah je ze
sdílených typů obsahu detailu. **Nová stránka = deklarace + třída** —
žádná komponenta frontendu, žádný endpoint ani texty v i18n frontendu na
míru modulu. Stránka je přehled a rozcestník (stav, kroky, co čeká), ne
agenda nad tabulkou (viewer), formulář ani stránka vlastností
(`settingsPages`).

```jsonc
"pages": [
    {
        "id": "closing",
        "name": "Year-end closing", "name:cs": "Uzávěrka roku", "name:en": "Year-end closing",
        "icon": "list-check",
        "navSection": "accounting", "navOrder": 300,
        "adminOnly": true,
        "class": "Shipard\\Module\\Economy\\Accounting\\Page\\ClosingPage"
    }
]
```

| Klíč | Povinný | Význam |
|------|---------|--------|
| `id` | ano | `[a-z][a-zA-Z0-9]*`, jedinečné v modulu; **globální id** stránky je `<id modulu>.<id>` (`economy.accounting.closing`) |
| `name` | ano | název v navigaci (vícejazyčný — `name:cs`, `name:en`, …) |
| `icon` | ne | klíč ikony z registru frontendu (`[a-z][a-z0-9-]*`) |
| `navSection` | ano | sekce hlavní navigace, nebo `_top` (položka nad sekcemi) |
| `navOrder` | ne | pořadí v sekci, výchozí 1000 |
| `adminOnly` | ne | stránka jen pro správce (výchozí `false`) |
| `class` | ano | FQCN třídy s rozhraním `Shipard\Core\Page\ContentPage`, konstruktor bez argumentů |

Neznámý klíč deklarace je chyba načtení modulu (`ModuleDefinition`).
`ConfigCompiler` deklarace aktivních modulů složí do cfgItem `core.pages`
(klíč = globální id, hodnota `name`, `icon`, `navSection`, `navOrder`,
`adminOnly`, `class`, `module`; duplicitní id i rezervovaný cfgItem = chyba
kompilace) — po přidání stránky je potřeba `ds-upgrade`. Čte ho jen
`PageRegistry::fromConfig()`.

**Navigace.** `NavigationController` přidá stránku do její sekce jako
položku `{id: "page:<globální id>", label, type: "contentPage", pageId,
icon?}` a řadí ji mezi viewery podle `navOrder`. Stránku `adminOnly`
ne-správce v navigaci nemá — to je úklid, bariéra je v endpointu (403).
Stránka modulu, který ve zdroji dat není zapnutý, neexistuje (404).

**Třída stránky** (`src/Core/Page/`) jen čte a skládá hodnotové objekty:

```php
final class ClosingPage implements ContentPage
{
    public function build(PageContext $ctx): PageResult
    {
        $texts = $ctx->texts('economy.accounting.pageTexts');

        return new PageResult(
            title: $texts->t('closing.title', 'Year-end closing'),
            subtitle: '2026',
            badges: [['label' => $texts->t('closing.open', 'Open'), 'style' => 'warning']],
            notices: [['type' => 'notice', 'tone' => 'info', 'text' => $texts->t('closing.hint', 'Close the steps in order.')]],
            cards: [
                new PageCard(
                    id: 'inventory',
                    title: $texts->t('closing.inventory', 'Inventory'),
                    subtitle: $texts->t('closing.inventoryCount', '{n, plural, one {# account} other {# accounts}}', ['n' => 12]),
                    tone: PageCard::TONE_WARNING,
                    open: true,
                    body: new PageCardBody(items: [
                        new PageItem(
                            id: 'receivables',
                            title: $texts->t('closing.receivables', 'Receivables'),
                            link: ['id' => 'open', 'kind' => 'open_viewer', 'target' => ['viewerId' => 'economy.accbal.cases']],
                            meta: $texts->t('closing.toCheck', '{n} to check', ['n' => 3]),
                        ),
                    ]),
                ),
                new PageCard(id: 'journal', title: $texts->t('closing.journal', 'Journal'), lazy: true),
            ],
        );
    }

    public function cardBody(PageContext $ctx, string $cardId): ?PageCardBody
    {
        return $cardId === 'journal' ? new PageCardBody(content: $this->journalTree($ctx)) : null;
    }
}
```

- **`PageContext`** nese globální id stránky, připojení, konfiguraci
  v jazyce požadavku, definice tabulek zdroje dat (`hasTable()`),
  konfiguraci zdroje dat a serveru a uživatele (`userId`, `isAdmin`).
  `texts(<cfgItem>)` dává katalog textů modulu (`FeedTexts` — ICU vzory,
  anglický fallback v PHP shodný s holým polem katalogu; texty stránky
  posílá server už přeložené). `recordActions(tabulka, řádek, id)` vrací
  akce záznamu z modulů dostupné uživateli pro daný záznam — tytéž
  položky, které dostává detail (`RecordActions::forDetail()`); stránka si
  z nich vybere podle `id` a rozdá je hlavičce, kartám a položkám.
- **`PageResult`** — `title` (povinný), `subtitle`, `badges` (`{label,
  style}`), `actions` (akce hlavičky: první je tlačítko, ostatní menu),
  `notices` (bloky `notice` s tónem `info` / `success` / `warning` /
  `danger`), `cards`, `refreshSeconds` (kladné číslo = stránka se sama
  obnovuje, viz níže).
- **`PageCard`** — `id` (jedinečné na stránce, `[A-Za-z0-9][A-Za-z0-9._-]*`
  do 80 znaků — jde do adresy líného těla), `title`, `subtitle`, `badges`,
  `tone` (`neutral` / `info` / `success` / `warning` / `danger` = barva
  rámečku), `muted` (tlumená karta — krok, na který ještě nedošlo; akce
  se na ní nekreslí), `open` (výchozí rozbalení), `action` (tlačítko
  v hlavičce karty), `actions` (menu) a tělo: buď `body`, nebo
  `lazy: true` — obojí najednou je chyba kontraktu.
- **`PageCardBody`** — `items` a pod nimi `content` (jeden blok obsahu;
  víc bloků = `composite`).
- **`PageItem`** — `id` (jedinečné v těle), `title`, `link` (akce
  navigace, kterou spustí klik na název; bez popisku), `meta` (doplňkový
  text — počty, datum), `badges`, `action`, `secondary` (**vedlejší
  tlačítko** před hlavní akcí, #225 D11 — druhá viditelná cesta, třeba
  „Hotovo i bez nich“ vedle „Schválit návrhy“; bez `action` je porušení
  kontraktu, karta a hlavička stránky ho nemají), `actions`, `content`
  (blok pod řádkem).

**Obsah** (`content` těla i položky) je jen ze sdílených typů obsahu
`DetailContent::SHARED_TYPES` — tytéž bloky jako rozšíření detailu
a prvek `content` formuláře (`docs/frontend.md` → Formát detail panelu),
včetně stromu jen pro čtení `tree` (`TreeContent::block()`,
`docs/viewer-tree.md` § 5.5). HTML ani typy vázané na viewer stránka
neposílá.

**Akce** stránky jsou čtyř druhů (`PageContract::ACTION_KINDS`), každá
`{id, kind, label, target, …}`:

| `kind` | `target` | Význam |
|--------|----------|--------|
| `record_action` | `{table, recordId}` | akce záznamu z modulu (`recordActions` výše) — položka z `PageContext::recordActions()` včetně `confirm` / `dialog` |
| `open_viewer` | `{viewerId, recordId?, viewGroup?, filters?, layout?}` | přechod do vieweru; `layout` (`list` / `grid` / `tree`) ho otevře v daném rozložení bez ohledu na uloženou volbu uživatele (#225 D9) |
| `open_detail` | `{viewerId, recordId, tabId?}` | detail záznamu v okně nad stránkou, jen ke čtení |
| `open_page` | `{pageId}` | přechod na jinou stránku modulu (globální id) |

Stránka **sama nic neprovádí** — co se má stát, je akce záznamu, a tu
provede sdílený spouštěč akcí frontendu stejnou cestou jako v detailu
(`POST /_ui/record-action/…`); po úspěchu se stránka načte znovu. Odkaz
položky (`link`) smí být jen navigace (`open_viewer`, `open_detail`,
`open_page`). `open_page` umí i detail záznamu a stavový řádek.

**Líné tělo karty** (D3): karta s `lazy: true` tělo v `build()` nenese;
frontend si ho vyžádá, až je karta rozbalená, voláním `cardBody()`. `null`
= stránka takovou kartu nemá (404 `PAGE_CARD_NOT_FOUND`). Patří sem
drahý obsah (strom, dlouhá tabulka), který většina návštěv nepotřebuje.

**Obnova** (`refreshSeconds`): stránka, která ukazuje běžící práci, řekne
frontendu, za kolik sekund se má načíst znovu; bez hodnoty se neobnovuje.
Co uživatel rozbalil, zůstává rozbalené.

**Kontrakt a izolace** (D5). Co třída vrátí, projde před odesláním
`PageContract` — obsah mimo sdílené typy, akce jiného druhu nebo bez
cíle, štítek bez `label` / `style`, duplicitní id karty nebo položky
a líná karta s tělem jsou `UnexpectedValueException` s cestou k místu
(`cards[1].items[0].content`); nic se neopravuje ani tiše nezahazuje.
Výjimku třídy — z `build()`, z `cardBody()`, z konstruktoru i z kontroly
kontraktu, stejně jako chybějící třídu — zachytí `PageRunner`: zapíše ji
do logu a místo stránky pošle titulek z deklarace s jednou hláškou
`danger`, místo těla karty tělo s jednou hláškou (texty jádra
`core.system.pageTexts`). Odpověď je 200 a zbytek aplikace běží dál;
třída stránky proto chybu databáze nechytá a nezakrývá.

Vzor a fixtura pro testy: `tests/Fixtures/modules/test/pages` (stránka se
vším, co kontrakt umí, a stránky, na kterých se zkouší izolace). Endpointy:
[rest-api.md](rest-api.md) → `GET /_ui/pages/…`; komponenta a spouštěč
akcí: [frontend.md](frontend.md) → Stránka modulu, Sdílený spouštěč akcí.

### Pole `miniApps`

**Miniaplikace modulu** (#184 U2–U5, `tasks/mini-apps-core.md`): rozhraní
na celou obrazovku mimo hlavní aplikaci, na vlastní adrese `/app/<id>/`.
Na rozdíl od stránky (`pages`) dodává modul i **komponentu frontendu**
a se serverem miniaplikace mluví jen přes operace své třídy. Celý popis —
adresa, hostitel, přihlášení, rozdělení buildu, jak miniaplikaci přidat —
je v [mini-apps.md](mini-apps.md); tady jen deklarace.

```jsonc
"miniApps": [
    {
        "id": "clock",
        "name": "Clock", "name:cs": "Hodiny", "name:en": "Clock",
        "icon": "clock",
        "component": "clock",
        "api": "Shipard\\Module\\Dev\\MiniAppDemo\\ClockApi",
        "navSection": "system", "navOrder": 900
    }
]
```

| Klíč | Povinný | Význam |
|------|---------|--------|
| `id` | ano | `[a-z][a-zA-Z0-9]*`, **jedinečné napříč moduly** — je v adrese `/app/<id>/`, proto bez prefixu modulu; `assets` a `icons` jsou rezervovaná |
| `name` | ano | název (vícejazyčný — `name:cs`, `name:en`, …) |
| `icon` | ne | klíč ikony z registru frontendu (`[a-z][a-z0-9-]*`) |
| `component` | ano | klíč komponenty v klientském registru miniaplikací (`[a-z][a-zA-Z0-9]*`) |
| `api` | ne | FQCN třídy s rozhraním `Shipard\Core\MiniApp\MiniAppApi`, konstruktor bez argumentů |
| `adminOnly` | ne | miniaplikace jen pro správce (výchozí `false`) |
| `navSection` | ne | sekce hlavní navigace, nebo `_top`; bez ní miniaplikace v navigaci není |
| `navOrder` | ne | pořadí v sekci, výchozí 1000 |

Neznámý klíč deklarace je chyba načtení modulu (`ModuleDefinition`); tvar
id definice modulu nehlídá. `ConfigCompiler` deklarace aktivních modulů
složí do cfgItem `core.miniApps` (klíč = id miniaplikace, hodnota
deklarace + `module`) — **shoda id ve dvou modulech zapnutých spolu je
chyba kompilace se jmény obou** a cfgItem je rezervovaný. Po přidání
miniaplikace je potřeba `ds-upgrade`. Čte ho jen
`MiniAppRegistry::fromConfig()`.

Pravidla nad celým stromem hlídá `MiniAppRules` (`MiniAppRulesTest`): tvar
id, rezervovaná id, shoda id napříč moduly, existence `navSection`
a třída `api` (existuje, má rozhraní, jde vytvořit bez argumentů, leží
v namespace modulu nebo modulu, na kterém závisí).

**Navigace.** Miniaplikace s `navSection` je v hlavní navigaci položka
`{id: "miniApp:<id>", label, type: "miniApp", miniAppId, icon?}`; klient
ji otevře v novém okně. `adminOnly` tu navigaci jen uklízí, bariéra je
v endpointech miniaplikace.

**Operace.** Třída `api` vyjmenuje operace a jejich metodu
(`operations()`) a provádí je (`run()`); jádro má jeden endpoint
`GET|POST /_ui/mini-apps/{id}/op/{operace}`. Operace, která zapisuje, je
`POST` — ve zdroji dat jen ke čtení ji politika odmítne dřív, než se
třída vytvoří. Výjimku třídy izoluje `MiniAppRunner` (log a 500
`MINI_APP_FAILED`). Viz [mini-apps.md](mini-apps.md) § 4,
[rest-api.md](rest-api.md) → `/_ui/mini-apps`.

Fixtura pro testy: `tests/Fixtures/modules/test/miniApps`.

### Pole `sendPurposes`

Účely odesílání (#90 D34) — k čemu slouží kontakt osoby
(`base_persons_contacts.send_purposes`) a co posílá tisk
(`prints[].sendPurpose`). Cfg položky se mezi moduly **neslučují** (cfgItem
se stejným id z pozdějšího modulu ten dřívější přepíše celý), proto má
rozšiřitelný seznam vlastní klíč — stejný vzor jako `journalDimensions`:

```jsonc
"sendPurposes": [
    { "id": "contracts", "name": "Contracts", "name:cs": "Smlouvy", "name:en": "Contracts", "order": 50 }
]
```

`ConfigCompiler` účely všech aktivních modulů složí do cfgItemu
**`base.persons.sendPurposes`** (klíč = `id`, pořadí podle `order`, pak
`id`). Základní čtyři účely deklaruje `base.persons`; další modul přidá
vlastní bez zásahu do něj. Stejné `id` ve dvou modulech zastaví kompilaci,
cfgItem `base.persons.sendPurposes` nejde deklarovat v `config`.
Po přidání účelu je potřeba `ds-upgrade`.

### Pole `aiFunctions`

AI funkce (#85 D36, `tasks/ai-functions.md`) — co modul volá na jazykovém
modelu. Deklarace nese **úroveň modelu**, ne model: který model úroveň
dnes znamená, říká mapa `core.ai.tiers` v repu; zdroj dat může u funkce
přepsat připojení, model i ladění v tabulce `core_ai_function_settings`
(řádek zakládá `ds-upgrade`). Stejný vzor jako `sendPurposes` — vlastní
klíč, protože cfg položky se mezi moduly neslučují:

```jsonc
"aiFunctions": [
    {
        "id": "mail.extraction",
        "name": "Incoming mail extraction",
        "name:cs": "Vytěžení došlé pošty",
        "name:en": "Incoming mail extraction",
        "description:cs": "Strukturované vytěžení dokladů z došlých zpráv…",
        "tier": "balanced",                  // fast | balanced | strong
        "defaults": { "maxTokens": 32768, "temperature": 0 },
        "requires": ["pdf"]                  // tools | pdf
    }
]
```

Validace v `ModuleDefinition`: `id` ve tvaru `oblast.nazev` (unikátní
v modulu), `tier` z trojice, `defaults.maxTokens` kladné celé číslo,
`defaults.temperature` číslo nebo nic (jiné klíče v `defaults` = chyba),
`requires` jen `tools` (tool smyčka chatu — popis pro detail funkce,
model podle něj resolver neodmítá; #85 D54) a `pdf`. `thinking` a `effort` deklarace nemá (výchozí = neposílat).
`ConfigCompiler` funkce všech aktivních modulů složí do cfgItemu
**`core.ai.functions`** (klíč = `id`, pořadí deklarací; stejné `id` ve dvou
modulech zastaví kompilaci, cfgItem nejde deklarovat v `config`). `core.ai`
na deklarujících modulech nezávisí — `AiFunctionRegistry::fromConfig()`
čte compiled config. Po přidání funkce je potřeba `ds-upgrade` (kompilace
+ založení řádku nastavení). Volající pak píše jen
`$resolver->resolve('mail.extraction', $override)->chatParams(...)` —
viz `docs/ai.md` §5.3–5.4.

### Pole `attachmentGuards`

Ochrana příloh záznamu před smazáním, přejmenováním, přeřazením a přidáním další — pro
záznamy, jejichž přílohy jsou vázané na nevratný stav. Registrace se čtou
za běhu (`AttachmentGuardLoader`, vzor `documentEventHandlers`), ptá se jich
`AttachmentService` a odmítnutí vrátí API jako 409 `ATTACHMENT_LOCKED`.

Guard se ptá i u **nahrání** nové přílohy (operace `upload`; `$attachment`
je v tu chvíli jen `table_id`, `record_id` a `name`). Většina guardů ho
pouští: k podanému tvrzení DPH je potřeba doložit potvrzení o přijetí,
k uzavřenému dokladu korespondenci. Blokuje se typicky jen změna toho, co
už tam je — a ne všeho, ale jen souborů, které si záznam vygeneroval sám
(`FilingAttachmentGuard` pozná svoje podle `metadata.kind`). Nahrání odmítá
jen záznam s pevným obsahem — odeslaná zpráva (`SentMessageAttachmentGuard`).

Guardy se načítají **jen v API**; CLI a seedery s přílohami pracují záměrně
bez omezení (migrace, úklid).

```jsonc
"attachmentGuards": [
    {
        "table": "economy_vat_filings",
        "class": "Shipard\\Module\\Economy\\Vat\\FilingAttachmentGuard"
    }
]
```


### Pole `documentLockProviders`

Zámek záznamů **cizí** tabulky (#55 D24): modul dodá provider důvodů, proč
záznam nejde uložit, změnit stav ani smazat, a jádro ho vynucuje ve všech
zápisových cestách (`TableGateway`, generické CRUD, nabídka přechodů,
přeúčtování) a posílá důvody do UI (banner, read-only formulář). Registrace
se čtou za běhu (`DocumentLoader` → `DocumentRegistry::getLockProviders()`),
instance staví `DocumentLockRegistry`. Vlastník tabulky na modulu
s providerem nezávisí — `docs.core` o DPH ani fiskálních měsících neví.

```jsonc
"documentLockProviders": [
    {
        "table": "docs_core_heads",
        "class": "Shipard\\Module\\Economy\\Vat\\VatPeriodLockProvider"
    }
]
```

Provider implementuje `Shipard\Core\Document\DocumentLockProvider`
(`lockReasons(string $tableId, array $data, ?array $original): list<DocumentLockReason>`),
typicky dědí z `AbstractDocumentLockProvider` (settery `db`/`config`/
`dsConfig`). Výjimka providera zápis **odmítne** (fail-closed). Import mód
(`Document::isLockExempt`) providery nevolá. Dnešní providery:
`economy.vat` → `VatPeriodLockProvider` (zamčená instance tvrzení),
`economy.codebooks` → `FiscalMonthLockProvider` (zamčený fiskální měsíc).
Detaily: `docs/document-system.md` sekce 16.

### Pole `accountingRuleConditions`

Podmínky pravidel účtování (#197 U10, `docs/accounting.md` § 5a): podle
čeho smí pravidlo „místo syntetiky → analytika“ vybírat. Jádro
(`economy.accounting`) deklaruje sedm podmínek (položka, druh položky,
pohyb, druh dokladu, osoba, typ dokladu, měna); modul, který chce další,
přidá rozšířením (`extensions`) sloupec do tabulky
`economy_accounting_rules` a deklaraci:

```jsonc
"accountingRuleConditions": [
    {"id": "itemKind", "ruleColumn": "item_kind", "source": "item.item_kind", "priority": 60,
     "table": "economy_items_kinds", "name": "Item kind", "name:cs": "Druh položky", "name:en": "Item kind"},
    {"id": "currency", "ruleColumn": "currency", "source": "head.doc_currency", "priority": 10,
     "cfgItem": "world.base.currencies", "labelField": "alpha3", "name": "Currency", "name:cs": "Měna"}
]
```

- `id` identifikátor (`[a-z][a-zA-Z0-9]*`), `ruleColumn` sloupec tabulky
  pravidel, `priority` kladné celé číslo — vyšší vyhrává při výběru
  nejkonkrétnějšího pravidla.
- `source` odkud engine bere hodnotu pro účtovaný řádek deníku:
  `row.<sloupec>` (řádek dokladu), `head.<sloupec>` (hlavička),
  `item.<sloupec>` (karta položky řádku), `line.partner` (osoba řádku
  deníku). Jiný tvar je chyba načtení; nový druh zdroje je změna enginu.
- Právě jedno z `table` / `cfgItem` — odkud formulář nabízí hodnoty a věta
  pravidla bere popisek (`displayPattern` tabulky, u cfgItemu
  `labelField`, jinak `name`). `lookup: true` (jen u `table` s registrovaným
  lookupem) = pole formuláře je lookup, jinak select.

`ConfigCompiler` registrace aktivních modulů složí do cfgItem
`economy.accounting.ruleConditions` (klíč = id, hodnota s `module`)
seřazený podle priority sestupně. Chyba kompilace: stejné id ve dvou
modulech, stejná priorita, `ruleColumn`, který tabulka pravidel nemá
(ani z rozšíření), tabulka podmínky, kterou zdroj dat nezná, a cfgItem téhož
id v `config[]`. Engine, formulář, viewer ani věta pravidla podmínky
nejmenují — čtou cfgItem.

### Pole `periodicInvoicingSources`

Zdroje periodické fakturace (#175 D1–D4,
`modules/economy/periodicInvoicing/README.md`): evidence, jejíž záznamy
nesou fakturační předpis a engine `economy.periodicInvoicing` za ně
vystavuje koncepty dokladů za splatná období. Prvním zdrojem jsou Zakázky.

```jsonc
"dependencies": ["economy.periodicInvoicing"],
"periodicInvoicingSources": [
    {"id": "workOrders", "class": "Shipard\\Module\\Economy\\WorkOrders\\WorkOrderInvoicingSource"}
]
```

`id` je identifikátor bez teček (`[a-z][a-zA-Z0-9]*`) — jde do CLI
(`periodic-invoicing-run --source=<id>`) a do klíče nálezu upozornění
(`zdroj:id`); duplicitní id v modulu je chyba při načtení. `ConfigCompiler`
registrace aktivních modulů složí do cfgItem
`economy.periodicInvoicing.sources` (klíč = id, hodnota `class`); id
deklarované ve dvou modulech i cfgItem téhož id z `config[]` je chyba
kompilace. Instance staví `InvoicingSources::fromConfig` (neexistující
třída, třída bez rozhraní nebo třída, která hlásí jiné id, =
`LogicException`). Třída implementuje
`Shipard\Module\Economy\PeriodicInvoicing\Source\PeriodicInvoicingSource`
— kandidáti, normalizovaný záznam, druh, řádky předpisu, dimenze, tabulka
období a její sloupec záznamu, viewer, sekce navigace a pojmenování záznamu;
typicky dědí `AbstractPeriodicInvoicingSource` (settery `db` / `config` /
`dsConfig`). Kontrakt záznamu a řádku předpisu, tvar tabulky období a postup
„jak přidat zdroj“ jsou v README modulu.

Modul zdroje se na engine napojuje třemi kroky: touto registrací, deklarací
`recordActions` se třídami enginu nad svou tabulkou (níže) a zapojením
`InvoicingDetailTab` ve svém vieweru. Běh, CLI, cron, upozornění a stránku
nastavení má engine jednou pro všechny zdroje.

### Pole `periodicInvoicingContributors`

Přispěvatelé obsahu faktury periodické fakturace, společní pro všechny
zdroje (#110 D7, D10, #175 D5, `docs/work-orders.md` §5.5): jiný modul
doplní nebo upraví řádky faktury za období podle podkladů (první případ:
přefakturace spotřeby). Zapíná se řádkem fakturačního předpisu
s `contributor = id`; záznam bez takového řádku přispěvatele nevolá.

```jsonc
"periodicInvoicingContributors": [
    {
        "id": "energy.consumption",
        "class": "Shipard\\Module\\Economy\\Energy\\ConsumptionContributor",
        "name": "Energy consumption",
        "name:cs": "Spotřeba energií"
    }
]
```

`ConfigCompiler` registrace aktivních modulů složí do cfgItem
`economy.periodicInvoicing.contributors` (klíč = id, `name` lokalizovaný,
`class`); duplicitní id přes moduly i cfgItem téhož id z `config[]` je
chyba kompilace. Z cfgItem bere
formulář řádku předpisu nabídku pole *Přispěvatel obsahu* (bez registrace
se pole neukáže), `WorkOrderRowDocument` ověřuje id a
`InvoiceContributorRegistry::fromConfig` staví instance (neexistující
třída nebo třída bez rozhraní = `LogicException`). Třída implementuje
`Shipard\Module\Economy\PeriodicInvoicing\Contributor\InvoiceContributor`
(`id()`, `contribute(ContributionContext): ContributionResult` — *Ready*
s kanonickými řádky, které nahradí řádky přispěvatele, *Waiting* s důvodem,
*Failed* se zprávou), typicky dědí `AbstractInvoiceContributor` (settery
`db` / `config` / `dsConfig`). Běh (`InvoicingRunService`) přispěvatele
volá nad rozpracovaným kanonickým dokladem před apply; kontext
(`ContributionContext`) nese id zdroje (`source`) a záznam (`record`).
V produkci zatím žádný registrovaný není.

### Pole `importConnectors`

Konektory cizích systémů pro převod dat (#185 D38, U1,
[import-converter.md](import-converter.md)): konektor říká, jaké **mapy**
zdroj má (účty, střediska, bankovní účty…), a dodává jejich hodnoty ze
surové vrstvy. Obrazovky, obnovu map a schvalování má doplněk `imports.core`
jednou pro všechny konektory.

```jsonc
"dependencies": ["imports.core"],
"importConnectors": [
    {"id": "oldShipard", "class": "Shipard\\Module\\Custacme\\Legacy\\LegacyConnector"}
]
```

`id` je **druh zdroje** — hodnota `source.kind` z manifestu balíku surové
vrstvy (`[a-z][a-zA-Z0-9]*`); duplicitní id v modulu je chyba při načtení.
`ConfigCompiler` registrace aktivních modulů složí do cfgItem
`core.imports.connectors` (klíč = id, hodnota `class`); druh zdroje
deklarovaný ve dvou modulech i cfgItem téhož id z `config[]` je chyba
kompilace — jeden druh zdroje má jeden konektor. Jádro třídu nezná: rozhraní
`Shipard\Module\Imports\Core\Connector\ImportConnector` i registr
`ImportConnectors::fromConfig` (neexistující třída nebo třída bez rozhraní =
`LogicException`) patří doplňku. Třída vzniká bez argumentů konstruktoru,
surovou vrstvu jen čte a do zdroje dat nic nezapisuje.

Konektor typicky leží v **privátním modulu** (kapitola 10) — specifika
cizího systému do veřejného repozitáře nepatří. Aby ho zdroj dat viděl,
musí být modul ve zdroji dat zapnutý (`shpd-ds ds-module enable <id>`):
kompilátor čte jen aktivní moduly. Zdroj převodu, jehož druh konektor nemá,
se v seznamu ukáže s vysvětlením a mapy u něj obnovit nejdou.

### Pole `importTransports`

Druhy **přenosu** snímku cizího systému do surové vrstvy (#185 D50,
[raw-layer.md](raw-layer.md) kap. 13): přenos řeší jen to, jak se balík
a přílohy dostanou ze zdroje. Pořadí kroků (balík → načtení → přílohy →
kontrola) řídí doplněk `imports.core` a je pro všechny přenosy stejné.

```jsonc
"dependencies": ["imports.core"],
"importTransports": [
    {"id": "upload", "class": "Shipard\\Module\\Custacme\\Legacy\\UploadTransport"}
]
```

`id` je **druh přenosu** (`[a-z][a-zA-Z0-9]*`) — hodnota klíče `transport`
v párování zdroje dat (`importSources` v `main.json`) a `type` v nabídce
konektoru. Pravidla jsou stejná jako u `importConnectors`: duplicitní id
v modulu je chyba při načtení, `ConfigCompiler` registrace aktivních modulů
složí do cfgItem `core.imports.transports` (klíč = id, hodnota `class`)
a druh přenosu deklarovaný ve dvou modulech i cfgItem téhož id z `config[]`
je chyba kompilace. Jádro třídu nezná: rozhraní
`Shipard\Module\Imports\Core\Transport\ImportTransport` i registr
`ImportTransports::fromConfig` (neexistující třída nebo třída bez rozhraní =
`LogicException`) patří doplňku. Třída vzniká bez argumentů konstruktoru.

První druh `sshGateway` (klient brány `shpd-raw-export`) registruje sám
doplněk `imports.core`. **Které přenosy zdroj podporuje, říká konektor** —
volitelným rozhraním `Connector\TransportOffering` vyjmenuje druhy přenosu
i s parametry (D51, [import-converter.md](import-converter.md) § 2). Zdroj
dat si při párování vybírá jen z této nabídky; konektor bez rozhraní
znamená jen ruční načtení (`shpd-ds raw-load`).

### Pole `importPlanSteps`

Kroky, které modul přidává do **plánu převodu dat** (#185 D125,
[import-converter.md](import-converter.md) § 6a → Kroky z modulů). Plán
převodu deklaruje doplněk `imports.core`; modul s vlastními tabulkami
(typicky jiný doplněk) do něj přidá krok se svými oblastmi, aniž by ho
převodník jmenoval.

```jsonc
"importPlanSteps": [
    {
        "id": "contracts",
        "order": 80,
        "name": "Contracts",
        "name:cs": "Smlouvy",
        "requires": ["persons", "places"],
        "areas": [
            {"id": "contractKinds", "name": "Contract kinds", "name:cs": "Druhy smluv", "table": "custacme_contracts_kinds"}
        ]
    }
]
```

Krok má **stejný tvar jako kroky plánu převodníku**
(`modules/imports/core/config/conversionPlan.jsonc`). Jádro zná jen obálku:
pole objektů, `id` identifikátor (`[a-z][a-zA-Z0-9]*`), `areas` pole;
duplicitní `id` v modulu je chyba při načtení. Význam polí kroku a oblasti
jádro nevykládá.

`ConfigCompiler` kroky aktivních modulů složí do cfgItem
`core.imports.planSteps` — seznam v pořadí modulů, každý krok navíc s polem
`module` (id modulu, kvůli hláškám); jazykové varianty názvů se lokalizují
jako u ostatních cfgItemů. Stejné `id` kroku ve dvou modulech i cfgItem
téhož id z `config[]` je chyba kompilace.

Pravidla patří doplňku: `ConversionPlan::fromConfig()` kroky připojí ke
krokům převodníku a nad **složeným** plánem běží všechna pravidla plánu;
porušení u kroku z modulu jmenuje modul a plán se nenačte. Modul na
doplňku importu **nemusí záviset** — bez něj se cfgItem jen nikdo neptá.
Krok smí v `requires` a `references` jmenovat kroky a oblasti plánu
převodníku. Mapy a záznamy pro oblasti kroku dodává konektor zdroje; když
je modul kroku ve zdroji dat vypnutý, obnova map je přeskočí.

Skutečná deklarace: krok **Smlouvy** doplňku Budovy
(`modules/facility/buildings/module.jsonc`, #185 D128) — volitelná oblast
druhů smluv s tabulkou a oblast záznamů smluv s vlastním formátem;
složený plán proti pravidlům ověřuje test doplňku
(`BuildingsImportPlanTest`).

### Pole `importRecordFormats`

Formáty **oblastí záznamů** převodu dat (#185 D126,
[import-converter.md](import-converter.md) § 6b → Registr formátů): oblast
plánu druhu `records` převádí záznamy (doklady) pokynem výměnného formátu
a formát říká, jak se pokyn dokončí, zkontroluje a uloží.

```jsonc
"importRecordFormats": [
    {"id": "shpd.contracts.contract.v1", "class": "Shipard\\Module\\Custacme\\Contracts\\Import\\ContractRecordFormat"}
]
```

`id` je **id výměnného formátu** — tvar `shpd.<oblast>.<název>.v<N>` hlídá
jádro, stejně jako neprázdnou `class`; duplicitní id v modulu je chyba při
načtení. `ConfigCompiler` registrace aktivních modulů složí do cfgItem
`core.imports.recordFormats` (klíč = id, hodnota `{class}`); formát
deklarovaný ve dvou modulech i cfgItem téhož id z `config[]` je chyba
kompilace.

Rozhraní je v jádře, ne v doplňku importu:
`Shipard\Module\Core\Exchange\Records\RecordFormat` (s `RecordOutcome`
a `RecordFormatContext`) — třída modulu tak převodník nejmenuje. Vzniká
s jediným argumentem `RecordFormatContext`; registr
`Records\RecordFormats` doplňku hlásí neexistující třídu nebo třídu bez
rozhraní jako `LogicException`. Formát dokladů `shpd.docs.document.v1`
registruje stejnou cestou sám doplněk `imports.core`. Oblast plánu, která
jmenuje formát mimo registr zdroje dat, je porušení pravidel plánu.
Skutečný formát modulu: `shpd.buildings.contract.v1` doplňku Budovy
(`Import\ContractRecordFormat`, `modules/facility/buildings/README.md`
→ Import smluv a krok převodu).

### Pole `datasetSections`

Sekce **datové sady**, kterou modul přidává k sekcím jádra (#224 U4,
[datasets.md](datasets.md) § 1 → Sekce z modulů): složka souborů
v sadě, které `dataset-dump` vyexportuje a `dataset-seed` nahraje.

```jsonc
"datasetSections": [
    {"id": "posRegisters", "class": "Shipard\\Module\\Economy\\Pos\\Dataset\\PosRegistersSection"}
]
```

`id` je **jméno složky** sekce a klíč v `counts` manifestu; duplicitní id
v modulu je chyba při načtení. Třída implementuje
`Shipard\Module\Core\Exchange\Dataset\DatasetSection`:

| Metoda | Co dává |
|--------|---------|
| `schemasDir()` | adresář se schématy modulu |
| `formatId()` | id formátu souborů bez verze (`shpd.dataset.posRegister`) — preflight validuje každý soubor proti `<formatId>.v1.json` |
| `exporter(SectionExportContext)` | `RecordExporter` sekce (`exportAll()`, `exportByIds()`, `getWarnings()`) |
| `seeder(SeedContext)` | `SectionSeeder` sekce |

Exportér i seeder hlásí jako `section()` id z deklarace. Modul, který
sekci přidává, závisí na `core.exchange`.

- **Registr `DatasetSections` se skládá z definic modulů** (`ModuleLoader`),
  ne z cfgItem — kontrola před nahráním potřebuje znát i sekce doplňku,
  který sada teprve zapne (`addons` v manifestu). `ConfigCompiler` se
  proto nemění.
- Sekce platí jen pro **moduly aktivní ve zdroji dat**; nahrává se
  a exportuje **za všemi sekcemi jádra** v pořadí modulů. Soubory sekce,
  jejíž modul zdroj dat nemá a manifest o něj nežádá, jsou chyba kontroly
  před nahráním.
- Pravidla nad stromem hlídá `DatasetSectionRules` (`DatasetSectionsTest`):
  id jedinečné napříč moduly, ne sekce jádra (`DatasetManifest::SECTIONS`)
  ani vyhrazená složka `expected`, třída v namespace modulu
  s rozhraním a bez argumentů konstruktoru, schéma verze 1 na místě.
- Seeder zapisuje cestou dokumentů svého modulu a soubor drží v jedné
  transakci; výjimku ze souboru hlásí jako `failed`, ne pádem nahrání.
- **Průchod sekce v prohlížeči** (nepovinný, #224 U18): třída sekce smí
  navíc implementovat `Dataset\E2e\DatasetWalkthrough` — `specFile()`
  (jméno specu `*.spec.mjs` v `tests/e2e/`, bez cesty; tvar a existenci
  souboru hlídá `DatasetSectionRules`) a `verify(WalkthroughVerifyContext,
  array $performed)` → kontroly `CheckResult` nad databází po průchodu.
  `shpd-ds dataset-e2e` pak sadu bez zpráv pošty, která soubory sekce
  nese, projde tímto specem a ověří touto metodou; `test-round` takovou
  demo sadu zařadí do vrstvy sad. Ověření porovnává databázi s tím, co
  spec udělal (`performed` z `walkthrough.json`), výjimka z něj je nález
  běhu. Viz `docs/test-corpus.md` § 19 → Průchod sekce modulu.

Skutečná sekce: kasy doplňku Maloobchodní kasa
(`modules/economy/pos/README.md` → Kasy v datové sadě). Fixtura
`tests/Fixtures/modules/test/datasetSection`.

### Pole `hostingAddressKeyOwners` a `hostingMailLookupSources`

Dva body rozšíření hostingu (#191 D29, D30, `docs/hosting.md` §5.3c),
oba `{id, class}` s identifikátorem `[a-z][a-zA-Z0-9]*`; duplicitní id
v modulu je chyba při načtení, id deklarované ve dvou modulech i cfgItem
téhož id z `config[]` je chyba kompilace. Jádro třídy nezná — rozhraní
i registry instancí patří modulu `hosting.core`.

```jsonc
"dependencies": ["hosting.core"],
"hostingAddressKeyOwners": [
    {"id": "legacyDataSources", "class": "Shipard\\Module\\Hosting\\Legacy\\LegacyKeyOwner"}
],
"hostingMailLookupSources": [
    {"id": "legacyDataSources", "class": "Shipard\\Module\\Hosting\\Legacy\\LegacyMailLookupSource"}
]
```

- **`hostingAddressKeyOwners`** → cfgItem `hosting.core.addressKeyOwners`
  (klíč = id vlastníka, hodnota `class`). Vlastník je evidence, jejíž
  řádky drží adresní klíče (`ds_id`, `web_id`, aliasy) v registru
  `hosting_core_address_keys`; třída implementuje
  `Shipard\Module\Hosting\Core\AddressKeys\AddressKeyOwner` a vrací klíče,
  které mají být obsazené (`expectedKeys()` — pro `shpd-ds
  hosting-address-keys check | rebuild`). Zápis do registru dělá dokument
  vlastníka přes `AddressKeyRegistry`, ne vlastník. `hosting.core`
  registruje `dataSources` a `reserved`, doplněk `hosting.legacy`
  `legacyDataSources`. Id vlastníka je zároveň hodnota sloupce `owner`
  registru (`enumString` nad tímto cfgItem).
- **`hostingMailLookupSources`** → cfgItem `hosting.core.mailLookupSources`
  (klíč = id zdroje, hodnota `class`). Zdroj dodává do lookupu mail-routeru
  (`GET /_hosting/mail/lookup`) záznamy klíč → `{api_url, api_token,
  target}`; třída implementuje
  `Shipard\Module\Hosting\Core\MailRouter\MailLookupSource`. Zdroje se
  skládají za vlastní zdroje dat v pořadí id, kolize klíče se vynechá
  a zaloguje, výjimka zdroje = 503 celého lookupu.

Pravidla deklarací (třída existuje, implementuje rozhraní, jde vytvořit
bez argumentů, hlásí deklarované id) hlídá `AddressKeyOwnerRules` nad
stromem modulů (`AddressKeyOwnerRulesTest`).

### Pole `overviewBlocks`

Bloky obrazovky **Přehled firmy** (#120, `docs/overview.md`): modul dodá
jeden příspěvek do jedné sekce (`money`, `receivables`, `payables`, `vat`,
`result` — cfgItem `core.overview.sections` v `core.system`).

```jsonc
"overviewBlocks": [
    {
        "id": "economy.bank.balances",
        "section": "money",
        "order": 10,
        "class": "Shipard\\Module\\Economy\\Bank\\Overview\\BankBalancesBlock"
    }
]
```

`ConfigCompiler` registrace aktivních modulů složí do cfgItem
`core.overview.blocks` (klíč = id, hodnota `section`, `order`, `class`;
duplicitní id přes moduly i rezervovaný cfgItem = chyba kompilace).
`OverviewBlockRegistry::fromConfig` staví instance bezparametrickým
konstruktorem — neexistující třída nebo třída bez rozhraní se zaloguje
a přeskočí (DS před `ds-upgrade` nesmí dávat 500). Třída implementuje
`Shipard\Core\Overview\OverviewBlock` (`isAvailable(OverviewContext)`,
`collect(OverviewContext): OverviewBlockResult`); texty bere z katalogu
modulu `<modul>.overviewTexts` (`config/overviewTexts.jsonc`, čtení přes
`FeedTexts`). Sběr s izolací per blok dělá `OverviewCollector`
(`GET /_ui/overview`, jen admin).

### Pole `statusItems`

Položky **stavového řádku** (#128 D1–D9, `docs/design-system.md` §8): modul
jimi říká, v jakém stavu je prostředí, zdroj dat nebo jeho vlastní agenda.
Do řádku patří **stav**, ne věc k vyřízení (ta má badge sekce a Přehled),
potvrzení akce (toast) ani stav jednoho záznamu (hláška u záznamu) — a jen
**odchylka** od klidného stavu: poskytovatel v klidu vrací prázdný seznam.

```jsonc
"statusItems": [
    {
        "id": "core.system.dataSource",
        "order": 10,
        "class": "Shipard\\Module\\Core\\System\\Status\\DataSourceStatusProvider"
    }
]
```

`ConfigCompiler` registrace aktivních modulů složí do cfgItem
`core.status.providers` (klíč = id poskytovatele, hodnota `order`, `class`;
duplicitní id přes moduly i rezervovaný cfgItem = chyba kompilace).
`StatusItemRegistry::fromConfig` staví instance bezparametrickým
konstruktorem — neexistující třída nebo třída bez rozhraní se zaloguje
a přeskočí (zdroj dat před `ds-upgrade` nesmí dávat 500). Třída implementuje
`Shipard\Core\Status\StatusItemProvider`
(`collect(StatusContext): list<StatusItem>`). Volá se s každým pollingem
přihlášeného uživatele (60 s), proto má být levná.

**Kontext** `StatusContext`: `db`, `config` (`ConfigRuntime`), `dsConfig`,
`serverConfig`, `language`, `dsState` (efektivní stav zdroje dat),
`cronEnabled`, `userId` a `isAdmin` (poskytovatel smí položku ukázat jen
správci), `tables` + `hasTable()`, `texts(cfgItem)`.

**Položka** `StatusItem` (readonly, validace v konstruktoru):

| Pole | Význam |
|------|--------|
| `id` | unikátní, s prefixem modulu (`core.readOnly`, `imports.core.run`) |
| `group` | `environment` \| `dataSource` \| `module` \| `jobs` — kam v řádku patří (níže); `device` je vyhrazená položkám z klienta a server ji odmítne |
| `tone` | `info` (ikona a text) \| `warning` \| `danger` (tónovaný štítek) |
| `icon` | jméno ikony z `iconMap` frontendu (`frontend/src/icons.js`) |
| `label` | krátký štítek v řádku — pár slov |
| `text` | plné vysvětlení v bublině |
| `order` | celé číslo, výchozí 1000 |
| `actions` | nepovinné akce v bublině `{id, label, kind, target}` — jen navigační druhy `open_viewer`, `open_panel`, `open_report`, `open_page` (`docs/alerts.md` §9; `open_page` = stránka modulu, pole `pages` výše) |
| `progress` | nepovinný průběh `{done, total}` (úlohy na pozadí) |

**Skupiny a pořadí v řádku:** vlevo `environment` → `dataSource` →
`module`, uprostřed `jobs`, vpravo `device` (z klienta). Ve skupině řadí
klient podle tónu (`danger` → `warning` → `info`), pak `order`, pak `id`.

**Texty posílá server** (#128 U1): `label` a `text` přicházejí už v jazyce
uživatele z katalogu modulu `<modul>.statusTexts`
(`config/statusTexts.jsonc`, čtení přes `$context->texts()` = `FeedTexts`,
úplnost hlídá `StatusTextsCatalogTest`); klient je kreslí, jak přišly,
a doplněk tak nesahá do i18n frontendu. Popisek akce je také už přeložený.

Sběr dělá `StatusItemCollector` (`GET /_ui/status-items`, jen přihlášený
uživatel, povolený i ve zdroji dat jen ke čtení) **s izolací per
poskytovatel**: výjimka — i z konstruktoru `StatusItem` — poskytovatele
vynechá celého a zaloguje, ostatní položky zůstanou. Položka s `id`, které
už přišlo, se vynechá s varováním; akce jiného druhu nebo bez cíle se
z položky vynechá, položka zůstává.

Jádro dodává stejnou cestou pět stavů (`DataSourceStatusProvider`
v `core.system`, katalog `core.system.statusTexts`):

| id | skupina | tón | štítek | podmínka |
|----|---------|-----|--------|----------|
| `core.realCopy` | `environment` | `warning` | Kopie reálných dat | server `development` a třída dat není `free` (`DataClass::showsRealCopy()`) |
| `core.mailSafety` | `environment` | `info` | Pojistka pošty | režim pojistky `redirect`, `allowlist` nebo `drop` (text podle režimu) |
| `core.trial` | `dataSource` | `info` | Zkušební režim | zdroj dat je ve zkušebním režimu (`operatingMode: trial`, `docs/ds-mode.md`) — data jdou smazat; vidí ji každý přihlášený |
| `core.readOnly` | `dataSource` | `warning` | Jen ke čtení | stav zdroje dat `read_only` |
| `core.cronOff` | `dataSource` | `info` | Cron vypnutý | periodické úlohy zdroje dat vypnuté |

Doplněk položku dodává stejně: `imports.core` ukazuje ve skupině
`dataSource` položku „Převod dat“ (`imports.core.conversion`, tón `info`),
dokud ve zdroji dat probíhá převod z jiného systému — s akcí `open_viewer`
jen pro správce (`docs/import-converter.md` § 7 → Stavový řádek, #185 D36).

**Úloha na pozadí** patří do skupiny `jobs` a nese `progress`. Příklad
z téhož doplňku (`imports.core.jobs`, #185 D60) — položka je vidět jen po
dobu běhu a jen správci:

```php
return [new StatusItem(
    'imports.core.jobs',
    StatusItem::GROUP_JOBS,
    StatusItem::TONE_INFO,
    'cloud-download',
    $texts->t('jobs.label.fetch', 'Fetching a snapshot'),   // štítek v řádku
    $text,                                                  // zdroj, fáze, kdo a kdy
    10,
    [['id' => 'openSource', 'label' => '…', 'kind' => 'open_viewer',
      'target' => ['viewerId' => 'imports.core.sources', 'recordId' => $sourceId]]],
    ['done' => 1_048_576, 'total' => 4_194_304],            // jen se známým celkem
)];
```

- `progress` posílej jen tehdy, když celek znáš a `done` ho nepřeroste
  (konstruktor jinak položku odmítne) — jinak ho vynech a průběh řekni
  textem.
- Položka má zmizet, jakmile úloha neběží: výsledek ani chyba do
  stavového řádku nepatří (hláška u záznamu). Úlohu, kterou žádný proces
  nedělá, poskytovatel ukazovat nesmí — stav odvozuj při čtení jako
  evidence úloh převodu (`docs/raw-layer.md` kap. 13.7).
- Akce záznamu, která úlohu spustí, se o stavový řádek nestará: frontend
  ho po každé úspěšné akci obnoví hned (`docs/frontend.md` → Stavový
  řádek).

Položky zařízení (připojení, most nativní aplikace) skládá frontend ve
stejném storu (`docs/frontend.md` → Stavový řádek).

### Pole `journalEventHandlers`, `openItemLookup` a `journalContributors`

Hooky účtování pro cizí moduly (saldokonto): účtovací enginy na modulu
`economy.accbal` nezávisí, ten se registruje sám.

```jsonc
"journalEventHandlers": [
    { "class": "Shipard\\Module\\Economy\\Accbal\\JournalLedgerHandler",       "events": ["journalWritten"] },
    { "class": "Shipard\\Module\\Economy\\Accbal\\ClearingRerouteHandler",     "events": ["journalWritten"] },
    { "class": "Shipard\\Module\\Economy\\Accbal\\CaseClosureRerouteHandler", "events": ["journalWritten"] }
],
"openItemLookup": "Shipard\\Module\\Economy\\Accbal\\LedgerOpenItemLookup",
"journalContributors": ["Shipard\\Module\\Economy\\Accbal\\CaseClosureContributor"]
```

- `journalEventHandlers` — registrace `{class, events}` **bez `table`**
  (událost `journalWritten(sourceKind, sourceId)` vysílají oba účtovací
  enginy po commitu (pře)zápisu i vymazání deníku zdroje). Čte se za běhu
  (`JournalEventHandlerLoader` → `JournalEventDispatcher`). **Pořadí je
  významové** — handlery se volají v pořadí resolvovaných modulů × pořadí
  pole, výjimka se zaloguje a spolkne; handler dědí z
  `AbstractJournalEventHandler` (settery `db`/`config`/`dsConfig` +
  `journalEvents` = dispatcher sám, pro handlery, které samy účtují).
- `openItemLookup` — holý FQCN, **jeden poskytovatel per DS** (dvě
  registrace = `LogicException` v `OpenItemLookupLoader`; bez registrace
  `NullOpenItemLookup`). Rozhraní `Shipard\Core\Accounting\OpenItemLookup`,
  báze `AbstractOpenItemLookup` (settery). Používá ho bankovní účtovací
  engine (účet úhrady = účet otevřeného předpisu, jinak clearing —
  `docs/bank.md` §6.1) a `ClearingRouter`; do document handlerů ho vkládá
  `DocumentEventHandlerLoader` automaticky. Detaily `docs/accounting.md`
  §7.1, `docs/accbal.md` rozhodnutí #19.
- `journalContributors` — seznam FQCN (#79 D3b), **víc modulů smí
  přispívat**, pořadí = pořadí resolvovaných modulů × pořadí pole;
  neexistující třída nebo třída bez rozhraní = `LogicException`
  v `JournalContributorLoader`, bez registrace prázdná
  `JournalContributorSet`. Rozhraní
  `Shipard\Core\Accounting\JournalContributor`, báze
  `AbstractJournalContributor` (settery). Volají ho **oba** účtovací
  enginy po sestavení řádků a před zápisem deníku — contributor vrátí
  požadavky na další řádky (kategorie předpisu nebo přesný účet), engine
  je doplní. Sadu injektují oba dispatchery (`setJournalContributors`)
  a loadery si ji při nepředání sestaví z modulů. Detaily
  `docs/accounting.md` §7.1, `docs/accbal.md` §5.8.

### Pole `documentEventHandlers`

Hook na události dokumentů **cizí** tabulky — modul reaguje na změny
dokumentů, aniž by vlastník tabulky na něm závisel (např. `economy.accounting`
účtuje `docs_core_heads`; později sklad, saldo). Registrace se čtou za běhu
(`DocumentEventHandlerLoader`, vzor `documentClasses`), dispatch dělá
`TableGateway` přes `DocumentEventDispatcher`.

Cílem nemusí být jen dokladová tabulka — handler lze registrovat i na
**číselník jiného modulu**: `docs.core` se hákuje na
`economy_codebooks_cash_desks` (`CashDeskSeriesEventHandler`, `afterSave`)
a po uložení pokladny do stavu 40 jí zakládá vázané číselné řady;
`economy.vat` stejně seeduje instance tvrzení po uložení registrace DPH.
Pozor na přechody stavu: bez `stateTransitionsRunDocumentHooks: true` na
tabulce jde změna stavu z UI přímým UPDATE a **žádný handler se nespustí** —
číselník, na který se hákuje kvůli stavu, musí mít flag zapnutý.

```jsonc
"documentEventHandlers": [
    {
        "table": "docs_core_heads",
        "class": "Shipard\\Module\\Economy\\Accounting\\DocsHeadsEventHandler",
        "events": ["stateChanged", "beforeDelete"]
    }
]
```

Sémantika událostí:

- **`beforeSave`** — uvnitř save transakce, po `Document::beforeSave()`
  a **před** zápisem hlavičky; child sety jsou v `$data` ještě přítomné
  a handler smí `$data` mutovat (dopočet sloupců hlavičky vlastněných
  cizím modulem — extension sloupce, např. `economy.vat` plní
  `vat_period`/`cs_period`/`rs_period` na `docs_core_heads`). Výjimka se
  **propaguje**, transakce se rollbackne a uložení selže.
- **`afterSave`** — po commitu a po `Document::afterSave()`, při **každém**
  uložení bez ohledu na změnu stavu (např. seed instancí tvrzení po
  uložení registrace DPH). Výjimka se zaloguje a **spolkne**; vedlejší
  efekty musí být idempotentní.
- **`stateChanged`** — po commitu uložení a po `afterSave`, jen pokud se
  `docState` reálně změnil. Přechod poskytuje `Document::getStateTransition()`
  (plní `trackStateChange`); pro nový záznam vzniklý rovnou mimo Koncept
  (import) je `old = 0`. Výjimka handleru se zaloguje a **spolkne** —
  uložení dokladu nesmí selhat kvůli hooku.
- **`beforeDelete`** — uvnitř delete transakce, před mazáním child tabulek
  (handler maže závislá data, např. řádky deníku). Výjimka se **propaguje**
  a transakce se rollbackne.

Handler dědí z `AbstractDocumentEventHandler` (settery `setDb`/`setConfig`/
`setDsConfig`, injektuje dispatcher). Víc handlerů na tabulku se volá
v pořadí registrace modulů.

Na co handler narazí (zkušenost doplňku evidence tržeb, #171 fáze 2):

- **Chyba z `beforeSave` není chyba pole.** `ValidationResult` se staví
  dřív a handler k němu nemá přístup. `\DomainException` gateway převede
  na 422 `DOMAIN_ERROR` a formulář ji ukáže jako hlášku nad poli; jakákoli
  jiná výjimka je 500. Chybu u konkrétního pole umí jen `Document::validate()`
  vlastníka tabulky.
- **`beforeDelete` se pro hlavní záznam z aplikace nevolá.** Doklad se
  „maže“ přechodem do stavu Smazáno a generické `DELETE` jde mimo gateway;
  `deleteDocument` volá jen mazání řádku sub-tabulky. Kdo má smazání
  zabránit, hlídá přechod stavu v `beforeSave` (`\DomainException`).
- **`stateChanged` z `DocumentApplier` běží uvnitř jeho transakce** —
  „po commitu“ platí jen pro uložení z formuláře. Zápis handleru do
  databáze se s dokladem vrátí, vedlejší efekt mimo databázi ne; handler,
  který posílá něco ven, to v otevřené transakci
  (`NestedTransaction::isActive()`) odloží na úlohu cronu.
- **Importní mód handler nevidí** — marker `_importNumber` je v tu chvíli
  pryč. Doklad převzatý importem pozná podle trvalého sloupce hlavičky
  `imported` (`docs/document-system.md` § 8b).
- **`ServerConfig` handler nedostává** — sekci `server.json` si modul čte
  sám (#178). Pozn.: cesta `DocRowsDocument::recomputeHeader`
gateway obchází — z přepočtu řádků se eventy nevyvolávají (stav se tam nemění).

### Pole `keepOnReset`

Volitelné pole názvů **vlastních** tabulek modulu, které příkaz
`shpd-ds ds-reset` nesmaže (systémové/konfigurační tabulky vs. data).
Vše neuvedené reset dropuje a rekreuje. Položky musí být tabulky vlastněné
tímto modulem (uvedené v `tables`), jinak nahlášení modulu skončí fatální
chybou (záchyt překlepů a zákaz „chránit" cizí tabulku).

Funguje i pro third-party moduly z `extraModulesPath` — každý modul si sám
deklaruje, co je systém a co data.

```jsonc
// modules/core/system/module.jsonc — chráníme všechny systémové tabulky
"keepOnReset": [
    "core_system_users",
    "core_system_sessions",
    "core_system_settings",
    "core_system_api_keys",
    "core_system_rate_limits"
]

// modules/core/mail/module.jsonc — konfigurace (AI profily, SMTP sendery),
// ne data (outbox a log se při resetu mažou)
"keepOnReset": [
    "core_mail_ai_profiles",
    "core_mail_senders"
]
```

Viz [docs/cli.md](cli.md) → `ds-reset`.

### Pole `clearSettingsOnReset`

Volitelné pole objektů `{key, table}`: nastavení v `core_system_settings`
(tabulka je `keepOnReset`, reset ji nemaže), jehož hodnota je **id řádku**
tabulky `table`. `ds-reset` takový klíč smaže, **jen když tabulku `table`
skutečně dropuje** — řádek je pryč a id by po `ds-upgrade` ukázalo na
cokoli, co stejné id dostane příště (#131 D42: řada „Majetek“ se po resetu
nezaložila, protože provisioner vyplněné nastavení nepřepisuje, a klíč pak
mířil na pokladní řadu). Po smazání klíč znovu nastaví provisionery
`ds-upgrade`. S `--keep=<table>` klíč zůstává (id dál platí); na zdroji dat
bez `core_system_settings` se nic nemaže. `--dry-run` klíče vypíše jako
`[clear] <key> (id in <table>)`.

Deklaruje modul, který klíč **vlastní**; `table` smí patřit jinému modulu
(říká, kam id míří). Oba řetězce jsou povinné a neprázdné, jinak načtení
modulu skončí chybou.

```jsonc
// modules/economy/assets/module.jsonc — řada účetních dokladů majetku
"clearSettingsOnReset": [
    { "key": "economy.assets.accountingSeries", "table": "docs_core_number_series" }
]
```

Datové sady tytéž klíče nenesou (`SetupExporter::SETTINGS_EXCLUDED`,
[docs/datasets.md](datasets.md)); test parity hlídá, že konstanta odpovídá
deklaracím modulů.

### Pole `provisioners`

Volitelné pole objektů `{class, order?}` (#174 D28): **výchozí data, bez
kterých modul ve zdroji dat nejde používat** — typicky seedové druhy
číselníku. Modul je zakládá sám; `ds-upgrade` žádný modul nejmenuje, takže
stejně zakládá svá data jádro, doplněk i modul z dalšího kořene.

```jsonc
// modules/facility/buildings/module.jsonc — výchozí druhy smluv
"provisioners": [
    { "class": "Shipard\\Module\\Facility\\Buildings\\ContractKindsProvisioner" }
]
```

Třída implementuje `Shipard\Core\Module\ModuleProvisioner`:

```php
public function provision(ModuleProvisionContext $context): array;
// → ['contract kinds' => ['created' => 7, 'existing' => 0]]
```

`ModuleProvisionContext` nese spojení zdroje dat (`db`), jeho konfiguraci
(`dsConfig`) a zkompilovanou konfiguraci modulů v jazyce výchozích dat
zdroje dat (`config` — `ProvisioningLanguage`, viz Výchozí jazyk; `null`,
když kompilát nejde načíst — provisioner pak nic nezakládá odhadem). Návratová hodnota jsou počty po skupinách záznamů,
klíč je anglický popisek do výpisu `ds-upgrade`.

Pravidla:

- **Běží vždy** — po synchronizaci schématu, i pod `skipProvisioning`
  a po `ds-reset` (ten `ds-upgrade` volá). Proto sem nepatří nic, co se
  u převáděného zdroje dat přenáší ze starého systému; referenční data
  jádra, která `skipProvisioning` vypíná (jednotky, osnova, fiskální roky,
  číselné řady), zůstávají v `DsUpgradeCommand`.
- **Idempotence** — druhý běh nic nezaloží a nic nepřepíše. Existující
  záznam se pozná podle stabilního klíče (`system_code`) v jakémkoli stavu;
  archivovaný ani smazaný se nevrací a uživatelem upravený se nemění.
- Jen **aktivní moduly** zdroje dat, v pořadí resolvovaných modulů
  (závislost před závislým) a `order` v modulu (výchozí 500).
- Třída leží v namespace svého modulu a jde vytvořit bez argumentů
  konstruktoru; neznámý klíč položky nebo třída uvedená dvakrát je chyba
  načtení modulu. Hlídá `ModuleProvisionerRules` nad stromem.
- **Výjimka ukončí `ds-upgrade` chybou** se jménem modulu a třídy — na
  rozdíl od rozšíření UI se nepřeskakuje, modul by zůstal bez dat, která
  potřebuje. `ds-module enable` v tom případě nechává modul zapsaný
  v `main.json`; po opravě stačí `ds-upgrade` znovu.

Provisionery jádra z doby před tímto polem (druhy míst, AI funkce, pravidla
předzpracování pošty…) zůstávají volané napevno z `DsUpgradeCommand`.

### Pole `disableChecks`

Volitelné pole objektů `{class, order?}` (#178 D10, U4): **kontroly před
vypnutím modulu**. Modul sám řekne, co by vypnutím zůstalo viset —
rozpracovaná data, která jeho periodické úlohy už nedokončí, nebo agenda,
která přestane běžet. Jádro žádný modul nejmenuje; stejný bod používá
doplněk i modul z dalšího kořene.

```jsonc
// modules/economy/salesRegistration/module.jsonc
"disableChecks": [
    { "class": "Shipard\\Module\\Economy\\SalesRegistration\\Addon\\SalesDisableCheck" }
]
```

Třída implementuje `Shipard\Core\Module\ModuleDisableCheck`:

```php
/** @return list<ModuleDisableFinding> prázdné = nic nebrání */
public function check(ModuleDisableCheckContext $context): array;

// ModuleDisableFinding::block('…text…', 3)    — vypnout nejde
// ModuleDisableFinding::warning('…text…', 1)  — uživatel potvrdí
```

`ModuleDisableCheckContext` nese spojení zdroje dat (`db`), jeho
konfiguraci (`dsConfig`), zkompilovanou konfiguraci **v jazyce textů**
(`config`, `null` bez kompilátu) a ten jazyk (`language`). Text nálezu jde
z katalogu modulu a počet je jeho součástí (bez skloňování —
„Smluv …: {count}“); `count` nálezu je navíc pro otisk a evidenci.

Pravidla:

- Kontroly běží pro **každý modul, který vypnutím přestane být aktivní**
  — i pro závislost, která zhasne s vypínaným doplňkem
  (`AddonPlan::$deactivated`). Pořadí: resolvované moduly (závislost před
  závislým), v modulu `order` (výchozí 500). Běh je na jednom místě
  (`ModuleDisableChecks::run()`), volá ho stránka Doplňky
  i `ds-module disable`.
- **Blok** vypnutí nepustí: v aplikaci nikdy, v konzoli ho přebije
  `ds-module disable --force` (zapíše se do evidence změn). **Varování**
  uživatel v aplikaci potvrdí; konzole ho jen vypíše.
- **Fail-closed:** výjimka z kontroly i výsledek mimo kontrakt je
  blokující nález „Kontrolu doplňku X nešlo provést“ (text jádra
  `core.system.addonTexts`) a záznam v logu. Neznámý stav není důvod modul
  vypnout — kontrola proto výjimku z databáze nechytá.
- Kontrola **jen čte**, nic neopravuje. Texty v CLI jsou anglicky
  (kontext s konfigurací `en`).
- Třída leží v namespace svého modulu a jde vytvořit bez argumentů
  konstruktoru; neznámý klíč položky nebo třída uvedená dvakrát je chyba
  načtení modulu. Hlídá `ModuleDisableCheckRules` nad stromem (společný
  základ s provisionery: `ModuleClassRules`).

První kontroly: **Evidence tržeb** — neuzavřené tržby (čekají, odesílají
se, selhaly) = blok, registrace V pořádku platná k dnešku = varování;
**Budovy** — smlouvy V pořádku s nastavenou fakturací = varování (stejná
podmínka jako zdroj periodické fakturace,
`ContractInvoicingSource::INVOICED_WHERE`).

### Pole `goLiveHandlers`

Volitelné pole objektů `{class, order?}` (#56 D13, U12): **co pro modul
znamená přechod zdroje dat do ostrého provozu** (`shpd-ds ds-mode live`,
[ds-mode.md](ds-mode.md) § 5). Modul sám řekne, co ve svých datech vidí,
a uzavře, co patří režimu, který končí — typicky frontu, ze které by po
změně režimu něco odešlo ven. Jádro žádný modul nejmenuje a stejné nálezy
ukáže konzole i aplikace. Tvar, pravidla i běh jsou podle `disableChecks`.

```jsonc
// modules/core/mailOutbound/module.jsonc
"goLiveHandlers": [
    { "class": "Shipard\\Module\\Core\\MailOutbound\\GoLive\\MailGoLiveHandler" }
]
```

Třída implementuje `Shipard\Core\DataSource\GoLiveHandler`:

```php
/** @return list<GoLiveFinding> prázdné = modul k přechodu nic neříká */
public function check(GoLiveContext $context): array;

/** @return list<GoLiveFinding> prázdné = uzavřeno; blok = něco zůstalo */
public function finishPrevious(GoLiveContext $context): array;

// GoLiveFinding::block('…', 3)    — přechod nejde provést
// GoLiveFinding::warning('…', 7)  — uživatel to má vidět před potvrzením
// GoLiveFinding::info('…', 64)    — co se při přechodu stane
```

`GoLiveContext` nese spojení zdroje dat (`db`), jeho konfiguraci
**v režimu, který končí** (`dsConfig` — `from()`, `fromConversion()`),
zkompilovanou konfiguraci v jazyce textů (`config`, `null` bez kompilátu),
jazyk, příznak `empty` (přechod data smaže), čas (`now` — handler nečte
globální hodiny) a nepovinně `serverConfig`, `documents`, `tables`
a `dispatcher` jako kontext akce záznamu.

Pravidla:

- Handlery běží pro **moduly aktivní ve zdroji dat**, v pořadí resolveru
  a `order` v modulu (výchozí 500). Běh je na jednom místě
  (`GoLiveHandlers::check()` / `finishPrevious()`), volá ho jen služba
  přechodu `Core\DataSource\GoLive`.
- **`check()` jen čte.** Běží při sestavení plánu a znovu pod zámkem
  zdroje dat. Blok přechod zastaví a přebít nejde.
- **`finishPrevious()`** běží v údržbě a **pod starým režimem**: pravidla
  režimu, který končí (pojistka pošty, trasa tržeb), ještě platí. Co
  uzavřít nejde, vrátí jako blok — přechod pak skončí **před** změnou
  režimu. Služba ho volá dvakrát po sobě, takže musí být idempotentní.
- **Fail-closed:** výjimka i výsledek mimo kontrakt je blokující nález
  (texty jádra `core.system.goLiveTexts`) a záznam v logu; ostatní handlery
  běží dál. Handler proto výjimku z databáze nechytá.
- Texty nálezů jsou z katalogu modulu v jazyce kontextu, v CLI anglicky;
  počet je součástí textu (bez skloňování).
- Třída leží v namespace svého modulu a jde vytvořit bez argumentů
  konstruktoru. Hlídá `GoLiveHandlerRules` nad stromem (společný základ
  `ModuleClassRules`).

První handlery: **odchozí pošta** (`core.mailOutbound` — z převodu vyřídí
celou frontu pod jeho pojistkou, `MailOutboxService::settleQueue()`),
**evidence tržeb** (z převodu pustí záchrannou síť a uzavře celou frontu,
`SaleQueue::settleAll()`), **převod dat** (`imports.core` — běžící úloha
je blok) a **periodická fakturace** (varování, kolik období vystaví první
denní běh).

### Pole `settingsItems`

Položky, které modul přidává do navigačního stromu režimu **Nastavení**.
Každá položka patří do sekce (definované v cfgItem `global.settingsSections`,
viz `modules/install/base/config/settingsSections.jsonc`) a odkazuje na
**právě jeden** cíl — `viewer`, `table`, nebo `page`:

```jsonc
"settingsItems": [
    { "viewer": "core.units", "section": "items" },
    { "table": "base_persons_contacts", "section": "other", "subsection": "other.persons", "order": 10 },
    { "page": "appSettings", "section": "app", "order": 10 }
]
```

| Pole | Typ | Povinné | Popis |
|------|-----|---------|-------|
| `viewer` / `table` / `page` / `panel` | string | Právě jedno | ID vieweru, název tabulky, ID settings page (z `settingsPages` téhož modulu), nebo ID panelu (z `panels` téhož modulu — klientská komponenta, mapa `panelComponents` v `ContentArea.svelte`; vzor `core.devices` → Toto zařízení, viz [app-settings.md](app-settings.md)). Panel v Nastavení `adminOnly` nečte — co smí ne-administrátor, řeší komponenta a server |
| `section` | string | Ano | ID sekce v Nastavení |
| `subsection` | string | Ne | ID podsekce |
| `order` | int | Ne | Pořadí v rámci sekce |
| `visibilityClass` | string | Ne | FQCN implementace `Shipard\Core\Navigation\NavItemVisibilityGate` — runtime podmínka viditelnosti odvozená z dat (protějšek `navigationProviders`, který položky přidává). Fail-open: bez DB, při chybějící třídě i při výjimce se položka zobrazí. První konzument: `VatAgendaNavGate` (agenda DPH u neplátce bez jediné registrace, `ds-setup.md` D11) |

Položky s vadnou strukturou (chybějící `section`, víc než jeden cíl) se
tolerantně přeskakují. Tabulky/viewery uvedené v `settingsItems` se
automaticky skrývají z hlavního navigačního stromu.

### Sekce hlavního sidebaru — `global.navSections` + `navSection`

Hlavní navigace (app mód) seskupuje viewery a tabulky do **sémantických
sekcí**, ne podle prefixu module ID. Mechanismus je paralelní k Nastavení:

- **cfgItem `global.navSections`**
  (`modules/install/base/config/navSections.jsonc`) definuje sekce sidebaru —
  `id`, `name`/`name:cs`/`name:en`, `icon`, `order`. Stejná struktura jako
  `global.settingsSections` (ploché sekce, bez podsekcí). Registruje se přes
  `config[]` v `module.jsonc` úplně stejně jako settingsSections; po přidání
  je nutný `vendor/bin/shpd-ds ds-upgrade`, aby se dostal do
  `compiled.<jazyk>.json`.
- **`navSection` + `navOrder` na vieweru** (`viewers[]`) — id sekce z
  navSections a pořadí v sekci (int). Tabulky bez vieweru (generický fallback
  item) je mohou nést v `tables/*.jsonc`.
- **Sentinel `navSection: "_top"`** = root-level leaf nad sekcemi (Došlá pošta,
  Úkoly). Řadí se dle `navOrder` společně se syntetickými Dashboard
  (`_order` 20) a Chat (`_order` 25) — položka s `navOrder` < 20 se zobrazí
  před Dashboardem (portál hostingu má 10).
- **Panel v hlavní navigaci:** panel z `panels[]` (viz
  [app-settings.md](app-settings.md) — „Panel — klientská komponenta
  v navigaci"), který deklaruje `navSection` (+ volitelně `navOrder`),
  se emituje i do hlavní navigace jako `{type: 'panel', panelId}`. Panel
  bez `navSection` zůstává jen v Nastavení/Účtu. Vzor: `hostingPortal`
  v `hosting.core` (`navSection: "_top"`, `navOrder: 10`).
- **`adminOnly` na deklaraci vieweru/panelu:** ne-adminovi se položka
  nevrací. Nezávisle na tom `NavigationController` ne-adminovi ořezává
  položky nad tabulkami s prefixem `core_system_` nebo s `adminOnly: true`
  v definici tabulky — tentýž zdroj pravdy, který na datech vynucuje
  `TableAccessGuard`. Navigace tak jen zrcadlí serverové bariéry.
  **Pozor na sémantiku vrstev:** viewer-level `adminOnly` je **úklid
  navigace, ne serverová bariéra** — data chrání jen table-level
  `adminOnly` / prefix `core_system_` (`TableAccessGuard`). Typický
  případ: viewer dosažitelný ne-adminům jinou cestou (dashboard karta
  s akcí `open_viewer`/`open_form`) — vzor `core.alerts.alerts`
  (task `hosting-07b`, D7): viewer `adminOnly`, tabulka bez.
- **Root leaf Chat** se emituje jen při aktivním `core.chat`
  (`core_chat_conversations` v runtime tabulkách) a ne-adminovi na DS
  s aktivním `hosting.core` se nevrací — identické s capability `chat`
  v `GET /_ui/dashboard` (viz [dashboard.md](dashboard.md)).
- **Fallback:** viewer/tabulka bez `navSection` (nebo s neznámou sekcí) padá do
  sekce `system`. Prázdné sekce se ve výstupu vynechají.
- **Vlastní sekce modulu** (#170 D13): položku do **existující** sekce modul
  přidá tak, že její `id` uvede v `navSection` — bez dalšího. **Novou** sekci
  deklaruje polem `navSections` ve svém `module.jsonc` (viz níže); potřebuje
  ji hlavně doplněk, který nemá kam dát svou agendu. Sekce instalačních
  modulů zůstávají v `config/navSections.jsonc`.

```jsonc
"viewers": [
    {
        "id": "docs.invoicesIn.heads",
        "name:cs": "Faktury přijaté", "name:en": "Received invoices",
        "icon": "invoice-in",
        "table": "docs_core_heads",
        "class": "…",
        "navSection": "purchase",   // sekce z global.navSections
        "navOrder": 10              // pořadí v sekci
    }
]
```

#### Vlastní sekce modulu — `navSections` a `settingsSections`

```jsonc
"navSections": [
    { "id": "facility", "name": "Facility", "name:cs": "Správa budovy",
      "name:en": "Facility", "icon": "company", "order": 37 }
],
"settingsSections": [
    { "id": "facility", "name": "Facility", "name:cs": "Správa budovy",
      "name:en": "Facility", "icon": "company", "order": 16 }
]
```

- Tvar položky je stejný jako v `navSections.jsonc` / `settingsSections.jsonc`
  instalačního modulu: `id` (`[a-z][a-zA-Z0-9]*`), `name` s jazykovými
  variantami a celočíselné `order` jsou povinné, `icon` volitelný. Sekce
  Nastavení smí nést `subsections` — podsekce má `id` ve tvaru
  `<id sekce>.<název>` (jako `other.system`), `name` a `order`. Chybný tvar
  nebo neznámý klíč je `InvalidArgumentException` při načtení modulu.
- `ConfigCompiler` sekce aktivních modulů **připojí** do `sections` cfgItemu
  `global.navSections`, resp. `global.settingsSections`, který dodal
  instalační modul — před lokalizací, takže `name:cs` se přeloží stejně jako
  u sekcí ze souboru. Pořadí v poli nehraje roli, oba controllery řadí podle
  `order`.
- **Shodné `id`** se sekcí instalačního modulu nebo se sekcí jiného modulu je
  chyba kompilace (`RuntimeException` se jmény obou modulů), ne tiché
  přepsání. Sekce deklarovaná ve zdroji dat, kde cfgItem žádný instalační
  modul nedodal, je také chyba — zdroj dat bez instalačního modulu
  nepodporujeme.
- Modul smí přidat jen **vlastní** sekci (případně s podsekcemi); podsekci do
  cizí sekce Nastavení nepřidává.
- Sekce bez položek se nevykreslí — prázdné sekce vynechává
  `NavigationController` i `SettingsController`.

**Viewer bez `table`:** klíč `table` je volitelný. Viewer bez tabulky
(přehled z konfigurace, vzor `core.ai.modelCatalog`) přepisuje
`TableViewer::loadRecord()`, nemá formulář ani zámky a v hlavní navigaci
se neobjeví — deklaruje se v `settingsItems`. Detaily `docs/frontend.md`
→ Registrace vieweru.

**`hideFromNavigation` na vieweru:** kromě tabulky (`tables/*.jsonc`) lze
`hideFromNavigation: true` deklarovat i na vieweru v `module.jsonc`. Skryje
**jen ten viewer**; sdílenou tabulku dál zobrazují ostatní viewery (vzor:
souhrnný `docs.core.heads` skrytý, ale Faktury přijaté/vydané nad sdílenou
`docs_core_heads` viditelné). Tabulka reprezentovaná jakýmkoli viewerem se
nikdy nevykreslí jako syrový fallback table item.

Seskupování provádí `NavigationController` (`src/Api/Controller/`); API tvar
odpovědi je shodný se starým prefix-groupingem, takže `Sidebar.svelte` se
nemění. Detaily viz [docs/frontend.md](frontend.md) — „Sidebar — dynamická
navigace ze serveru".

### Pole `settingsPages`

Server-driven stránky vlastností — třetí typ obsahu v Nastavení vedle
vieweru a tabulky. Hodnoty polí žijí v key-value tabulce
`core_system_settings` (`id` pole = klíč, tečkové namespacy). Stránka se
zapojuje do navigace přes `settingsItems` s `page`.

```jsonc
"settingsPages": [
    {
        "id": "appSettings",
        "name": "Application",
        "name:cs": "Aplikace",
        "icon": "settings",
        "fields": [
            {
                "id": "app.name",              // klíč v core_system_settings
                "type": "text",
                "name:cs": "Název zdroje dat", "name:en": "Data source name",
                "hint:cs": "Plný název — výchozí hodnota pochází z instalace.",
                "maxLength": 120
            },
            {
                "id": "app.icon",
                "type": "image",
                "slot": "icon",                // branding slot (viz app-settings.md)
                "name:cs": "Ikona aplikace", "name:en": "Application icon"
            }
        ]
    }
]
```

Typy polí (`text` jako default, `image`, `select`, `color`, `checkbox`,
`theme`, `shell`, `language`, `avatar`), mezinadpis bez hodnoty
(`section`) a jejich atributy popisuje
[docs/app-settings.md](app-settings.md) §6. `name`/`hint` jsou
vícejazyčné (`:cs`/`:en` suffixy, standardní fallback chain). Pole s
neznámým typem nebo bez `id` se tolerantně přeskakují. `image` pole
neukládá hodnotu přes stránku — odkazuje na branding slot s vlastním
upload endpointem.

Endpointy, ukládání a branding sloty: [docs/app-settings.md](app-settings.md).

### Instalační modul — příklad

```jsonc
{
    "id": "install.base",
    "name": "Base installation",
    "name:cs": "Základní instalace",
    "name:en": "Base installation",
    "description": "Base set of modules for system operation",
    "description:cs": "Základní sada modulů pro provoz systému",
    "description:en": "Base set of modules for system operation",
    "dependencies": [
        "core.system",
        "base.persons"
    ]
}
```

Instalační modul nemá vlastní tabulky ani konfigurace — slouží výhradně jako metabalík, který přes závislosti zajistí aktivaci potřebných modulů.

---

## 6. Závislosti

### Pravidla

- Závislosti jsou jednoduché — bez verzování (celý systém je jedno monorepo s jednou verzí)
- Modul deklaruje závislosti v poli `dependencies` v `module.jsonc`
- Závislosti jsou tranzitivní: pokud A závisí na B a B závisí na C, pak aktivace A aktivuje i B i C
- **Cirkulární závislosti jsou chyba** — systém je musí detekovat a odmítnout (ignorovat modul s cyklickou závislostí)

### Řešení závislostí — algoritmus

1. Načíst seznam aktivovaných modulů z konfigurace zdroje dat
2. Pro každý aktivovaný modul rekurzivně načíst závislosti
3. Detekovat cykly (DFS s detekcí back-edge)
4. Pokud je nalezen cyklus — zalogovat chybu, přeskočit problematický modul
5. Topologicky seřadit moduly (závislosti před závislými)
6. Výsledné pořadí se použije pro:
   - Vytváření tabulek (nejdříve tabulky modulů bez závislostí)
   - Aplikaci extensions (až po vytvoření cílových tabulek)
   - Kompilaci konfigurace

---

## 7. Tabulky

### Pojmenování tabulek

Formát: `{skupina}_{modul}_{tabulka}`

Příklady:
- `core_system_users`
- `core_system_sessions`
- `base_persons_contacts`
- `economy_docs_heads`
- `economy_docs_rows`

Pravidla:
- Malá písmena, podtržítka jako oddělovač
- Prefix vždy odpovídá modulu, který tabulku vlastní
- Název tabulky je globálně unikátní v rámci databáze

### Definiční soubor tabulky

Umístění: `modules/{skupina}/{modul}/tables/{id_tabulky}.jsonc`

Podrobný formát definice tabulky bude specifikován v samostatném dokumentu `docs/table-definitions.md`.

### Extensions — rozšíření tabulek

Extension je JSONC soubor, který přidává sloupce, indexy nebo cizí klíče do tabulky jiného modulu.

Umístění: `modules/{skupina}/{modul}/extensions/ext-{cilova-tabulka}.jsonc`

Extension může přidat:
- Nové sloupce
- Nové indexy
- Nové cizí klíče

Extension nemůže:
- Odebírat existující sloupce, indexy nebo klíče
- Měnit definici existujících sloupců (to může jen vlastník tabulky)

**Pořadí aplikace:**
1. Nejprve se sestaví základní definice všech tabulek z jejich vlastnících modulů
2. Poté se aplikují extensions v pořadí daném topologickým seřazením modulů (podle závislostí)
3. Modul s extension musí mít v `dependencies` uveden modul vlastnící cílovou tabulku

---

## 8. Konfigurace modulů

### Definiční soubory

Každý modul může definovat libovolný počet konfiguračních položek. Konfigurační soubor je JSONC s libovolnou datovou strukturou — sazby DPH, typy dokladů, definice virtuálních skupin atd. Obsahová pole mohou být vícejazyčná.

### ID konfigurace

ID konfigurace je globální identifikátor ve formátu tečkové notace. Nemusí odpovídat ID modulu — existují i globální/nesystémové konfigurace.

Příklady:
- `economy.docs.vatRates` — sazby DPH (patří modulu `economy.docs`)
- `economy.docs.docTypes` — typy dokladů
- `base.persons.virtualGroups` — virtuální skupiny osob
- `global.currencies` — příklad globální konfigurace

### Kompilace konfigurace

Všechny konfigurační soubory ze všech aktivních modulů se „zkompilují" — jeden soubor na jazyk:

**Umístění:**
```
/opt/shipard/data-sources/{ds-id}/config/configuration/compiled.cs.json
/opt/shipard/data-sources/{ds-id}/config/configuration/compiled.en.json
```

**Struktura kompilovaného souboru (compiled.cs.json):**

```json
{
    "_meta": {
        "compiled": "2026-03-14T10:30:00+01:00",
        "version": "0.1.0",
        "language": "cs",
        "modules": ["core.system", "base.persons", "economy.docs"]
    },
    "items": {
        "economy.docs.vatRates": {
            "rates": [
                {"id": "standard", "rate": 21, "name": "Základní sazba"},
                {"id": "reduced1", "rate": 12, "name": "Snížená sazba"}
            ]
        },
        "base.persons.virtualGroups": {
            "groups": [
                {"id": "suppliers", "name": "Dodavatelé"},
                {"id": "customers", "name": "Odběratelé"}
            ]
        }
    }
}
```

V kompilovaných souborech jsou vícejazyčné suffixy odstraněny — pole `name` vždy obsahuje hodnotu pro daný jazyk.

**Přístup v aplikaci:**

```php
$lang = $user->getLanguage(); // "cs"
$config = ConfigRuntime::load($dataSourcePath, $lang);
$vatRates = $config->cfgItem('economy.docs.vatRates');
// $vatRates['rates'][0]['name'] === "Základní sazba"
```

Soubor se načítá při startu aplikace jedním čtením z disku.

---

## 9. Aktivace modulů ve zdroji dat

### Konfigurace — `config/main.json`

Do konfigurace zdroje dat se přidá pole `modules` a `defaultLanguage`
(heslo k databázi v `main.json` není — žije v `secrets/db.password`,
viz [operations/secrets.md](operations/secrets.md) §5):

```json
{
    "id": "a3f2-b8c1-d4e7-f9a0",
    "name": "Naše firma s.r.o.",
    "database_name": "a3f2_b8c1_d4e7_f9a0",
    "database_user": "shpd_a3f2b8c1",
    "created": "2026-03-12T14:30:00+01:00",
    "defaultLanguage": "cs",
    "modules": [
        "install.base"
    ]
}
```

Pole `modules` obsahuje seznam přímo aktivovaných modulů. Tranzitivní závislosti se dořeší automaticky. Zdroj dat má v seznamu svůj instalační modul; další moduly (doplňky, privátní moduly) se přidávají příkazem `shpd-ds ds-module`, ne ruční úpravou souboru.

Pole `defaultLanguage` určuje jazyk, pokud informace o jazyce uživatele chybí (nepřihlášený uživatel, API volání bez jazykového kontextu).

**Sekce modulu.** Modul smí mít v `main.json` vlastní klíč nejvyšší úrovně
(`[a-z][a-zA-Z0-9]*`). Jádro ho nevykládá, jen podá:
`DataSourceConfig::section(string $key)` vrátí hodnotu, jak je v souboru,
nebo `null`. Tvar, výchozí hodnoty i chyby jsou věc třídy modulu a zapisuje
ji jen příkaz modulu přes `MainConfigFile::patch()`. Klíče, které čte jádro
(`DataSourceConfig::CORE_KEYS`), tudy číst nejde. Dnes: `importSources`
doplňku `imports.core` — párování zdroje převodu se vzdáleným zdrojem
(#185 D54, [raw-layer.md](raw-layer.md) kap. 13).

### Deaktivace modulu

Při odebrání modulu z `modules`:
- Tabulky se **neodstraňují** automaticky
- Konfigurační položky modulu se odeberou z kompilovaných souborů při další kompilaci
- Časem bude existovat servisní chod pro výmaz nepotřebných tabulek

### Doplňky

**Doplněk** je modul, který není součástí `install.base` a ve zdroji dat se zapíná — správa budovy, správa počítačové sítě (#170). První doplněk v repozitáři je `facility.buildings` (Budovy, #174 — [README](../modules/facility/buildings/README.md)). Většina firem ho nepoužije, ale je obecný a veřejný, takže patří do hlavního repozitáře. Druhý je `hosting.legacy` (Staré zdroje dat hostingu, #191 — [README](../modules/hosting/legacy/README.md)): doplněk dedikovaného zdroje dat, který se po dokončení převodů vypne; napojuje se na `hosting.core` jen přes body rozšíření `hostingAddressKeyOwners` a `hostingMailLookupSources` (kapitola 5).

**Skupina `dev`** drží vývojářské doplňky — moduly, které slouží jen k ladění a na produkční server nepatří. Jsou omezené (`"restricted": true`) a jen pro konzoli (`"offer": "none"`), takže je zdroj dat zapne jen s povolením politiky modulů serveru (10.10) a stránka Doplňky je nenabízí nikdy. První je `dev.miniAppDemo` s miniaplikací Hodiny, na které se zkouší vrstva miniaplikací ([dev/mini-app-demo.md](dev/mini-app-demo.md)).

**Umístění.** Doplněk leží v `modules/{skupina}/{modul}/` jako každý jiný modul, ve skupině podle své domény. Žádný podadresář `addons/` ani druhý kořen: ID je trvalé (tabulky, namespace, klíče konfigurace), zařazení ne — doplněk přejde do jádra a naopak změnou jednoho pole. Doplněk je vždy **jeden modul**.

**Deklarace.** Od jádra se doplněk liší jen polem v `module.jsonc`:

```jsonc
{
    "id": "facility.buildings",
    "name": "Buildings",
    "kind": "addon",
    "dependencies": ["core.system", "core.attachments", "base.persons", "base.places"]
}
```

`ModuleDefinition` vrací druh jako `ModuleKind` (`Core`, `Addon`, `Install` — instalační podle skupiny `install`). Pravidla mezi druhy drží `ModuleKindRules` a test je pouští nad celým stromem `modules/`:

- modul jádra nezávisí, ani tranzitivně, na doplňku;
- `install.base` nezávisí, ani tranzitivně, na doplňku — jiný instalační modul smí (dedikovaný zdroj dat doplněk přinese rovnou);
- každý modul je dosažitelný z některého instalačního modulu, nebo je doplněk, nebo závislost doplňku;
- příznak `restricted` má jen doplněk a doplněk bez něj nezávisí, ani tranzitivně, na doplňku s ním;
- pole `offer` s jinou než výchozí hodnotou má jen doplněk.

**Doplněk s omezením** (`"restricted": true`, #201 D1). Doplněk, který nemá mít na serveru k dispozici každý zdroj dat, dostane v `module.jsonc` vedle `"kind": "addon"` příznak `restricted` (boolean, výchozí `false`). Podléhá pak politice modulů serveru stejně jako modul z dalšího kořene: bez povolení správce serveru ho zdroj dat nevidí ani nezapne (kapitola 10.10). Dnes ho má `hosting.legacy` — patří jen hostingovému zdroji dat a který to je, říká správce serveru.

**Předpoklady** (#216 D1–D3). Doplněk nepřinese jádro, které zdroj dat nemá. Zapnutím modulu se smí nově aktivovat jen **on sám, doplňky a moduly z dalších kořenů**; modul hlavního repozitáře, který doplněk není, musí být ve zdroji dat aktivní už předtím — přichází s instalačním modulem. Nové pole k tomu není, předpoklad se odvozuje ze závislostí: `nově aktivní = resolve(přímé + modul) − resolve(přímé)`.

- Doplněk bez splněného předpokladu se **nenabízí** (stránka Doplňky, `ds-module list`) a zapnutí končí kódem `missingPrerequisite`. Výjimka nese **hranici**, ne celý uzávěr — moduly jádra, na kterých přímo závisí zapínaný modul nebo modul, který by s ním přibyl: Evidence tržeb na zdroji dat hostingu → jen `docs.core`, ne všechno, co má pod sebou. Konzole má stejné pravidlo a `--force` pro ně není.
- Proto se zdroji dat hostingu (`install.hosting`) nenabízí Evidence tržeb, Budovy ani `imports.core` a běžnému zdroji dat (`install.base`) `hosting.legacy` — ten potřebuje `hosting.core`.
- **Zapnutý** doplněk s nesplněným předpokladem (zapnutý před zavedením pravidla) zůstává vidět a jde vypnout (D3, jako #201 D6); plán vypnutí uvede v `deactivated` i jádro, které si přitáhl.

**Pole `offer`** (#216 D4–D7) říká, komu se doplněk nabízí:

| Hodnota | Význam |
|---|---|
| `"enable"` (výchozí) | zapíná a vypíná ho administrátor zdroje dat na stránce Doplňky i správce serveru z konzole |
| `"none"` | **jen konzole** — stránka Doplňky ho vypnutý neukáže, zapnutý ukáže bez tlačítek s větou, že ho spravuje správce serveru |
| `"request"` | rezervováno pro doplněk na žádost (#216 D7); loader hodnotu **odmítne** — modul s ní se nenačte |

Pole smí mít doplněk a modul z dalšího kořene; instalační modul s ním je chyba načtení, jádro s ním porušuje `ModuleKindRules`. Hodnotu drží `ModuleDefinition::$offer` (`AddonOffer`). O tom, kdo se ptá, rozhoduje **kanál volajícího** `AddonChannel`: `App` = stránka Doplňky a proces, který spustila (`ds-module … --change=<id>`), `Console` = `ds-module` z příkazové řádky — tedy i agent hostingu, který moduly převodu zapíná bez `--change` ([hosting.md](hosting.md) §5.3d). Kanál `App` doplněk s `offer: "none"` odmítne kódem `notOffered` při zapnutí, vypnutí, kontrole před vypnutím i dokončení; nedokončenou změnu takového doplňku dokončí konzole nebo další `ds-upgrade`. Posuzuje se jen modul, o který se žádá — doplněk s `offer: "none"` smí přibýt jako závislost doplňku zapínaného z aplikace (jako politika, #201 D5). Dnes ho mají `imports.core` (převod zahajuje agent hostingu nebo správce serveru) a `hosting.legacy`.

**Zapnutí a vypnutí** — `shpd-ds ds-module` v adresáři zdroje dat ([cli.md](cli.md)):

```bash
shpd-ds ds-module list [--json]        # přímé a aktivní moduly, dostupné doplňky
shpd-ds ds-module enable <id>          # jen doplněk nebo modul z dalšího kořene
shpd-ds ds-module disable <id>         # jen přímo zapnutý modul mimo install.*
```

Příkaz zapíše `modules` v `config/main.json` a ve stejném procesu spustí `ds-upgrade` — jinak by `main.json` tvrdil aktivní modul bez tabulek a dispatcher periodických úloh, který aktivní moduly čte z `main.json`, by pouštěl jeho úlohy. Vypnutí nechává tabulky modulu v databázi (viz Deaktivace modulu).

**Stránka Doplňky** (#178): administrátor zdroje dat zapíná a vypíná doplňky v **Nastavení → Aplikace → Doplňky** (panel `addons` modulu `core.system`, `adminOnly`). Stránka nic nepočítá sama a změnu neprovádí — jde stejnou cestou jako konzole:

- **Pravidla na jednom místě** — `Core\Module\DataSourceAddons` (`snapshot()`, `planEnable()`, `planDisable()`, `planFinish()` → `AddonPlan`, nebo `AddonRuleException` s kódem pravidla). Volá ji `ds-module` i `AddonsController`, každý se svým kanálem (`AddonChannel`); o tom, co jde zapnout a vypnout, nerozhoduje nikdo jiný (D3, D12). Uplatňuje i politiku modulů serveru (#201, kapitola 10.10) — nepovolený modul se nenabízí a zapnutí odmítne kódem `notAllowed` —, předpoklady doplňku (`missingPrerequisite`) a pole `offer` (`notOffered`, #216). Pořadí kontrol zapnutí: `notFound` → `notOffered` (jen kanál `App`) → `installModule` → `coreModule` → `notAllowed` → `alreadyActive` → `wouldNotResolve` → `missingPrerequisite`.
- **Změna na pozadí** — request změnu ověří, založí řádek evidence a spustí odpojený `shpd-ds ds-module <akce> <id> --change=<id>` (`AddonChangeSpawner`); `ds-upgrade` uvnitř requestu neběží. Odpojený proces spuštěný z requestu dostane pevný systémový `PATH` (`Core\Process\SystemPath::DEFAULT`, stejný jako cron) — PHP-FPM requestu `PATH` nepředává; z konzole se `PATH` dědí (`DetachedProcess`, #185 D64). Ve zdroji dat běží nejvýš jedna změna, druhý požadavek dostane 409 (D4). API: [rest-api.md](rest-api.md) → Doplňky.
- **Zámek zdroje dat** — `Core\Server\DataSourceUpgradeLock`, soubor `/opt/shipard/run/ds-upgrade-<id>.lock` (`flock`, znovu vstupitelný v procesu, otevíraný close-on-exec). Drží ho `ds-upgrade` po celý běh (čeká na něj nejvýš 10 minut) a `ds-module enable|disable|finish` od kontroly pravidel po konec upgradu; request stránky jen na založení změny a spawn. Dispatcher cronu zdroj dat s drženým zámkem v tiku přeskočí (D5, U2).
- **Evidence změn** — tabulka `core_system_module_changes` (kapitola 12), jediný zápis `Core\Module\ModuleChangeLog`. Zapisuje každá změna, ze stránky (`source: app`, uživatel) i z konzole (`cli`, uživatel systému). Stavy `running` → `done` / `failed` / `incomplete`; **Přerušeno** se neukládá, odvozuje se při čtení (řádek `running`, zámek nikdo nedrží a od založení uběhlo víc než 30 s — po zápisu `main.json` je změna Nedokončená, před ním neúspěšná).
- **Nedokončeno** — selže-li upgrade, `main.json` zůstává změněný a změna je `incomplete` s koncem výpisu (D6). Stránka nabídne **Dokončit** = `ds-module finish <id>` (upgrade pod zámkem, změna `upgrade`). Úspěšný `ds-upgrade` — jakkoli spuštěný, i při nasazení — nedokončené změny uzavře (`completed_later`, U3).
- **Kontroly před vypnutím** — pole `disableChecks` (kapitola 5): blok vypnutí v aplikaci nepustí, varování uživatel potvrdí (D10).

**Jádro o doplňku neví.** Doplněk se napojuje jen přes body rozšíření — `extensions`, `documentEventHandlers`, `overviewBlocks`, `statusItems`, `periodicInvoicingSources`, `periodicInvoicingContributors`, `importConnectors`, `importTransports`, `importPlanSteps`, `importRecordFormats`, `datasetSections` (#224), `hostingAddressKeyOwners`, `hostingMailLookupSources` (#191), položky do existujících sekcí přes `navSection`, vlastní sekce přes `navSections` / `settingsSections`, vlastní příkazy CLI přes `commands` / `serverCommands`, vlastní úlohy cronu přes `cronJobs`, vlastní sekci `server.json` přes `serverConfig`, taby a štítky detailu cizí tabulky přes `detailExtensions`, záložku jejího formuláře přes `formTabs`, štítky řádku jejího seznamu přes `rowDecorators`, akce jejího záznamu přes `recordActions` (#172), skupiny příloh jejího záznamu přes `attachmentGroups` (#202), výchozí data přes `provisioners` (#174 D28) a další pole z kapitoly 5. Příkaz i úlohu doplňku tak vidí jen zdroj dat, který ho má zapnutý — factory CLI ani dispatcher cronu se kvůli doplňku nemění. Stejně tak `ServerConfig`: nastavení doplňku na úrovni serveru čte třída doplňku ze své sekce, jádro pro ni getter nemá. Chybějící bod rozšíření je **změna jádra s vlastní issue**, řešená obecně, ne na míru jednomu doplňku. Formulář jádra proto sloupce doplňku nejmenuje; do formuláře a detailu cizí tabulky se doplněk napojuje celou vlastní záložkou — `formTabs` a `detailExtensions` (kapitola 5 → Pole `detailExtensions`, `formTabs` a `rowDecorators`, #172 D16–D19). Viewer ani formulář jádra se kvůli doplňku nemění a poskytovatel doplňku, který spadne, cizí detail, formulář ani seznam nerozbije.

**Dokumentace doplňku** žije u modulu: `README.md` podle [documentation.md](documentation.md) a specifikace v `modules/{skupina}/{modul}/docs/` (vzor `modules/core/mail/docs/`) — do kořenového `docs/` patří jen obecná pravidla. Uživatelská dokumentace zůstává v `help/`, zadání v `tasks/`. Stránka nápovědy, která popisuje jen funkci doplňku, nese hlavičku `modules: [<id doplňku>]` (`scripts/help-index.py --check` hlídá, že modul existuje): asistent ji najde ve všech zdrojích dat a tam, kde doplněk zapnutý není, ji označí poznámkou, kdo a kde ho zapne — neskrývá ji, protože návod na zapnutí je právě na ní (#178 D13, [help-authoring.md](help-authoring.md) §3 a §7). Přehled všech modulů po druzích je v generovaném rozcestníku [`modules/README.md`](../modules/README.md) (`php scripts/modules-index.php`, `--check` běží v pre-commit hooku).

**Co běží u zákazníka** — agent v jeho síti, sběr dat z čidel — není modul, ale samostatná komponenta podle [services.md](services.md).

---

## 10. Third-party moduly

Hlavní repozitář Shipardu obsahuje moduly v adresáři `modules/`. Pro některé situace ale potřebujeme moduly držet mimo hlavní repozitář:

- **Interní zákaznické moduly** — specifická logika pro konkrétního zákazníka, která nemá smysl pro veřejnost
- **Placené moduly** — moduly, které jsou zpoplatněné a nemohou být v public repozitáři
- **Experimenty a prototypy** — moduly, které se zatím nezveřejnily

Shipard takové moduly podporuje přes mechanismus **dalších rootů** (extra module roots). Modul z externího rootu se chová identicky jako modul z hlavního `modules/` — stejné `module.jsonc`, stejné tabulky, stejné PHP třídy, stejné závislosti.

### 10.1 Konfigurace — `extraModulesPath` v `server.json`

V serverové konfiguraci se přidá volitelné pole `extraModulesPath` se seznamem absolutních cest k dalším rootům:

```json
{
    "host": "127.0.0.1",
    "port": 3306,
    "admin_user": "root",
    "admin_password": "...",
    "mode": "production",
    "extraModulesPath": [
        "/opt/shipard/extra/acme-customer/modules",
        "/opt/shipard/extra/billing-pro/modules"
    ]
}
```

Pravidla:
- Pole je **volitelné** — bez něj se chová systém jako dřív (jen hlavní `modules/`)
- Cesty jsou **absolutní** a musí existovat (jinak start aplikace selže s chybou)
- **Pořadí v poli definuje pořadí načítání** — hlavní `modules/` je vždy první, extras pak v deklarovaném pořadí
- Změna `extraModulesPath` vyžaduje **restart aplikace / nový request** — není to live reload

### 10.2 Adresářová struktura externího rootu

Externí root má stejnou strukturu jako hlavní `modules/`:

```
/opt/shipard/extra/acme-customer/modules/
└── custacme/                        ← skupina
    └── reporting/                   ← modul
        ├── module.jsonc
        ├── tables/
        │   └── custacme_reporting_reports.jsonc
        ├── src/
        │   └── ReportDocument.php   ← Shipard\Module\Custacme\Reporting\ReportDocument
        └── forms/
            └── custacme_reporting_reports.jsonc
```

Skupiny v externím rootu mohou být úplně nové (`custacme`) nebo i existující (`economy`, pokud chce externí modul přidávat do oficiální skupiny). Jediná podmínka — ID modulu `{skupina}.{modul}` musí být globálně unikátní napříč všemi rooty.

### 10.3 Konvence pro ID modulu

Aby se předešlo kolizím mezi externími moduly, doporučujeme tyto prefixy ve skupině — **bez podtržítka**, skupina je jedno slovo malými písmeny (kapitola 4):

| Prefix | Účel | Příklad |
|--------|------|---------|
| `cust…` | Zákaznické (in-house) moduly | `custacme.reporting` |
| `ext…` | Placené moduly od vendorů | `extbillingpro.invoices` |

Konvence prefixů **není vynucena v kódu** — systém hlídá jen tvar jména (10.8) a kolize ID. Pokud dva externí rooty deklarují stejné ID modulu, `ds-upgrade` (nebo HTTP request) selže s konkrétní chybovou hláškou jmenující obě cesty:

```
Module 'custacme.reporting' found in multiple roots:
  '/opt/shipard/extra/acme-v1/modules/custacme/reporting'
  '/opt/shipard/extra/acme-v2/modules/custacme/reporting'
```

### 10.4 Rezervované rozsahy `tableId`

`tableId` musí být globálně unikátní napříč všemi moduly. Pro řízenou alokaci ve smíšeném prostředí (core + externí moduly) doporučujeme následující rozdělení:

| Rozsah | Použití |
|--------|---------|
| `1 – 9 999` | Core (oficiální Shipard moduly) |
| `10 000 – 19 999` | Custom (in-house zákaznické moduly) |
| `20 000 – 29 999` | Vendor (placené moduly od třetích stran) |
| `30 000 – 65 535` | Rezerva |

Rozsahy jsou **konvence, ne enforcement** — `ds-upgrade` neodmítne `tableId` z důvodu "špatného rozsahu". Slouží jako koordinační nástroj při paralelním vývoji a usnadňují alokaci přes `next-table-id --range`.

Pro alokaci v rámci rozsahu:

```bash
bin/shpd-server next-table-id --range=10000:10099
# 10000
```

Příkaz vrátí **první volný** `tableId` v daném rozsahu, ne `max + 1` — to umožňuje znovu použít ID po smazaných modulech a hospodárně využít rozsah.

Bez `--range` vrací příkaz historicky `max(použité) + 1` napříč všemi rooty.

### 10.5 PHP třídy v externím modulu

PHP třídy externích modulů se autoloadují **automaticky**. Konvence namespace → adresář:

- Namespace: `Shipard\Module\{Group}\{Module}\{ClassName}`
- Cesta: `{root}/{group}/{module}/src/{ClassName}.php`

Konverze:
- Group v namespace = první písmeno velké → adresář malými písmeny (`Custacme` → `custacme`)
- Module v namespace = PascalCase → adresář v camelCase (`Reporting` → `reporting`, `MyModule` → `myModule`)

Pravidlo: první písmeno na malé, zbytek beze změny.

Příklady:

| Namespace | Adresář |
|-----------|---------|
| `Shipard\Module\Base\Persons\PersonDocument` | `base/persons/src/PersonDocument.php` |
| `Shipard\Module\Docs\InvoicesOut\Foo` | `docs/invoicesOut/src/Foo.php` |
| `Shipard\Module\Custacme\Reporting\ReportDocument` | `custacme/reporting/src/ReportDocument.php` |

> ⚠️ **Skupina je jedno slovo malými písmeny.** Jméno skupiny nesmí obsahovat podtržítko ani velké písmeno (`[a-z][a-z0-9]*`) — `cust_acme` ani `custAcme` neprojde a adresář s `module.jsonc` pod takovým jménem je chyba při načtení modulů (10.8). Skupina `custacme` má namespace `Shipard\Module\Custacme\Reporting\…`: v namespace se z ní stane jen první písmeno velké. Víceslovné jméno v camelCase smí mít jen **modul** (`myModule` → `MyModule`).

`composer.json` **nemusí být upravován** — registrace tříd je dynamická přes `ModuleClassLoader`.

### 10.6 Frontend

Externí moduly jsou **backend-only**. Veškeré UI se renderuje přes server-driven UI mechanismus (viewers, forms, settings) definovaný v `module.jsonc` a JSONC souborech. Vlastní Svelte komponenty z externího modulu zatím podporované nejsou — frontend je SPA bundle build-ovaný z hlavního repozitáře.

Praktický důsledek: externí modul může definovat tabulky, viewer pro CRUD, edit formy přes JSONC, validační logiku v PHP Document třídách a vlastní endpointy přes Controller třídy. Ale nemůže přidat vlastní Svelte view.

### 10.7 Instalace externího modulu — postup

1. Naklonovat / zkopírovat externí modul na server, např. do `/opt/shipard/extra/acme-customer/modules/`
2. Přidat cestu do `server.json` pole `extraModulesPath`
3. Restartovat aplikaci (nebo počkat na další request — PHP nemá perzistentní stav)
4. Povolit modul zdroji dat: `sudo shpd-server module-policy allow <id> <ds>` (10.10) — bez povolení modul zdroj dat nevidí a zapnutí skončí kódem `notAllowed`
5. Aktivovat modul v konkrétním DS: `shpd-ds ds-module enable <id>` v adresáři DS — zapíše ID do `modules` v `config/main.json` a spustí `ds-upgrade` (kapitola 9 → Doplňky)

Přístup k privátnímu repozitáři (deploy klíč, alias v `~/.ssh/config`, vlastník checkoutu) popisuje [operations/production.md](operations/production.md) kapitola 8 → Privátní moduly a omezené doplňky.

**Aktualizace modulu** = běžný `sudo shpd-server upgrade` (#201 D7, [cli.md](cli.md) → `upgrade`): stáhne hlavní repozitář i repozitáře všech dalších kořenů a teprve potom pustí `ds-upgrade-all`. Kořen, který není git checkout, `upgrade` jen vypíše — novou verzi do něj nahraj ručně **před** spuštěním `upgrade`; když v žádném repozitáři nic nepřichází, pusť po nahrání `sudo shpd-server ds-upgrade-all`.

### 10.8 Detekce kolizí a chybové stavy

| Situace | Chování |
|---------|---------|
| Cesta v `extraModulesPath` neexistuje | `RuntimeException` při startu — adminkovi se ukáže konkrétní hláška |
| Stejné ID modulu ve dvou rootech | `RuntimeException` při startu s oběma cestami |
| Adresář s `module.jsonc` a neplatným jménem skupiny nebo modulu (`cust_acme/reporting`, `core/Work_orders`) | `RuntimeException` při načtení modulů s cestou a očekávaným tvarem — stejná závažnost jako kolize ID; adresáře bez `module.jsonc` se ignorují |
| Stejné `tableId` ve dvou modulech | `SchemaValidator` selže během `ds-upgrade` se seznamem konfliktních souborů |
| Modul aktivovaný v DS, ale neexistující v žádném rootu | `ModuleResolver` zaloguje warning a modul přeskočí |
| PHP třída z modulu, který není v žádném rootu | Standardní PHP `Class not found` při použití |

### 10.9 Co Shipard zatím nedělá

Pro úplnost — tyto věci jsou mimo scope aktuální implementace a budou řešeny později:

- **Verzování modulů** — neexistuje `require: "extbillingpro.invoices: ^2.0"`. Externí moduly jsou prostě adresáře s aktuální verzí
- **Distribuce přes composer** — externí moduly nejsou composer balíky, instalují se ručně (případně jako git submoduly do separátního privátního repozitáře)
- **Sandbox / izolace PHP kódu** — PHP třídy z externích modulů běží ve stejném procesu se stejnými oprávněními
- **Frontend komponenty** — viz 10.6
- **Oprávnění uvnitř modulu** — kdo smí co v jakém modulu se zatím neřeší. Které moduly smí který zdroj dat *zapnout*, říká politika serveru (10.10)

### 10.10 Politika modulů serveru

Na serveru s cizími zdroji dat nesmí privátní modul zapnout kdokoli. Které moduly smí který zdroj dat zapnout, říká **politika serveru** (#201 D1–D6) — sekce `modulePolicy` v `server.json`:

```json
{
    "modulePolicy": {
        "allow": {
            "custacme.reporting": ["a3f2-b8c1-d4e7-f9a0"],
            "extbillingpro.invoices": ["*"]
        }
    }
}
```

**Co politice podléhá** (D1): modul z dalšího kořene a doplněk hlavního repozitáře s příznakem `restricted` (kapitola 9). Takový modul je ve výchozím stavu **nedostupný**. Ostatní moduly hlavního repozitáře se politikou neřídí. Rozhoduje o tom jen `ModulePolicy::governs()`; instalační modul nepodléhá nikdy.

**Tvar sekce** (D2): klíč je ID modulu, hodnota seznam celých ID zdrojů dat, nebo `["*"]` = všechny zdroje dat serveru. `*` se s ID nekombinuje. Chybějící sekce = nic povoleno. **Neplatná sekce** (jiný tvar, neznámý klíč, neplatné ID) = také nic povoleno, ani její platná část — a chyba v `doctor`. Start aplikace ani `ds-upgrade` kvůli ní neselžou: `ServerConfig::getModulePolicy()` vrací surovou hodnotu a vykládá ji až `ModulePolicy`.

**Správa** (D3) jen příkazem, ne ruční úpravou ([cli.md](cli.md) → `module-policy`):

```bash
shpd-server module-policy list [--json]
sudo shpd-server module-policy allow custacme.reporting a3f2-b8c1-d4e7-f9a0
sudo shpd-server module-policy allow extbillingpro.invoices '*'
sudo shpd-server module-policy revoke custacme.reporting a3f2-b8c1-d4e7-f9a0
```

**Uplatnění** (D4): jen `DataSourceAddons`. Nepovolený modul `ds-module list` ani stránka Doplňky nenabízí a zapnutí odmítne kódem `notAllowed`; konzole má stejné pravidlo jako aplikace a `--force` pro ně není. Vypnutí politika neomezuje.

**Jen přímé moduly** (D5): posuzuje se modul uvedený v `modules` v `main.json`. Povolení modulu kryje i moduly, které přinese jako závislosti — privátní konektor tak nepotřebuje povolení zvlášť pro modul, na kterém stojí. Instalační modul volí správce serveru v `ds-create`, proto se nekontroluje.

**Odebrání povolení modul nevypne** (D6): zdroj dat ho dál používá a vidí ho, aby ho šel vypnout (`ds-module disable`). Nesoulad hlásí `doctor` i `module-policy list`: varování za modul zapnutý bez povolení a za povolení modulu, který v žádném kořeni není; chyba za neplatnou sekci.

---

## 11. CLI příkaz `shpd-ds ds-upgrade`

Příkaz se spouští z adresáře zdroje dat:

```bash
cd /opt/shipard/data-sources/{ds-id}
shpd-ds ds-upgrade
```

### Kroky

1. **Načtení konfigurace** — přečíst `config/main.json`, načíst seznam aktivovaných modulů
2. **Řešení závislostí** — rekurzivně načíst závislosti, detekovat cykly, topologicky seřadit
3. **Načtení definic tabulek** — pro každý modul načíst definiční soubory tabulek (JSONC)
4. **Aplikace extensions** — v pořadí závislostí aplikovat extensions na základní definice
5. **Kompilace konfigurace** — pro každý podporovaný jazyk vygenerovat `compiled.{lang}.json`
6. **Kontrola databáze:**
   - Pro každou tabulku v definici:
     - Pokud tabulka neexistuje → `CREATE TABLE`
     - Pokud tabulka existuje → porovnat sloupce:
       - Chybějící sloupec → `ALTER TABLE ADD COLUMN`
       - Změněný typ (bezpečná změna — prodloužení stringu, rozšíření int) → `ALTER TABLE MODIFY COLUMN`
       - Přebytečný sloupec → **ignorovat** (nechat)
   - Zkontrolovat indexy:
     - Chybějící index → `CREATE INDEX`
7. **Výstup** — zobrazit souhrn provedených změn

Celý běh drží **zámek zdroje dat** (`DataSourceUpgradeLock`, #178 D5, U2 —
kapitola 9): dva upgrady, ani upgrade a změna modulů z aplikace, se
v jednom zdroji dat nepotkají a dispatcher cronu zdroj dat po dobu upgradu
přeskočí. Na držený zámek příkaz čeká nejvýš 10 minut, pak končí chybou
a nic nemění; stejně tak, když soubor zámku nejde otevřít (`shpd-server
fix-permissions`). Zámek je v procesu znovu vstupitelný — `ds-module`,
`ds-reset` i `dataset-seed` volají `ds-upgrade` ve stejném procesu.

Úspěšný běh na konci **uzavře nedokončené změny modulů**
(`ModuleChangeLog::closeIncomplete()`, #178 U3) — stránka Doplňky pak
neukazuje starou chybu. Zdroj dat bez tabulky evidence se přeskočí.

### Příklad výstupu

```
Shipard Data Source Upgrade v0.1.0
Data source: Naše firma s.r.o. (a3f2-b8c1-d4e7-f9a0)

Resolving modules...
  Active modules: 5 (install.base + 4 dependencies)
  Module order: core.system, base.persons, economy.docs, economy.contracts, install.base

Compiling configuration...
  Config items: 8
  Languages: cs, en, sk, de
  Written to: config/configuration/compiled.cs.json
  Written to: config/configuration/compiled.en.json
  Written to: config/configuration/compiled.sk.json
  Written to: config/configuration/compiled.de.json

Checking database...
  [CREATE] core_system_users
  [CREATE] core_system_sessions
  [CREATE] core_system_settings
  [OK]     base_persons_contacts
  [ALTER]  economy_docs_heads — added column: payment_method (varchar(50))
  [CREATE] economy_docs_rows

Upgrade complete. 3 tables created, 1 table altered, 1 table unchanged.
```

### Spouštění

- **Vývoj:** manuálně přes CLI
- **Produkce:** automaticky po deploy

---

## 12. Modul `core.system`

Základní modul, který je vždy aktivní (závislost `install.base` a všech dalších instalačních profilů).

### Tabulky

#### `core_system_users`

Uživatelé systému s přihlašovacími údaji.

| Sloupec | Účel |
|---------|------|
| `id` | Primární klíč |
| `login` | Přihlašovací jméno |
| `password_hash` | Hash hesla |
| `full_name` | Celé jméno uživatele |
| `email` | E-mail |
| `is_active` | Aktivní/neaktivní |
| `created` | Datum vytvoření |
| `modified` | Datum poslední změny |

#### `core_system_sessions`

Aktivní uživatelské relace.

| Sloupec | Účel |
|---------|------|
| `id` | Primární klíč |
| `user_id` | FK na users |
| `token` | Session token |
| `ip_address` | IP adresa |
| `created` | Datum vytvoření |
| `expires` | Datum expirace |

#### `core_system_settings`

Systémová nastavení zdroje dat (key-value).

| Sloupec | Účel |
|---------|------|
| `id` | Primární klíč |
| `key` | Klíč nastavení |
| `value` | Hodnota (JSON) |
| `modified` | Datum poslední změny |

#### `core_system_module_changes`

Evidence zapnutí a vypnutí modulů zdroje dat (#178 D11, U1) — historie
i stav běžící změny. `adminOnly`, `systemManaged`, mimo navigaci; jediný
zápis je `Core\Module\ModuleChangeLog`. V `keepOnReset`: historie
konfigurace přežívá `ds-reset` stejně jako `main.json`.

| Sloupec | Účel |
|---------|------|
| `module` | ID modulu |
| `action` | `enable` / `disable` / `upgrade` (dokončení nedokončené změny) |
| `source` | `app` (stránka Doplňky) / `cli` (`ds-module`) |
| `user` / `os_user` | Kdo: uživatel aplikace (`app`), uživatel systému (`cli` — `SUDO_USER`, jinak vlastník procesu) |
| `state` | `running` / `done` / `failed` / `incomplete` |
| `config_written` | `main.json` už je zapsaný — přerušená změna s příznakem je Nedokončená |
| `forced` | `ds-module disable --force` přebil blokující nález |
| `findings` | Nálezy kontrol před vypnutím (JSON), které uživatel potvrdil nebo konzole přebila |
| `message`, `output_tail` | Zpráva a posledních ~4 kB výpisu (důvod selhání) |
| `created`, `finished` | Založení a uzavření |
| `completed_later` | Kdy nedokončenou změnu uzavřel pozdější úspěšný `ds-upgrade` |

---

## 13. Implementační plán pro Claude Code

### Prerekvizita

Tento dokument předpokládá existující kostru projektu z PRD v0.1 (CLI utility, server config, data source config).

### Fáze 1 — JSONC parser a i18n resolver

**Soubory:**
- `src/Core/Utils/JsoncParser.php` — parsování JSONC (strip komentářů, trailing čárek)
- `src/Core/I18n/LocalizedFieldResolver.php` — fallback logika pro vícejazyčná pole
- `src/Core/I18n/ConfigLocalizer.php` — rekurzivní rozbalení vícejazyčných polí pro daný jazyk

**Testy:**
- JSONC: komentáře (jednořádkové, víceřádkové), trailing čárky, komentáře uvnitř řetězců
- I18n: fallback chain (cs → en → holé), chybějící překlady, vnořené struktury

### Fáze 2 — Loader modulů

**Soubory:**
- `src/Core/Module/ModuleDefinition.php` — datová třída pro `module.jsonc`
- `src/Core/Module/ModuleLoader.php` — načtení `module.jsonc` ze souborového systému
- `src/Core/Module/ModuleResolver.php` — řešení závislostí, detekce cyklů, topologické řazení

**Testy:**
- Načtení validního `module.jsonc`
- Chybějící povinná pole
- Řešení závislostí — lineární řetěz, strom, diamantový pattern
- Detekce cyklických závislostí
- Topologické řazení

### Fáze 3 — Definice tabulek

**Soubory:**
- `src/Core/Database/TableDefinition.php` — datová třída pro definici tabulky
- `src/Core/Database/ExtensionLoader.php` — načtení a aplikace extensions
- `src/Core/Database/TableMerger.php` — sloučení základní definice s extensions

**Testy:**
- Načtení definice tabulky z JSONC
- Aplikace extension (přidání sloupce, indexu)
- Sloučení v správném pořadí

### Fáze 4 — Kompilace konfigurace

**Soubory:**
- `src/Core/Config/ConfigCompiler.php` — kompilace konfiguračních souborů, generování jazykových variant
- `src/Core/Config/ConfigRuntime.php` — runtime přístup přes `cfgItem()` s podporou jazyků

**Testy:**
- Kompilace z více modulů, více jazyků
- Správný fallback pro chybějící překlady
- Přístup přes `cfgItem()`
- Chybějící klíč

### Fáze 5 — Database upgrade

**Soubory:**
- `src/Core/Database/SchemaComparator.php` — porovnání definice vs. skutečný stav DB
- `src/Core/Database/SchemaMigrator.php` — generování a provádění ALTER/CREATE příkazů

**Testy:**
- CREATE TABLE z definice
- Detekce chybějícího sloupce
- Bezpečný ALTER (prodloužení stringu, rozšíření int)
- Ignorování přebytečných sloupců

### Fáze 6 — CLI příkaz `ds-upgrade`

**Soubory:**
- `src/Command/DataSource/DsUpgradeCommand.php`

**Testy:**
- End-to-end test s mockovanou DB

### Fáze 7 — Základní moduly

- Vytvořit `modules/core/system/module.jsonc` a definiční soubory tabulek
- Vytvořit `modules/install/base/module.jsonc`

---

## 14. Otevřené otázky

- [ ] Formát definice tabulky (JSONC) — bude specifikován v `docs/table-definitions.md`
- [ ] Formát extension JSONC
- [ ] Servisní chod pro výmaz nepotřebných tabulek
- [ ] Migrace dat při změně struktury tabulek
- [ ] Správa oprávnění (který uživatel smí co v kterém modulu)
- [ ] Přidávání dalších jazyků za běhu
- [ ] Detekce chybějících překladů (validační nástroj)
