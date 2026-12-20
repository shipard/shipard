# Testovací miniaplikace Hodiny

Vývojářský doplněk `dev.miniAppDemo` přináší miniaplikaci **Hodiny** — na ní
se zkouší vrstva miniaplikací: adresa `/app/<id>/`, hostitel, přihlášení,
vlastní endpointy, zdroj dat jen ke čtení a most nativní aplikace. Nic
neukládá a nemá tabulky. Jak miniaplikace fungují a jak přidat vlastní:
[`docs/mini-apps.md`](../mini-apps.md).

Doplněk je **omezený** a spravuje ho **jen konzole**: stránka Doplňky ho
nenabízí nikdy a bez povolení politiky serveru ho neukáže ani
`shpd-ds ds-module list`. Na produkční server nepatří.

---

## 1. Zapnutí

Na vývojovém serveru, pro zdroj dat s ukázkovými daty (třída `free`):

```bash
sudo shpd-server module-policy allow dev.miniAppDemo <id zdroje dat>
```

```bash
cd /opt/shipard/data-sources/<id zdroje dat> && shpd-ds ds-module enable dev.miniAppDemo
```

První příkaz zapíše povolení do `server.json` (proto root), druhý doplněk
zapne a pustí `ds-upgrade`. Vypnutí: `shpd-ds ds-module disable
dev.miniAppDemo`; povolení odebere `sudo shpd-server module-policy revoke
dev.miniAppDemo <id zdroje dat>`.

Frontend musí být sestavený (`cd frontend && npm run build`) — komponenta
Hodin je samostatný chunk v `public/app/assets/`.

## 2. Adresa

```
https://<adresa serveru>/<id zdroje dat>/app/clock/
```

V hlavní aplikaci je v sekci **Systém** položka **Hodiny**; otevře
miniaplikaci v novém okně.

## 3. Co na ní ověřit

| Co | Jak | Čekaný výsledek |
|----|-----|-----------------|
| Položka navigace | klik na Hodiny v sekci Systém | nové okno s adresou `/<id>/app/clock/`; hlavní aplikace zůstává, kde byla |
| Hostitel | okno miniaplikace | lišta s názvem a uživatelem, dole stavový řádek; žádný sidebar |
| Čas | velké hodiny a datum | čas v časové zóně zdroje dat (řádek Časová zóna), tiká po vteřině |
| Vlastní endpoint čtení | řádek Hodiny prohlížeče | „shodné se serverem“, nebo o kolik vteřin se liší |
| Vlastní endpoint zápisu | tlačítko Zkusit zápis | odpověď serveru s tím, co dostal |
| Přímá adresa bez přihlášení | adresa v anonymním okně | přihlašovací obrazovka; po přihlášení heslem i přes poskytovatele zůstaneš v miniaplikaci |
| Rozdělení buildu | panel Network v prohlížeči | miniaplikace nestáhne chunk `AppShell-…js`, hlavní aplikace nestáhne `Clock-…js` |
| Zdroj dat jen ke čtení | `shpd-ds ds-state set read_only`, pak Zkusit zápis | „Server zápis odmítl: DS_READ_ONLY“, oznámení a štítek Jen ke čtení ve stavovém řádku; hodiny jdou dál |
| Neznámá miniaplikace | adresa `/<id>/app/neexistuje/` | hláška s tlačítkem Otevřít Shipard |
| Zdroj dat bez doplňku | adresa `/<jiné id>/app/clock/` | táž hláška; položka v navigaci není |
| Most nativní aplikace | simulace mostu (`docs/native-bridge.md` §9a), nebo nativní aplikace s ruční adresou serveru | řádek Most nativní aplikace ukáže „simulace“, nebo platformu a verzi aplikace |

Zdroj dat po zkoušce vrať: `shpd-ds ds-state set active`.

## 4. Kde je kód

| Co | Kde |
|----|-----|
| deklarace doplňku a miniaplikace | `modules/dev/miniAppDemo/module.jsonc` |
| operace `now` (čtení) a `echo` (zápis nanečisto) | `modules/dev/miniAppDemo/src/ClockApi.php` |
| komponenta | `frontend/src/miniApps/clock/Clock.svelte` |
| řádek registru | `frontend/src/miniApps/index.js` |
| testy | `tests/Unit/Module/Dev/MiniAppDemo/`, `frontend/tests/Unit/dsClock.test.mjs` |

Testy jádra na doplňku nestojí — používají fixturu
`tests/Fixtures/modules/test/miniApps`.
