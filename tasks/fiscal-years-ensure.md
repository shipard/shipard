# Účetní roky zakládá denní úloha

**Stav:** naplánováno — upřesnění R1–R4 schválená 2026-12-26, připraveno k implementaci

> Task pro Claude Code (1 commit). Nález z ověření sady „Prodejna“ (#224).

## Proč

Účetní rok dnes zakládá jen `ds-upgrade` a průvodce nastavením. Zdroj dat,
který vznikl po posledním nasazení, má jen běžný rok, a první doklad
v novém roce se uloží V pořádku, ale **nezaúčtuje se** (nález
`fiscal_period_missing`). Týká se to všech dokladů; na kase si toho obsluha
nevšimne. Období DPH stejný problém nemají, hlídá je denní úloha
`vat-periods-ensure`.

## Před implementací přečti

- `modules/economy/codebooks/src/FiscalYearsProvisioner.php`,
  `DsUpgradeCommand::provisionFiscalYears()`
- vzor: `modules/economy/vat/src/Command/VatPeriodsEnsureCommand.php`
  a `cronJobs` v jeho `module.jsonc`
- `docs/cli.md` → cron, `docs/ds-setup.md` § 5.2

## Upřesnění (schválená 2026-12-26)

- ✓ **R1 — Příkaz `fiscal-years-ensure`** v modulu `economy.codebooks`, denní
  slot, jen aktivní zdroj dat. Zajistí rok k dnešku **i následující**, týmž
  pravidlem jako `ds-upgrade`. Když běžný rok chybí, založí oba v jednom běhu.
- ✓ **R2 — Stejné podmínky jako `ds-upgrade`.** Nerozhodnutý první měsíc nebo
  domácí měna = nic nezakládá a příkaz skončí úspěchem; hlásí to dnešní
  upozornění. Zdroj dat v režimu převodu a s vypnutým zakládáním výchozích
  dat úloha vynechá. Podmínka je na jednom místě, které čte i `ds-upgrade`.
- ✓ **R3 — Nezaúčtované doklady se samy nepřeúčtují.** Doklad uložený dřív, než
  rok vznikl, zůstává v upozornění na chyby účtování. Zpětné doplnění roku na
  dokladu je mimo rozsah.
- ✓ **R4 — Smazaný nebo zamčený rok** úloha nevrací ani neodemyká; pozná ho
  podle začátku jako dnes.

## Testy

- Rok chybí / existuje / existuje i další; přelom roku; hospodářský rok
  (začátek jiný než leden); druhý běh nic; nerozhodnutá nastavení; režim
  převodu; rok v koši.
- `ds-upgrade` dává stejný výsledek jako dosud, jen na čerstvém zdroji dat
  založí oba roky hned.
- Integrační: zdroj dat jen s rokem 2026, doklad s datem 2. 1. 2027 po běhu
  úlohy je zaúčtovaný.

## Hotovo když

- [ ] cílené PHPUnit, integrační test, celá unit sada
- [ ] úloha v denním slotu a v `docs/cli.md`; poznámka o fiskálním roce
      v `demo/datasets/README.md` upravená
- [ ] `help/uctarna/kdyz-se-doklad-nezauctuje.md`: roky vznikají samy, co
      dělat, když přesto chybí
- [ ] **Stav** a index tasků
