# Modul: Evidence tržeb (economy.salesRegistration)

**Doplněk** (`"kind": "addon"`, #170) — evidence tržeb u správce daně, zatím
česká EET 2.0 (zákon účinný od 1. 1. 2027, datové rozhraní v4.1). Zapíná ho
administrátor zdroje dat v **Nastavení → Aplikace → Doplňky** (#178), nebo
správce serveru z konzole:

```bash
shpd-ds ds-module enable economy.salesRegistration
```

Vypnutí hlídá kontrola `Addon\SalesDisableCheck` (`disableChecks`,
`docs/modules.md` kap. 5): neuzavřené tržby — čekají na odeslání, odesílají
se, selhaly — vypnutí **blokují** (v konzoli přebije `--force`), registrace
V pořádku platná k dnešku je varování.

Design: issue #171. Specifikace: [docs/sales-registration.md](docs/sales-registration.md).
Fáze 1 (`tasks/sales-registration-phase1.md`) je základ — typ evidence,
registrace, certifikát, pojistka serveru, odeslání zprávy, Ověřit spojení
a upozornění na certifikát. Fáze 2 (`tasks/sales-registration-phase2.md`)
přidala tržby z dokladů: rozdílové zasílání při přechodu dokladu, frontu
s opakováním, záchrannou síť, agendu Evidence tržeb a upozornění na tržby.
Fáze 3 (`tasks/sales-registration-phase3.md`) přidala Kontaktní platbu —
fakturu Převodem zaplacenou na místě (příznak ve formuláři, akce na dokladu
V pořádku) — a evidenci tržeb přímo na dokladu (záložka a štítek v detailu,
štítek „EET“ v seznamu).
Návod pro uživatele: [registrace a certifikát](../../../help/evidence-trzeb/registrace-a-certifikat.md),
[tržby z dokladů](../../../help/evidence-trzeb/trzby-z-dokladu.md),
[kontaktní platba](../../../help/evidence-trzeb/kontaktni-platba.md).

Data typu evidence nedeklaruje tento modul, ale modul země
(`world.cz.salesRegistrationTypes`, typ `cz.eet2`: platnost, měna, adresy
prostředí, masky polí). Doplněk k typu přiřazuje třídu, která protokol umí
(`economy.salesRegistration.engines`) — modul jádra tak nejmenuje třídu
doplňku (#171 D17). Typ bez enginu se nenabízí; zdroj dat bez aktivního
modulu země nemá žádný typ a nic dalšího se nerozbije.

## Závislosti

- `core.system`
- `docs.core` — tržby vznikají z dokladů a evidenční jednotka žije na
  číselné řadě (extension `docs_core_number_series`)

Na modulu země záměrně nezávisí. Jádro o doplňku neví — žádný modul jádra
ani `install.base` na něm nezávisí (`ModuleKindRules`).

## Tabulky

| Tabulka | Popis |
|---|---|
| `economy_sales_registration_registrations` | Registrace: typ evidence, název, identifikátor poplatníka, režim, platnost, výchozí jednotka, certifikát (klíč šifrovaně), stavy `core.system.docStatesArchive` |
| `economy_sales_registration_units` | Evidenční jednotky registrace: číslo jednotky u správce daně a název; spravují se jen z formuláře registrace |
| `economy_sales_registration_sales` | Tržby: doklad a pořadí tržby dokladu, registrace, jednotka, označení pokladny, pořadové číslo, čas, částka; stav fronty a kód potvrzení. Zakládá jen doplněk (`systemManaged`) |
| `economy_sales_registration_attempts` | Pokusy o odeslání tržby: UUID, čas, výsledek, kódy, varování, `transactionId`, těla zpráv tam i zpět |

Rozšíření cizích tabulek ([extensions/](extensions/)):

- `docs_core_number_series.sales_registration_unit` — evidenční jednotka řady;
- `docs_core_heads.contact_payment`, `contact_payment_at`,
  `contact_payment_changed_at` — Kontaktní platba: příznak, čas platby
  (v zóně místa tržby) a systémový čas změny;
- `docs_core_rows` — jen index `payment_reference` pro varování, že fakturu
  už hradí pokladní doklad.

## Body rozšíření dokladů

Všechno, co doplněk přidává k dokladům, jde přes body rozšíření cizí
tabulky (`docs_core_heads`) — zdroj dat bez doplňku z toho nemá nic:

| Bod | Třída | Co dělá |
|---|---|---|
| `formTabs` | `ContactPayment/ContactPaymentFormTab` | záložka Evidence tržeb ve formuláři faktury vydané a zálohové faktury vydané |
| `recordActions` | `Actions/ContactPaymentAction`, `Actions/CancelContactPaymentAction` | Kontaktní platba a její zrušení na dokladu V pořádku |
| `detailExtensions` | `Docs/DocSalesDetailExtension` | záložka Evidence tržeb a štítek stavu v detailu dokladu |
| `rowDecorators` | `Docs/DocSalesRowDecorator` | štítek „EET“ v seznamu dokladů |
| `documentEventHandlers` | `Sales/DocsHeadsSalesHandler`, `ContactPayment/ContactPaymentSaveHandler` | tržby při přechodu dokladu; kontroly příznaku při uložení |

## Třídy

- `SalesRegistrationTypes` / `SalesRegistrationType` — registr typů: mapa
  enginů × data typu z `world.<země>.salesRegistrationTypes`
- `RegistrationDocument` — pravidla registrace: typ z registru, maska
  identifikátoru, výchozí jednotka jen vlastní, unikátní (typ, poplatník)
  mezi živými registracemi
- `UnitDocument` — maska čísla jednotky podle typu registrace, číslo
  u registrace jen jednou
- `RegistrationsForm` — formulář registrace se sub-tabulkou jednotek
- `RegistrationsViewer` — Nastavení → Evidence tržeb → Registrace EET
- `Certificate/Pkcs12Importer` — `.p12` + heslo → klíč a certifikát v PEM
  s ověřenou identitou; `Certificate/LegacyPkcs12Reader` — záložní
  `openssl pkcs12 -legacy` pro zastaralou šifru, heslo jen na stdin
- `Certificate/KeyFiles` — dočasné soubory klíče v privátním adresáři
  zdroje dat `tmp/`, smazané ve `finally`
- `Actions/UploadCertificateAction` — akce záznamu „Nahrát certifikát“
  (jen správce)
- `Actions/VerifyConnectionAction` — akce záznamu „Ověřit spojení“:
  zkušební zpráva v ověřovacím módu (jen správce)
- `Engine/SalesRegistrationEngine` — rozhraní engine typu evidence
  a hodnotové objekty `SalesMessage`, `SenderIdentity`, `EngineEnvironment`,
  `SendResult`, `SendStatus`
- `Country/Cz/Eet2Engine` — engine `cz.eet2` (EET 2.0) nad knihovnou
  `ondrejnov/eet`
- `Sender/SalesRegistrationSender` — odeslání jedné zprávy: typ → engine,
  trasa, identita, dočasný klíč, log
- `Checks/CertificateExpiringCheck`, `CertificateExpiredCheck`,
  `CertificateMissingCheck` — upozornění na pokladní certifikát (společný
  základ `CertificateCheck`)
- `Texts` — texty akcí, hlášek a upozornění z katalogu
  `economy.salesRegistration.texts`
- `SaleRule` — pravidlo typu, kdy doklad do evidence spadá
- `Series/SeriesUnitFormTab`, `Series/SeriesUnitHandler` — evidenční
  jednotka ve formuláři číselné řady a kontrola kódu řady proti masce
  označení pokladny
- `Evaluation/DocSaleEvaluator` — spadá doklad do evidence a jakou částkou
  (čistá služba); `DocFacts`, `RegistrationFacts`, `DocEvaluation`,
  `SerialNumber`, `Money`; `DocFactsLoader` čte databázi
- `Sales/SaleSync` — rozdílové zasílání pod zámkem dokladu;
  `Sales/DocsHeadsSalesHandler` — handler dokladů; `Sales/ReconcileScanner`
  — záchranná síť
- `Queue/SaleQueue` — fronta (jediná cesta odeslání), `SaleStore` její SQL,
  `SaleOutcome` stav tržby podle výsledku, `SaleState`
- `SalesViewer` — Prodej → Evidence tržeb
- `Actions/ResendSaleAction` — akce záznamu „Odeslat znovu“
- `ContactPayment/ContactPaymentPolicy` — kde se Kontaktní platba nabízí
  (data typu `contactPayment` registrací V pořádku);
  `ContactPayment/PaymentTime` — čas platby a jeho zóna;
  `ContactPayment/ContactPaymentSaveHandler` — kontroly při uložení;
  `ContactPayment/ContactPaymentFormTab` — záložka formuláře;
  `ContactPayment/ContactPaymentService` (+ `ContactPaymentOutcome`) —
  nastavení a zrušení na dokladu V pořádku;
  `ContactPayment/CashPaymentLookup` — fakturu už hradí pokladní doklad
- `Actions/ContactPaymentAction`, `Actions/CancelContactPaymentAction`
  (společný základ `ContactPaymentActionBase`) — akce záznamu nad dokladem
- `Sales/ImmediateSend` — okamžitý pokus o odeslání s jističem, sdílí ho
  handler dokladů i akce
- `Docs/DocSalesDetailExtension`, `Docs/DocSalesRowDecorator`,
  `Docs/DocSales` — evidence tržeb v detailu a seznamu dokladů
- `Evaluation/ReasonTexts` — důvody vyhodnocení slovy
- `Checks/SaleUnconfirmedCheck`, `SaleOverdueCheck`, `SaleFailedCheck`
  (společný základ `SaleCheck`), `DocUnregistrableCheck` — upozornění na
  tržby
- `Command/SalesRegistrationRunCommand`,
  `Command/SalesRegistrationReconcileCommand` — úlohy cronu
- `Safety/SalesRegistrationServerConfig` — pojistka serveru, sekce
  `salesRegistration` v `server.json` (níže)
- `Safety/MessageRouteResolver` → `MessageRoute` — jediné místo, které
  rozhoduje, kam zpráva jde; `Safety/MessageRouteText` totéž slovy
- `Safety/PlaygroundIdentity` — sdílená testovací identita playgroundu
  z [resources/playground/](resources/playground/README.md)

## Konfigurace

| Klíč | Soubor | Popis |
|---|---|---|
| `economy.salesRegistration.engines` | [config/engines.jsonc](config/engines.jsonc) | Typ evidence → třída engine; země je první část id typu |
| `economy.salesRegistration.modes` | [config/modes.jsonc](config/modes.jsonc) | Režim registrace: ostrý / ověřovací / playground |
| `economy.salesRegistration.saleStates` | [config/saleStates.jsonc](config/saleStates.jsonc) | Stav tržby ve frontě a jeho styl ve vieweru |
| `economy.salesRegistration.attemptStatuses` | [config/attemptStatuses.jsonc](config/attemptStatuses.jsonc) | Výsledek pokusu o odeslání |
| `economy.salesRegistration.viewerDetailLabels` | [config/viewerDetailLabels.jsonc](config/viewerDetailLabels.jsonc) | Texty vieweru |
| `economy.salesRegistration.formTexts` | [config/formTexts.jsonc](config/formTexts.jsonc) | Texty prvků formuláře |
| `economy.salesRegistration.texts` | [config/texts.jsonc](config/texts.jsonc) | Texty akcí záznamu a jejich hlášek |

Doplněk deklaruje vlastní sekci Nastavení **Evidence tržeb**
(`settingsSections`, #170 D13); agenda tržeb je v sekci **Prodej** hlavní
navigace.

## Příkazy a cron

| Příkaz | Slot | Popis |
|---|---|---|
| `sales-registration-run [--limit=N]` | `minute` | Fronta: obnova zaseknutých a splatné tržby |
| `sales-registration-reconcile [--days=N] [--dry-run]` | `five-minutes` | Záchranná síť: chybějící tržby dokladů z posledních dní |

Popis v [docs/cli.md](../../../docs/cli.md).

## Upozornění

| Id | Závažnost | Kdy |
|---|---|---|
| `economy.salesregistration.cert_expiring` | warning | certifikát platné registrace vyprší do 30 dnů |
| `economy.salesregistration.cert_expired` | error | certifikát platné registrace vypršel |
| `economy.salesregistration.cert_missing` | warning | platná registrace nemá certifikát |

| `economy.salesregistration.sale_unconfirmed` | warning | tržba čeká na potvrzení déle než hodinu |
| `economy.salesregistration.sale_overdue` | error | tržba není potvrzená ani po 48 hodinách |
| `economy.salesregistration.sale_failed` | error | tržbu služba odmítla |
| `economy.salesregistration.doc_unregistrable` | error | doklad do evidence spadá, ale tržbu založit nejde |

„Platná registrace“ = stav V pořádku a dnešek v její platnosti. Upozornění
na tržby dávají jeden nález na registraci, `doc_unregistrable` na doklad.

## Knihovna

`ondrejnov/eet` — klient EET 2.0 (sestavení a podpis zprávy, HTTPS, ověření
podpisu potvrzení). Bez release tagu, proto pinovaný commit
`cd26c32b573b0560ab8fe35ad2f3b8ff8fe096f8` v `composer.json`. Balík je
v `repositories` jako `vcs` z GitHubu: Packagist má pod `dev-master` stále
starou verzi pro EET 1 (závislost na `ext-soap`), a Composer bere u pinu
commitu metadata z hlavy větve v repozitáři balíků. `minimum-stability` se
kvůli tomu nemění. Doplněk používá knihovnu jen v `Eet2Engine`.

## Konfigurace serveru

Doplněk deklaruje sekci `salesRegistration` v `/etc/shipard/server.json`
(`serverConfig` v `module.jsonc`, [docs/modules.md](../../../docs/modules.md) kap. 5).
Čte ji [SalesRegistrationServerConfig.php](src/Safety/SalesRegistrationServerConfig.php):

| Klíč | Výchozí | Popis |
|---|---|---|
| `salesRegistration.safety.mode` | produkční server `off`, jinak `drop` | Pojistka serveru: `off` = rozhoduje režim registrace, `playground` = všechno na neprodukční prostředí se sdílenou testovací identitou (nikdy s certifikátem zdroje dat), `drop` = nic neodejde. Chybná hodnota = `drop`. Zdroj dat ji nepřepíše ([docs/sales-registration.md](docs/sales-registration.md) §5) |

```json
"salesRegistration": { "safety": { "mode": "playground" } }
```
