# Tabulka: Hosting — denní příjem mail-routerů (hosting_core_mail_router_days)

Denní počty příjmu pošty router × zdroj dat × den z reportu mail-routeru
(`POST /_hosting/mail/report`, #208 D9–D10, kontrakt `docs/hosting.md`
§5.3a). Dny jsou dny UTC. Jen čísla — žádné adresy, Message-ID ani předměty.

`tableId = 494`. Bez stavového modelu, **`adminOnly = true`**,
`hideFromNavigation`. Řádky zapisuje výhradně `RouterReportStore`
(`modules/hosting/core/src/MailRouter/`): dny okna reportu nahradí celé,
řádky routeru starší než 90 dní smaže v téže transakci. Čte
`RouterIntakeReader` (detail routeru — tab Příjem, detail zdroje dat — tab
Pošta).

## Struktura

| Sloupec | Typ | Popis |
|---|---|---|
| `router` | int, NOT NULL, ref `hosting_core_mail_routers` | Router, který počty nahlásil |
| `data_source` | int, NOT NULL, ref `hosting_core_data_sources` | Zdroj dat; klíč z reportu (`ds_id` nebo web-id) přeložený bez ohledu na stav řádku |
| `day` | date, NOT NULL | Den UTC |
| `accepted` | int, default 0 | Příjemci, které policy přijala (podle času verdiktu) |
| `delivered` | int, default 0 | Zprávy přijaté ten den, které jsou teď doručené |
| `dead_letter` | int, default 0 | Zprávy přijaté ten den, které jsou teď v dead letter |

Řádek s nulami se neukládá; dva klíče téhož zdroje dat v jednom dni se
sečtou.

## Indexy

| Index | Typ | Sloupce |
|---|---|---|
| `unq_router_ds_day` | unique | `router`, `data_source`, `day` |
| `idx_ds_day` | index | `data_source`, `day` |
