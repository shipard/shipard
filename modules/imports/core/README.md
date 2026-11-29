# Modul: Importy — surová vrstva (imports.core)

**Doplněk** (`"kind": "addon"`, #170) — surová vrstva importu z cizích
systémů (#185 D2): kompletní snímek databáze zdroje nahraný do samostatné
databáze jen ke čtení, evidence snímků a kontrola úplnosti příloh. Zapíná ho
správce serveru z konzole:

```bash
shpd-ds ds-module enable imports.core
```

Design: issue #185 (D17–D24, D26–D28). Zadání: `tasks/raw-layer-core.md`.
Specifikace: [docs/raw-layer.md](../../../docs/raw-layer.md).

Převody (číselníky, osoby, doklady) sem nepatří — čtou surovou vrstvu a jsou
další etapy #185. Specifika konkrétního zdroje (profil baliče, popis
struktury, převody starého Shipardu) žijí v privátním modulu (D26).

## Závislosti

- `core.system`

Jádro o doplňku neví (`ModuleKindRules`). Surové databáze zná jen podle
vzoru názvu `<db zdroje dat>__raw_<n>` (`Core\Database\RawDatabaseNames`) —
tak je najde `ds-delete` i `ds-list`, i když evidence už neexistuje.

## Tabulky

| Tabulka | Popis |
|---------|-------|
| `imports_core_sources` | Zdroj převodu — kód `<kind>-<id>`, stav `open` / `locked` |
| `imports_core_snapshots` | Snímek — surová databáze, stav, změřené počty řádků, stav příloh |

Obě tabulky jsou `systemManaged` a v `keepOnReset`: evidence přežívá
`ds-reset` stejně jako surové databáze a adresář `raw/`, které popisuje.
Zapisuje jen `Raw\RawRegistry`.

## Konfigurace

| cfgItem | Obsah |
|---------|-------|
| `imports.core.sourceStates` | Stav zdroje převodu (`Raw\SourceState`) |
| `imports.core.snapshotStates` | Stav snímku a jeho přechody (`Raw\SnapshotState`) |
| `imports.core.attStates` | Stav příloh snímku (`Raw\AttState`) |
