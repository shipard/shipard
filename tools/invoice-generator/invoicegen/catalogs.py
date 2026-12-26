"""Číselníky Shipardu, proti kterým se validuje příběh demo sady: účtová
osnova, nabídka účetních položek, jednotky, druhy dokumentů spisovny,
účely odeslání kontaktů, dostupné šablony PDF, pravidla daňových odpisů
země (#131 fáze 2c), daňové skupiny položek a číselníky kasy (#224). Čte se
přímo z repozitáře (konfigurace modulů), žádná databáze."""

from __future__ import annotations

from dataclasses import dataclass
from datetime import date
from decimal import Decimal
from pathlib import Path

from .jsonc import load_jsonc

CHART_FILE = "modules/economy/accounting/config/accountChartDefault.jsonc"
OFFER_FILE = "modules/economy/items/config/accountingItemsDefault.jsonc"
UNITS_FILE = "modules/core/units/config/unitsSeed.jsonc"
ITEM_KINDS_FILE = "modules/economy/items/config/itemKindsSeed.jsonc"
TAXONOMY_FILE = "modules/core/exchange/config/contentTags.jsonc"
REGISTRY_KINDS_FILE = "modules/base/registry/config/docKinds.jsonc"
PERSONS_MODULE_FILE = "modules/base/persons/module.jsonc"
PERIOD_TEXTS_FILE = "modules/economy/periodicInvoicing/config/periodTexts.jsonc"
ASSET_RULES_FILE = "modules/world/assets/config/assets-cz.jsonc"
VAT_FILE = "modules/world/vat/config/vat-cz.jsonc"
POS_MODULE_FILE = "modules/economy/pos/module.jsonc"
POS_CONFIG_DIR = "modules/economy/pos/config"
POS_REGISTERS_TABLE = "modules/economy/pos/tables/economy_pos_registers.jsonc"
POS_BUTTONS_TABLE = "modules/economy/pos/tables/economy_pos_buttons.jsonc"
INVOICE_TEMPLATES_DIR = "demo/invoices/templates"
REGISTRY_TEMPLATES_DIR = "demo/datasets/templates"


@dataclass(frozen=True)
class OfferItem:
    code: str
    name_cs: str
    account: str
    content_tags: tuple[str, ...]


@dataclass(frozen=True)
class ItemKind:
    code: str          # system_code druhu (service, stock, accounting, other)
    name_cs: str
    item_type: int


@dataclass(frozen=True)
class StraightRate:
    """Roční sazby rovnoměrné metody (§ 31 odst. 1) odpisové skupiny s platností
    podle data zařazení (`straightRates` v assets-cz.jsonc)."""
    code: str
    valid_from: date | None
    valid_to: date | None
    first: Decimal
    next: Decimal
    increased: Decimal

    def valid_at(self, acquired: date) -> bool:
        return (self.valid_from is None or self.valid_from <= acquired) and (self.valid_to is None or acquired <= self.valid_to)


@dataclass(frozen=True)
class AssetRules:
    """Pravidla daňových odpisů země (world.assets, D6) — jen to, co generátor
    umí spočítat: odpisové skupiny, metody a sazby rovnoměrné metody,
    zaokrouhlení (CZ: na celé koruny nahoru)."""
    groups: frozenset[str]
    methods: frozenset[str]
    straight_rates: tuple[StraightRate, ...]
    rounding_mode: str                           # ceil | round
    rounding_precision: int


@dataclass(frozen=True)
class PosCatalog:
    """Číselníky a výchozí hodnoty kasy (doplněk `economy.pos`) — z konfigurace
    a definic tabulek modulu, ne opsané (#224 U10). `register_defaults` /
    `button_defaults` = výchozí hodnota sloupce (`pay_cash` → True)."""
    addon: str                                   # id doplňku, který sekci kas přidává
    section: str                                 # složka sekce v sadě (posRegisters)
    button_colors: tuple[str, ...]
    button_asks: tuple[str, ...]
    receipt_print_modes: tuple[str, ...]
    receipt_widths: tuple[int, ...]
    register_defaults: dict[str, object]
    button_defaults: dict[str, object]
    label_length: int                            # délka vlastního textu tlačítka


@dataclass(frozen=True)
class Catalogs:
    chart_accounts: frozenset[str]
    offer: dict[str, OfferItem]
    units: frozenset[str]
    unit_shortcuts: dict[str, str]               # system_code → česká zkratka (ks, hod, měs)
    item_kinds: dict[str, ItemKind]
    taxonomy: frozenset[str]                     # štítky obsahu (core.exchange.contentTags)
    registry_kinds: dict[str, tuple[str, ...]]   # druh → povolené klíče kindFields
    send_purposes: frozenset[str]
    invoice_templates: frozenset[str]
    registry_templates: frozenset[str]
    period_texts: dict[str, dict[str, str]]      # periodicita → jazyk → text {období} (cfgItem periodTexts, #131 fáze 2b)
    asset_rules: AssetRules                      # pravidla daňových odpisů CZ (world.assets, #131 fáze 2c)
    vat_groups: dict[str, str]                   # základní daňová skupina položek → český název (world.vat, #223)
    vat_codes: frozenset[str]                    # kódy DPH země (world.vat)
    pos: PosCatalog                              # číselníky kasy (economy.pos, #224)


def _date_or_none(value) -> date | None:
    return date.fromisoformat(str(value)) if value is not None else None


def load_asset_rules(path: Path) -> AssetRules:
    raw = load_jsonc(path)
    rates = tuple(
        StraightRate(code=str(r["code"]), valid_from=_date_or_none(r.get("from")), valid_to=_date_or_none(r.get("to")),
                     first=Decimal(r["first"]), next=Decimal(r["next"]), increased=Decimal(r["increased"]))
        for r in raw.get("straightRates") or []
    )
    rounding = raw.get("rounding") or {}
    return AssetRules(
        groups=frozenset(str(code) for code in (raw.get("groups") or {})),
        methods=frozenset(str(code) for code in (raw.get("methods") or {})),
        straight_rates=rates,
        rounding_mode=str(rounding.get("mode") or "ceil"),
        rounding_precision=int(rounding.get("precision") or 0),
    )


def _column_defaults(table_file: Path) -> tuple[dict[str, object], dict[str, dict]]:
    """Výchozí hodnoty sloupců tabulky (boolean jako bool) a jejich definice."""
    columns = {str(c["id"]): c for c in load_jsonc(table_file)["columns"]}
    defaults: dict[str, object] = {}
    for column_id, column in columns.items():
        if "default" not in column:
            continue
        default = column["default"]
        defaults[column_id] = bool(default) if column.get("type") == "boolean" else default
    return defaults, columns


def load_pos_catalog(repo_root: Path) -> PosCatalog:
    module = load_jsonc(repo_root / POS_MODULE_FILE)
    config = repo_root / POS_CONFIG_DIR
    register_defaults, _ = _column_defaults(repo_root / POS_REGISTERS_TABLE)
    button_defaults, button_columns = _column_defaults(repo_root / POS_BUTTONS_TABLE)
    return PosCatalog(
        addon=str(module["id"]),
        section=str(module["datasetSections"][0]["id"]),
        button_colors=tuple(load_jsonc(config / "buttonColors.jsonc")),
        button_asks=tuple(load_jsonc(config / "buttonAsks.jsonc")),
        receipt_print_modes=tuple(load_jsonc(config / "receiptPrintModes.jsonc")),
        receipt_widths=tuple(int(width) for width in load_jsonc(config / "receiptWidths.jsonc")),
        register_defaults=register_defaults,
        button_defaults=button_defaults,
        label_length=int(button_columns["label"]["length"]),
    )


def load_catalogs(repo_root: Path) -> Catalogs:
    chart = load_jsonc(repo_root / CHART_FILE)
    accounts = frozenset(str(entry["number"]) for entry in chart)

    offer_raw = load_jsonc(repo_root / OFFER_FILE)
    offer: dict[str, OfferItem] = {}
    for entry in offer_raw["items"]:
        code = str(entry["code"])
        offer[code] = OfferItem(
            code=code,
            name_cs=str(entry.get("name:cs") or entry.get("name") or code),
            account=str(entry["account"]),
            content_tags=tuple(entry.get("contentTags") or ()),
        )

    units_raw = load_jsonc(repo_root / UNITS_FILE)
    units = frozenset(str(entry["system_code"]) for entry in units_raw)
    unit_shortcuts = {str(entry["system_code"]): str(entry["shortcut"]) for entry in units_raw}
    item_kinds = {
        str(entry["system_code"]): ItemKind(code=str(entry["system_code"]), name_cs=str(entry["name:cs"]),
                                            item_type=int(entry["item_type"]))
        for entry in load_jsonc(repo_root / ITEM_KINDS_FILE)
    }
    taxonomy = frozenset(str(tag) for tag in load_jsonc(repo_root / TAXONOMY_FILE))

    kinds_raw = load_jsonc(repo_root / REGISTRY_KINDS_FILE)
    registry_kinds = {kind: tuple(spec.get("fields") or ()) for kind, spec in kinds_raw.items()}

    persons_module = load_jsonc(repo_root / PERSONS_MODULE_FILE)
    send_purposes = frozenset(str(p["id"]) for p in persons_module.get("sendPurposes", []))

    period_texts: dict[str, dict[str, str]] = {}
    for periodicity, spec in load_jsonc(repo_root / PERIOD_TEXTS_FILE).items():
        texts = {key.split(":", 1)[1]: str(value) for key, value in spec.items() if key.startswith("text:")}
        if "text" in spec:
            texts.setdefault("en", str(spec["text"]))
        period_texts[str(periodicity)] = texts

    vat = load_jsonc(repo_root / VAT_FILE)

    return Catalogs(
        chart_accounts=accounts,
        offer=offer,
        units=units,
        unit_shortcuts=unit_shortcuts,
        item_kinds=item_kinds,
        taxonomy=taxonomy,
        registry_kinds=registry_kinds,
        send_purposes=send_purposes,
        invoice_templates=frozenset(p.stem for p in (repo_root / INVOICE_TEMPLATES_DIR).glob("*.html")),
        registry_templates=frozenset(p.stem for p in (repo_root / REGISTRY_TEMPLATES_DIR).glob("*.html")),
        period_texts=period_texts,
        asset_rules=load_asset_rules(repo_root / ASSET_RULES_FILE),
        vat_groups={str(code): str(spec.get("name:cs") or spec.get("name") or code)
                    for code, spec in (vat.get("itemVatGroups") or {}).items()},
        vat_codes=frozenset(str(code) for code in (vat.get("vatCodes") or {})),
        pos=load_pos_catalog(repo_root),
    )
