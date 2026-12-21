# core.mailOutbound — Odchozí pošta

Fronta odchozí pošty, odesílatelé a odesílání fronty. Modul jádra se
závislostí jen na `core.system` — má ho zdroj dat s agendou pošty
(`core.mail` na něm závisí) i zdroj dat hostingu (`install.hosting`), kde
frontou odcházejí pozvánky a obnova hesla.

Specifikace: [docs/mail/outbound.md](../../../docs/mail/outbound.md).

## Co modul nese

| Co | Kde |
|---|---|
| Tabulky [core_mail_outbox](tables/core_mail_outbox.md), [core_mail_outbox_log](tables/core_mail_outbox_log.md), [core_mail_senders](tables/core_mail_senders.md) — všechny `adminOnly` | [tables/](tables/) |
| Viewer Odesílatelé pošty (`core.mail.senders`) | [src/SendersViewer.php](src/SendersViewer.php) |
| Stránka nastavení Odchozí pošta (`mail.defaultFrom`) | `module.jsonc` → `settingsPages` |
| Upozornění `core.mail.outbox_health` | `module.jsonc` → `alertChecks` |
| Katalog zásahů pojistky `core.mail.safetyActions` | [config/safetyActions.jsonc](config/safetyActions.jsonc) |

Služba (`MailOutboxService`, `MailServiceFactory`, transporty, pojistka)
žije v jádře — `src/Core/Mail/`.

## Jména z doby `core.mail`

Tabulky, viewer, upozornění, katalog a klíč nastavení nesou `core_mail_*`
/ `core.mail.*` / `mail.*` — odchozí pošta dřív patřila modulu `core.mail`
a přesun nebyl důvod k migraci dat. Nové věci se jmenují po modulu
(`core.mailOutbound.viewerDetailLabels`).

## CLI příkazy

| Příkaz | Popis |
|---|---|
| `bin/shpd-ds mail-outbox-run [--limit=N]` | Zpracuje frontu odchozí pošty (cron 1×/min, první úloha slotu `minute`). |
| `bin/shpd-ds mail-outbox-retry --id N` | Vrátí selhanou odchozí zprávu do fronty. |
| `bin/shpd-ds mail-send-test --to x@y…` | Zkušební zpráva odchozím transportem. |

## Na čem modul nezávisí

- **`core.attachments`** — zpráva s přílohou jde jen ve zdroji dat, který
  modul příloh má; jinak skončí chybou složení zprávy.
- **`core.mail`** — kdo chce znát výsledek transportu svých zpráv
  (Odeslaná pošta), deklaruje posluchače polem `mailOutboxListeners` ve
  svém `module.jsonc`.
