"""Příběh prodejny (#224 U10) — druh `register` v `story.jsonc`: vlastní
firma, partneři, položky s daňovou skupinou a čárovým kódem, kasy
a číselníky. Nemá období ani doklady, takže z příběhu firmy (`story.py`)
sdílí jen hlavičku, identity, čísla osob, řazení jmen a `setup/`.

Soubory příběhu: `story.jsonc`, `partners.jsonc`, `items.jsonc`,
`registers.jsonc`, `setup/*.jsonc`. Platné hodnoty (daňové skupiny, barvy
a dotazy tlačítek, režimy a šířky tisku, výchozí hodnoty kasy) jdou
z konfigurace modulů přes `Catalogs`, ne z opsaných seznamů. Všechny
nálezy se hlásí najednou jako `StoryError`.
"""

from __future__ import annotations

import re
from dataclasses import dataclass
from datetime import date
from decimal import Decimal
from pathlib import Path

from .catalogs import Catalogs
from .checks import validate_identities
from .collation import czech_key, robust_order
from .datasetio import SETUP_FORMAT, SETUP_TABLES
from .ean import MAX_SEQUENCE, UNKNOWN_SEQUENCE, internal_ean
from .story import (
    ITEM_CODE_PATTERN, KIND_REGISTER, LANGUAGES, PARTNER_KEY_PATTERN, Item, Party, StoryError, _header, _identity,
    _is_amount, _is_int, _is_text, _load_file, _load_setup, _overlap_with_corpus, _person_ids, _Problems,
    identities_for_checks,
)

REQUIRED_SETUP = ("settings", "cash_desks", "vat_registrations")
# Tvar kódu záznamu (`Core\Database\RecordCode`) a délka sloupce kódu kasy.
REGISTER_CODE_PATTERN = re.compile(r"^[A-Za-z0-9][A-Za-z0-9._-]{0,39}$")
REGISTER_STATES = ("draft", "confirmed", "archived")
TERMINAL_KIND = 0            # platební terminál (`economy.codebooks.paymentTerminalKinds`); 1 = brána
CONFIRMED_STATE = 40

# Pole kasy v příběhu → sloupec (`RegisterEnvelope::REGISTER_FIELDS`); výchozí
# hodnotu dává definice tabulky.
REGISTER_FLAGS = {
    "payCash": "pay_cash", "payCard": "pay_card", "showPaymentButtons": "show_payment_buttons",
    "allowItemSearch": "allow_item_search", "allowPriceChange": "allow_price_change", "openDrawer": "open_drawer",
}


@dataclass(frozen=True)
class Button:
    item: str
    label: str | None
    color: str
    ask: str


@dataclass(frozen=True)
class ButtonGroup:
    name: str
    buttons: tuple[Button, ...]


@dataclass(frozen=True)
class Register:
    code: str
    name: str
    notice: str | None
    cash_desk: str
    state: str
    sort_order: int
    pay_cash: bool
    pay_card: bool
    show_payment_buttons: bool
    allow_item_search: bool
    allow_price_change: bool
    receipt_print: str
    receipt_width: int
    open_drawer: bool
    groups: tuple[ButtonGroup, ...]

    def button_items(self) -> frozenset[str]:
        return frozenset(button.item for group in self.groups for button in group.buttons)


@dataclass(frozen=True)
class RegisterStory:
    dir: Path
    name: str
    title: str
    description: str | None
    anchor: date                    # jen `manifest.created` — příběh nemá období
    own: Party
    customers: dict[str, Party]
    suppliers: dict[str, Party]
    items: dict[str, Item]
    registers: tuple[Register, ...]
    setup: dict[str, dict]          # všechny tabulky `SETUP_TABLES`, i prázdné (U17)
    verified_at: str
    kind: str = KIND_REGISTER

    def parties(self) -> dict[str, Party]:
        return {"own": self.own, **self.customers, **self.suppliers}

    def button_items(self) -> frozenset[str]:
        """Kódy položek, které mají tlačítko aspoň na jedné kase."""
        return frozenset(code for register in self.registers for code in register.button_items())


# ── Partneři ─────────────────────────────────────────────────────────────────

def _party(key: str, kind: str, raw: dict, problems: _Problems, catalogs: Catalogs) -> Party:
    """Partner prodejny: odběratel (kvůli faktuře) nebo jiná osoba —
    provozovatel terminálu. Bez pravidel placení a fakturace."""
    where = f"{kind} {key}"
    language = raw.get("language", "cs")
    if language not in LANGUAGES:
        problems.add(where, f"language musí být jeden z {', '.join(LANGUAGES)}")
    purposes = raw.get("sendPurposes", [])
    if not isinstance(purposes, list) or any(p not in catalogs.send_purposes for p in purposes):
        problems.add(where, f"sendPurposes musí být seznam z {', '.join(sorted(catalogs.send_purposes))}")
        purposes = []
    contact = raw.get("contact") or {}
    if purposes and (not _is_text(contact.get("name")) or not contact.get("email")):
        problems.add(where, "kontakt s účelem odeslání potřebuje name a email")
    return Party(key=key, kind=kind, identity=_identity(raw), person_id=raw.get("personId"), language=language,
                 currency="CZK", send_purposes=tuple(purposes))


# ── Číselníky ────────────────────────────────────────────────────────────────

def _rows(setup: dict[str, dict], table: str) -> list[dict]:
    return (setup.get(table) or {}).get("rows", [])


def _setup_checks(setup: dict[str, dict], person_ids: set[str], problems: _Problems, catalogs: Catalogs) -> set[str]:
    """Vazby číselníků prodejny; vrací kódy vlastních daňových skupin."""
    desk_codes = [row.get("code") for row in _rows(setup, "cash_desks")]
    for i, code in enumerate(desk_codes):
        if not _is_text(code):
            problems.add("setup/cash_desks.jsonc", f"rows[{i}].code chybí")
        elif desk_codes.index(code) != i:
            problems.add("setup/cash_desks.jsonc", f"rows[{i}].code {code} je v souboru dvakrát")

    own_groups: set[str] = set()
    for i, row in enumerate(_rows(setup, "vat_groups")):
        where = "setup/vat_groups.jsonc"
        code = row.get("code")
        if not _is_text(code) or not _is_text(row.get("name")):
            problems.add(where, f"rows[{i}] potřebuje code a name")
        elif code in catalogs.vat_groups:
            problems.add(where, f"rows[{i}].code {code} je základní skupina — vlastní skupina potřebuje jiný kód")
        elif code in own_groups:
            problems.add(where, f"rows[{i}].code {code} je v souboru dvakrát")
        else:
            own_groups.add(code)
    for i, row in enumerate(_rows(setup, "vat_groups_rows")):
        where = "setup/vat_groups_rows.jsonc"
        if row.get("vat_group") not in own_groups:
            problems.add(where, f"rows[{i}].vat_group {row.get('vat_group')!r} není v setup/vat_groups.jsonc")
        if row.get("vat_code") not in catalogs.vat_codes:
            problems.add(where, f"rows[{i}].vat_code {row.get('vat_code')!r} není kód DPH země")
        for column in ("valid_from", "valid_to"):
            value = row.get(column)
            if value is None:
                continue
            try:
                date.fromisoformat(value)
            except (TypeError, ValueError):
                problems.add(where, f"rows[{i}].{column} musí být datum YYYY-MM-DD nebo null")

    terminal_codes: set[str] = set()
    for i, row in enumerate(_rows(setup, "payment_terminals")):
        where = "setup/payment_terminals.jsonc"
        code = row.get("code")
        if not _is_text(code) or not _is_text(row.get("name")):
            problems.add(where, f"rows[{i}] potřebuje code a name")
        elif code in terminal_codes:
            problems.add(where, f"rows[{i}].code {code} je v souboru dvakrát")
        else:
            terminal_codes.add(code)
        if row.get("cash_desk") is not None and row["cash_desk"] not in desk_codes:
            problems.add(where, f"rows[{i}].cash_desk {row['cash_desk']!r} není v setup/cash_desks.jsonc")
        if row.get("partner") is not None and row["partner"] not in person_ids:
            problems.add(where, f"rows[{i}].partner {row['partner']!r} není číslo osoby příběhu")
        if row.get("partner") is None and row.get("docState") == CONFIRMED_STATE:
            problems.add(where, f"rows[{i}]: terminál bez osoby smí být jen Koncept")
    return own_groups


def _card_terminal(setup: dict[str, dict], cash_desk: str) -> bool:
    """Má pokladna výchozí platební terminál V pořádku s osobou? Bez něj
    kasa úhradu kartou zapnout nesmí (`RegisterDocument`)."""
    return any(
        row.get("kind", TERMINAL_KIND) == TERMINAL_KIND and row.get("is_default") is True
        and row.get("docState") == CONFIRMED_STATE and row.get("cash_desk") == cash_desk
        and row.get("partner") is not None
        for row in _rows(setup, "payment_terminals")
    )


# ── Položky ──────────────────────────────────────────────────────────────────

def _items(raw, problems: _Problems, catalogs: Catalogs, setup: dict[str, dict], own_groups: set[str]) -> dict[str, Item]:
    items: dict[str, Item] = {}
    if not isinstance(raw, dict) or not raw:
        problems.add("items.jsonc", "musí být neprázdný objekt kód → položka")
        return items
    accounts = set(catalogs.chart_accounts) | {str(row.get("number")) for row in _rows(setup, "accounts")}
    groups = set(catalogs.vat_groups) | own_groups
    barcodes: dict[int, str] = {}
    for code, spec in raw.items():
        where = f"items.jsonc {code}"
        before = len(problems.items)
        if not ITEM_CODE_PATTERN.fullmatch(code):
            problems.add(where, "kód musí odpovídat ^[A-Z0-9][A-Z0-9-]{1,9}$")
        if code in catalogs.offer:
            problems.add(where, "kód koliduje s nabídkou účetních položek")
        if not isinstance(spec, dict):
            problems.add(where, "musí být objekt")
            continue
        if not _is_text(spec.get("name")):
            problems.add(where, "name chybí")
        kind = spec.get("kind")
        if kind not in catalogs.item_kinds:
            problems.add(where, f"kind musí být z {', '.join(catalogs.item_kinds)}")
        if spec.get("unit") not in catalogs.units:
            problems.add(where, f"unit musí být kód jednotky z {', '.join(sorted(catalogs.units))}")
        for field in ("price", "priceWithVat"):
            if spec.get(field) is not None and not _is_amount(spec[field]):
                problems.add(where, f"{field} musí být kladné číslo")
        if spec.get("price") is not None and spec.get("priceWithVat") is not None:
            problems.add(where, "položka drží jednu cenu — uveď price (bez DPH), nebo priceWithVat, ne obě")
        group = spec.get("vatGroup")
        if group is not None and group not in groups:
            problems.add(where, f"vatGroup {group!r} není základní skupina ({', '.join(catalogs.vat_groups)}) "
                                "ani vlastní ze setup/vat_groups.jsonc")
        account = spec.get("account")
        if account is not None and account not in accounts:
            problems.add(where, f"account {account!r} není v osnově")
        if account is None and kind == "accounting":
            problems.add(where, "účetní položka potřebuje account — doklad ji účtuje přímo na něj")
        barcode = spec.get("barcode")
        ean = None
        if barcode is not None:
            if not _is_int(barcode) or not 1 <= barcode <= MAX_SEQUENCE:
                problems.add(where, f"barcode musí být pořadové číslo 1..{MAX_SEQUENCE} (kontrolní číslici dopočítá generátor)")
            elif barcode == UNKNOWN_SEQUENCE:
                problems.add(where, f"barcode {barcode} je vyhrazený pro neznámý kód na stránce s čárovými kódy")
            elif barcode in barcodes:
                problems.add(where, f"barcode {barcode} má už položka {barcodes[barcode]} — dva stejné čárové kódy")
            else:
                barcodes[barcode] = code
                ean = internal_ean(barcode)
        if len(problems.items) > before:
            continue
        items[code] = Item(
            code=code, name=spec["name"], kind=kind, unit=spec["unit"],
            price=Decimal(spec["price"]) if spec.get("price") is not None else None, vat_pct=None, account=account,
            price_with_vat=Decimal(spec["priceWithVat"]) if spec.get("priceWithVat") is not None else None,
            vat_group=group, ean=ean,
        )
    # Soubory položek jdou v pořadí exportu (`ORDER BY code` v kolaci databáze);
    # generátor řadí bez ní, proto se obě pořadí musí shodovat.
    codes = list(items)
    if sorted(codes, key=str.lower) != sorted(codes, key=czech_key):
        problems.add("items.jsonc", "pořadí kódů se v české kolaci liší od abecedy ASCII (kód s „CH“ uprostřed řady na C) "
                                    "— přejmenuj kód")
    for problem in robust_order(codes):
        problems.add("řazení položek", problem)
    return items


# ── Kasy ─────────────────────────────────────────────────────────────────────

def _buttons(where: str, raw, group_color: str, problems: _Problems, catalogs: Catalogs,
             items: dict[str, Item]) -> tuple[Button, ...]:
    pos = catalogs.pos
    if not isinstance(raw, list):
        problems.add(where, "buttons musí být pole")
        return ()
    buttons: list[Button] = []
    for i, spec in enumerate(raw):
        at = f"{where}.buttons[{i}]"
        if isinstance(spec, str):
            spec = {"item": spec}
        if not isinstance(spec, dict):
            problems.add(at, "musí být kód položky nebo objekt {item, label, color, ask}")
            continue
        item = spec.get("item")
        if item not in items:
            problems.add(at, f"položka {item!r} není v items.jsonc")
            continue
        label = spec.get("label")
        if label is not None and (not _is_text(label) or len(label) > pos.label_length):
            problems.add(at, f"label musí být text do {pos.label_length} znaků")
        color = spec.get("color", group_color)
        if color not in pos.button_colors:
            problems.add(at, f"color musí být z {', '.join(pos.button_colors)}")
        ask = spec.get("ask", pos.button_defaults["ask"])
        if ask not in pos.button_asks:
            problems.add(at, f"ask musí být z {', '.join(pos.button_asks)}")
        buttons.append(Button(item=item, label=label, color=color, ask=ask))
    return tuple(buttons)


def _registers(raw, problems: _Problems, catalogs: Catalogs, setup: dict[str, dict],
               items: dict[str, Item]) -> tuple[Register, ...]:
    pos = catalogs.pos
    defaults = pos.register_defaults
    if not isinstance(raw, list) or not raw or not all(isinstance(r, dict) for r in raw):
        problems.add("registers.jsonc", "musí být neprázdné pole kas")
        return ()
    desk_codes = {row.get("code") for row in _rows(setup, "cash_desks")}
    registers: list[Register] = []
    seen: set[str] = set()
    for i, spec in enumerate(raw):
        code = spec.get("code")
        where = f"registers.jsonc {code if _is_text(code) else f'[{i}]'}"
        if not isinstance(code, str) or not REGISTER_CODE_PATTERN.fullmatch(code):
            problems.add(where, "code musí být kód bez mezer a diakritiky (písmena, číslice, tečka, pomlčka, podtržítko; do 40 znaků)")
            continue
        if code.lower() in seen:
            problems.add(where, "kód kasy je v souboru dvakrát")
        seen.add(code.lower())
        if not _is_text(spec.get("name")):
            problems.add(where, "name chybí")
        notice = spec.get("notice")
        if notice is not None and not _is_text(notice):
            problems.add(where, "notice musí být text nebo null")
        cash_desk = spec.get("cashDesk")
        if cash_desk not in desk_codes:
            problems.add(where, f"cashDesk {cash_desk!r} není pokladna ze setup/cash_desks.jsonc")
        state = spec.get("state", "confirmed")
        if state not in REGISTER_STATES:
            problems.add(where, f"state musí být z {', '.join(REGISTER_STATES)}")
        flags: dict[str, bool] = {}
        for field, column in REGISTER_FLAGS.items():
            value = spec.get(field, defaults[column])
            if not isinstance(value, bool):
                problems.add(where, f"{field} musí být true / false")
                value = bool(defaults[column])
            flags[column] = value
        if not flags["pay_cash"] and not flags["pay_card"]:
            problems.add(where, "kasa potřebuje aspoň jeden způsob úhrady (payCash / payCard)")
        if flags["pay_card"] and cash_desk in desk_codes and not _card_terminal(setup, cash_desk):
            problems.add(where, f"payCard: pokladna {cash_desk} nemá v setup/payment_terminals.jsonc výchozí terminál "
                                "V pořádku s osobou — karta bez terminálu nejde zapnout")
        receipt_print = spec.get("receiptPrint", defaults["receipt_print"])
        if receipt_print not in pos.receipt_print_modes:
            problems.add(where, f"receiptPrint musí být z {', '.join(pos.receipt_print_modes)}")
        receipt_width = spec.get("receiptWidth", defaults["receipt_width"])
        if receipt_width not in pos.receipt_widths:
            problems.add(where, f"receiptWidth musí být z {', '.join(str(w) for w in pos.receipt_widths)}")
        sort_order = spec.get("sortOrder", defaults["sort_order"])
        if not _is_int(sort_order):
            problems.add(where, "sortOrder musí být celé číslo")
            sort_order = 0

        groups: list[ButtonGroup] = []
        groups_raw = spec.get("groups")
        if not isinstance(groups_raw, list) or not all(isinstance(g, dict) for g in groups_raw):
            problems.add(where, "groups musí být pole skupin {name, color, buttons}")
            groups_raw = []
        for g, group in enumerate(groups_raw):
            at = f"{where} groups[{g}]"
            if not _is_text(group.get("name")):
                problems.add(at, "name chybí")
                continue
            color = group.get("color", pos.button_defaults["color"])
            if color not in pos.button_colors:
                problems.add(at, f"color musí být z {', '.join(pos.button_colors)}")
            groups.append(ButtonGroup(name=group["name"],
                                      buttons=_buttons(at, group.get("buttons"), color, problems, catalogs, items)))
        registers.append(Register(
            code=code, name=spec.get("name"), notice=notice, cash_desk=cash_desk, state=state, sort_order=sort_order,
            pay_cash=flags["pay_cash"], pay_card=flags["pay_card"], show_payment_buttons=flags["show_payment_buttons"],
            allow_item_search=flags["allow_item_search"], allow_price_change=flags["allow_price_change"],
            receipt_print=receipt_print, receipt_width=receipt_width, open_drawer=flags["open_drawer"],
            groups=tuple(groups),
        ))
    for problem in robust_order([r.code for r in registers]):
        problems.add("řazení kas", problem)
    return tuple(registers)


# ── Načtení ──────────────────────────────────────────────────────────────────

def load_register_story(story_dir: Path, catalogs: Catalogs, *, anchor: date | None = None,
                        reserved_demo: dict | None = None, reserved_corpus: dict | None = None) -> RegisterStory:
    """Načte a zvaliduje příběh prodejny; `anchor` přepíše kotvu ze
    `story.jsonc` (jen `manifest.created`). Rezervované identity jako
    `story.load_story`."""
    problems = _Problems()
    story_raw = _load_file(story_dir, "story.jsonc", problems)
    partners_raw = _load_file(story_dir, "partners.jsonc", problems)
    items_raw = _load_file(story_dir, "items.jsonc", problems)
    registers_raw = _load_file(story_dir, "registers.jsonc", problems)
    if story_raw is None or partners_raw is None or items_raw is None or registers_raw is None:
        raise StoryError(f"{story_dir.name}: " + "; ".join(problems.items))

    if story_raw.get("kind") != KIND_REGISTER:
        problems.add("story.kind", f"musí být {KIND_REGISTER}")
    name, title, description, story_anchor = _header(story_raw, problems)
    for key in ("monthsBefore", "billing", "adhoc", "projects", "assets", "payroll", "bank", "cashRegister", "cashExpenses"):
        if key in story_raw:
            problems.add(f"story.{key}", "příběh prodejny nemá období ani doklady — pole vynech")

    # ── vlastní firma a číselníky ──
    own_raw = story_raw.get("own")
    if not isinstance(own_raw, dict):
        problems.add("story.own", "musí být objekt identity")
        own_raw = {}
    if own_raw.get("language") not in LANGUAGES:
        problems.add("story.own.language", f"musí být jeden z {', '.join(LANGUAGES)}")
    setup, _binders = _load_setup(story_dir, None, own_raw, problems)
    for table in REQUIRED_SETUP:
        if table not in setup:
            problems.add(f"setup/{table}.jsonc", "chybí")
    # Export píše soubor i pro prázdnou tabulku (U17) — co příběh nemá, je prázdné.
    for table in SETUP_TABLES:
        setup.setdefault(table, {"format": SETUP_FORMAT, "table": table, "rows": []})

    # ── partneři ──
    verified_at = partners_raw.get("verifiedAt")
    try:
        date.fromisoformat(verified_at)
    except (TypeError, ValueError):
        problems.add("partners.verifiedAt", "není ISO datum")
        verified_at = "1970-01-01"
    customers_raw = partners_raw.get("customers", {})
    suppliers_raw = partners_raw.get("suppliers", {})
    if not isinstance(customers_raw, dict):
        problems.add("partners.customers", "musí být objekt")
        customers_raw = {}
    if not isinstance(suppliers_raw, dict):
        problems.add("partners.suppliers", "musí být objekt")
        suppliers_raw = {}
    all_partners = {**customers_raw, **suppliers_raw}
    if not all_partners:
        problems.add("partners", "příběh potřebuje aspoň jednoho partnera")
    if len(all_partners) != len(customers_raw) + len(suppliers_raw):
        problems.add("partners", "klíč odběratele a dodavatele se nesmí shodovat")
    for key in all_partners:
        if not PARTNER_KEY_PATTERN.fullmatch(str(key)):
            problems.add(f"partners.{key}", "klíč musí být [a-z][a-z0-9]{1,11}")
    if all_partners:
        for problem in validate_identities(identities_for_checks(own_raw, all_partners, verified_at), reserved=reserved_demo,
                                           plain_court_registration=False):
            problems.add("identity", problem)
    _overlap_with_corpus({"own": own_raw, **all_partners}, reserved_corpus, problems)
    _person_ids({"own": own_raw, **all_partners}, problems)

    own = Party(key="own", kind="own", identity=_identity(own_raw), person_id=own_raw.get("personId"),
                language=own_raw.get("language"))
    customers = {key: _party(key, "customer", raw, problems, catalogs) for key, raw in customers_raw.items()
                 if isinstance(raw, dict)}
    suppliers = {key: _party(key, "supplier", raw, problems, catalogs) for key, raw in suppliers_raw.items()
                 if isinstance(raw, dict)}
    names = [p.identity.get("name") for p in (own, *customers.values(), *suppliers.values())]
    for problem in robust_order([n for n in names if isinstance(n, str)]):
        problems.add("řazení osob", problem)

    # ── číselníky, položky, kasy ──
    person_ids = {str(raw.get("personId")) for raw in (own_raw, *all_partners.values()) if isinstance(raw, dict)}
    own_groups = _setup_checks(setup, person_ids, problems, catalogs)
    items = _items(items_raw, problems, catalogs, setup, own_groups)
    registers = _registers(registers_raw, problems, catalogs, setup, items)

    if problems.items:
        raise StoryError(f"{story_dir.name}: " + "; ".join(problems.items))

    return RegisterStory(
        dir=story_dir, name=name, title=title, description=description, anchor=anchor or story_anchor,
        own=own, customers=customers, suppliers=suppliers, items=items, registers=registers, setup=setup,
        verified_at=verified_at,
    )
