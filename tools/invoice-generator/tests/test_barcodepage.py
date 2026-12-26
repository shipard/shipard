"""Stránka s čárovými kódy (#224): kódování EAN-13 do čar a obsah stránky."""

from __future__ import annotations

import re
import tempfile
import unittest
from decimal import Decimal
from pathlib import Path

from invoicegen.barcodepage import (
    MODULES, PAGE_FILE, QUIET_LEFT, QUIET_RIGHT, barcode_page, barcode_svg, ean13_bars, ean13_modules, price_text,
)
from invoicegen.catalogs import load_catalogs
from invoicegen.demo import build_demo_dataset
from invoicegen.ean import UNKNOWN_SEQUENCE, internal_ean
from invoicegen.jsonc import load_jsonc
from invoicegen.registerstory import load_register_story
from tests.fixtures import REPO_ROOT

STORY_DIR = Path(__file__).resolve().parent / "data" / "register-story"
CATALOGS = load_catalogs(REPO_ROOT)

# Známý vzor: 5901234123457 rozepsaný ručně podle tabulek EAN-13. První
# číslice 5 dává levé polovině sady L G G L L G.
KNOWN_CODE = "5901234123457"
KNOWN_MODULES = (
    "101"
    "0001011" "0100111" "0110011" "0010011" "0111101" "0011101"   # 9 L, 0 G, 1 G, 2 L, 3 L, 4 G
    "01010"
    "1100110" "1101100" "1000010" "1011100" "1001110" "1000100"   # 1 2 3 4 5 7 v sadě R
    "101"
)
# Čáry téhož kódu jako (pozice, šířka) v modulech.
KNOWN_BARS = [
    (0, 1), (2, 1),
    (6, 1), (8, 2), (11, 1), (14, 3), (18, 2), (22, 2), (26, 1), (29, 2), (32, 4), (37, 1), (40, 3), (44, 1),
    (46, 1), (48, 1),
    (50, 2), (54, 2), (57, 2), (60, 2), (64, 1), (69, 1), (71, 1), (73, 3), (78, 1), (81, 3), (85, 1), (89, 1),
    (92, 1), (94, 1),
]


def story():
    return load_register_story(
        STORY_DIR, CATALOGS,
        reserved_demo=load_jsonc(REPO_ROOT / "demo" / "invoices" / "suppliers.jsonc"),
        reserved_corpus=load_jsonc(REPO_ROOT / "tests" / "corpus" / "cz" / "identities.jsonc"),
    )


class Ean13EncodingTest(unittest.TestCase):
    def test_known_code_gives_the_known_pattern(self) -> None:
        self.assertEqual(KNOWN_MODULES, ean13_modules(KNOWN_CODE))

    def test_bar_widths_of_the_known_code(self) -> None:
        self.assertEqual(KNOWN_BARS, ean13_bars(KNOWN_CODE))

    def test_symbol_structure_holds_for_internal_codes(self) -> None:
        for sequence in (1, 2, 24, 250, 987654321, UNKNOWN_SEQUENCE):
            code = internal_ean(sequence)
            modules = ean13_modules(code)
            self.assertEqual(MODULES, len(modules))
            self.assertEqual(("101", "01010", "101"), (modules[:3], modules[45:50], modules[92:]), code)
            for index in range(12):
                digit = modules[3 + index * 7:10 + index * 7] if index < 6 else modules[50 + (index - 6) * 7:57 + (index - 6) * 7]
                # Každá číslice má dvě čáry a dvě mezery; levá začíná mezerou, pravá čarou.
                self.assertEqual(2, len(re.findall(r"1+", digit)), (code, index))
                self.assertEqual("0" if index < 6 else "1", digit[0])
            bars = ean13_bars(code)
            self.assertEqual(30, len(bars), code)
            self.assertTrue(all(1 <= width <= 4 for _, width in bars))
            self.assertEqual(sum(width for _, width in bars), modules.count("1"))

    def test_first_digit_two_uses_its_parity(self) -> None:
        # Vnitřní rozsah začíná dvojkou: levá polovina jde sadami L L G G L G.
        modules = ean13_modules(internal_ean(1))          # 2 000000 000015
        left = [modules[3 + i * 7:10 + i * 7] for i in range(6)]
        self.assertEqual(["0001101", "0001101", "0100111", "0100111", "0001101", "0100111"], left)

    def test_invalid_code_is_refused(self) -> None:
        for code in ("5901234123458", "590123412345", "59012341234571", "59O1234123457"):
            with self.assertRaises(ValueError):
                ean13_modules(code)


class BarcodeSvgTest(unittest.TestCase):
    def test_svg_draws_the_bars_inside_quiet_zones(self) -> None:
        svg = barcode_svg(KNOWN_CODE)
        width = QUIET_LEFT + MODULES + QUIET_RIGHT
        self.assertIn(f'viewBox="0 0 {width} 64"', svg)
        self.assertIn('width="45.20mm"', svg, "113 modulů po 0,4 mm")
        bars = [(int(x), int(w)) for x, w in re.findall(r'<rect x="(\d+)" y="0" width="(\d+)"', svg)]
        self.assertEqual([(QUIET_LEFT + position, bar) for position, bar in KNOWN_BARS], bars)
        heights = [int(h) for h in re.findall(r'<rect x="\d+" y="0" width="\d+" height="(\d+)"', svg)]
        self.assertEqual([60, 60], heights[:2], "okrajové čáry jsou delší")
        self.assertEqual([60, 60], heights[14:16], "středové čáry jsou delší")
        self.assertEqual(55, heights[2])
        self.assertEqual(["5", "901234", "123457"], re.findall(r"<text[^>]*>(\d+)</text>", svg))
        self.assertIn('aria-label="EAN 5901234123457"', svg)


class BarcodePageTest(unittest.TestCase):
    def test_page_lists_items_with_a_barcode_by_button(self) -> None:
        page = barcode_page(story(), CATALOGS)
        sections = re.split(r"<section>", page)[1:]
        self.assertEqual(["Položky s tlačítkem na kase", "Položky bez tlačítka", "Neznámý kód"],
                         [re.search(r"<h2>([^<]+)</h2>", s).group(1) for s in sections])
        codes = [re.findall(r'aria-label="EAN (\d{13})"', s) for s in sections]
        self.assertEqual([["2000000000015"], ["2000000002507"], [internal_ean(UNKNOWN_SEQUENCE)]], codes)
        self.assertIn("<h3>Káva</h3>", sections[0])
        self.assertIn('<span class="price">45,50\u00a0Kč</span><span class="code">KAVA</span>', sections[0])
        self.assertIn('<span class="price">16\u00a0Kč bez DPH</span><span class="code">SESIT</span>', sections[1])
        self.assertNotIn("Rohlík", page, "položka bez čárového kódu na stránce není")

    def test_page_is_one_file_without_outside_references(self) -> None:
        page = barcode_page(story(), CATALOGS)
        self.assertTrue(page.startswith("<!DOCTYPE html>\n"))
        self.assertEqual([], re.findall(r'(?:src|href)="', page))
        self.assertEqual({"http://www.w3.org/2000/svg"}, set(re.findall(r'https?://[^"\s<]+', page)), "jen jmenný prostor SVG")
        self.assertNotIn("<script", page)
        self.assertIn("@page { size: A4;", page)
        self.assertEqual(page, barcode_page(story(), CATALOGS), "stejný příběh = stejné bajty")

    def test_names_are_escaped(self) -> None:
        loaded = story()
        item = loaded.items["KAVA"]
        object.__setattr__(item, "name", 'Káva <b>"silná"</b> & mléko')
        page = barcode_page(loaded, CATALOGS)
        self.assertIn("<h3>Káva &lt;b&gt;&quot;silná&quot;&lt;/b&gt; &amp; mléko</h3>", page)

    def test_price_text_follows_the_card(self) -> None:
        items = story().items
        self.assertEqual("45,50\u00a0Kč", price_text(items["KAVA"], CATALOGS))
        self.assertEqual("16\u00a0Kč bez DPH", price_text(items["SESIT"], CATALOGS))
        self.assertEqual("cena se zadává na kase", price_text(items["NIC"], CATALOGS))
        object.__setattr__(items["NIC"], "price_with_vat", Decimal("1219.9"))
        self.assertEqual("1\u00a0219,90\u00a0Kč / kg", price_text(items["NIC"], CATALOGS), "cena za jednotku jinou než kus")


class BarcodePageBuildTest(unittest.TestCase):
    def test_build_writes_the_page_only_when_asked_and_changed(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            out = Path(tmp) / "kramek"
            page = Path(tmp) / PAGE_FILE
            without = build_demo_dataset(STORY_DIR, out, repo_root=REPO_ROOT)
            self.assertEqual((None, False), (without.barcode_page, without.barcode_page_written))
            self.assertFalse((STORY_DIR / PAGE_FILE).exists(), "bez cesty se stránka nepíše")

            first = build_demo_dataset(STORY_DIR, out, repo_root=REPO_ROOT, barcode_page_path=page)
            self.assertEqual((page, True), (first.barcode_page, first.barcode_page_written))
            self.assertEqual(barcode_page(first.story, CATALOGS), page.read_text(encoding="utf-8"))
            self.assertFalse((out / PAGE_FILE).exists(), "stránka není součást sady")

            stamp = page.stat().st_mtime_ns
            second = build_demo_dataset(STORY_DIR, out, repo_root=REPO_ROOT, barcode_page_path=page)
            self.assertFalse(second.barcode_page_written)
            self.assertEqual(stamp, page.stat().st_mtime_ns, "druhý běh soubor nepřepíše")

    def test_company_story_has_no_page(self) -> None:
        from invoicegen.story import KIND_COMPANY, story_kind
        self.assertEqual(KIND_COMPANY, story_kind(REPO_ROOT / "demo" / "datasets" / "stories" / "it-servis"))
        self.assertFalse((REPO_ROOT / "demo" / "datasets" / "stories" / "it-servis" / PAGE_FILE).exists())


if __name__ == "__main__":
    unittest.main()
