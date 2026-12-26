"""Demo sada „Prodejna“ (#224 U10–U17): příběh v `demo/datasets/stories/prodejna`
nese, co má sada ukázat, a sada v repozitáři je přesně to, co z něj generátor
sestaví."""

from __future__ import annotations

import re
import tempfile
import unittest
from datetime import date
from pathlib import Path

from invoicegen.barcodepage import PAGE_FILE, barcode_page
from invoicegen.catalogs import load_catalogs
from invoicegen.demo import build_demo_dataset
from invoicegen.ean import UNKNOWN_SEQUENCE, ean_valid, internal_ean
from invoicegen.jsonc import load_jsonc
from invoicegen.registerstory import load_register_story
from tests.fixtures import REPO_ROOT

STORY_DIR = REPO_ROOT / "demo" / "datasets" / "stories" / "prodejna"
DATASET_DIR = REPO_ROOT / "demo" / "datasets" / "prodejna"
CATALOGS = load_catalogs(REPO_ROOT)

# Den před změnou kódu vlastní skupiny a den po ní (U13).
BEFORE = date(2026, 12, 31)
AFTER = date(2027, 1, 2)


def snapshot(root: Path) -> dict[str, bytes]:
    return {p.relative_to(root).as_posix(): p.read_bytes() for p in sorted(root.rglob("*")) if p.is_file()}


def code_on(rows: list[dict], group: str, day: date) -> str | None:
    for row in rows:
        if row["vat_group"] != group:
            continue
        starts = date.fromisoformat(row["valid_from"])
        ends = date.fromisoformat(row["valid_to"]) if row["valid_to"] else None
        if starts <= day and (ends is None or day <= ends):
            return row["vat_code"]
    return None


class ProdejnaStoryTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls) -> None:
        cls.story = load_register_story(
            STORY_DIR, CATALOGS,
            reserved_demo=load_jsonc(REPO_ROOT / "demo" / "invoices" / "suppliers.jsonc"),
            reserved_corpus=load_jsonc(REPO_ROOT / "tests" / "corpus" / "cz" / "identities.jsonc"),
        )

    def test_identities_are_made_up_and_verified(self) -> None:
        story = self.story
        self.assertEqual("prodejna", story.name)
        self.assertIsNotNone(story.verified_at, "identity ověřené v registrech (--verify-identities)")
        self.assertEqual(1, len(story.customers), "jeden odběratel pro fakturu (U15)")
        self.assertEqual(1, len(story.suppliers), "provozovatel terminálu (U15)")
        for party in story.parties().values():
            self.assertTrue(party.email.endswith(".example"), party.email)

    def test_items_cover_what_the_set_should_show(self) -> None:
        items = self.story.items
        on_buttons = self.story.button_items()
        self.assertGreaterEqual(len(items), 40)
        self.assertGreaterEqual(len([c for c in items if c not in on_buttons]), 10, "položky jen pro hledání a čtečku")
        with_barcode = [i for i in items.values() if i.ean is not None]
        self.assertGreaterEqual(len(with_barcode), 20)
        self.assertTrue(all(i.ean.startswith("20") and ean_valid(i.ean) for i in with_barcode), "vnitřní rozsah (U12)")
        self.assertEqual(["NOVINKA"], [c for c, i in items.items() if i.vat_group is None and i.price is None
                                       and i.price_with_vat is None], "jedna položka bez skupiny i ceny")
        self.assertEqual({"standard", "reduced", "exemptWithCredit", "outOfScope", "ukazka-zmena"},
                         {i.vat_group for i in items.values() if i.vat_group is not None})
        self.assertEqual(["SESIT"], [c for c, i in items.items() if i.price is not None], "cena jen bez DPH")
        self.assertEqual({"kg", "pcs"}, {i.unit for i in items.values()})
        self.assertEqual(["OBAL"], [c for c, i in items.items() if i.kind == "accounting"], "vratný obal se účtuje na svůj účet")
        self.assertEqual(("379100", "outOfScope"), (items["OBAL"].account, items["OBAL"].vat_group))
        self.assertTrue(any(len(i.name) > 40 for i in items.values()), "dlouhý název s kratším textem tlačítka")

    def test_registers_follow_the_assignment(self) -> None:
        main, stall = self.story.registers
        self.assertEqual(("HLAVNI", "POK", True, True, "always", 80, True, True, True),
                         (main.code, main.cash_desk, main.pay_cash, main.pay_card, main.receipt_print, main.receipt_width,
                          main.allow_item_search, main.allow_price_change, main.open_drawer))
        self.assertEqual(("STANEK", "STANEK", True, False, "onRequest", 58, False, False, False),
                         (stall.code, stall.cash_desk, stall.pay_cash, stall.pay_card, stall.receipt_print,
                          stall.receipt_width, stall.allow_item_search, stall.allow_price_change, stall.open_drawer))
        self.assertEqual(["Pečivo", "Nápoje", "Potraviny", "Ostatní", "Různé"], [g.name for g in main.groups])
        self.assertEqual(2, len(stall.groups))
        self.assertTrue(stall.button_items() & main.button_items(), "část stejných položek na obou kasách")
        buttons = [b for g in main.groups for b in g.buttons]
        self.assertEqual(set(CATALOGS.pos.button_colors), {b.color for b in buttons}, "celá paleta barev")
        self.assertEqual({"none", "quantity", "price"}, {b.ask for b in buttons})
        self.assertTrue(any(b.label is not None for b in buttons))
        terminals = self.story.setup["payment_terminals"]["rows"]
        self.assertEqual([("POK", True, 40)], [(t["cash_desk"], t["is_default"], t["docState"]) for t in terminals],
                         "terminál jen u hlavní pokladny (U14)")

    def test_one_button_is_unsellable_on_purpose(self) -> None:
        # U16: tlačítko bez dotazu na cenu u položky bez ceny — nahrání na ně upozorní.
        items = self.story.items
        unsellable = [(r.code, b.item) for r in self.story.registers for g in r.groups for b in g.buttons
                      if b.ask != "price" and items[b.item].price is None and items[b.item].price_with_vat is None]
        self.assertEqual([("HLAVNI", "SEZONA")], unsellable)
        for register in self.story.registers:
            for item in register.button_items():
                self.assertIsNotNone(items[item].vat_group, f"{item}: tlačítko položky bez daňové skupiny nejde prodat")

    def test_own_group_changes_its_code_at_new_year(self) -> None:
        groups = self.story.setup["vat_groups"]["rows"]
        self.assertEqual(["ukazka-zmena"], [g["code"] for g in groups])
        for text in (groups[0]["name"], groups[0]["notice"]):
            self.assertNotRegex(text.lower(), r"zákon|§|novel", "skupina nesmí vypadat jako výklad zákona (U13)")
        rows = self.story.setup["vat_groups_rows"]["rows"]
        self.assertEqual(("cz-121", "cz-120"), (code_on(rows, "ukazka-zmena", BEFORE), code_on(rows, "ukazka-zmena", AFTER)))

    def test_after_new_year_the_register_sells_at_the_same_prices(self) -> None:
        # Pevný den po 1. 1. 2027: vlastní skupina má kód i potom a položka,
        # které se kód mění, drží cenu s DPH — na kase se tedy nezmění.
        rows = self.story.setup["vat_groups_rows"]["rows"]
        own = {g["code"] for g in self.story.setup["vat_groups"]["rows"]}
        changing = {g for g in own if code_on(rows, g, BEFORE) != code_on(rows, g, AFTER)}
        self.assertEqual({"ukazka-zmena"}, changing)
        for group in own:
            self.assertIsNotNone(code_on(rows, group, AFTER), f"{group}: bez kódu po Novém roce by položka nešla prodat")
        in_changing = [i for i in self.story.items.values() if i.vat_group in changing]
        self.assertEqual(["SIRUP"], [i.code for i in in_changing])
        for item in in_changing:
            self.assertIsNotNone(item.price_with_vat, f"{item.code}: cena bez DPH by se změnou kódu zdražila")
            self.assertIn(item.code, self.story.button_items())


class ProdejnaDatasetTest(unittest.TestCase):
    def test_committed_set_is_what_the_story_builds(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            out = Path(tmp) / "prodejna"
            summary = build_demo_dataset(STORY_DIR, out, repo_root=REPO_ROOT)
            self.assertEqual({"setup": 17, "exchangeRates": 0, "persons": 3, "items": 40, "workOrders": 0, "assets": 0,
                              "docs": 0, "bank": 0, "registry": 0, "mail": 0, "posRegisters": 2}, summary.counts)
            built, committed = snapshot(out), snapshot(DATASET_DIR)
            self.assertEqual(sorted(built), sorted(committed))
            self.assertEqual([], [name for name in built if built[name] != committed[name]],
                             "sada se liší od příběhu — spusť demo/datasets/build.py --story prodejna")

    def test_committed_barcode_page_is_what_the_story_builds(self) -> None:
        story = load_register_story(
            STORY_DIR, CATALOGS,
            reserved_demo=load_jsonc(REPO_ROOT / "demo" / "invoices" / "suppliers.jsonc"),
            reserved_corpus=load_jsonc(REPO_ROOT / "tests" / "corpus" / "cz" / "identities.jsonc"),
        )
        page = (STORY_DIR / PAGE_FILE).read_text(encoding="utf-8")
        self.assertEqual(barcode_page(story, CATALOGS), page,
                         "stránka se liší od příběhu — spusť demo/datasets/build.py --story prodejna")
        codes = re.findall(r'aria-label="EAN (\d{13})"', page)
        self.assertEqual(sorted(i.ean for i in story.items.values() if i.ean) + [internal_ean(UNKNOWN_SEQUENCE)],
                         sorted(codes[:-1]) + codes[-1:], "každá položka s kódem jednou, neznámý kód poslední")
        self.assertNotIn(codes[-1], {i.ean for i in story.items.values()})
        self.assertFalse((DATASET_DIR / PAGE_FILE).exists(), "stránka patří k příběhu, sada je shodná s exportem")

    def test_manifest_names_the_addon(self) -> None:
        manifest = load_jsonc(DATASET_DIR / "manifest.jsonc")
        self.assertEqual((["economy.pos"], "cz", {"accountingItems": "all"}),
                         (manifest["addons"], manifest["country"], manifest["provision"]))


if __name__ == "__main__":
    unittest.main()
