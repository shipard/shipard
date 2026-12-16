# hosting_legacy_data_sources

Staré zdroje dat — zdroje dat, které běží ve starém systému (dnes starý
Shipard) a jejichž poštu doručuje mail-router s `target: "legacy"`
(#191 D22–D31, `docs/hosting.md` §5.3c). `tableId = 497`. Stavový model
`core.system.docStatesArchive`; **živý je jen stav V pořádku** — Koncept je
výsledek importu, který se teprve čistí, do lookupu nejde. Přechody stavů
jdou přes dokument (`stateTransitionsRunDocumentHooks`), protože koš
uvolňuje adresní klíče řádku a obnova z koše je znovu získává.

## Sloupce

| Sloupec | Typ | Význam |
|---|---|---|
| `system` | enumString(30), cfgItem `hosting.legacy.systems` | Systém, ve kterém zdroj dat běží; po založení se nemění |
| `source_id` | varchar(40) | ID zdroje dat ve starém systému (`[A-Za-z0-9-]{1,40}`, u starého Shipardu gid); po založení se nemění |
| `name` | varchar(200) | Název |
| `web_id` | varchar(50), nullable | Web id podle pravidel registru adresních klíčů; NULL = bez web id |
| `aliases` | varchar(250), nullable | Další adresní klíče oddělené čárkou, malými písmeny (u starého Shipardu `dsId2` a údaje, které nesplní pravidla `web_id`) |
| `url_app` | varchar(200) | Adresa aplikace (`https://…`) — `api_url` v lookupu |
| `source_server` | varchar(100), nullable | Jméno zdrojového serveru podle ssh configu Nového Shipardu; jen evidence |
| `admin_email`, `admin_name` | varchar(200), nullable | Technický správce ve starém systému; v betě jen evidence (D31) |
| `mail_token` | encrypted_text, sensitive | Poštovní klíč `shpd_mr_` + 64 hex; šifruje `LegacyDataSourceDocument` |
| `mail_key_deployed_at` | datetime, nullable, system | Čas potvrzení, že starý systém zná hash aktuálního klíče; nový klíč ho vynuluje, nastavuje jen `hosting-legacy-mail-keys confirm` |
| `created`, `modified` | datetime | Razítka |
| `docState`, `docStateMain` | smallint | Stav |

## Indexy

| Index | Typ | Sloupce |
|---|---|---|
| `unq_system_source` | unique | `system`, `source_id` |
| `idx_doc_state` | index | `docStateMain`, `docState` |

## Adresní klíče

Řádek drží v registru `hosting_core_address_keys` (vlastník
`legacyDataSources`) klíče `source_id` (`sourceId`), `web_id` (`webId`)
a aliasy (`alias`), všechny malými písmeny — od uložení řádku v každém
stavu mimo koš (i v Konceptu, aby import odhalil kolize hned). Skládá je
`LegacyKeys::keysOf()`, zapisuje `LegacyDataSourceDocument::afterPersist()`.
Jedinečnost `web_id` a aliasů napříč hostingem drží registr, ne index.
