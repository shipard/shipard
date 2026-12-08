"""Testy scripts/check-sensitive.py — kontrola zadaných souborů.

Spuštění:
    python3 -m unittest discover -s scripts/tests

Termíny z `.git/sensitive-terms` test nečte — předává vlastní soubor.
"""

from __future__ import annotations

import contextlib
import importlib.util
import io
import tempfile
import unittest
from pathlib import Path

SCRIPT = Path(__file__).resolve().parent.parent / "check-sensitive.py"

_spec = importlib.util.spec_from_file_location("check_sensitive", SCRIPT)
check_sensitive = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(check_sensitive)

# ID se skládá až za běhu — literál by při commitu zachytil sám skript.
REAL_LIKE_ID = "-".join(["k7q2", "m9x4", "p3w8", "z6r1"])
ALLOWED_ID = "a3f2-b8c1-d4e7-f9a0"


class CheckSensitivePathsTest(unittest.TestCase):
    def setUp(self) -> None:
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.dir = Path(tmp.name)
        self.terms = self.dir / "terms"
        self.terms.write_text("# komentář\nTajná Firma\n", encoding="utf-8")

    def write(self, name: str, text: str) -> str:
        path = self.dir / name
        path.write_text(text, encoding="utf-8")
        return str(path)

    def run_script(self, *argv: str) -> tuple[int, str]:
        err = io.StringIO()
        with contextlib.redirect_stderr(err), \
                contextlib.redirect_stdout(io.StringIO()):
            try:
                code = check_sensitive.main(list(argv), terms_file=self.terms)
            except SystemExit as e:  # chyba použití z argparse
                code = e.code
        return code, err.getvalue()

    def test_data_source_id_is_reported_with_given_path(self) -> None:
        path = self.write("komentar.md", f"úvod\nzdroj {REAL_LIKE_ID} má chybu\n")
        code, err = self.run_script(path)
        self.assertEqual(1, code)
        self.assertIn(f"{path}:2: ", err)
        self.assertIn(REAL_LIKE_ID, err)

    def test_clean_file_passes(self) -> None:
        code, err = self.run_script(self.write("ok.md", "nic citlivého\n"))
        self.assertEqual(0, code)
        self.assertEqual("", err)

    def test_allowed_placeholder_passes(self) -> None:
        code, _ = self.run_script(self.write("ok.md", f"příklad {ALLOWED_ID}\n"))
        self.assertEqual(0, code)

    def test_custom_term_is_reported(self) -> None:
        path = self.write("x.md", "faktura pro tajná firma s.r.o.\n")
        code, err = self.run_script(path)
        self.assertEqual(1, code)
        self.assertIn(f"{path}:1: ", err)
        self.assertIn("Tajná Firma", err)

    def test_given_file_is_checked_regardless_of_suffix(self) -> None:
        path = self.write("body.xyz", f"{REAL_LIKE_ID}\n")
        code, _ = self.run_script(path)
        self.assertEqual(1, code)

    def test_missing_path_is_an_error(self) -> None:
        missing = str(self.dir / "neni.md")
        code, err = self.run_script(missing)
        self.assertEqual(2, code)
        self.assertIn(missing, err)

    def test_directory_is_an_error(self) -> None:
        code, err = self.run_script(str(self.dir))
        self.assertEqual(2, code)
        self.assertIn(str(self.dir), err)

    def test_missing_path_wins_over_finding_but_finding_is_printed(self) -> None:
        path = self.write("x.md", f"{REAL_LIKE_ID}\n")
        code, err = self.run_script(path, str(self.dir / "neni.md"))
        self.assertEqual(2, code)
        self.assertIn(REAL_LIKE_ID, err)

    def test_path_with_all_is_a_usage_error(self) -> None:
        code, err = self.run_script("--all", self.write("ok.md", "text\n"))
        self.assertEqual(2, code)
        self.assertIn("--all", err)

    def test_unknown_option_is_a_usage_error(self) -> None:
        code, _ = self.run_script("--vsechno")
        self.assertEqual(2, code)


if __name__ == "__main__":
    unittest.main()
