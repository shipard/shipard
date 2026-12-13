# Tabulka: Hosting — adresní klíče (hosting_core_address_keys)

Registr adresních klíčů hostingu (#191 D29, `docs/hosting.md` §5.3c):
každý obsazený řetězec, podle kterého mail-router a subdomény hledají
zdroj dat — `ds_id` a `web_id` vlastních zdrojů dat (vlastník
`dataSources`), rezervovaná jména (`reserved`) a klíče cizích evidencí
(doplněk se starými zdroji dat, vlastník `legacyDataSources`). Jedinečnost
klíčů napříč tabulkami drží tahle tabulka, ne indexy tabulek vlastníků
(`unq_web_id` v tabulce DS je proto obyčejný index).

`tableId = 496`. **`adminOnly = true`**, **`systemManaged = true`** — bez
Document třídy a bez formuláře. **Jediný zápis** je
`AddressKeys\AddressKeyRegistry` (`claim` / `replace` / `release`),
volaný dokumentem vlastníka v transakci uložení a provisionerem
`AddressKeysProvisioner`. Řádky zakládá a maže jen ten, komu patří
(vlastník + `owner_id`); `shpd-ds hosting-address-keys check | rebuild`
registr porovná s tabulkami vlastníků a srovná.

## Struktura

| Sloupec | Typ | Popis |
|---|---|---|
| `key` | varchar(60) `ascii_bin`, NOT NULL, UNIQUE | Normalizovaný klíč — malá písmena, `[a-z0-9-]`, nejvýš 60 znaků (`AddressKeyShape`). Binární porovnání, unikátní index `unq_key` je poslední autorita za validací dokumentů. |
| `kind` | enumString(10), NOT NULL | Druh klíče — [`hosting.core.addressKeyKinds`](../config/addressKeyKinds.jsonc): `dsId`, `webId`, `sourceId`, `alias`, `reserved`. |
| `owner` | enumString(40), NOT NULL | Id vlastníka z registru vlastníků (cfgItem `hosting.core.addressKeyOwners`, pole `hostingAddressKeyOwners` v `module.jsonc`). |
| `owner_id` | int, NOT NULL, default 0 | Id řádku vlastníka; u rezervovaných jmen 0. |
| `created` | datetime, NOT NULL, system | Čas zápisu. |

Index `idx_owner` (`owner`, `owner_id`) — klíče jednoho řádku vlastníka.

## Pravidla

- **Uvolnění:** přesun řádku vlastníka do koše (`docState = 90`) jeho
  klíče smaže; obnova z koše je znovu získává a obsazený klíč obnovu
  zastaví (chyba `_form` `key_taken`). Archiv klíče drží.
- **Rezervovaná jména** (`kind = reserved`, `owner = reserved`,
  `owner_id = 0`): `ReservedNames::WEB_IDS` — dnešní `RESERVED_WEB_IDS`
  plus `hq` a `old`; zakládá je provisioner idempotentně, jméno držené
  jiným vlastníkem se nerezervuje.
- **Tvar klíče** zná jen `AddressKeyShape`: `webId` podle
  `WEB_ID_PATTERN`, ne jen z číslic, předpony `new-` a `old-` jsou
  rezervované; `sourceId` a `alias` `[a-z0-9-]{1,40}`; `dsId` tvar
  `xxxx-xxxx-xxxx-xxxx`. Pravidla platí pro nový nebo změněný klíč;
  historické hodnoty projdou.
