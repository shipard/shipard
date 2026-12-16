# Tabulka: Hosting — denní odmítnutí mail-routerů (hosting_core_mail_router_refusals)

Denní počty odmítnutí router × den × verdikt × důvod z reportu
mail-routeru (`POST /_hosting/mail/report`, #208 D11, kontrakt
`docs/hosting.md` §5.3a). Mimo zdroje dat — u důvodu `unknown_data_source`
je klíč cizí řetězec z adresy, proto se ani neukládá. Dny jsou dny UTC.

`tableId = 495`. Bez stavového modelu, **`adminOnly = true`**,
`hideFromNavigation`. Zapisuje výhradně `RouterReportStore` (okno reportu
nahradí celé, starší než 90 dní smaže), čte `RouterIntakeReader`.

## Struktura

| Sloupec | Typ | Popis |
|---|---|---|
| `router` | int, NOT NULL, ref `hosting_core_mail_routers` | Router, který počty nahlásil |
| `day` | date, NOT NULL | Den UTC |
| `verdict` | enumString(8), cfgItem `hosting.core.routerVerdicts` | `reject` nebo `defer` |
| `reason` | varchar(40), NOT NULL | Důvod (`unknown_domain`, `malformed`, `unknown_data_source`, `empty_recipient`, `error`); neznámý důvod tvaru `[a-z_]{1,40}` se uloží, jak přišel |
| `count` | int, default 0 | Počet odmítnutí; řádek s nulou se neukládá |

## Indexy

| Index | Typ | Sloupce |
|---|---|---|
| `unq_router_day_verdict_reason` | unique | `router`, `day`, `verdict`, `reason` |
