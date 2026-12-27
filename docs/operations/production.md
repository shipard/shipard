# Produkční instalace

Postup pro nasazení Shipardu do produkčního (ostrého) provozu na čistém
Ubuntu LTS. Vývojové prostředí řeší [`../dev/linux-install.md`](../dev/linux-install.md);
tenhle dokument popisuje produkční mód, který se od dev liší ve třech věcech:

- běží pod dedikovaným systémovým uživatelem `shipard` (ne pod tvým účtem),
- servíruje se přes HTTPS na doméně (ne přes HTTP na IP),
- datové zdroje se zakládají z CLI — **vývojářský dashboard `/_dev/`
  je v produkci vypnutý** (vrací 404).

> **Stav:** Shipard je v alfa fázi. Produkční nasazení je zatím
> ověřované v praxi — ber tenhle postup jako výchozí a počítej s ručním
> doladěním, hlavně u nginx/TLS.

---

## Předpoklady

- **Ubuntu LTS** — nové servery **26.04**; 24.04 zůstává podporovaná pro
  stávající servery, které se postupně upgradují
- **root přístup** přes `sudo`
- **doména** směřující na server a **TLS certifikát** (řešíš ručně — viz
  kapitola 6)

---

## 1. Stažení repozitáře

V produkci klonuj rovnou do datového rootu (ne do `~`):

```bash
sudo mkdir -p /opt/shipard
sudo git clone https://github.com/shipard/shipard.git /opt/shipard/shpd
```

(Ownership se srovná v dalším kroku instalačním skriptem.)

---

## 2. Instalace systémových balíčků a setup

```bash
cd /opt/shipard/shpd
sudo bash scripts/install-packages.sh --mode=production
```

Oproti dev módu skript navíc **vytvoří systémového uživatele `shipard`**
(`useradd --system --shell /usr/sbin/nologin --home-dir /opt/shipard`),
pod kterým poběží PHP-FPM pool. Dále nainstaluje PHP 8.5 (na 24.04 z PPA
`ondrej/php`, na 26.04 ze systémových repozitářů), MariaDB, nginx,
composer, Node.js 24 (LTS, z NodeSource — pro build frontendu; už
nainstalovaný Node ≥ 22 se ponechá), vytvoří `/opt/shipard/`
a `/etc/shipard/` a aktivuje nginx site ze šablony
`docs/nginx/production.conf`. Na jiné verzi systému skript skončí chybou
dřív, než cokoli nainstaluje.

Permission kontrakt je stejný single-user model jako v dev, jen je OS
uživatel `shipard` — detaily v
[`permissions.md`](permissions.md).

**Převlastni clone na uživatele `shipard`.** V kroku 1 jsi klonoval jako
root, takže repozitář patří `root:root`. Instalační skript samotný clone
**nepřevlastňuje** (počítá s tím, že už patří shipard uživateli) — a když
`/opt/shipard/shpd` existuje jako skutečný adresář, nechá ho být. Sjednoť
vlastnictví ručně, jinak `composer install` ani pozdější `git pull` pod
uživatelem `shipard` nezapíšou (`Permission denied` při zápisu do `vendor/`):

```bash
sudo chown -R shipard:shipard /opt/shipard/shpd
```

(`chown -R` zahrne i `.git`, takže `sudo -u shipard git pull` nebude hlásit
„dubious ownership".)

---

## 3. Instalace PHP závislostí

```bash
cd /opt/shipard/shpd
sudo -u shipard composer install --no-dev --optimize-autoloader
```

`--no-dev` vynechá vývojové závislosti, `--optimize-autoloader` sestaví
classmap. Instalační skript composer **nespouští** — je to samostatný krok.

Na Ubuntu 24.04 vypíše composer při každém spuštění stovky řádků
`Deprecation Notice: Constant E_STRICT is deprecated…` — composer z apt
(2.7.1) je starší než PHP 8.5. Výpisy jsou neškodné, instalace proběhne
v pořádku; na 26.04 se neobjevují.

---

## 4. Build frontendu

Frontend (Svelte 5 SPA) se sestavuje do `public/app` a nginx ho odtud
servíruje. Node.js pro build nainstaloval instalační skript v kroku 2. Sestav frontend:

```bash
cd /opt/shipard/shpd/frontend
sudo -u shipard npm ci
sudo -u shipard npm run build
```

`npm ci` je pro produkci vhodnější než `npm install` — instaluje přesně
podle `package-lock.json`. Výstup skončí v `/opt/shipard/shpd/public/app/`
(base cesta `/app/`).

`npm run build` staví i **vývojářský dashboard** (`public/_dev/`, Svelte
SPA pro `/_dev/`, `frontend/vite.dev.config.js`). V produkci je to mrtvý
kód bez rizika: stránky `/_dev/…` obsluhuje PHP, které je mimo mód
`development` nezná (404), a soubory v `public/_dev/assets/` jsou jen JS
a CSS bez dat a tajemství — volají `/_dev/api/…`, které v produkci také
vrací 404. Šablona `docs/nginx/production.conf` má navíc
`location ^~ /_dev/ { return 404; }`, takže nginx nepodá ani ty soubory.
Stavět zvlášť nic nemusíš; `public/_dev/` můžeš po buildu klidně smazat.

---

## 5. Inicializace server configu

```bash
sudo shpd-server server-init --mode=production --user=shipard
```

Vytvoří `/etc/shipard/server.json` s admin DB credentials (ownership
`root:shipard`, mode `0640`).

---

## 6. nginx a TLS

Instalační skript aktivoval site ze šablony `docs/nginx/production.conf`.
Živý `/etc/nginx/sites-available/shipard.conf` je po instalaci **ručně
spravovaný soubor** — git na něj už nedosáhne. Config se proto dělí na
dvě vrstvy:

### Verzované přes include (spravuje repo)

Systémové parametry žijí ve verzovaných souborech v repu a do site configu
se **includují**. Změna parametru = `git pull` + reload služby, žádné ruční
mergování:

```nginx
# V KAŽDÉM server bloku:
include /opt/shipard/shpd/docs/nginx/shipard-common.conf;

# NAVÍC jen v HTTPS (listen 443 ssl) blocích:
include /opt/shipard/shpd/docs/nginx/shipard-tls.conf;
```

- `shipard-common.conf` — systémové parametry pro všechny bloky
  (`client_max_body_size 128M` — bez něj padají uploady příloh na 413).
- `shipard-tls.conf` — TLS policy (TLSv1.3, session cache, HSTS).
  **Patří výhradně do 443 ssl bloků** — HSTS hlavička poslaná přes plain
  HTTP je chyba. Parametry TLS bez HSTS si sám includuje ze
  `shipard-tls-params.conf` (#183 D5 — vývojové https bloky berou jen ten,
  HSTS na vývojovém jménu by znemožnil proklik přes varování certifikátu);
  produkční site soubor se kvůli tomu nemění.

Šablony include řádky už obsahují; při ruční tvorbě nebo úpravě configu
je nezapomeň doplnit. `shpd-server doctor` chybějící include hlásí jako
warning; `shpd-server upgrade` po změně těchto souborů nginx sám reloadne
(viz §11). Stejný pattern má PHP-FPM pool — `include=` na
`docs/php/shipard-fpm-common.conf` (upload limity), generuje ho
instalační skript. Třetí upgrade-spravovaný systémový soubor je
`/etc/cron.d/shipard` — generuje ho `shpd-server cron-install`
(idempotentně, marker s verzí šablony), viz §10.

### Ruční část (per-server, git se jí nedotýká)

- **TLS certifikáty** — šablona má `listen 443 ssl;`, ale žádné
  `ssl_certificate` / `ssl_certificate_key`. Bez nich `nginx -t`
  neprojde. Doplň cesty ke svým certifikátům.
- **HTTP → HTTPS redirect** — přidej `server { listen 80; ... return 301
  https://$host$request_uri; }` (a případně location pro ACME challenge,
  pokud budeš certy obnovovat automaticky). Do tohoto bloku TLS include
  nepatří.
- **`server_name`** — uprav z `*.shipard.cz` na svou doménu.

Poznámka: `fastcgi_pass` v šabloně míří na výchozí socket, ale instalační
skript ho při nasazení automaticky přepíše na socket poolu `shipard`.
Ověř výsledný `/etc/nginx/sites-available/shipard.conf`.

Po úpravách:

```bash
sudo nginx -t && sudo systemctl reload nginx
```

---

## 7. Ověření

```bash
sudo -u shipard shpd-server doctor
```

Spouštěj doctor **jako uživatel `shipard`** — konfigurace `/etc/shipard`
je `root:shipard 0750`, takže tvůj přihlašovací účet do ní bez členství
ve skupině `shipard` nevidí (a doctor by mylně hlásil „config missing").

Vypíše report: mode (musí být `production`), shipard-user, PHP-FPM pool
user, kontrolu cest a DB konektivitu. Exit 0 = OK.

Kdyby doctor hlásil problém s právy:

```bash
sudo shpd-server fix-permissions --dry-run
sudo shpd-server fix-permissions
```

---

## 8. Vytvoření datového zdroje a uživatele

V produkci se DS zakládají z CLI. Spouštěj je **jako uživatel `shipard`**,
aby soubory vznikly se správným ownership:

```bash
# 1) Nový datový zdroj (default instalační modul install.base)
sudo -u shipard shpd-server ds-create --name "Moje firma" --module install.base
```

DS vznikne v `/opt/shipard/data-sources/<id>`. Do jeho adresáře přejdi a
dokonči inicializaci:

```bash
cd /opt/shipard/data-sources/<id>

# 2) Synchronizace DB schématu podle modulů
sudo -u shipard shpd-ds ds-upgrade

# 3) Založení admin uživatele
sudo -u shipard shpd-ds user-create \
    --login admin \
    --password 'ZVOL_SILNE_HESLO' \
    --name 'Správce' \
    --email admin@example.cz

# 4) Ověřit práva — ds-create nastavuje kontraktní módy (0750) sám;
#    fix-permissions je záchranná brzda pro starší DS nebo ruční zásahy
sudo shpd-server fix-permissions
```

`ds-create` sám nespouští `ds-upgrade` ani nezakládá uživatele — jsou to
samostatné kroky (stejný sled, jaký v dev provádí dashboard).

`secrets.key` pro šifrování citlivých dat se vytvoří automaticky při
`ds-create` (mode `0600 shipard:shipard`). Viz [`secrets.md`](secrets.md).

> **Práva čerstvého DS:** `ds-create` nastavuje adresářům kontraktní módy
> (0750) explicitně a při běhu pod rootem (hosting provisioning) strom
> rovnou chownuje na uživatele shipard. `sudo shpd-server fix-permissions`
> (krok 4 výše) tak slouží jako záchranná brzda pro DS založené staršími
> verzemi nebo po ručních zásazích. Na závěr ověř
> `sudo -u shipard shpd-server doctor`.

Datový zdroj je pak dostupný na `https://<tvoje-doména>/<id>/app/`.

### Privátní moduly a omezené doplňky

**Instalace privátního modulu.** Repozitář modulu se klonuje vedle hlavního
checkoutu, typicky do `/opt/shipard/extra/<repo>`. Checkout musí patřit
uživateli Shipardu — pod ním `upgrade` stahuje a cizí vlastník skončí chybou
gitu „dubious ownership“.

1. Vyrob uživateli Shipardu deploy klíč, pro každý repozitář vlastní —
   GitHub nedovolí jeden deploy klíč na víc repozitářů:

   ```bash
   sudo -u shipard -H sh -c 'mkdir -p -m 700 ~/.ssh && ssh-keygen -t ed25519 -N "" -f ~/.ssh/deploy_acme'
   sudo -u shipard -H sh -c 'cat ~/.ssh/deploy_acme.pub'
   ```

   Veřejnou část přidej v repozitáři na GitHubu (Settings → Deploy keys)
   **bez práva zápisu**.

2. Do `~/.ssh/config` uživatele Shipardu přidej alias hostitele, který klíč
   vybere:

   ```
   Host github-acme
       HostName github.com
       User git
       IdentityFile ~/.ssh/deploy_acme
       IdentitiesOnly yes
   ```

3. Naklonuj repozitář přes alias. Při prvním spojení ověř a potvrď otisk
   serveru, pozdější `upgrade` se pak už na nic neptá:

   ```bash
   sudo install -d -o shipard -g shipard /opt/shipard/extra
   sudo -u shipard -H git clone git@github-acme:<organizace>/<repo>.git /opt/shipard/extra/<repo>
   ```

4. Přidej kořen modulů do `extraModulesPath` v `/etc/shipard/server.json`
   ([`modules.md`](../modules.md) 10.1), například
   `"/opt/shipard/extra/<repo>/modules"`.

5. Ověř, že `upgrade` repozitář vidí — náhled vypíše `Fetching origin of
   /opt/shipard/extra/<repo>...`:

   ```bash
   sudo shpd-server upgrade --dry-run
   ```

Privátní modul pak aktualizuje běžný `shpd-server upgrade` (kapitola 11).
Seznam konkrétních repozitářů a klíčů patří do privátního provozního
repozitáře, ne sem.

**Povolení zdrojům dat.** Modul z dalšího kořene (`extraModulesPath`)
a doplněk s příznakem `restricted` nesmí zapnout každý zdroj dat — musí ho
mít povolený politikou serveru (#201, [`modules.md`](../modules.md) 10.10). Bez povolení ho
správce zdroje dat na stránce Doplňky nevidí a zapnutí skončí chybou:

```bash
# Povolit modul jednomu zdroji dat (zapisuje do /etc/shipard/server.json — jako root)
sudo shpd-server module-policy allow custacme.reporting <id>

# Co je povolené a co nesedí (modul zapnutý bez povolení, povolení navíc)
sudo -u shipard shpd-server module-policy
```

Teprve potom modul ve zdroji dat zapni (`shpd-ds ds-module enable
custacme.reporting`, doplněk i v Nastavení → Aplikace → Doplňky). Na
**hostingovém zdroji dat**, který má obsluhovat i zdroje dat starého
systému, povol `hosting.legacy` — jen jemu, nikdy `'*'`: doplněk přináší
portál hostingu. Odebrání povolení (`module-policy revoke`) modul nevypne;
`doctor` ho pak hlásí varováním.

> Server, který privátní moduly nebo `hosting.legacy` používal před
> zavedením politiky: zapnuté moduly běží dál, `doctor` je ale hlásí jako
> zapnuté bez povolení. Povol je příkazem, který k nálezu vypíše.

> **Testovací DS na produkci (zkušební režim):** `shpd-ds ds-reset` na
> produkčním serveru ostrý zdroj dat tvrdě odmítá. Zdroj dat určený
> k opakovaným testům přepni do **zkušebního režimu** — `sudo shpd-ds
> ds-mode trial` v jeho adresáři (na produkci s potvrzením). Jen ve
> zkušebním režimu a v režimu převodu se reset povolí (s hlasitým
> warningem, konfirmace zůstává). Režim ukazuje `shpd-server ds-list`
> a `doctor`, uživatelům štítek Zkušební režim ve stavovém řádku.
> Dřívější příznak `"enableReset": true` se **už nečte** a na zkušební
> režim se sám nepřevádí — `doctor` ho hlásí varováním. Viz
> [`ds-mode.md`](../ds-mode.md) a [`cli.md`](../cli.md) § `ds-reset`.

---

## 9. Namapování domény na datový zdroj

V produkci aplikace vybírá datový zdroj podle **hostname** požadavku. Mapu
`host → ds-id` drží soubor `/etc/shipard/domains.json` a spravuje ji CLI:

```bash
# Přiřaď doménu datovému zdroji (spouštěj jako root — zapisuje do /etc/shipard)
sudo shpd-server domain-add --host data-source-name.example.com --ds <id>

# Výpis všech mapování
sudo shpd-server domain-list

# Zrušení mapování
sudo shpd-server domain-remove --host data-source-name.example.com
```

Mapa se čte při každém požadavku, takže po `domain-add` není potřeba nic
restartovat — stačí obnovit stránku. Aplikace pak běží na
`https://<host>/app/`.

Předpoklady, aby to fungovalo:

- **DNS** hostu míří na server.
- **nginx `server_name`** pokrývá tento host (viz kapitola 6).
- **Datový zdroj existuje** (kapitola 8) — `domain-add` jeho existenci ověří.

> Pozn.: dev režim (přístup přes IP adresu) domény neřeší — tam se ID
> zdroje bere z první části cesty (`/{id}/app/`). `domains.json` se uplatní
> jen u přístupu přes hostname. Když host v mapě není (nebo mapa ještě
> neexistuje), aplikace vrátí `404 Unknown host`.

> **Servery s provisioning agentem** (sekce `hosting` v `server.json`):
> `domain-add` pouští cron agent jako shipard user a atomický zápis
> (tmp + rename) vyžaduje zápis na **adresář** mapy — root-managed
> `/etc/shipard` agentovi nestačí. Přesměruj umístění klíčem
> `domainsFile` v `server.json` na app-writable cestu (např.
> `/opt/shipard/domains.json`) a soubor tam přesuň; stejný klíč čte
> HTTP resolver i všechny `domain-*` commandy (`dataSources` funguje
> obdobně pro adresář zdrojů dat). Nezapisovatelný adresář hlásí
> `shpd-server doctor`.

---

## 10. Zálohování a provoz

- **Databáze:** pravidelný dump (mariadb-dump) všech DS databází.
- **`secrets/` adresáře:** `/opt/shipard/data-sources/<id>/secrets/`
  **musí** být součástí zálohy. **Ztráta `secrets.key` = ztráta všech
  šifrovaných dat** (API klíče, tokeny) daného DS. Tarball adresáře DS
  klíč zahrnuje; po obnově ověř permissions a spusť `shpd-ds
  ds-secrets-health`. Detaily v [`secrets.md`](secrets.md).
- **Surová vrstva importu** (surové databáze `<db>__raw_<n>` a adresář
  `raw/` zdroje dat): dokud zdrojový systém běží, do běžných záloh
  **nemusí** — dá se vyrobit znovu. **Po vypnutí zdroje je jedinou kopií
  a zálohovat se musí, včetně hardlinků** (#185 D24,
  [`../raw-layer.md`](../raw-layer.md) kap. 11).
- **Logy:** `/opt/shipard/log/shipard.log` (viz [`../logging.md`](../logging.md)).
- **Firewall:** ven vystav jen 80/443 (a SSH). PHP-FPM socket je lokální.
- **Cron:** všechny periodické úlohy (outbox worker, alerts runner,
  prune joby) běží přes generovaný `/etc/cron.d/shipard` — čtyři sloty
  volají dispatcher `shpd-server cron --slot=…`, který sám iteruje
  aktivní DS. Soubor zapisuje `shpd-server upgrade` (resp. `shpd-server
  cron-install`), žádné ruční cron řádky se nespravují a
  `ds-create`/`ds-delete` regeneraci nevyžadují. Dispatcher loguje do
  `shipard.log`, stdout slotů jde do `/opt/shipard/log/cron.log`
  (rotovaný stávajícím logrotate pravidlem pro `/opt/shipard/log/*.log`).
  Živost hlídá `shpd-server doctor` (sekce Cron: existence + verze
  souboru, stáří heartbeatů v `/opt/shipard/run/`). Sloty a per-DS
  příkazy viz [`../cli.md`](../cli.md) § `cron`. Per DS jde cron vypnout
  přepínačem `cron` v `config/state.json` (`shpd-ds ds-state cron --off`,
  hromadně `shpd-server ds-cron`, [`../ds-state.md`](../ds-state.md) §8)
  — na produkci je DS s vypnutým cronem v `doctor` varování (sekce Data
  source states), protože ostrý DS má běžet celý; jeden tik pro jeden DS
  spustí `shpd-server cron --slot=<slot> --ds=<id>`.

  Mail relay se konfiguruje klíčem `mail.relay` v `server.json` (per-DS
  override v `main.json`); stav fronty hlídá `shpd-server doctor` a alert
  check `core.mail.outbox_health`.

- **AI analýza pošty (`ai.analysis.maxConcurrent`):** limit souběžných
  běhů `shpd-ds mail-analyze` per server, klíč v `server.json` (sekci
  `ai.analysis` čte modul `core.mail`); výchozí `2`, `0` = analýza pošty na tomto serveru vypnutá (vypínač — žádný runner
  se nespustí), záporná nebo nečíselná hodnota = chyba konfigurace
  (běží se s výchozí hodnotou a chybou v logu). Každý běh drží jedno HTTP
  spojení k modelu až 14 minut; u zdrojů dat přes AI gateway hostingu
  drží spojení i PHP-FPM worker portálu — limit proto nezvedej nad počet
  workerů, které si gateway může dovolit ([`ai-gateway.md`](ai-gateway.md)).
  Sloty jsou `flock` soubory `ai-analysis-<n>.lock` v `/opt/shipard/run/`;
  adresář vlastní shipard-user, pod kterým běží i PHP-FPM pool (spawn
  z requestu). Runnery logují do `/opt/shipard/log/analysis.log`.
  Runner po dokončení zprávy dobírá frontu a slot drží nejvýš 10 minut;
  pak ho uvolní a pro zbytek fronty spustí nástupce — dlouhá fronta
  jednoho zdroje dat tak slot neobsadí trvale (#85 D25).

  ```json
  "ai": { "analysis": { "maxConcurrent": 2 } }
  ```

- **Pojistka odchozí pošty (`mail.safety`):** klíč v `server.json` vedle
  `mail.relay`. Rozhoduje, jestli pošta dojde skutečným příjemcům —
  režimy a přesné chování viz
  [`../mail/outbound.md`](../mail/outbound.md) § Pojistka. Zdroj dat ji
  smí jen zpřísnit: vlastní sekcí (`shpd-ds ds-mail-safety set …`), a
  zdroj dat v režimu převodu bez sekce neposílá nic (#191 D32, D33) —
  na produkčním serveru tak převáděný zdroj dat poštu ven nepustí, dokud
  mu ji správce výslovně nenastaví (`redirect` / `allowlist`).

  | Server | Nastavení |
  |--------|-----------|
  | produkční | nic — bez sekce a s `mode: production` pošta odchází beze změny |
  | testovací (kopie ostrých dat) | **vždy výslovně** `redirect` na týmovou adresu, i když běží v `mode: production` |
  | vývojový | bez sekce nic neodejde (`drop`); kdo chce poštu vidět, nastaví `redirect` na svou adresu nebo `allowlist` s vlastní doménou |

  ```json
  "mail": {
      "relay":  { "host": "relay.example.com" },
      "safety": { "mode": "redirect", "redirectTo": "testy@example.com" }
  }
  ```

  Chybná sekce (neznámý režim, `redirect` bez `redirectTo`, neplatná
  adresa) znamená, že neodejde nic — i na produkčním serveru. Po každé
  úpravě ověř `shpd-server doctor` (řádek `Mail safety` v sekci Outbound
  mail) a `shpd-ds mail-send-test --to <adresa>`. Konkrétní adresu
  přesměrování drž jen v `server.json`, ne ve veřejných textech.

---

## 11. Nasazení nové verze

Nasazení orchestruje `shpd-server upgrade` — jedno spuštění pod rootem:

```bash
sudo shpd-server upgrade --dry-run   # náhled: příchozí commity + plán kroků
sudo shpd-server upgrade             # reálný běh
```

Příkaz provede (kroky přes `sudo -u shipard -H`, doctor přímo jako root):

1. `git fetch` + pre-flight a potom `git pull --ff-only` — hlavní repozitář
   a po něm repozitáře dalších kořenů modulů (`extraModulesPath`, viz §8).
   Pre-flight **všech** repozitářů proběhne dřív, než se cokoli stáhne:
   čistý worktree, větev (ne detached HEAD) s protějškem na `origin`, žádné
   rozešlé lokální commity. Stačí jeden nevyhovující nebo nedostupný
   repozitář a nezmění se nic. Kořen mimo git příkaz jen vypíše (`[skip]`)
   — ten aktualizuj ručně **před** spuštěním `upgrade`.
2. `composer install --no-dev --optimize-autoloader` — jen když se změnil
   `composer.json`/`composer.lock` (nebo `--full`)
3. frontend build (`npm ci && npm run build`) — jen při změně pod `frontend/`
   (nebo `--full`)
4. `shpd-server ds-upgrade-all` (vynechatelné přes `--skip-ds-upgrade`)
5. `shpd-server cron-install` — idempotentní regenerace
   `/etc/cron.d/shipard` + `/opt/shipard/run` (viz §10). Běží jen pod
   rootem; jinak příkaz vypíše ruční `sudo` příkaz.
6. `shpd-server completion-install` — idempotentní instalace bash
   completion obou binárek do `/etc/bash_completion.d`. Běží jen pod
   rootem; jinak příkaz vypíše ruční `sudo` příkaz.
7. reload služeb — jen při změně verzovaných systémových confů (viz §6):
   `docs/nginx/**` → `nginx -t && systemctl reload nginx`, `docs/php/**` →
   `systemctl reload php<ver>-fpm`. Běží jen pod rootem; jinak příkaz
   vypíše ruční `sudo` příkazy.
8. `shpd-server doctor`

Composer, frontend a reload služeb se řídí jen změnami hlavního repozitáře;
`ds-upgrade-all` běží, když přichází commit do kteréhokoli. Bez příchozích
commitů ve všech repozitářích skončí `Already up to date.`. Selhání kroku běh
zastaví (žádný automatický rollback) — dokonči ruční kroky níže. Selhání
doctoru vrátí FAILURE, ale kód už je nasazený.

**Selhal `git pull`** (typicky práva v privátním checkoutu): příkaz vypíše,
který repozitář je nasazený a který ne, a `ds-upgrade-all` nepustí. Oprav
příčinu a spusť příkaz, který výpis poradí. Když už je nějaký repozitář
nasazený, je to `sudo shpd-server upgrade --full` — běh bez `--full` by změny
hlavního repozitáře už neviděl a přeskočil by composer i frontend.

`composer.lock` je verzovaný — server instaluje přesně verze z repozitáře.
Na serveru proto nikdy nespouštěj `composer update`: změnil by lock,
worktree by přestal být čistý a další `upgrade` by skončil v pre-flightu.
Když se to stane, vrať lock a nainstaluj z něj:

```bash
cd /opt/shipard/shpd
sudo -u shipard git checkout composer.lock
sudo -u shipard composer install --no-dev --optimize-autoloader
```

**Ruční fallback** (co příkaz dělá pod kapotou):

```bash
cd /opt/shipard/shpd
sudo -u shipard git pull
# totéž v každém repozitáři z extraModulesPath, ještě před ds-upgrade-all
sudo -u shipard -H git -C /opt/shipard/extra/<repo> pull --ff-only
sudo -u shipard composer install --no-dev --optimize-autoloader
(cd frontend && sudo -u shipard npm ci && sudo -u shipard npm run build)
sudo -u shipard shpd-server ds-upgrade-all
sudo shpd-server cron-install
sudo shpd-server completion-install
sudo shpd-server doctor
```

> Pozn.: `scripts/dev-update.sh` je určený pro vývoj (`npm install`, bez
> `--no-dev`) — v produkci použij `shpd-server upgrade`.

> Pozn. k opcache: default `opcache.validate_timestamps=1` znamená, že
> PHP-FPM si změněné soubory načte sám — reload FPM po upgradu není potřeba.
> Kdyby se validace timestampů někdy vypnula, patří na konec upgradu
> `systemctl reload php8.5-fpm`.

## 12. Vypnutí `ai-analyzer`

Externí AI analyzer (repozitář `shipard/ai-analyzer`, systemd služba na
samostatném stroji) byl zrušen (#85 D20–D24, `tasks/ai-analyzer-removal.md`):
analýzu došlé pošty dělá `shpd` sám runnerem `shpd-ds mail-analyze`
a pull protokol `/_mail/analysis/*`, na který démon volal, vrací 404.
Na serveru, kde démon ještě běží, ho vypni **po** nasazení této verze —
jinak jen plní log chybami 404.

1. Nasadit `shpd` (`shpd-server upgrade`, §11) a pustit `ds-upgrade` na
   všech zdrojích dat (`ds-upgrade-all` je součást upgradu). Ve výpisu
   zdrojů dat s poštou se jednou objeví
   `[DEACTIVATE] user '_ai_analyzer'` — účet démona je od té chvíle
   neaktivní a jeho API klíče zneplatněné (účet zůstává kvůli `created_by`
   starších běhů analýz).
2. Ověřit analýzu v procesu: nahrát doklad bez ISDOC z Dashboardu →
   do minuty návrh v sekci **Připraveno** / **Ke kontrole**; v logu
   `analysis.log` běh `mail-analyze`. Když zprávy zůstávají **Ve frontě**,
   do 15 minut se ozve upozornění **Analýza pošty stojí**
   (`core.mail.analysis_stalled`) — zkontroluj cron, `ai.analysis.maxConcurrent`
   a práva k `/opt/shipard/run` (§10).
3. Na stroji démona zastavit a odregistrovat jednotky (názvy z `deploy/systemd`
   repozitáře: `shipard-ai-analyzer-reload.path`, `shipard-ai-analyzer-reload.service`, `shipard-ai-analyzer-sources-sync.service`, `shipard-ai-analyzer-sources-sync.timer`, `shipard-ai-analyzer.service`):

   ```bash
   sudo systemctl disable --now shipard-ai-analyzer-reload.path shipard-ai-analyzer-reload.service shipard-ai-analyzer-sources-sync.service shipard-ai-analyzer-sources-sync.timer shipard-ai-analyzer.service
   ```

4. Odstranit instalaci — unit soubory, konfiguraci, stavový adresář
   a venv (cesty z `deploy/install.sh`):

   ```bash
   sudo rm -f /etc/systemd/system/shipard-ai-analyzer*
   sudo systemctl daemon-reload
   sudo rm -rf /etc/shipard-ai-analyzer /var/lib/shipard-ai-analyzer /opt/shipard-ai-analyzer
   sudo userdel shipard-ai-analyzer
   ```

5. Na hostingu už není co mazat — registr analyzerů z UI zmizel, tabulka
   `hosting_core_ai_analyzers` a sloupec `analyzer_token` zůstávají
   v databázi osiřelé (servisní výmaz je položka roadmapy M5). Nový agent
   `hosting-sync` token analyzeru už nemintuje; starší agent, který ho
   ještě pošle, chybu nedostane.
