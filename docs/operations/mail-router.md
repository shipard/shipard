# Připojení mail-routeru k hostingu (D4)

Runbook pro napojení mail-router stroje na hosting: hosting brokeruje
per-DS `shpd_ak_` tokeny (`mail_token`, `encrypted_text`) a servíruje
lookup endpointem; na routeru je oneshot `lookup-sync` (systemd timer),
který atomicky přepisuje `lookup.json`. Design: `docs/hosting.md` §5.3,
zadání `tasks/hosting-04-mail-router.md`. Deployment routeru samotného:
`mail_router:deploy/README.md` (`shpd-mail install`); CLI routeru je
`shpd-mail` (#208).

## 1. Řádek routeru + klíč (na hostingu)

1. Nastavení → Hosting → **Mail-routery** → nový záznam: název +
   obsluhované mail domény (čárkami oddělené; server je trimuje
   a lowercasuje). Domény musí odpovídat `virtual_mailbox_domains`
   Postfixu na router stroji.
2. Klíč routeru (z adresáře hosting DS):

   ```bash
   cd /opt/shipard/data-sources/<hosting-ds-id>
   sudo shpd-ds hosting-router-key --router <ndx> --generate
   ```

   Token `shpd_hk_…` se vytiskne **jednou** — na hostingu zůstává jen
   prefix + SHA-256 hash. Revokace: `--revoke` (router pak jede na
   poslední stažený lookup, pošta se neztrácí).

## 2. Konfigurace na mail-router stroji

`/etc/shipard-mail-router/config.yaml` — přidat sekci:

```yaml
lookup_sync:
  url:     https://portal.example.com/api/v1/_hosting/mail/lookup
  api_key: shpd_hk_XXXX
  # timeout: 10        # volitelné, sekundy
```

Bez sekce `lookup_sync` proces odmítne běžet (exit 2, jasná hláška) —
`lookup.json` zůstává ručně spravovaný.

## 3. Timer + ověření

```bash
sudo shpd-mail config-check     # sekce lookup_sync je platná
sudo systemctl enable --now shipard-mail-router-lookup-sync.timer

# ruční první běh + kontrola:
sudo shpd-mail lookup-sync      # běh přes systemd + výpis z journalu
sudo shpd-mail status           # počet DS, hosts, ETag, poslední běh timeru
sudo shpd-mail lookup show firma-xyz@shipard.email   # token jen prefixem
```

`sudo shpd-mail doctor` ověří i dosažitelnost URL (jeden GET s klíčem,
nic nezapíše): `401` = špatný klíč routeru.

Timer běží à 2 minuty (`OnUnitActiveSec=2min`, `OnBootSec=30s`).
ETag cache (`lookup.json.etag`) drží nezměněné běhy na 304. Eventy
v journalu: `lookup_sync_updated` / `lookup_sync_unchanged` /
`lookup_sync_failed` (stale lookup, exit 0). Změněný `lookup.json`
načte běžící router mtime-watchem, bez restartu.

Chování při výpadku hostingu: sync loguje warning a končí exit 0 —
router jede na poslední stažený (stale) lookup. Nevalidní odpověď
(JSON, chybějící `api_url`/`api_token`) soubor **nikdy** nepřepíše.

## 4. Nový DS z portálu

Nic ručního: provisioning agent (`shpd-server hosting-sync`) po
`user-create` spustí `mail-router-setup --json` (jen když má DS aktivní
`core.mail`), token nahlásí confirmem a hosting ho uloží šifrovaně.
Do 2 minut ho stáhne lookup-sync → DS přijímá poštu. V lookupu je DS
pod `ds_id` i pod `web_id` slugem (pokud je vyplněný).

## 5. Ruční backfill existujícího DS

Plaintext tokeny nejsou nikde uložené — DS založené před Fází 3 je
třeba nahlásit hostingu ručně:

1. Na DS (rotace je bezpečná, router si nový token stáhne):

   ```bash
   cd /opt/shipard/data-sources/<ds-id>
   sudo shpd-ds mail-router-setup --force --json
   # → {"api_key": "shpd_ak_…", "user_id": N}
   ```

2. Na hostingu: Nastavení → Hosting → Zdroje dat → řádek DS → sekce
   **Pošta** → pole „Mail token" (prázdné, placeholder `●●●●●●`) →
   vložit `api_key` → Uložit. Prázdný submit hodnotu nemění; uložení
   šifruje `HostingDataSourceDocument`.
3. Ověřit, že DS je `lifecycle = active` a má vyplněné `url_app` —
   jinak se v lookupu neobjeví.
4. Po dalším běhu lookup-sync zkontrolovat `lookup.json` na routeru
   (nebo curl-em endpoint, viz níže).

Během okna mezi krokem 1 a stažením nového lookupu router doručuje
starým tokenem → shpd vrací 401 → zpráva skončí v **dead letter**
(401 router neopakuje). Pošta se neztrácí: po stažení nového lookupu
`sudo shpd-mail dlq` a `sudo shpd-mail queue retry --ds <id>`.

## 6. Diagnostika endpointu (curl)

```bash
URL='https://portal.example.com/api/v1/_hosting/mail/lookup'
KEY='shpd_hk_…'

curl -sS -H "Authorization: Bearer $KEY" "$URL" | python3 -m json.tool
# 304 test:
ETAG=$(curl -sSI -H "Authorization: Bearer $KEY" "$URL" | grep -i '^etag' | cut -d' ' -f2 | tr -d '\r')
curl -sS -o /dev/null -w '%{http_code}\n' -H "Authorization: Bearer $KEY" -H "If-None-Match: $ETAG" "$URL"
```

- `401` — špatný/revokovaný klíč routeru (`hosting-router-key --generate`).
- `404` — DS nemá aktivní modul `hosting.core` (chybí tabulky).
- DS chybí v odpovědi — nemá `mail_token`, není `active`, nebo je
  archivovaný; jeden nedešifrovatelný token přeskočí jen dotčený DS
  (warning v error logu hostingu).

Endpoint je jediné místo (vedle queue payloadu provisioningu), kde
secret opouští hosting dešifrovaný — provozovat výhradně přes https.

## 7. Report routeru a upozornění (#208)

Router posílá každých 5 minut report stavu a denních počtů na
`POST /_hosting/mail/report` týmž klíčem jako lookup (kontrakt
`docs/hosting.md` §5.3a). Hosting z něj počítá pět upozornění
a ukazuje ho adminovi:

- **Nastavení → Hosting → Mail routery**: štítek u routeru říká, jak starý
  je poslední report (zelený do 15 minut, jinak oranžový, „bez reportu“).
- Detail routeru, tab **Stav**: čas reportu, verze a commit routeru,
  fronta, lookup a stav služeb.
- Detail routeru, tab **Příjem**: přijato / doručeno / nedoručitelné po
  dnech a zdrojích dat za 7 dní a odmítnutí po důvodech.
- Detail zdroje dat, tab **Pošta**: totéž pro jeden DS, sečtené přes
  všechny routery.

Dny jsou dny UTC. Počty se drží 90 dní, žádné adresy ani předměty.

### Runbook upozornění

Akce upozornění otevře detail routeru na tabu Stav. Na routeru:

| Upozornění | Co dělat |
|---|---|
| `router_silent` — router 15 min neposlal report | `sudo shpd-mail status` (běží timer reportu?), `sudo shpd-mail logs -n 200`, `sudo shpd-mail doctor`. Na hostingu ověřit klíč curl-em níže. Bez reportu jsou ostatní čtyři upozornění slepá. |
| `router_dead_letter` — zprávy v dead letter | `sudo shpd-mail dlq`, detail `sudo shpd-mail queue show <id>`; po opravě příčiny `queue retry <id>` (nebo `--ds <id>`), neopravitelné `queue drop <id>`. Upozornění zmizí s dalším reportem. |
| `router_queue_stuck` — nejstarší čekající zpráva přes 30 min | `sudo shpd-mail queue list --state pending`, `sudo shpd-mail logs -n 200` — typicky nedostupný DS server (5xx, timeout — worker opakuje). Neplatný `mail_token` (401) skončí v dead letter, ne ve frontě — `router_dead_letter`. |
| `router_service_down` — služba není `active` (nález na službu) | `sudo shpd-mail status`, `sudo shpd-mail logs -n 200`, pak `sudo systemctl restart shipard-mail-router.target` (časovače `systemctl enable --now shipard-mail-router-<název>.timer`). |
| `router_lookup_stale` — lookup se přes hodinu nestáhl | `sudo shpd-mail lookup-sync` (výpis z journalu), `sudo shpd-mail doctor` (dosažitelnost URL a klíč). Router mezitím routuje podle posledního `lookup.json`. |

### Diagnostika reportu (curl)

Report sestaví router; ruční odeslání je jen pro ověření klíče a cesty:

```bash
URL='https://portal.example.com/api/v1/_hosting/mail/report'
read -rs KEY            # klíč routeru shpd_hk_…, ne do historie shellu

curl -sS -o /dev/null -w '%{http_code}\n' -X POST \
  -H "Authorization: Bearer $KEY" -H 'Content-Type: application/json' \
  --data '{}' "$URL"
```

- `422` (`VALIDATION_ERROR`, cesty nálezů v `details`) — klíč i cesta
  jsou v pořádku, prázdný report jen neprošel validací; nic se nezapsalo.
- `401` — špatný nebo revokovaný klíč (`hosting-router-key --generate`).
- `404` — DS nemá aktivní modul `hosting.core`.
- `413` — tělo nad 256 KB.
- `405` — jiná metoda než `POST`.

## 8. Doména starého systému (doplněk `hosting.legacy`, #191 D25)

Pošta pro zdroje dat starého Shipardu jde přes stejný router
(`target: "legacy"` v lookupu, `docs/hosting.md` §5.3c). Než se doména
starého systému přidá na router, musí mít každý její živý zdroj dat
v hostingu řádek V pořádku s **nasazeným** poštovním klíčem — jinak
router jeho poštu odmítne jako neznámý zdroj dat. Postup na hostingu:

1. Povolit doplněk hostingovému zdroji dat (politika modulů serveru, #201
   — bez povolení ho zapnout nejde), zapnout ho a naimportovat zdroje dat
   (smyšlený soubor jen na zdroji dat `free`):

   ```bash
   sudo shpd-server module-policy allow hosting.legacy <hosting-id>
   cd /opt/shipard/data-sources/<hosting-id>
   sudo shpd-ds ds-module enable hosting.legacy
   sudo shpd-ds hosting-legacy-import export.json --dry-run
   sudo shpd-ds hosting-legacy-import export.json
   ```

   Řádky vznikají v Konceptu; po kontrole v Nastavení → Hosting → Staré
   zdroje dat je přepnout do V pořádku.

2. Vyrobit klíče a vyvézt hashe:

   ```bash
   sudo shpd-ds hosting-legacy-mail-keys generate
   sudo shpd-ds hosting-legacy-mail-keys export --output=tmp/mail-key-hashes.json
   ```

   Soubor nese jen hashe (`sha256:<hex>`), ne klíče. Na každý server
   starého systému ho dopravit a zapsat hashe do `config/mailRouter.json`
   zdrojů dat (druhá strana: task 02 v repu `shipard-old`; dokud není,
   ručně). Server vrátí potvrzení `shpd.hosting.mailKeyReceipt.v1`.

3. Potvrdit nasazení a zkontrolovat, že nic neblokuje:

   ```bash
   sudo shpd-ds hosting-legacy-mail-keys confirm receipt-srv1.json receipt-srv2.json
   sudo shpd-ds hosting-legacy-mail-keys status      # exit 0 = router nic neodmítne
   ```

   `status` vypíše řádky v Konceptu, bez klíče a s nenasazeným klíčem —
   každý je zdroj dat, jehož pošta skončí odmítnutá. Teprve s exit 0
   dál.

4. Doménu přidat na router (`config.yaml` → `domains`, `sudo shpd-mail
   postfix apply`), pak MX. Lookup si router stáhne do 2 minut —
   záznamy starých zdrojů dat mají `target: "legacy"`, záznamy DS jsou
   beze změny.

5. Sledovat report routeru: neznámé klíče (`unknownKeys`, upozornění na
   odmítnutou poštu) ukážou zdroj dat, který v hostingu chybí nebo nemá
   klíč. Klíče starých zdrojů dat report nepočítá do denních počtů DS
   (přijde s dalším taskem).

Vypnutí doplňku (`ds-module disable hosting.legacy`) staré zdroje dat
z lookupu odebere; jejich klíče v registru uklidí
`sudo shpd-ds hosting-address-keys rebuild`.
