"""Stránka s čárovými kódy k příběhu prodejny (#224): jeden soubor HTML bez
vnějších závislostí, čáry jako SVG, tisk na A4 z prohlížeče. Slouží
k vyzkoušení čtečky — ke každé položce s čárovým kódem nese název, cenu
a kód, zvlášť položky bez tlačítka a jeden kód, který sada nezná."""

from __future__ import annotations

from decimal import Decimal
from html import escape

from .catalogs import Catalogs
from .ean import UNKNOWN_SEQUENCE, ean_valid, internal_ean
from .registerstory import RegisterStory
from .story import Item

# Vzory číslic EAN-13 (7 modulů, 1 = čára). Sada L kóduje levou polovinu
# s lichou paritou; sada R je její doplněk, sada G zrcadlo sady R.
_L = ("0001101", "0011001", "0010011", "0111101", "0100011", "0110001", "0101111", "0111011", "0110111", "0001011")
_R = tuple("".join("1" if bit == "0" else "0" for bit in pattern) for pattern in _L)
_G = tuple(pattern[::-1] for pattern in _R)
# První číslice se netiskne čarami — určuje, kterou sadou (L / G) jde
# každá ze šesti číslic levé poloviny.
_PARITY = ("LLLLLL", "LLGLGG", "LLGGLG", "LLGGGL", "LGLLGG", "LGGLLG", "LGGGLL", "LGLGLG", "LGLGGL", "LGGLGL")
_GUARD = "101"
_CENTER = "01010"

MODULES = 95            # čáry a mezery symbolu bez klidových zón
QUIET_LEFT = 11         # klidová zóna vlevo (modulů) — pod ní stojí první číslice
QUIET_RIGHT = 7
MODULE_MM = Decimal("0.40")   # šířka modulu při tisku; jmenovitá je 0,33 mm, zvětšení čtení usnadní
BAR_HEIGHT = 55         # výška čar v modulech
GUARD_EXTRA = 5         # o kolik modulů jsou okrajové a středové čáry delší
DIGITS_HEIGHT = 9       # prostor pro číslice pod čarami

PAGE_FILE = "carove-kody.html"


def ean13_modules(code: str) -> str:
    """95 modulů symbolu EAN-13 jako řetězec `0` / `1` (1 = čára)."""
    if not ean_valid(code):
        raise ValueError(f"{code!r} není platný EAN-13")
    parity = _PARITY[int(code[0])]
    left = "".join((_L if parity[i] == "L" else _G)[int(digit)] for i, digit in enumerate(code[1:7]))
    right = "".join(_R[int(digit)] for digit in code[7:])
    return _GUARD + left + _CENTER + right + _GUARD


def ean13_bars(code: str) -> list[tuple[int, int]]:
    """Čáry symbolu jako (pozice, šířka) v modulech od začátku symbolu."""
    bars: list[tuple[int, int]] = []
    start = None
    for position, module in enumerate(ean13_modules(code) + "0"):
        if module == "1" and start is None:
            start = position
        elif module == "0" and start is not None:
            bars.append((start, position - start))
            start = None
    return bars


def _is_guard(position: int) -> bool:
    return position < 3 or 45 <= position < 50 or position >= 92


def barcode_svg(code: str) -> str:
    """Symbol EAN-13 s číslicemi jako SVG; rozměr v milimetrech, čáry
    obdélníky v jednotkách modulu."""
    width = QUIET_LEFT + MODULES + QUIET_RIGHT
    height = BAR_HEIGHT + DIGITS_HEIGHT
    rects = "".join(
        f'<rect x="{QUIET_LEFT + position}" y="0" width="{bar}" '
        f'height="{BAR_HEIGHT + (GUARD_EXTRA if _is_guard(position) else 0)}"/>'
        for position, bar in ean13_bars(code)
    )
    text_y = BAR_HEIGHT + DIGITS_HEIGHT - 1
    digits = (
        f'<text x="{QUIET_LEFT - 2}" y="{text_y}" text-anchor="end">{code[0]}</text>'
        f'<text x="{QUIET_LEFT + 3 + 21}" y="{text_y}" text-anchor="middle" textLength="38">{code[1:7]}</text>'
        f'<text x="{QUIET_LEFT + 50 + 21}" y="{text_y}" text-anchor="middle" textLength="38">{code[7:]}</text>'
    )
    return (
        f'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 {width} {height}" '
        f'width="{width * MODULE_MM}mm" height="{height * MODULE_MM}mm" role="img" aria-label="EAN {code}">'
        f'<rect width="{width}" height="{height}" fill="#fff"/>'
        f'<g fill="#000" shape-rendering="crispEdges">{rects}</g>'
        f'<g fill="#000" font-family="monospace" font-size="9">{digits}</g>'
        "</svg>"
    )


def _money(amount: Decimal) -> str:
    text = f"{amount:.2f}" if amount != amount.to_integral_value() else f"{amount:.0f}"
    whole, _, fraction = text.partition(".")
    groups = []
    while len(whole) > 3:
        groups.insert(0, whole[-3:])
        whole = whole[:-3]
    groups.insert(0, whole)
    return "\u00a0".join(groups) + (f",{fraction}" if fraction else "") + "\u00a0Kč"


def price_text(item: Item, catalogs: Catalogs) -> str:
    """Cena položky, jak ji drží karta: s DPH, bez DPH, nebo žádná."""
    unit = catalogs.unit_shortcuts.get(item.unit, item.unit)
    per = "" if item.unit == "pcs" else f" / {unit}"
    if item.price_with_vat is not None:
        return _money(item.price_with_vat) + per
    if item.price is not None:
        return _money(item.price) + per + " bez DPH"
    return "cena se zadává na kase"


def _card(title: str, price: str, code_label: str, ean: str) -> str:
    return (
        '<article class="card">'
        f"<h3>{escape(title)}</h3>"
        f'<p class="meta"><span class="price">{escape(price)}</span><span class="code">{escape(code_label)}</span></p>'
        f"{barcode_svg(ean)}"
        "</article>"
    )


def _section(title: str, note: str, cards: list[str]) -> str:
    if not cards:
        return ""
    return f'<section><h2>{escape(title)}</h2><p class="note">{escape(note)}</p><div class="cards">{"".join(cards)}</div></section>'


_STYLE = """
@page { size: A4; margin: 12mm; }
* { box-sizing: border-box; }
html { font-family: system-ui, -apple-system, "Segoe UI", sans-serif; font-size: 10pt; color: #000; background: #fff; }
body { margin: 0 auto; padding: 8mm; max-width: 186mm; }
h1 { font-size: 16pt; margin: 0 0 1mm; }
h2 { font-size: 12pt; margin: 7mm 0 1mm; break-after: avoid; }
p { margin: 0; }
.lead, .note { color: #444; }
.note { margin-bottom: 3mm; break-after: avoid; }
.cards { display: grid; grid-template-columns: repeat(3, 1fr); gap: 4mm; }
.card { display: flex; flex-direction: column; border: 0.2mm solid #999; border-radius: 1.5mm; padding: 3mm 3mm 2mm;
  break-inside: avoid; }
.card h3 { font-size: 10pt; margin: 0 0 1mm; line-height: 1.25; }
.meta { display: flex; justify-content: space-between; gap: 2mm; margin-bottom: 2mm; }
.price { font-weight: 600; }
.code { font-family: ui-monospace, monospace; color: #444; }
svg { display: block; margin: auto auto 0; max-width: 100%; }
@media print { body { padding: 0; max-width: none; } }
""".strip()


def barcode_page(story: RegisterStory, catalogs: Catalogs) -> str:
    """HTML stránky s čárovými kódy položek příběhu, řazené kódem položky."""
    on_buttons = story.button_items()
    with_button: list[str] = []
    without_button: list[str] = []
    for code in sorted(story.items):
        item = story.items[code]
        if item.ean is None:
            continue
        card = _card(item.name, price_text(item, catalogs), code, item.ean)
        (with_button if code in on_buttons else without_button).append(card)
    unknown = [_card("Kód, který sada nezná", "kasa položku nenajde", "—", internal_ean(UNKNOWN_SEQUENCE))]
    sections = "".join((
        _section("Položky s tlačítkem na kase", "Čtečka je přidá na účtenku stejně jako stisk tlačítka.", with_button),
        _section("Položky bez tlačítka", "Na kase je najde jen čtečka nebo hledání — tedy jen kasa se zapnutým hledáním.",
                 without_button),
        _section("Neznámý kód", "Kasa má ohlásit, že položku s tímto kódem nezná, a účtenku nechat beze změny.", unknown),
    ))
    title = f"{story.title} — čárové kódy"
    return (
        "<!DOCTYPE html>\n"
        '<html lang="cs">\n'
        "<!-- Vygenerováno z příběhu demo sady (demo/datasets/build.py) — neupravuj ručně. -->\n"
        "<head>\n"
        '<meta charset="utf-8">\n'
        '<meta name="viewport" content="width=device-width, initial-scale=1">\n'
        f"<title>{escape(title)}</title>\n"
        f"<style>\n{_STYLE}\n</style>\n"
        "</head>\n"
        "<body>\n"
        f"<h1>{escape(title)}</h1>\n"
        f'<p class="lead">{escape(story.own.name)} · kódy EAN-13 z vnitřního rozsahu 20, žádné skutečné zboží. '
        "Vytiskni na A4 ve skutečné velikosti (100 %).</p>\n"
        f"{sections}\n"
        "</body>\n"
        "</html>\n"
    )
