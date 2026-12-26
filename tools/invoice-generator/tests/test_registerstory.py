"""Příběh druhu `register` (#224 U10): prodejna bez dokladů — položky
s cenou a daňovou skupinou, kasy se skupinami a tlačítky. Testy stojí na
vlastní fixtuře `tests/data/register-story`, ne na příběhu v `demo/`."""

from __future__ import annotations

import shutil
import tempfile
import unittest
from datetime import date
from decimal import Decimal
from pathlib import Path

from invoicegen.catalogs import load_catalogs
from invoicegen.datasetio import MODULE_SECTIONS, SECTIONS, SETUP_TABLES
from invoicegen.demo import MANAGED, REGISTER_MANAGED, build_demo_dataset, build_register_files
from invoicegen.dumpshape import item_record, register_record
from invoicegen.jsonc import load_jsonc
from invoicegen.registerstory import load_register_story
from invoicegen.story import KIND_COMPANY, KIND_REGISTER, StoryError, load_story, story_kind
from tests.fixtures import REPO_ROOT

STORY_DIR = Path(__file__).resolve().parent / "data" / "register-story"
COMPANY_STORY_DIR = REPO_ROOT / "demo" / "datasets" / "stories" / "it-servis"
CATALOGS = load_catalogs(REPO_ROOT)
RESERVED_DEMO = load_jsonc(REPO_ROOT / "demo" / "invoices" / "suppliers.jsonc")
RESERVED_CORPUS = load_jsonc(REPO_ROOT / "tests" / "corpus" / "cz" / "identities.jsonc")


def load(story_dir: Path = STORY_DIR, **kwargs):
    return load_register_story(story_dir, CATALOGS, reserved_demo=RESERVED_DEMO, reserved_corpus=RESERVED_CORPUS, **kwargs)


def snapshot(root: Path) -> dict[str, bytes]:
    return {p.relative_to(root).as_posix(): p.read_bytes() for p in sorted(root.rglob("*")) if p.is_file()}


class RegisterStoryLoadTest(unittest.TestCase):
    def test_story_loads(self) -> None:
        story = load()
        self.assertEqual((KIND_REGISTER, "kramek", "Test — Krámek", date(2026, 12, 1)),
                         (story.kind, story.name, story.title, story.anchor))
        self.assertEqual(["F00001", "F00002"], sorted(p.person_id for p in story.parties().values()))
        self.assertEqual({}, story.customers, "odběratelé jsou nepovinní")
        self.assertEqual(["ROHLIK", "KAVA", "SESIT", "OBAL", "NIC"], list(story.items))
        self.assertEqual(sorted(SETUP_TABLES), sorted(story.setup), "chybějící číselníky jsou prázdné tabulky")
        self.assertEqual([], story.setup["bank_accounts"]["rows"])
        self.assertEqual("bank_accounts", story.setup["bank_accounts"]["table"])

    def test_item_carries_one_price_group_and_barcode(self) -> None:
        items = load().items
        kava = items["KAVA"]
        self.assertEqual((None, Decimal("45.50"), "standard", "2000000000015", "604100"),
                         (kava.price, kava.price_with_vat, kava.vat_group, kava.ean, kava.account))
        sesit = items["SESIT"]
        self.assertEqual((Decimal("16"), None, "vlastni", "2000000002507", None),
                         (sesit.price, sesit.price_with_vat, sesit.vat_group, sesit.ean, sesit.account))
        nic = items["NIC"]
        self.assertEqual((None, None, None, None), (nic.price, nic.price_with_vat, nic.vat_group, nic.ean))
        self.assertEqual("accounting", items["OBAL"].kind)

    def test_registers_take_defaults_from_the_table_definition(self) -> None:
        main, stall = load().registers
        self.assertEqual(("HLAVNI", "POK", "confirmed", True, True, True, True, True, "always", 80, True),
                         (main.code, main.cash_desk, main.state, main.pay_cash, main.pay_card, main.show_payment_buttons,
                          main.allow_item_search, main.allow_price_change, main.receipt_print, main.receipt_width, main.open_drawer))
        self.assertEqual(("STANEK", "Jen v sezóně", "draft", True, False, False, False, "onRequest", 58, False),
                         (stall.code, stall.notice, stall.state, stall.pay_cash, stall.pay_card, stall.allow_item_search,
                          stall.allow_price_change, stall.receipt_print, stall.receipt_width, stall.open_drawer))
        self.assertEqual(["Pečivo", "Různé"], [g.name for g in main.groups])
        rohlik, kava = main.groups[0].buttons
        self.assertEqual(("ROHLIK", None, "yellow", "quantity"), (rohlik.item, rohlik.label, rohlik.color, rohlik.ask),
                         "barvu bere tlačítko ze skupiny")
        self.assertEqual(("KAVA", "Espresso", "blue", "none"), (kava.item, kava.label, kava.color, kava.ask),
                         "vlastní barva tlačítka vyhrává")
        obal = main.groups[1].buttons[0]
        self.assertEqual(("OBAL", "gray", "none"), (obal.item, obal.color, obal.ask), "tlačítko jen kódem položky")
        self.assertEqual(frozenset({"ROHLIK", "KAVA", "OBAL"}), load().button_items())

    def test_anchor_argument_overrides_the_story(self) -> None:
        self.assertEqual(date(2027, 1, 2), load(anchor=date(2027, 1, 2)).anchor)

    def test_story_kind_reads_the_story_file(self) -> None:
        self.assertEqual(KIND_REGISTER, story_kind(STORY_DIR))
        self.assertEqual(KIND_COMPANY, story_kind(COMPANY_STORY_DIR), "příběh bez pole kind je firma")

    def test_company_loader_refuses_a_register_story(self) -> None:
        with self.assertRaises(StoryError) as ctx:
            load_story(STORY_DIR, CATALOGS, reserved_demo=RESERVED_DEMO, reserved_corpus=RESERVED_CORPUS)
        self.assertIn("story.kind", str(ctx.exception))


class RegisterStoryValidationTest(unittest.TestCase):
    def setUp(self) -> None:
        self.tmp = tempfile.TemporaryDirectory()
        self.dir = Path(self.tmp.name) / "kramek"
        shutil.copytree(STORY_DIR, self.dir)

    def tearDown(self) -> None:
        self.tmp.cleanup()

    def edit(self, name: str, old: str, new: str, count: int = 1) -> None:
        path = self.dir / name
        text = path.read_text(encoding="utf-8")
        self.assertIn(old, text)
        path.write_text(text.replace(old, new, count), encoding="utf-8")

    def problems(self) -> str:
        with self.assertRaises(StoryError) as ctx:
            load(self.dir)
        return str(ctx.exception)

    def assert_problem(self, fragment: str) -> None:
        self.assertIn(fragment, self.problems())

    def test_untouched_copy_loads(self) -> None:
        self.assertEqual("kramek", load(self.dir).name)

    def test_button_with_unknown_item(self) -> None:
        self.edit("registers.jsonc", '"buttons": ["OBAL"]', '"buttons": ["LIMO"]')
        self.assert_problem("registers.jsonc HLAVNI groups[1].buttons[0]: položka 'LIMO' není v items.jsonc")

    def test_register_with_unknown_cash_desk(self) -> None:
        self.edit("registers.jsonc", '"cashDesk": "STANEK"', '"cashDesk": "TRH"')
        self.assert_problem("TRH")
        self.assertIn("cashDesk", self.problems())

    def test_card_without_terminal(self) -> None:
        self.edit("registers.jsonc", '"allowItemSearch": false,', '"allowItemSearch": false,\n\t\t"payCard": true,')
        self.assert_problem("karta bez terminálu nejde zapnout")

    def test_card_with_terminal_in_draft(self) -> None:
        self.edit("setup/payment_terminals.jsonc", '"is_default": true, "docState": 40', '"is_default": true, "docState": 10')
        self.assert_problem("karta bez terminálu nejde zapnout")

    def test_two_items_with_the_same_barcode(self) -> None:
        self.edit("items.jsonc", '"barcode": 250', '"barcode": 1')
        self.assert_problem("dva stejné čárové kódy")

    def test_barcode_must_be_a_sequence_number(self) -> None:
        self.edit("items.jsonc", '"barcode": 250', '"barcode": "2000000002507"')
        self.assert_problem("barcode")

    def test_barcode_reserved_for_the_unknown_code(self) -> None:
        self.edit("items.jsonc", '"barcode": 250', '"barcode": 9999999999')
        self.assert_problem("vyhrazený pro neznámý kód")

    def test_unknown_vat_group(self) -> None:
        self.edit("items.jsonc", '"vatGroup": "vlastni"', '"vatGroup": "cizi"')
        self.assert_problem("cizi")

    def test_own_vat_group_must_not_reuse_a_base_code(self) -> None:
        self.edit("setup/vat_groups.jsonc", '"code": "vlastni"', '"code": "standard"')
        self.assert_problem("standard")

    def test_group_row_with_unknown_vat_code(self) -> None:
        self.edit("setup/vat_groups_rows.jsonc", '"vat_code": "cz-120"', '"vat_code": "cz-999"')
        self.assert_problem("cz-999")

    def test_terminal_with_unknown_person(self) -> None:
        self.edit("setup/payment_terminals.jsonc", '"partner": "F00002"', '"partner": "F00009"')
        self.assert_problem("F00009")

    def test_terminal_with_unknown_cash_desk(self) -> None:
        self.edit("setup/payment_terminals.jsonc", '"cash_desk": "POK"', '"cash_desk": "TRH"')
        self.assert_problem("TRH")

    def test_item_with_both_prices(self) -> None:
        self.edit("items.jsonc", '"price": 16,', '"price": 16, "priceWithVat": 19.36,')
        self.assert_problem("items.jsonc SESIT: položka drží jednu cenu")

    def test_accounting_item_needs_an_account(self) -> None:
        self.edit("items.jsonc", '"vatGroup": "outOfScope", "account": "379100"', '"vatGroup": "outOfScope"')
        self.assert_problem("OBAL")

    def test_two_registers_with_the_same_code(self) -> None:
        self.edit("registers.jsonc", '"code": "STANEK"', '"code": "HLAVNI"')
        self.assert_problem("HLAVNI")

    def test_register_without_any_payment(self) -> None:
        self.edit("registers.jsonc", '"allowItemSearch": false,', '"allowItemSearch": false,\n\t\t"payCash": false,')
        self.assert_problem("STANEK")

    def test_unknown_button_color(self) -> None:
        self.edit("registers.jsonc", '"color": "blue"', '"color": "ruzova"')
        self.assert_problem("registers.jsonc HLAVNI groups[0].buttons[1]: color musí být z gray, blue")

    def test_story_has_no_period_or_documents(self) -> None:
        self.edit("story.jsonc", '"anchor": "2026-12-01",', '"anchor": "2026-12-01",\n\t"monthsBefore": 3,')
        self.assert_problem("story.monthsBefore")

    def test_story_needs_at_least_one_register(self) -> None:
        (self.dir / "registers.jsonc").write_text("[]\n", encoding="utf-8")
        self.assert_problem("registers.jsonc: musí být neprázdné pole kas")

    def test_missing_registers_file(self) -> None:
        (self.dir / "registers.jsonc").unlink()
        self.assert_problem("registers.jsonc")


class RegisterRecordShapeTest(unittest.TestCase):
    def test_item_record_key_order_follows_the_exporter(self) -> None:
        items = load().items
        self.assertEqual(["format", "formatVersion", "code", "name", "ean", "kind", "salesPriceWithVat", "vatGroup", "unit",
                          "accountingAccount", "status", "applyOptions"], list(item_record(items["KAVA"], CATALOGS)))
        sesit = item_record(items["SESIT"], CATALOGS)
        self.assertEqual(["format", "formatVersion", "code", "name", "ean", "kind", "salesPriceNoVat", "vatGroup", "unit",
                          "status", "applyOptions"], list(sesit))
        self.assertEqual((Decimal("16"), "vlastni", "2000000002507"), (sesit["salesPriceNoVat"], sesit["vatGroup"], sesit["ean"]))
        self.assertEqual(["format", "formatVersion", "code", "name", "kind", "unit", "status", "applyOptions"],
                         list(item_record(items["NIC"], CATALOGS)), "položka bez ceny, skupiny a kódu pole nenese")

    def test_register_record_omits_default_button_values(self) -> None:
        main, stall = load().registers
        record = register_record(main, CATALOGS)
        self.assertEqual(["format", "register", "groups"], list(record))
        self.assertEqual("shpd.dataset.posRegister.v1", record["format"])
        self.assertEqual(["code", "name", "notice", "cashDesk", "state", "sortOrder", "payCash", "payCard", "showPaymentButtons",
                          "allowItemSearch", "allowPriceChange", "receiptPrint", "receiptWidth", "openDrawer"],
                         list(record["register"]))
        self.assertEqual([{"item": "ROHLIK", "color": "yellow", "ask": "quantity"},
                          {"item": "KAVA", "label": "Espresso", "color": "blue"}], record["groups"][0]["buttons"])
        self.assertEqual([{"item": "OBAL"}], record["groups"][1]["buttons"], "šedá a dotaz none se nepíší")
        self.assertEqual([], register_record(stall, CATALOGS)["groups"])


class BuildRegisterDatasetTest(unittest.TestCase):
    def test_files_have_no_documents_and_every_codebook(self) -> None:
        files, counts = build_register_files(load(), CATALOGS)
        self.assertEqual({"setup": 17, "exchangeRates": 0, "persons": 2, "items": 5, "workOrders": 0, "assets": 0, "docs": 0,
                          "bank": 0, "registry": 0, "mail": 0, "posRegisters": 2}, counts)
        self.assertEqual([*SECTIONS, *MODULE_SECTIONS], list(counts), "sekce jádra, pak sekce modulů")
        self.assertEqual({f"setup/{t}.jsonc" for t in SETUP_TABLES}, {k for k in files if k.startswith("setup/")})
        self.assertEqual(["posRegisters/0001-hlavni.jsonc", "posRegisters/0002-stanek.jsonc"],
                         sorted(k for k in files if k.startswith("posRegisters/")))
        self.assertEqual(["items/0001-kava-kava.jsonc", "items/0002-nic-bez-skupiny-i-ceny.jsonc", "items/0003-obal-vratny-obal.jsonc",
                          "items/0004-rohlik-rohlik.jsonc", "items/0005-sesit-sesit.jsonc"],
                         sorted(k for k in files if k.startswith("items/")))
        self.assertFalse([k for k in files if k.split("/")[0] in ("docs", "bank", "mail", "registry", "workOrders", "assets")])

    def test_build_writes_the_set_and_second_run_writes_nothing(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            out = Path(tmp) / "kramek"
            first = build_demo_dataset(STORY_DIR, out, repo_root=REPO_ROOT)
            self.assertIsNone(first.economy)
            self.assertEqual((0, 0), (first.rendered, first.reused), "příběh prodejny nemá PDF")
            self.assertEqual(27, len(first.sync.written))
            files = snapshot(out)
            self.assertEqual(27, len(files))
            self.assertFalse((STORY_DIR / "build-state.json").exists(), "bez PDF není ani stav sestavení")

            manifest = load_jsonc(out / "manifest.jsonc")
            self.assertEqual(["format", "name", "title", "description", "dateMode", "created", "country", "addons", "provision",
                              "counts"], list(manifest))
            self.assertEqual((["economy.pos"], "2026-12-01T00:00:00Z", {"accountingItems": "all"}),
                             (manifest["addons"], manifest["created"], manifest["provision"]))
            settings = load_jsonc(out / "setup" / "settings.jsonc")["rows"]
            self.assertEqual({"key": "app.name", "value": "Testovací Krámek Vzorek s.r.o."}, settings[0])
            terminal = load_jsonc(out / "setup" / "payment_terminals.jsonc")["rows"][0]
            self.assertEqual(("POK", "F00002"), (terminal["cash_desk"], terminal["partner"]))
            self.assertEqual([], load_jsonc(out / "setup" / "doc_kinds.jsonc")["rows"])
            for name in REGISTER_MANAGED:
                if name not in ("workOrders", "assets", "docs", "bank", "registry", "mail"):
                    self.assertTrue((out / name).exists(), name)

            second = build_demo_dataset(STORY_DIR, out, repo_root=REPO_ROOT)
            self.assertEqual(((), ()), (second.sync.written, second.sync.removed))
            self.assertEqual(files, snapshot(out), "druhý běh = stejné bajty")

    def test_anchor_moves_only_the_manifest(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            build_demo_dataset(STORY_DIR, Path(tmp) / "a", repo_root=REPO_ROOT)
            build_demo_dataset(STORY_DIR, Path(tmp) / "b", repo_root=REPO_ROOT, anchor=date(2027, 1, 2))
            a, b = snapshot(Path(tmp) / "a"), snapshot(Path(tmp) / "b")
            self.assertEqual(["manifest.jsonc"], [k for k in a if a[k] != b[k]])
            self.assertEqual("2027-01-02T00:00:00Z", load_jsonc(Path(tmp) / "b" / "manifest.jsonc")["created"])

    def test_company_story_does_not_manage_module_sections(self) -> None:
        self.assertNotIn("posRegisters", MANAGED, "sada firmy se s druhem register nemění")
        self.assertIn("posRegisters", REGISTER_MANAGED)


if __name__ == "__main__":
    unittest.main()
