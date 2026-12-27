# Evidence tržeb — specifikace doplňku

Doplněk `economy.salesRegistration` (#171). Tento dokument popisuje, **jak je
to udělané**; návod pro uživatele je v `help/`, zadání v
`tasks/sales-registration-phase1.md`, `tasks/sales-registration-phase2.md`
a `tasks/sales-registration-phase3.md`.

Kapitoly 2–9 popisují základ z fáze 1 (typ, registrace, certifikát,
pojistka, engine), kapitoly 10–16 tržby z dokladů z fáze 2 (data,
vyhodnocení dokladu, rozdílové zasílání, fronta, záchranná síť, agenda,
upozornění), kapitoly 17–18 fázi 3 (Kontaktní platba, evidence tržeb na
dokladu).

## 1. Rozsah

Evidence tržeb podle zákona účinného od 1. 1. 2027 (EET 2.0, datové rozhraní
v4.1). Zatím Česko; model je stavěný tak, aby unesl další státy a víc
registrací různých typů v jednom zdroji dat (#171 D16).

| Fáze | Obsah | Stav |
|---|---|---|
| 1 | typ evidence, registrace a evidenční jednotky, certifikát, pojistka serveru, engine, Ověřit spojení, upozornění na certifikát | hotovo 2026-11-26 (`tasks/sales-registration-phase1.md`) |
| 2 | tržby a pokusy, napojení na doklady, fronta s opakováním, záchranná síť, agenda Evidence tržeb, upozornění na tržby | hotovo 2026-11-26 (`tasks/sales-registration-phase2.md`) |
| 3 | Kontaktní platba (příznak na faktuře, záložka formuláře, akce na dokladu V pořádku), záložka a štítky evidence na dokladu | hotovo 2026-11-26 (`tasks/sales-registration-phase3.md`) |

Mimo rozsah (#171 D14, U20): `urceno_cerp_zuct` / `cerp_zuct`, pověřující
poplatník, automatická obnova certifikátu, potvrzovací kód na tisku,
kontaktní platba přes API a výměnný formát, další země.

## 2. Typ evidence (D2, D17)

Typ evidence má dvě poloviny, každou u jiného modulu:

- **data typu** deklaruje modul země — cfgItem
  `world.<země>.salesRegistrationTypes`, klíč = id typu (`cz.eet2`): název,
  `country`, `validFrom`, `currency`, `environments` (`production`,
  `playground` → `url`), masky `taxpayerId` (s popiskem — v Česku „EIČ“),
  `unitId`, `cashRegisterId` (s popisem masky `hint` pro hlášku ve
  formuláři řady), `serialNumber` a `amount`, časová zóna místa tržby
  `timeZone` a pravidla `rules`, kdy doklad do evidence spadá (§ 11.1);
- **třídu engine** přiřazuje doplněk — cfgItem
  `economy.salesRegistration.engines`, `{"<id typu>": "<FQCN>"}`.

Modul jádra tak nejmenuje třídu doplňku (#170 D6) a doplněk na modulu země
nezávisí.

**Registr** `SalesRegistrationTypes::fromConfig()` je jediné čtení obou
cfgItemů. Skládá se od mapy enginů: země je první část id typu (`cz.eet2` →
`world.cz.salesRegistrationTypes`) — `ConfigRuntime` cfgItemy vyjmenovat
neumí a ani to není potřeba. Důsledky:

- typ bez enginu se nenabízí;
- záznam mapy, jehož modul země není ve zdroji dat aktivní, se ignoruje;
- vadná položka (žádné prostředí přes HTTPS, maska, která není regulární
  výraz, chybějící měna) se přeskočí — nic nespadne, registrace takového typu
  jen neprojde validací.

Masky jsou regulární výrazy bez oddělovačů, jak je píše XSD; kontroluje se
celá hodnota (`SalesRegistrationType::matches()`).

Rozhraní engine nepředpokládá online potvrzení každé tržby — výsledek je
obecný stav a kód potvrzení, data specifická pro typ jsou v doplňcích zprávy.

## 3. Registrace a evidenční jednotky (D3, D10, D16, U3)

### 3.1 Registrace — `economy_sales_registration_registrations`

| Sloupec | Popis |
|---|---|
| `type` | id typu evidence z registru (`cz.eet2`). `varchar`, ne `enumString` — nabídka se skládá ze dvou cfgItemů; hodnotu hlídá `RegistrationDocument` |
| `name` | název registrace |
| `taxpayer_id` | obecný identifikátor poplatníka, význam podle typu (EET 2.0: EIČ). **Systémový** — plní ho jen nahrání certifikátu (CN certifikátu) |
| `mode` | režim `production` / `verification` / `playground` (cfgItem `economy.salesRegistration.modes`), **výchozí `verification`** — nová registrace nic neeviduje |
| `valid_from`, `valid_to` | platnost registrace |
| `default_unit` | výchozí evidenční jednotka — musí patřit této registraci |
| `cert_pem` | certifikát v PEM (veřejná část), systémový |
| `cert_key` | soukromý klíč v PEM, `encrypted_text` — šifrovaný klíčem zdroje dat (`DsSecretCipher`), systémový a citlivý; heslo k `.p12` se neukládá |
| `cert_valid_from`, `cert_valid_to`, `cert_serial`, `cert_uploaded_at`, `cert_uploaded_by` | údaje certifikátu a nahrání, systémové |
| `notice` | poznámka |

Stavy: `core.system.docStatesArchive`, nová registrace je **Koncept**.
Registrace V pořádku je jen ke čtení (úprava přes V opravě), jednotky se
s ní zamykají taky.

**Bez `exchangeKey`.** Přirozený klíč je dvojice (typ, poplatník), kterou
jedním sloupcem vyjádřit nejde, identifikátor je do nahrání certifikátu
prázdný a registrace s certifikátem se mezi zdroji dat nepřenáší.

**Pravidla `RegistrationDocument`** (uložení přichází i jako částečná data,
pravidla se počítají nad uloženým řádkem doplněným o příchozí hodnoty):

- typ je z registru; typ, který z registru zmizel (vypnutý modul země),
  úpravu ostatních polí neblokuje, nově ho zvolit nejde;
- po nahrání certifikátu typ nejde změnit — certifikát patří typu;
- identifikátor poplatníka odpovídá masce typu;
- výchozí jednotka patří této registraci;
- **mezi živými registracemi** (Koncept, V pořádku, V opravě) je dvojice
  (typ, poplatník) jen jednou. Archiv dvojici nést smí — proto to hlídá
  dokument, ne unikátní index. Registrace různých typů (česká EET a později
  evidence jiné země) žijí vedle sebe (D16).

### 3.2 Evidenční jednotky — `economy_sales_registration_units`

`registration`, `unit_id` (text — tvar říká maska typu, u EET 2.0 číslo
z DIS+ 1 až 999999999), `name`. Unikátní index (`registration`, `unit_id`).
Bez stavů; spravují se jen ze sub-tabulky ve formuláři registrace
(`hideFromNavigation`). `UnitDocument` hlídá masku podle typu nadřízené
registrace a duplicitu srozumitelnou hláškou. Smazání jednotky, která byla
výchozí jednotkou, registraci výchozí jednotku odebere.

### 3.3 UI

Vlastní sekce Nastavení **Evidence tržeb** (`settingsSections`) s položkou
Registrace EET. Formulář `RegistrationsForm`: typ, název, režim, platnost,
výchozí jednotka (až u uložené registrace — nabízí její jednotky), poznámka;
sekce Certifikát ukazuje údaje jen ke čtení (blok `properties`). Soukromý
klíč formulář ani viewer nenačítají — viewer čte vyjmenované sloupce,
`getEditableSensitiveColumns()` je prázdné.

## 4. Certifikát (D11, U1)

### 4.1 Nahrání

Akce záznamu **Nahrát certifikát** (`recordActions` → `uploadCertificate`,
`admin: true`) nad registrací v živém stavu. Dialog: soubor (`.p12` / `.pfx`,
nejvýš 64 KiB — `accept` hlídá jen prohlížeč, obsah ověřuje import), heslo
a upozornění, co se stane. Postup `UploadCertificateAction`:

1. `Pkcs12Importer::import()` — `openssl_pkcs12_read`. Selže-li jinak než na
   hesle (typicky zastaralá šifra RC2-40, kterou mají `.p12` playgroundu
   a kterou OpenSSL 3 bez legacy provideru odmítá), zkusí se
   `LegacyPkcs12Reader`: `openssl pkcs12 -legacy -nodes -clcerts -in <soubor>
   -passin stdin` přes `proc_open`. **Heslo jde jen na stdin** — nikdy do
   argumentů, proměnných prostředí ani logu; prostředí podprocesu je pevné,
   binárka se hledá přes `UpdateEnvironment::findTool()`.
2. Kontroly: klíč patří k certifikátu, CN odpovídá masce identifikátoru typu,
   certifikát právě platí.
3. Registrace s jiným vyplněným identifikátorem certifikát odmítne.
4. Zápis přes `TableGateway` (platí pravidla `RegistrationDocument`):
   `cert_pem`, `cert_key` = `DsSecretCipher::forConfig()->encrypt(klíč v PEM)`,
   `taxpayer_id` = CN, platnost, sériové číslo, kdy a kdo nahrál. Nový
   certifikát přepíše starý (obnova po roce).

Heslo se neukládá ani neloguje. Nešifrovaný klíč žije jen v paměti mezi
převodem a zašifrováním. Do logu jde jen registrace, typ, identifikátor
a konec platnosti.

Chyby rozlišuje `CertificateImportException::$kind` a akce je vrací jako
chybu pole (422): špatné heslo (pole hesla), soubor není certifikát, klíč
nepatří k certifikátu, nejde o certifikát daného typu (CN mimo masku),
vypršel / ještě neplatí, jiný poplatník; chybějící `openssl` u zastaralé
šifry je chyba formuláře.

Šifra produkčních `.p12` z CA EET zatím není ověřená — obě cesty fungují,
takže na ní nezáleží.

### 4.2 Klíč při odeslání

Knihovna EET čte klíč jen ze souboru. `KeyFiles::with()` proto dešifrovaný
klíč a certifikát zapíše do privátního adresáře zdroje dat `tmp/` (adresář
`0700`, soubory `0600` vytvořené pod umask `0077` — nikdy systémový `/tmp`),
zavolá předanou funkci s cestami a soubory smaže ve `finally`, i po výjimce.
Soubor žije jen po dobu načtení klíče. Po tvrdém pádu procesu by soubor
zůstal, proto každé použití nejdřív uklidí vlastní soubory starší 10 minut.

Adresář `tmp/` je v kontraktu práv (`PermissionSpec::getDataSourceEntries()`,
`docs/operations/permissions.md`); při založení pod rootem dostane vlastníka
zdroje dat. Adresář přístupný skupině nebo ostatním se nepoužije.

## 5. Pojistka serveru a kam zpráva jde (D9, D10, U2)

### 5.1 Pojistka

Sekce `salesRegistration` v `/etc/shipard/server.json` (deklaruje doplněk
polem `serverConfig`, čte `SalesRegistrationServerConfig`), klíč
`safety.mode`:

| Režim | Chování |
|---|---|
| `off` | rozhoduje režim registrace |
| `playground` | všechno jde na neprodukční prostředí se sdílenou testovací identitou — certifikát zdroje dat ven nejde nikdy |
| `drop` | nic se neodešle |

Výchozí stavy po vzoru `mail.safety`: sekce chybí a server je `production`
→ `off`; sekce chybí a jiný režim serveru → `drop`; chybná hodnota → `drop`
s popisem problému (`source: invalid`). Třída **nikdy nevyhazuje** —
nečitelný `server.json` je taky `drop`. Pojistka je věc serveru, zdroj dat ji
nepřepíše. Smysl: kopie ostrých dat na dev nebo testovacím serveru nesmí
poslat tržbu správci daně pod certifikátem zákazníka.

**Zdroj dat v režimu převodu neposílá nic** (#191 D34,
`tasks/conversion-outbound-safety.md`): příznak `conversion` v `main.json`
(`DataSourceConfig::isConversion()`) má před pojistkou serveru i režimem
registrace přednost a trasa je `drop` s důvodem `conversion` — i na
produkčním serveru s pojistkou `off` a registrací v produkčním režimu.
Převáděné doklady (a doklady, na kterých se převod zkouší) tak správci
daně neodejdou. Vlastní nastavení zdroj dat nemá — na rozdíl od pojistky
odchozí pošty není, co by šlo bezpečně povolit dřív, než převod skončí.

`doctor` ani `/_app/info` režim pojistky zatím neukazují — pro sekce modulů
tam není bod rozšíření (#171 D13, mimo fázi 1). Režim je vidět v detailu
každé registrace.

### 5.2 Kam zpráva jde

Jedna funkce, `MessageRouteResolver::resolve(pojistka, režim převodu
zdroje dat, režim registrace, zpráva žádá ověření)`. Zdroj dat v režimu
převodu je vždy „nic se neodešle“. **Zkušební režim** zdroje dat
(`docs/ds-mode.md`, #56 D11) tržby nezadržuje — chová se jako ostrý
a rozhoduje jen pojistka serveru a režim registrace. Mimo režim převodu:

| Pojistka | Režim registrace | Prostředí | Identita | Ověřovací mód |
|----------|------------------|-----------|----------|---------------|
| `off` | `production` | produkce | certifikát registrace | podle zprávy |
| `off` | `verification` | produkce | certifikát registrace | vždy |
| `off` | `playground` | playground | testovací | podle zprávy |
| `playground` | jakýkoli | playground | testovací | podle režimu |
| `drop` | jakýkoli | nic se neodešle | — | — |

Ověřovací mód má jedno pravidlo: zpráva ho žádá (Ověřit spojení), nebo je
registrace v ověřovacím režimu. Registrace s neznámým režimem se neposílá
(`dropped`). Výsledek `MessageRoute` nese u `dropped` důvod (`configured` /
`default` / `invalid` / `unknownMode` / `conversion`) a popis problému
konfigurace.

**Zahozená tržba je konečná.** Tržba, kterou zastavila pojistka nebo režim
převodu, končí stavem Zahozeno a fronta se k ní nevrací; akce **Odeslat
znovu** se nabízí jen u tržby ve stavu Selhalo a Čeká na odeslání
(`SaleState::RESENDABLE`), u zahozené ne. Po skončení režimu převodu
proto tržby zachycené za převodu zůstávají Zahozeno — neodešlou se samy
a z aplikace je poslat nejde. Je to záměr: tržby převzatých dokladů byly
zaevidované v původním systému.

**Konec převodu uzavře celou frontu** (#56 D13, `docs/ds-mode.md` § 5).
Tržba, která by ve frontě přečkala změnu režimu (čeká na odeslání, je
zaseknutá, nebo selhala a šla by poslat znovu), by po ní odešla do ostré
evidence. Přechod do ostrého provozu `shpd-ds ds-mode live` proto ještě
v převodu zavolá handler doplňku (`GoLive\SalesGoLiveHandler`, bod
rozšíření `goLiveHandlers`):

1. pustí **záchrannou síť** (`ReconcileScanner`) — doklad z posledních
   dní převodu, kterému tržba chybí, ji dostane teď a po přechodu už mu ji
   síť nezaloží,
2. **uzavře celou frontu** (`SaleQueue::settleAll()`): zaseknuté tržby
   vrátí hned, selhané zařadí znovu a každé dá jeden pokus bez ohledu na
   termín a limit dávky — trasa převodu ji zahodí.

Zůstane-li tržba neuzavřená (typicky registrace, která není V pořádku —
pokus pak končí chybou dřív, než dojde na trasu), **režim se nezmění**
a příkaz to řekne. Ze zkušebního režimu se fronta neuzavírá — zkušební
režim tržby nezadržuje a po přechodu se odešlou; plán přechodu řekne
kolik.

Akce **Ověřit spojení** v režimu převodu
nic neodešle a řekne důvod („Zdroj dat je v režimu převodu — nic se
neodešle.“); stejnou větu má hláška nad Přehledem registrace. U registrace
**bez certifikátu** se akce v režimu převodu vůbec nenabízí — bez
certifikátu ji detail ukazuje, jen když zpráva půjde pod testovací
identitou, a to v režimu převodu neplatí (stejně jako při pojistce
`drop`); důvod pak říká jen hláška nad Přehledem.

`MessageRouteText::describe()` říká trasu slovy — hláška nad Přehledem
v detailu registrace (blok `notice`, u `drop` tón `warning`) a později
výsledek akcí. Viewer `ServerConfig` nedostává, pojistku si načte
`SalesRegistrationServerConfig::forServer()` sama.

### 5.3 Testovací identita

S testovací identitou jde ve zprávě **EIČ testovacího certifikátu**, ne
identifikátor registrace — jinak služba vrací varování 1 (EIČ zprávy ≠ EIČ
certifikátu). Klíč a certifikát `CZ00000019` jsou v
`resources/playground/` (`PlaygroundIdentity`); pocházejí z veřejného balíku
finanční správy pro vývojáře, proto smí být v repozitáři — zdroj, převod,
platnost (do 14. 5. 2027) a postup obnovy jsou v tamním README. Obsah
dokumentu „Přístupové a provozní informace — playground“ (TLP:AMBER) do
repozitáře nepatří.

`PlaygroundIdentityTest::testCertificateIsValidForAtLeast30Days` začne padat
30 dní před koncem platnosti certifikátu — signál k obnově. Tentýž test
hlídá, že v doplňku není žádný jiný soukromý klíč.

## 6. Engine a odeslání zprávy (D12)

### 6.1 Kontrakt engine

`SalesRegistrationEngine::send(SalesMessage, SenderIdentity,
EngineEnvironment): SendResult` — třída z mapy
`economy.salesRegistration.engines`, instance bez argumentů konstruktoru.

- Engine pošle **jednu zprávu** do daného prostředí pod danou identitou.
  **Nikdy nevyhazuje** — každé selhání je stav výsledku.
- Nerozhoduje, kam zpráva jde, ani pod jakou identitou; nic neukládá
  a neopakuje. Klíč čte ze souborů identity jen po dobu volání.
- Nepředpokládá online potvrzení každé tržby: `confirmationCode` je obecný
  kód potvrzení, pokud ho protokol vydává.

| Objekt | Obsah |
|---|---|
| `SalesMessage` | `uuid` (generuje volající — pokus jde zapsat před odesláním a potvrzení se váže na toto UUID), jednotka, pokladna, pořadové číslo, čas tržby, částka jako desetinný řetězec, měna, první zaslání, ověřovací mód, identifikátor poplatníka (doplní odesílač), `extras` typu |
| `SenderIdentity` | cesty k dočasným souborům klíče a certifikátu, identifikátor poplatníka, příznak testovací identity |
| `EngineEnvironment` | název prostředí a adresa služby z dat typu |
| `SendResult` | `status`, `sent` (odešlo něco po síti?), kód potvrzení, kód a text chyby, varování `[kód → text]`, `transactionId`, odeslané a přijaté tělo, doba v ms, příznak testu, `untrusted`, `problem` (místní důvod), trasa (prostředí, testovací identita, ověření) |

Stavy `SendStatus`: `confirmed` (jediný, který plní evidenční povinnost),
`verified`, `rejected`, `retryLater`, `unknown`, `dropped`.

### 6.2 `Eet2Engine` — typ `cz.eet2`

Tenká vrstva nad knihovnou `ondrejnov/eet` (pinovaný commit, viz README
modulu): `Certificate::fromPem()` z dočasných souborů, `Dispatcher`,
`CurlTransport` s limity knihovny 2,5 s na požadavek a 2 s na spojení
(HTTP/1.1, TLS ≥ 1.2, ověřený certifikát serveru).

| Knihovna | Stav |
|---|---|
| `send()` vrátí POK | `confirmed` |
| `check()` vrátí true (chyba s kódem 0) | `verified` |
| chyba služby −1 nebo 8 | `retryLater` |
| jiná chyba služby | `rejected` |
| `TransportException` (timeout, výpadek, SOAP fault, nečitelná odpověď) | `unknown` |
| `ResponseVerificationException` | `unknown` + `untrusted`, POK se nepřebírá |
| `ValidationException`, nečitelný certifikát, `extras` | `rejected`, nic neodešlo |

- `Dispatcher::check()` chybu služby polyká a vrací `false` — ověřovací mód
  se proto vyhodnocuje z `getLastResponse()`, ne z výjimky.
- Čas tržby jde v zóně `Europe/Prague`.
- `extras` (čerpání a zúčtování, pověřující poplatník — #171 D14) engine
  zatím neumí a zprávu s nimi **odmítne**, aby z daňové zprávy nic tiše
  nezmizelo.
- Chybové odpovědi služba nepodepisuje, ověřuje se jen potvrzení: podpis,
  řetěz k I.CA (`resources/ica-signing-ca.pem` knihovny), platnost
  certifikátu, `O = Generální finanční ředitelství` a shoda UUID se zprávou.
  CRL ani OCSP se nekontrolují.

### 6.3 Odesílač

`SalesRegistrationSender::send(řádek registrace, SalesMessage)`:

1. trasa — `MessageRouteResolver` (§5.2); `drop` = `dropped` bez sítě, klíč
   se ani nedešifruje;
2. typ registrace → engine; adresa prostředí z dat typu;
3. identita: certifikát registrace (klíč dešifrovaný `DsSecretCipher` až
   tady), nebo `PlaygroundIdentity` — s ní jde ve zprávě její identifikátor;
4. `KeyFiles::with()` — dočasné soubory jen po dobu volání enginu (§4.2);
5. `ErrorLogger::info('sales registration: message <stav>')` — registrace,
   typ, UUID, prostředí, stav, kódy, `transactionId`, doba. **Bez klíče,
   hesla a těl zpráv** (`SendResult::logContext()`).

Místní důvody, proč nic neodešlo (`SendResult::$problem`): `safety`, `type`,
`environment`, `noCertificate`, `key`, `noTestIdentity`, `message`,
`internal`. Odesílač nic neukládá a neopakuje — žurnál pokusů a opakování
staví fáze 2 nad vráceným výsledkem.

### 6.4 Ověřit spojení (U4)

Akce záznamu `verifyConnection` (`admin: true`), dostupná u živé registrace
s výchozí jednotkou a certifikátem — bez certifikátu jen když trasa vede na
testovací identitu. Po potvrzení pošle přes odesílač zkušební zprávu:
výchozí jednotka registrace, pokladna `SHIPARD-TEST`, pořadové číslo
`TEST-<RRRRMMDDhhmmss>`, částka 0,00, **vždy ověřovací mód** — nic se
neeviduje. Výsledek: „Spojení ověřeno — prostředí, identita“ (`success`),
jinak `warning` s kódem a textem chyby; varování služby (např. 1 = EIČ
zprávy ≠ EIČ certifikátu) úspěch mění na `warning`. Pod pojistkou `drop`
řekne, proč se nic neodešle.

### 6.5 Testy

- `Eet2EngineTest` — falešný transport nad oficiálními vzorovými zprávami
  a skutečnými odpověďmi playgroundu (`tests/Fixtures/…/eet/`, kopie fixtur
  knihovny); převod každého výsledku a výjimky.
- `SalesRegistrationSenderTest` — tabulka tras, klíč registrace nikdy na
  playground, úklid dočasného souboru i po výjimce, log bez tajemství.
- `Eet2PlaygroundTest` (suite Integration) — živý playground, jen
  s `SHIPARD_EET_PLAYGROUND=1`.

## 7. Upozornění (D13)

Tři kontroly `alertChecks` nad společným základem `CertificateCheck`
(id malými písmeny — pravidlo `AlertCheckDefinition`):

| Id | Závažnost | Kdy |
|---|---|---|
| `economy.salesregistration.cert_expiring` | warning | certifikát vyprší do 30 dnů (a ještě platí) |
| `economy.salesregistration.cert_expired` | error | certifikát vypršel |
| `economy.salesregistration.cert_missing` | warning | registrace nemá certifikát |

Hlídají se jen **platné registrace**: stav V pořádku a dnešek v rozmezí
`valid_from` – `valid_to`. Koncept, registrace v opravě, archiv a registrace
mimo platnost upozornění nenesou. Jeden nález na registraci
(`findingKey` = id, předmět = řádek registrace), nálezy „vyprší“ a „vypršel“
se nepřekrývají. Kontroly soukromý klíč nenačítají. Upozornění na tržby
ve frontě a na doklady, které nejde zaevidovat, jsou v § 16.

## 8. Chybějící body rozšíření

Co fáze 1 obešla a co patří do obecné změny jádra s vlastní issue
(#170 D6), ne do úpravy na míru doplňku:

- **`doctor` a `/_app/info` neznají sekce `server.json` z modulů** — režim
  pojistky evidence tržeb ukazuje jen detail registrace (#171 D13).
- **Viewer ani `detailExtensions` nedostávají `ServerConfig`** — pojistku si
  doplněk načítá sám (`SalesRegistrationServerConfig::forServer()`).
- ~~**Stránky `help/` nejsou vázané na aktivní moduly**~~ — vyřešeno
  (#178 D13, `tasks/help-inactive-modules.md`): hlavičku `modules:` čte
  `HelpPage` a kontroluje `help-index.py`; asistent stránku doplňku najde
  i ve zdroji dat bez něj, ale s poznámkou, že doplněk zapnutý není a kdo
  ho zapne (`docs/help-authoring.md` §7).
- **Podproces se vstupem na stdin** — `CapturedProcess` stdin neumí, záložní
  čtení `.p12` má vlastní `proc_open`.
- ~~**Doplněk se nezapíná z aplikace**~~ — vyřešeno (#178,
  `tasks/addons-settings-page.md`): administrátor ho zapíná a vypíná na
  stránce **Doplňky** v Nastavení → Aplikace (`docs/modules.md` §9).
  Doplněk k tomu deklaruje kontrolu před vypnutím
  (`disableChecks` → `Addon\SalesDisableCheck`): neuzavřené tržby
  (`SaleState::OPEN`) vypnutí blokují — frontu posílá úloha cronu doplňku
  a po vypnutí by zůstaly neodeslané; registrace V pořádku platná
  k dnešku je varování.

Fáze 2 k tomu přidala:

- **Handler událostí dokladů nedostává `ServerConfig`** — pojistku si čte
  sám stejně jako viewer (`DocsHeadsSalesHandler::queue()`).
- **Handler `beforeSave` neumí chybu k poli** — kontrola kódu číselné řady
  (§ 10.3) i zákaz koše (§ 12.3) končí `\DomainException`, tedy hláškou
  nad formulářem (422 `DOMAIN_ERROR`), ne u pole.
- **`beforeDelete` se pro hlavičku dokladu z aplikace nevolá** — doklad se
  „maže“ přechodem do stavu Smazáno; doplněk proto hlídá přechod
  v `beforeSave` (§ 12.3).
- **Handler nemá „po commitu“ uvnitř cizí transakce** — z applieru běží
  `stateChanged` před commitem; doplněk to pozná (`NestedTransaction::isActive()`)
  a odeslání nechá cronu (§ 13.4). Obecný bod „po commitu vnější transakce“
  jádro nemá.

Fáze 3 k tomu přidala:

- **Záložka formuláře z modulu nemá přepočet ani převod hodnot** — čas
  platby se ukládá tak, jak ho pole dá (čas bez zóny), a zónu mu dává až
  doplněk (§ 17.2). Chybu u pole záložka vrátit neumí; kontroly při uložení
  končí hláškou nad formulářem (§ 17.3).
- **Formulář dokladu nemá pole editovatelná ve stavu V pořádku** — seznam
  takových sloupců patří formuláři tabulky a modul do něj nepřidává.
  Kontaktní platbu na dokladu V pořádku proto nastavuje akce záznamu, ne
  záložka (§ 17.4).
- **Dekorátor řádků dostává jen sloupce, které viewer vybral** — sloupce
  z extension mezi nimi nejsou; štítek si stav tržeb čte sám jedním
  dotazem (§ 18.3).
- **Akce záznamu se v detailu bez přihlášeného uživatele nevypisují** —
  ověření proti skutečné databázi jde jen skriptem v procesu (§ 17.6).

## 9. Co není ověřené

- **Produkce.** Knihovna i doplněk jsou ověřené jen proti playgroundu —
  k produkci zatím nejsou certifikáty. Adresa produkce a vydavatel
  podpisového certifikátu potvrzení (I.CA Public CA/RSA 06/2022, subjekt
  `O = Generální finanční ředitelství`) jsou z dokumentu „Přístupové
  a provozní informace — produkce“ (verze 1.2 z 11. 11. 2026) a odpovídají
  tomu, co engine ověřuje; první ostré potvrzení to musí potvrdit.
- **Šifra produkčních `.p12`** z CA EET — import má obě cesty (§4.1).
- **Fixtury stárnou**: testovací certifikát playgroundu do 14. 5. 2027,
  podpisový certifikát skutečného potvrzení do 8. 6. 2027; testy začnou
  padat 30 dní předem.

Z fáze 2:

- **Časová zóna serveru = zóna zdroje dat** (#179, `docs/time-zone.md`).
  Čas přechodu dokladu (`doc_state_changed_at`), a tedy i čas tržby, je
  místní čas zdroje dat: PHP-FPM i `shpd-ds` (cron) si zónu zdroje dat
  nastavují samy, `php.ini` nerozhoduje a neplatnou zónu hlásí `doctor`.
  Kde tento dokument říká „zóna serveru“ (`date_default_timezone_get()`),
  jde o zónu zdroje dat; doplněk kvůli tomu nic nepřevádí — agenda i detail
  dokladu ukazují uložený čas beze změny a do zóny místa tržby (`timeZone`
  typu) se převádí jen čas ve zprávě. Dokud jsou obě zóny stejné
  (`Europe/Prague`), je převod identita. Prodejku vystavenou 1. 1. v 0:30
  hlídá `SalesFromDocumentsTest`. Časy zapsané před zavedením zóny vznikly
  v UTC a nepřevádějí se.
- **Odmítnutí tržby službou naostro.** Stav `failed` a text chyby jsou
  ověřené jen na připravených výsledcích enginu — playground při ověření
  žádnou z našich zpráv neodmítl.
- **Výpadek služby naostro.** Backoff, jistič a přeskočení registrace
  v běhu cronu jsou ověřené testy, ne skutečným výpadkem.
- **Kód detekce duplicit.** Metodika klíč duplicit nedefinuje; opakování
  po nejasné odpovědi (`unknown`) posílá stejná data s novým UUID
  a `prvni_zaslani = false`. Jak se k tomu služba staví, playground
  neukázal.
- **Zátěž záchranné sítě.** Průchod posledních 7 dní je levný díky
  předvýběru (§ 14), na zdroji dat s tisíci prodejek denně ale změřený
  není.
- **Doklady importované před fází 2** nemají příznak `imported` (sloupec
  vznikl až teď, výchozí 0). Záchranná síť je vidí jen v okně 7 dní od
  importu a D8d je vyřadí, pokud jsou vystavené před začátkem registrace —
  ostrá registrace dřív než 1. 1. 2027 začít nesmí.

Z fáze 3:

- **Zóna prohlížeče.** Čas kontaktní platby se chápe jako čas v zóně místa
  tržby (§ 17.2). Uživatel s prohlížečem v jiné zóně než je místo tržby
  dostane v dialogu výchozí „teď“ ve své zóně — čas tržby by byl posunutý.
- **Dialog a záložka v prohlížeči.** Akce i záložka jsou ověřené proti
  skutečné databázi a playgroundu (skript v procesu, HTTP), ne proklikem.
- **Index na řádcích dokladů.** Varování D8c hledá přes index
  `idx_salesreg_payment_reference`, který přidává extension doplňku; na
  zdroji dat se statisíci řádků ho `ds-upgrade` teprve vytvoří a změřený
  tam není.

## 10. Data tržeb (D4, D5, D21)

### 10.1 Tržba — `economy_sales_registration_sales`

Závazek poslat správci daně jednu zprávu s pevnými daty. Vzniká z přechodu
dokladu rozdílovým výpočtem (§ 12); doklad může mít víc tržeb.

| Skupina | Sloupce |
|---|---|
| pevná data | `doc_head`, `doc_sequence` (pořadí tržby dokladu 1, 2, …), `registration`, `unit`, `unit_id` (označení jednotky v době vzniku), `cash_register_id` (kód řady), `serial_number`, `sold_at`, `amount` (se znaménkem), `currency`, `created` |
| fronta | `state`, `attempt_count`, `next_attempt`, `claimed_at`, `confirmation_code`, `confirmed_at`, `environment`, `test`, `last_problem`, `last_error` |

Indexy: unikátní (`doc_head`, `doc_sequence`) — pojistka proti dvojímu
rozdílu (U7), (`state`, `next_attempt`) pro frontu, `registration`,
`sold_at`. Data tržby se po vzniku nemění, mění se jen stav fronty.
Tabulka je `systemManaged` a všechny sloupce systémové — generické CRUD
záznam nezaloží, nesmaže ani nepřepíše.

`sold_at` je ve stejné zóně jako `doc_state_changed_at` dokladu (zóna PHP);
do zóny místa tržby (`timeZone` typu, U10) ho převádí až sestavení zprávy.

### 10.2 Pokus — `economy_sales_registration_attempts`

Jedna datová zpráva: `sale`, `uuid`, `started_at`, `first_sending`,
`verification`, `environment`, `test_identity`, `status` (`sending`,
`interrupted` nebo hodnota `SendStatus`), `sent`, `problem`, `error_code`,
`error_text`,
`warnings` (JSON), `confirmation_code`, `transaction_id`, `request_body`,
`response_body` (`mediumtext`), `duration_ms`.

Řádek vzniká **před odesláním** (UUID, čas, stav `sending`) a po odpovědi
se doplní — pád procesu uprostřed tak zanechá stopu, že zpráva odejít
mohla. Opakování je nový řádek s novým UUID. Těla zpráv zůstávají jen tady —
v detailu tržby ani v logu nejsou.

**Přerušený pokus.** Spadne-li proces mezi odesláním a zápisem výsledku,
zůstane pokus `sending` se `sent = 0`. Obnova zaseknuté tržby (§ 13.2) mu
nastaví stav `interrupted` („Přerušeno“) — jediný stav pokusu, který není
ani `sending`, ani výsledek enginu. `sent` zůstává 0: jestli zpráva odešla,
nevíme. Detail tržby ho ukazuje vlastním popiskem a zvýrazněný jako chybu.

**První zaslání.** `first_sending` je pravda, dokud tržba nemá pokus se
`sent = 1` **nebo** se stavem `interrupted` (`SaleStore::hasSentAttempt()`).
Přerušený pokus se bere jako možná odeslaný — metodika chce
`prvni_zaslani = false` u každého dalšího pokusu o zaslání téže tržby, takže
raději `false` u skutečně prvního zaslání než dvakrát `true`. Pokusy
zastavené pojistkou (`dropped`) nebo problémem na naší straně se nepočítají.

### 10.3 Evidenční jednotka na číselné řadě (D21)

Pokladní zařízení = číselná řada: `id_pokl` je kód řady
(`docs_core_number_series.code`). Jednotku řadě přidává extension doplňku —
sloupec `sales_registration_unit` (`extensions/docs_core_number_series.jsonc`,
nesystémový, aby ho směla editovat záložka z modulu).

- **Záložka** `Series\SeriesUnitFormTab` (`formTabs`) — select jednotek
  registrací V pořádku (`registrace — číslo název`); vybraná jednotka zůstává
  v nabídce i po archivaci registrace. Bez jediné jednotky se záložka
  nezobrazí. První skutečné `formTabs` ve stromu.
- **Kontrola** `Series\SeriesUnitHandler` (`beforeSave` na řadě) — při
  přiřazení jednotky i při změně kódu řady s jednotkou musí kód projít
  maskou `cashRegisterId` typu (EET 2.0: 20 znaků, omezená sada); řada
  s jednotkou musí mít kód. Chyba je `\DomainException` s popisem masky
  z dat typu. Řada, která se nemění, se znovu nekontroluje.

## 11. Vyhodnocení dokladu (D8a, D8d, D8e, D18, D19, D22, U9, U11)

`Evaluation\DocSaleEvaluator` — čistá služba bez sítě, databáze a zápisu.
Vstup `DocFacts` (hlavička, řádky, řada, země) a registrace V pořádku
(`RegistrationFacts`), výstup `DocEvaluation`: **nespadá** / **spadá**
(částka, registrace, jednotka, označení pokladny) / **spadá, ale nejde
založit** (důvod). Databázi čte jen `DocFactsLoader`. Stejné vyhodnocení
používá handler, záchranná síť i upozornění.

### 11.1 Pravidla typu (D23)

`rules` u typu jsou data země; první pravidlo, které se hlavičky týká,
rozhodne (`SaleRule`, `SalesRegistrationType::ruleFor()`):

| Klíč | Význam |
|---|---|
| `docTypes` | typy dokladů (povinné) |
| `paymentMethods` | způsoby úhrady; chybí = jakýkoli |
| `cashDir` | směr pokladního dokladu; chybí = jakýkoli |
| `rowOperations` | pravidlo nad řádky — do evidence jde jen součet řádků s těmito pohyby (`sale.*` = prefix); chybí = celá částka dokladu |

`cz.eet2`: prodejka a faktura vydaná hotově nebo kartou celou částkou;
pokladní doklad příjem řádky `sale.*`, `payment.receivable`,
`advance.received`. Platební bránou (5) do evidence nespadá (D15),
`transfer.in` a `acc.entry` taky ne. Vadné pravidlo vyřadí celý typ —
tiše vynechané pravidlo by znamenalo neodeslané tržby. Odkazy pravidel na
existující typy dokladů, způsoby úhrady a pohyby hlídá
`SalesRegistrationTypesDataTest`.

### 11.2 Pořadí rozhodování

1. doklad převzatý importem → nespadá nikdy: trvalý příznak hlavičky
   `imported` (nastavuje `DocDocument` při vzniku dokladu v importním
   módu), nebo `source_kind` `import.*` (D8e, U11). Doklad založený
   pokynem přes API je skutečná tržba;
2. jen stavy V pořádku a Storno; Storno = částka 0;
3. registrace podle **země registrace DPH** dokladu (`vat_registration` →
   `country`, bez ní domácí země zdroje dat) a **platnosti k času tržby**
   v zóně místa tržby (D22), jejíž typ má pro hlavičku pravidlo a která
   nezačala až po vystavení dokladu (D8d: `issue_date` < `valid_from`).
   Žádná = nespadá, víc = nejde založit;
4. částka (D18): pravidlo nad hlavičkou bere `total_amount_dom` (obsahuje
   zaokrouhlení, cizí měna jde kurzem dokladu); pravidlo nad řádky součet
   `vat_total_dom` vyhovujících řádků — a když vyhovují všechny řádky
   s nenulovou částkou, zase `total_amount_dom`, aby šla hotovost
   zaokrouhleně. Nulová částka = nespadá;
5. domácí měna dokladu = měna typu, jednotka z řady, jinak výchozí jednotka
   registrace (musí patřit té registraci), označení pokladny = kód řady —
   vše přes masky typu.

Pořadové číslo (D19) je `SerialNumber::of()`: první tržba dokladu nese číslo
dokladu, další příponu `-2`, `-3`, … Pořadové číslo a částku proti maskám
typu kontroluje až `saleProblem()` nad konkrétní tržbou — číslo závisí na
pořadí tržby a částka je rozdíl.

**Doklad s tržbou zůstává u její registrace**: další vyhodnocení bere jen
tu registraci a platnost k času tržby ani D8d znovu neposuzuje. Oprava
dokladu po skončení registrace by jinak poslala storno platné tržby.

Důvody „nejde založit“ (U9): `multipleRegistrations`, `registrationGone`,
`currency`, `noUnit`, `foreignUnit`, `unitId`, `cashRegisterId`,
`serialNumber`, `amount`.

**Kontaktní platba** (D8b, U14, U15) je druhý zdroj v kroku 3–4: doklad,
který pravidlo typu nemá, ale nese příznak a data typu mu ho dovolují
(§ 17.1), spadá celou částkou dokladu. Platnost registrace se pak posuzuje
k **času platby** a D8d podle data vystavení se neuplatní — viz § 17.2.
`DocEvaluation::$source` říká, čím doklad spadá (`rule` / `contactPayment`).

Doklad, kterého se evidence netýká (typ a úhrada bez pravidla i bez
příznaku), má důvod `noRule` bez ohledu na platnost registrace — platnost
se posuzuje až u dokladu, který by spadnout mohl.

## 12. Tržby z dokladů — rozdílové zasílání (D6, D20, U7, U12)

### 12.1 Rozdíl

`Sales\SaleSync::sync(docId)`: částka podle vyhodnocení − součet **všech**
tržeb dokladu (bez ohledu na stav); nenulový rozdíl = nová tržba `pending`
s `sold_at` = `doc_state_changed_at` dokladu (D20; kontaktní platba má čas
vlastní, § 17.5) a pořadím `n` = poslední + 1. Storno dá zápornou tržbu `-2`, oprava rozdíl, oprava beze změny částky
nic; součet tržeb dokladu = částka, která do evidence spadá. Koncept
a V opravě se nevyhodnocují.

Vyrovnávací tržba dokladu, který do evidence už nespadá (storno, změna
způsobu úhrady), bere registraci, jednotku a označení pokladny z poslední
tržby — vznikne i po archivaci registrace.

### 12.2 Souběh (U7)

Výpočet běží pod pojmenovaným zámkem dokladu (`GET_LOCK`, klíč
`<databáze>:salesreg:doc:<id>`, 5 s) — funguje i uvnitř cizí transakce.
(doklad, pořadí) je unikátní; duplicita znamená, že tržbu vytvořil jiný
proces, a výpočet se zopakuje. Doklad bez tržeb, který nespadá, se vyřídí
bez zámku. Výsledek `SyncResult`: `none` / `created` / `wouldCreate`
(nanečisto) / `unregistrable` / `busy`.

### 12.3 Handler dokladů

`Sales\DocsHeadsSalesHandler` na `docs_core_heads`:

- `stateChanged` — nový stav 40 nebo 30 (i starý stav 0: „Vystavit
  a uzavřít“, pokyn přes API) spustí `sync()`. Výjimky loguje; chybějící
  tržbu dorovná záchranná síť. Založení tržby a její okamžité odeslání
  (§ 13.4) mají každé svůj `try`:
  - selhání založení — `error` „sale of document {doc} not created“;
  - tržba vznikla, selhalo až odeslání nebo sestavení fronty — `warning`
    „sale {sale} of document {doc} not sent right away — left to the queue“
    s kontextem `sale`, `doc`, `registration` a třídou a textem výjimky.
    Tržbu pošle cron: hned, pokud zůstala `pending`; spadlo-li odeslání až
    po zámku odesílatele, zůstane `sending` a do fronty ji vrátí obnova po
    10 minutách (její pokus pak bude `interrupted`).
- `beforeSave` — doklad s tržbou nejde přesunout do koše (stav 90):
  `\DomainException`, formulář dostane 422 s hláškou „stornujte ho“.
- `beforeDelete` — pojistka pro tvrdé smazání řádku.

## 13. Fronta a stavy (D5, D7, D24, U5, U6)

### 13.1 Stavy tržby

```
pending ──claim──▶ sending ──▶ confirmed   (potvrzeno; povinnost splněna)
   ▲                  │   ├──▶ verified    (ověřovací režim; konečný)
   │                  │   ├──▶ dropped     (pojistka serveru; konečný, bez upozornění)
   │                  │   └──▶ failed      (odmítnuto službou / neplatná zpráva)
   └── backoff ───────┘                       └─ Odeslat znovu → pending
```

`Queue\SaleOutcome` mapuje `SendResult` na stav. Odesílač vrací problémy
na naší straně stavem „odmítnuto“ s vyplněným `problem`, proto se
rozhoduje podle něj:

| Výsledek | Stav tržby |
|---|---|
| `confirmed` | `confirmed` + kód, čas, `test` (playground / testovací identita) |
| `verified` | `verified` |
| `dropped` | `dropped` |
| `rejected` bez `problem`, nebo `problem = message` | `failed` |
| `retryLater`, `unknown` | `pending` + backoff |
| `rejected` s jiným `problem` (certifikát, klíč, testovací identita, typ, prostředí, registrace není V pořádku, interní chyba) | `pending` + backoff — zpráva neodešla a problém odstraní nastavení |

Backoff 1 min → 5 min → 15 min → 1 h, dál po hodině bez konce (D7).

### 13.2 Jeden pokus

`Queue\SaleQueue::attempt()` je jediná cesta odeslání — handler, cron
i akce Odeslat znovu:

1. **zámek odesílatele** (D24): `UPDATE … SET state = 'sending' WHERE id = ?
   AND state = 'pending'`; kdo řádek nezmění, neposílá;
2. pokus zapsaný před odesláním (§ 10.2);
3. `SalesRegistrationSender::send()` se zprávou z dat tržby — nové UUID,
   původní `sold_at` převedený do zóny typu, `firstSending` podle pokusů;
4. výsledek do pokusu, stav tržby podle § 13.1, log (id, stavy, kódy, doby —
   bez těl zpráv a klíčů).

SQL je v `Queue\SaleStore`; čas dostává parametrem z PHP, žádné `NOW()`.
`sending` starší 10 minut znamená pád procesu — `recoverStale()` vrací
tržbu na `pending` bez zvýšení počtu pokusů a jejím pokusům, které zůstaly
`sending`, nastaví `interrupted` (§ 10.2). Pokusy označí **dřív**, než tržbu
vrátí: spadne-li obnova mezi oběma dotazy, tržba zůstane `sending` a příští
běh ji dorovná — opačné pořadí by nechalo pokus `sending` navždy.

### 13.3 Jistič (U6)

`circuitOpen(registrace)`: skončil poslední dokončený pokus registrace
v posledních 60 s výpadkem (`retryLater`, `unknown`)? Pokus bez výsledku
(`sending`, `interrupted`) dokončený není. Handler pak neposílá
hned a tržbu nechá cronu. Běh cronu po výpadku přeskočí zbylé tržby téže
registrace (`skipped`).

### 13.4 Kdy se posílá

- **Handler** hned po založení tržby — jen mimo transakci a při zavřeném
  jističi. Z applieru běží `stateChanged` před commitem a doklad se ještě
  může vrátit (`totals_check_failed`); tržba tam vznikne v téže transakci
  a odešle ji cron. Okamžité odeslání se tak týká dokladů z formuláře.
- **Cron** `sales-registration-run` (slot `minute`, `--limit`, výchozí 20):
  obnova zaseknutých + splatné `pending` od nejstaršího termínu.
- **Akce Odeslat znovu** (§ 15).

Handler ani příkaz `ServerConfig` nedostávají — pojistku čtou přes
`SalesRegistrationServerConfig::forServer()` (fail-closed).

## 14. Záchranná síť (D7, D20, U9)

`sales-registration-reconcile` (slot `five-minutes`, před `alerts-run`;
`--days`, výchozí 7; `--dry-run`) → `Sales\ReconcileScanner`: doklady ve
stavu 40 a 30 se změnou stavu v okně projde týmž `SaleSync::sync()`. Tržba
dostane čas přechodu dokladu, ne čas nálezu, a pošle ji nejbližší běh
fronty.

Okno má **dvě hrany** (U21): změna stavu dokladu, nebo změna příznaku
Kontaktní platba (`contact_payment_changed_at`). Akce Kontaktní platba stav
dokladu nemění — faktura s přechodem starším než okno by jinak bez tržby
zůstala, kdyby okamžité založení spadlo. V SQL je to sjednocení dvou
rozsahů, každý nad svým indexem (`idx_doc_state_changed`,
`idx_contact_payment_changed`).

Předvýběr: bez importovaných; typ dokladu z pravidel registrací V pořádku,
doklad s příznakem Kontaktní platba, nebo doklad, který už tržbu má;
a **bez dokladů s tržbou založenou po poslední změně** (stavu i příznaku) —
u těch je rozdíl hotový. `--dry-run` vypíše, co by vzniklo, a u tržby
s časem z kontaktní platby to řekne (`contact payment` /
`contact payment changed`).

## 15. Agenda a akce (D25, U12)

- **Viewer** `SalesViewer` (`economy.salesRegistration.sales`, sekce
  Prodej): řádek = pořadové číslo, částka, jednotka, stav, štítek testu,
  čas tržby a konec kódu potvrzení. Filtry stav (vč. „Nevyřízené“),
  registrace a jednotka (jen když je z čeho vybírat), období (kalendářní
  měsíc). Tržby nemají `docState` — stav fronty je sloupec `state`, popisky
  a styl z `economy.salesRegistration.saleStates`. Bez akce Přidat.
- **Detail**: hlavička pořadové číslo + částka, štítek stavu; Přehled (tržba,
  odeslání) a záložka Pokusy (čas, prostředí, výsledek, kódy a varování,
  `transactionId`, doba). Akce **Otevřít doklad** (`open_detail` na
  `docs.core.heads`). Těla zpráv viewer nečte.
- **Akce záznamu Odeslat znovu** (`Actions\ResendSaleAction`,
  `recordActions`, bez `admin`): tržbu `failed` nebo `pending` vrátí do
  fronty s termínem hned a zkusí ji odeslat. Pojistku bere z kontextu akce.

## 16. Upozornění na tržby (D13, D25, U9)

| Check | Závažnost | Kdy |
|---|---|---|
| `economy.salesregistration.sale_unconfirmed` | warning | tržba `pending` / `sending` / `failed` starší než 1 h (a mladší než 48 h) |
| `economy.salesregistration.sale_overdue` | error | táž tržba starší než 48 h |
| `economy.salesregistration.sale_failed` | error | tržba `failed` |
| `economy.salesregistration.doc_unregistrable` | error | doklad spadá, ale tržbu založit nejde (§ 11.2) |

Stáří se měří od času tržby. První tři dávají **jeden nález na registraci**
s počtem a nejstarší tržbou (`Checks\SaleCheck`) — výpadek služby nedá
stovky upozornění. `doc_unregistrable` je průchod záchranné sítě nanečisto,
nález na doklad, nejvýš 30. `dropped` a `verified` upozornění nedávají.

## 17. Kontaktní platba (D8b, D8c, D8d, U13–U17, U21–U25)

Faktura vystavená s úhradou Převodem do evidence pravidlem nespadá. Zaplatí-li
ji zákazník na místě (QR kód, karta na terminálu), rozhoduje **skutečnost**:
příznak na hlavičce říká, jak se platilo, a evidence z něj odvodí tržbu celou
částkou dokladu. Způsob úhrady ani zaúčtování se nemění.

### 17.1 Data (U13, U14, U21)

Extension `docs_core_heads` (jen zdroj dat s doplňkem):

| Sloupec | Význam |
|---|---|
| `contact_payment` | příznak (boolean, výchozí 0) |
| `contact_payment_at` | čas platby, jak ho uživatel zadal — čas v zóně místa tržby, bez zóny (§ 17.2); prázdný = čas přechodu do V pořádku (U16) |
| `contact_payment_changed_at` | kdy se příznak nebo čas naposledy změnil; systémový, v zóně serveru jako `doc_state_changed_at` (U21) |

Výměnný formát sloupce nenese (U20). Matice round-tripu je porovnává jen na
zdroji dat s doplňkem a shoda drží, protože doplněk do dokladu bez příznaku
nic nezapisuje.

**Kde doklad smí příznak nést** říkají data typu evidence, klíč
`contactPayment` (položky `{docTypes, paymentMethods}` jako u `rules`, jen nad
hlavičkou): `cz.eet2` — faktura vydaná Převodem (1); zálohová faktura vydaná
Převodem (1) nebo Kartou (2). Chybí Platební bránou (5, D15), Zápočtem (4)
a Dobírkou (3). Dvojice, která spadá už pravidlem, příznak nést nesmí —
pravidlo má přednost (`SalesRegistrationType::allowsContactPayment()`).
Hlídá `SalesRegistrationTypesDataTest`. U pokladního dokladu se příznak
nenabízí (příjem spadá pravidlem nad řádky).

Jediné čtení pro kód je `ContactPayment\ContactPaymentPolicy` (nad
registracemi V pořádku): bez registrace se příznak nenabízí vůbec. Čte ji
handler uložení, záložka formuláře, akce i detail dokladu.

### 17.2 Čas platby a jeho zóna (U23)

Pole formuláře i dialog akce jsou `datetime-local` — dávají čas **bez zóny**,
hodiny na zdi v místě tržby. `contact_payment_at` proto drží čas v zóně místa
tržby (`timeZone` typu, `Europe/Prague`), tak jak byl zadán; ostatní časy
evidence jsou v zóně serveru. Převod dělá jen `ContactPayment\PaymentTime`:
do `sold_at` jde okamžik platby v zóně serveru, do zprávy ho fronta převede
zpět do zóny místa tržby. Na serveru ve světovém čase by jinak platba zadaná
ve 14:30 šla do zprávy jako 15:30 — v budoucnu.

Čas v budoucnu se odmítá; pár minut napřed (`FUTURE_TOLERANCE`, 5 min —
hodiny prohlížeče) projde a zapíše se „teď“.

### 17.3 Kontroly při uložení (U22)

`ContactPayment\ContactPaymentSaveHandler` (`beforeSave` na `docs_core_heads`,
`\DomainException` → 422 s hláškou nad formulářem):

- příznak jen u typů a úhrad podle § 17.1 — i když se u dokladu s příznakem
  změní způsob úhrady nebo typ;
- čas platby musí být čitelný a ne v budoucnu;
- vypnutý příznak čas platby nedrží;
- změna příznaku nebo času nastaví `contact_payment_changed_at`; při uložení,
  které zároveň mění stav dokladu, je to čas tohoto přechodu
  (`DocDocument::beforeSave()` běží před handlery) — tržba pak vzniká
  přechodem, ne změnou příznaku.

Příznak bez času je v pořádku. Doklad bez příznaku handler nechává být:
nezapíše nic, registrace nečte.

### 17.4 Formulář a akce (U16, U17)

- **Záložka Evidence tržeb** (`ContactPayment\ContactPaymentFormTab`,
  `formTabs`): zaškrtávátko, čas platby a nápověda. Vzniká u typů dokladů
  z `contactPayment` registrací V pořádku (faktura vydaná, zálohová faktura
  vydaná); způsob úhrady neposuzuje — uživatel ho ve formuláři teprve volí
  a hlídá ho uložení. V Konceptu a V opravě se pole editují, tržba vzniká
  přechodem do V pořádku.
- **Akce Kontaktní platba** (`Actions\ContactPaymentAction`, `recordActions`,
  bez `admin`) na dokladu V pořádku bez příznaku, kde ho data typu dovolují:
  dialog s časem platby (výchozí teď) a s varováním D8c. Provedení je
  `ContactPayment\ContactPaymentService::set()`:
  1. vyhodnocení nanečisto (`SaleSync::evaluation()` nad dokladem
     s příznakem) — doklad, který by nespadl (platba mimo platnost
     registrace, nulová částka), příznak nedostane a chyba jde k poli času;
     „nejde založit“ se naopak zapíše, tržbu po opravě nastavení dorovná síť;
  2. **podmíněný zápis** tří sloupců (`WHERE docState = 40 AND
     contact_payment = 0`) přímo — bez přechodu stavu, bez hooků jádra, bez
     ohledu na zámek dokladu nebo podaného období DPH (obsah ani zaúčtování
     se nemění). Nula zapsaných řádků = doklad se mezitím změnil, tedy ani
     dvojí kliknutí druhou tržbu nezaloží;
  3. `SaleSync::sync()` a okamžitý pokus (`Sales\ImmediateSend` — týž, který
     volá handler dokladů, s jističem U6).
  Výsledek akce říká, co se stalo: potvrzeno / ověřeno / čeká ve frontě /
  zastavila pojistka / služba odmítla / nejde založit a proč.
- **Akce Zrušit kontaktní platbu** (`Actions\CancelContactPaymentAction`):
  na dokladu V pořádku s příznakem, jen s potvrzením. Zápis
  (`contact_payment = 0`, čas `NULL`, čas změny) a stejný výpočet — rozdíl
  vyrovná záporná tržba. V Konceptu a V opravě se příznak ruší zaškrtávátkem.

Spadne-li cokoli po zápisu příznaku, akce vrátí „tržba vznikne sama“
a dorovná ji záchranná síť (§ 14).

**Varování D8c** (`ContactPayment\CashPaymentLookup`): hradí-li fakturu už
doklad V pořádku, který do evidence spadá, kontaktní platba by tržbu
zaevidovala podruhé. Vazbu řádek úhrady nenese odkazem; páruje se klíčem
saldokonta čistě nad daty dokladů — řádek `payment.receivable` nebo
`advance.received` se stejným `payment_reference` a specifickým symbolem,
`partner` řádku = `partner_balance` faktury (jinak `partner`), shodná měna.
„Spadá“ = doklad už tržbu má, nebo ho tak vyhodnotí rozdílový výpočet.
Hledání jde přes index `idx_salesreg_payment_reference` na `docs_core_rows`,
který přidává extension doplňku (U25) — počítá se při otevření detailu každé
faktury, která akci nabízí.

### 17.5 Čas tržby (U13, U21, U24)

O čase rozhoduje **jediné místo**, `SaleSync::saleTime()`, a jen z dat dokladu
a toho, zda už tržbu má — handler, akce i záchranná síť tak dojdou ke
stejnému času:

1. tržba kontaktní platby, která je **první tržbou** dokladu, nebo vzniká
   **změnou příznaku po posledním přechodu** (`contact_payment_changed_at >
   doc_state_changed_at` — akce na dokladu V pořádku, i opětovné nastavení
   po zrušení, U24) → čas platby; bez něj čas přechodu (U16);
2. jiná tržba po změně příznaku (zrušení akcí) → `contact_payment_changed_at`
   — přechod stavu tam není;
3. jinak čas přechodu dokladu (D20) — storno a oprava dokladu s příznakem
   nesou dál čas přechodu (U13).

`SyncResult::$timeBasis` říká, z čeho čas je (`transition` /
`contactPayment` / `contactPaymentChange`).

### 17.6 Ověření

Testy: `DocSaleEvaluatorTest` (příznak, přednost pravidla, U15, faktura
s odpočtem zálohy), `SaleSyncTest` (všechny větve času, zóna),
`ContactPaymentSaveHandlerTest`, `ContactPaymentServiceTest`,
`ContactPaymentActionsTest`, `ContactPaymentFormTabTest`,
`CashPaymentLookupTest`; integrační `ContactPaymentTest` nad skutečnou
databází (akce a zrušení, příznak v Konceptu, odmítnuté úhrady, doklad před
registrací, záchranná síť, D8c) — ven nic neposílá. Akce chtějí přihlášení,
živě proti playgroundu se ověřují skriptem v procesu s `RecordActionContext`.

## 18. Evidence tržeb na dokladu (D13, U18, U19)

Vše přes body rozšíření cizí tabulky — viewer ani formulář dokladů se kvůli
doplňku nemění a na zdroji dat bez doplňku z toho není nic
(`DocumentsWithoutAddonTest` nad skutečným stromem modulů).

### 18.1 Záložka detailu

`Docs\DocSalesDetailExtension` (`detailExtensions`): záložka **Evidence
tržeb** u dokladů, které do evidence spadají, mají tržbu, nebo se jich týká
kontaktní platba (nabízejí akci, nesou příznak).

- **Vyhodnocení** — totéž, které dělá rozdílový výpočet
  (`SaleSync::evaluation()`, doklad s tržbou zůstává u její registrace):
  spadá a jakou částkou, čím (typem a úhradou / kontaktní platbou), jednotka
  a pokladní zařízení; nespadá a proč; nejde založit a proč. Důvody slovy
  z `Evaluation\ReasonTexts` (sdílí je upozornění a výsledek akce).
- **Kontaktní platba** — příznak a čas platby; u dokladu, který akci
  nabízí, hláška, jak ho označit.
- **Tržby dokladu** — pořadové číslo (odkaz `open_detail` do agendy
  `economy.salesRegistration.sales`), čas, částka, stav (potvrzení
  z playgroundu označené „test“), konec kódu potvrzení, počet pokusů;
  odmítnutá tržba zvýrazněná, u víc tržeb součtový řádek.

Řádky dokladu se čtou jen u typů s pravidlem nad řádky (`DocFactsLoader`).

### 18.2 Štítek v hlavičce detailu

Stav evidence dokladu = **nejhorší stav jeho tržeb** (`SaleState::worst()`:
`failed` > `pending` / `sending` > `dropped` > `confirmed` / `verified`),
popisek „EET: {stav}“ (playground „EET test: {stav}“), styl ze sady stavů
tržby. Doklad bez tržby štítek nemá.

### 18.3 Štítek v seznamu dokladů

`Docs\DocSalesRowDecorator` (`rowDecorators`): span „EET“ (playground „EET
test“) jen u dokladů s tržbou, třída podle nejhoršího stavu (`danger` /
`warning` / `muted` / `success`). Stavy tržeb celé stránky řádků čte jedním
dotazem (`Docs\DocSales::statesOf()`); vyhodnocení ani řádky dokladů nečte.

