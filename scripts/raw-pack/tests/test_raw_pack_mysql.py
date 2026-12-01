"""Testy čistých funkcí baliče (bez databáze): `python3 -m unittest` z adresáře
`scripts/raw-pack`. Dump proti skutečné databázi ověřuje integrační test
`tests/Integration/Imports/RawPackScriptTest.php`."""

from __future__ import annotations

import importlib.util
import json
import os
import sys
import tempfile
import unittest
from pathlib import Path

SCRIPT = Path(__file__).resolve().parent.parent / "raw-pack-mysql.py"
# Sdílená sada názvů — nad stejnou běží i test pravidla v PHP.
SECRET_LIKE_FIXTURE = SCRIPT.parents[2] / "tests" / "Fixtures" / "raw" / "secret-like-columns.json"
spec = importlib.util.spec_from_file_location("raw_pack_mysql", SCRIPT)
pack = importlib.util.module_from_spec(spec)
sys.modules["raw_pack_mysql"] = pack
spec.loader.exec_module(pack)


class LikePatternTest(unittest.TestCase):
    def matches(self, pattern: str, name: str) -> bool:
        return pack.like_to_regex(pattern).fullmatch(name) is not None

    def test_percent_matches_anything(self):
        self.assertTrue(self.matches("log%", "log"))
        self.assertTrue(self.matches("log%", "log_2026"))
        self.assertFalse(self.matches("log%", "catalog"))
        self.assertTrue(self.matches("%cache%", "my_cache_data"))

    def test_underscore_matches_one_character(self):
        self.assertTrue(self.matches("t_", "t1"))
        self.assertFalse(self.matches("t_", "t"))
        self.assertFalse(self.matches("t_", "t12"))

    def test_backslash_makes_wildcards_literal(self):
        self.assertTrue(self.matches(r"%\_log", "events_log"))
        self.assertFalse(self.matches(r"%\_log", "catalog"))
        self.assertTrue(self.matches(r"100\%", "100%"))
        self.assertFalse(self.matches(r"100\%", "1000"))

    def test_regex_characters_are_literal(self):
        self.assertTrue(self.matches("a.b", "a.b"))
        self.assertFalse(self.matches("a.b", "axb"))
        self.assertTrue(self.matches("x(1)%", "x(1)_y"))

    def test_case_is_ignored(self):
        self.assertTrue(self.matches("LOG%", "log_a"))


class SelectTablesTest(unittest.TestCase):
    def test_exact_names_and_patterns_are_left_out(self):
        profile = {"name": "p", "excludeTables": ["sessions"], "excludeTablePatterns": [r"%\_log", "cache%"]}
        included, excluded = pack.select_tables(
            ["cache_x", "catalog", "events_log", "items", "sessions", "sessions2"], profile,
        )
        self.assertEqual(included, ["catalog", "items", "sessions2"])
        self.assertEqual(excluded, ["cache_x", "events_log", "sessions"])

    def test_exact_name_is_case_sensitive(self):
        included, excluded = pack.select_tables(["Sessions"], {"name": "p", "excludeTables": ["sessions"], "excludeTablePatterns": []})
        self.assertEqual((included, excluded), (["Sessions"], []))


class ProfileTest(unittest.TestCase):
    def load(self, data) -> dict:
        with tempfile.NamedTemporaryFile("w", suffix=".json", delete=False) as f:
            f.write(data if isinstance(data, str) else json.dumps(data))
        self.addCleanup(os.unlink, f.name)
        return pack.load_profile(f.name)

    def test_lists_are_optional(self):
        self.assertEqual(
            self.load({"name": "x"}),
            {"name": "x", "excludeTables": [], "excludeTablePatterns": [], "redactColumns": {}},
        )

    def test_example_profile_is_valid(self):
        profile = pack.load_profile(str(SCRIPT.parent / "profile.example.json"))
        self.assertEqual(profile["name"], "example")
        included, excluded = pack.select_tables(["orders", "audit_log", "cache_pages", "catalog"], profile)
        self.assertEqual(included, ["orders", "catalog"])
        self.assertEqual(excluded, ["audit_log", "cache_pages"])
        self.assertEqual(profile["redactColumns"]["registrations"], ["cert_password"])

    def test_redact_columns_are_read(self):
        profile = self.load({"name": "x", "redactColumns": {"accounts": ["api_token", "pin"], "users": ["note"]}})
        self.assertEqual(profile["redactColumns"], {"accounts": ["api_token", "pin"], "users": ["note"]})
        self.assertEqual(self.load({"name": "x", "redactColumns": {}})["redactColumns"], {})

    def test_invalid_redact_columns(self):
        for value in (
            ["accounts"], "accounts", None, 1,
            {"accounts": "api_token"}, {"accounts": []}, {"accounts": [""]}, {"accounts": [1]},
            {"accounts": ["a", "a"]}, {"": ["a"]}, {"accounts": {"api_token": True}},
        ):
            with self.assertRaises(pack.PackError, msg=repr(value)):
                self.load({"name": "x", "redactColumns": value})

    def test_invalid_profiles(self):
        for data in ("{broken", [1], {}, {"name": ""}, {"name": "x", "excludeTables": "a"}, {"name": "x", "excludeTablePatterns": [1]}):
            with self.assertRaises(pack.PackError, msg=repr(data)):
                self.load(data)

    def test_missing_file(self):
        with self.assertRaises(pack.PackError):
            pack.load_profile("/nonexistent/profile.json")


class RedactColumnsTest(unittest.TestCase):
    COLUMNS = {
        "accounts": ["id", "name", "api_token", "cert_password", "web_secret"],
        "users": ["id", "login", "pwd_hash", "Salt"],
        "items": ["id", "name"],
        "sessions": ["id", "token"],
    }

    def test_only_existing_columns_of_dumped_tables_are_kept(self):
        redact = {
            "accounts": ["api_token", "gone", "cert_password"],
            "sessions": ["token"],
            "ghost": ["password"],
            "users": ["missing"],
        }
        resolved, warnings = pack.resolve_redact_columns(redact, ["accounts", "items", "users"], ["sessions"], self.COLUMNS)

        self.assertEqual(resolved, {"accounts": ["api_token", "cert_password"]})
        self.assertEqual(len(warnings), 4)
        text = "\n".join(warnings)
        self.assertIn("'accounts.gone' does not exist", text)
        self.assertIn("'sessions' is left out of the dump by the profile", text)
        self.assertIn("'ghost' is not a table of the database", text)
        self.assertIn("'users.missing' does not exist", text)

    def test_names_are_exact(self):
        resolved, warnings = pack.resolve_redact_columns(
            {"Accounts": ["api_token"], "users": ["salt"]}, ["accounts", "users"], [], self.COLUMNS,
        )
        self.assertEqual(resolved, {})
        self.assertEqual(len(warnings), 2)

    def test_nothing_to_redact(self):
        self.assertEqual(pack.resolve_redact_columns({}, ["items"], [], self.COLUMNS), ({}, []))


class SecretLikeTest(unittest.TestCase):
    def test_rule_matches_the_shared_fixture(self):
        names = json.loads(SECRET_LIKE_FIXTURE.read_text(encoding="utf-8"))
        self.assertGreater(len(names), 20)
        for name, expected in names.items():
            self.assertIs(pack.is_secret_like(name), expected, name)

    def test_every_part_of_the_rule_is_in_the_fixture(self):
        names = json.loads(SECRET_LIKE_FIXTURE.read_text(encoding="utf-8"))
        for part in pack.SECRET_LIKE_PARTS:
            self.assertTrue(any(expected and part in name.lower() for name, expected in names.items()), part)

    def test_redacted_and_left_out_columns_are_not_reported(self):
        columns = RedactColumnsTest.COLUMNS
        found = pack.secret_like_columns(["accounts", "items", "users"], columns, {"accounts": ["api_token", "cert_password"]})
        # `sessions` v dumpu není; `items` nic podezřelého nemá.
        self.assertEqual(found, {"accounts": ["web_secret"], "users": ["pwd_hash", "Salt"]})
        self.assertEqual(pack.count_columns(found), 3)
        self.assertEqual(pack.qualified(found), ["accounts.web_secret", "users.pwd_hash", "users.Salt"])

    def test_fully_covered_database_reports_nothing(self):
        columns = {"accounts": ["id", "api_token"]}
        self.assertEqual(pack.secret_like_columns(["accounts"], columns, {"accounts": ["api_token"]}), {})


class BatchOutputTest(unittest.TestCase):
    def test_unescape(self):
        self.assertEqual(pack.unescape_batch("plain"), "plain")
        self.assertEqual(pack.unescape_batch(r"a\tb"), "a\tb")
        self.assertEqual(pack.unescape_batch(r"a\\b"), "a\\b")
        self.assertEqual(pack.unescape_batch(r"a\nb"), "a\nb")


class DumpTest(unittest.TestCase):
    def test_complete_dump_ends_with_marker(self):
        self.assertTrue(pack.dump_is_complete(b"INSERT ...;\n-- Dump completed on 2026-11-29 10:00:00\n"))
        self.assertTrue(pack.dump_is_complete(b"x\n-- Dump completed\n\n\n"))

    def test_interrupted_dump_is_not_complete(self):
        self.assertFalse(pack.dump_is_complete(b""))
        self.assertFalse(pack.dump_is_complete(b"INSERT INTO `t` VALUES (1"))
        self.assertFalse(pack.dump_is_complete(b"-- Dump completed on x\nINSERT INTO `t` VALUES (1);\n"))

    def test_argv_has_no_databases_switch_and_keeps_tables_last(self):
        argv = pack.dump_argv("/usr/bin/mariadb-dump", True, "/tmp/x.cnf", "shop", ["a", "b"])
        self.assertEqual(argv[1], "--defaults-file=/tmp/x.cnf", "option file must be the first switch")
        self.assertEqual(argv[-4:], ["--", "shop", "a", "b"])
        for switch in ("--single-transaction", "--quick", "--skip-lock-tables", "--hex-blob",
                       "--default-character-set=utf8mb4", "--skip-triggers"):
            self.assertIn(switch, argv)
        for switch in ("--databases", "--all-databases", "--routines", "--events", "--set-gtid-purged=OFF"):
            self.assertNotIn(switch, argv)

    def test_mysql_dump_gets_its_own_switches(self):
        argv = pack.dump_argv("/usr/bin/mysqldump", False, "/tmp/x.cnf", "shop", ["a"])
        self.assertIn("--set-gtid-purged=OFF", argv)
        self.assertIn("--column-statistics=0", argv)

    def test_failed_dump_raises(self):
        with tempfile.TemporaryDirectory() as tmp:
            with self.assertRaises(pack.PackError):
                pack.write_dump([sys.executable, "-c", "import sys; print('partial'); sys.exit(3)"], Path(tmp) / "d.gz")
            with self.assertRaises(pack.PackError):
                pack.write_dump([sys.executable, "-c", "print('no marker')"], Path(tmp) / "d.gz")

    def test_dump_is_gzip_with_matching_sha256(self):
        import gzip
        import hashlib
        with tempfile.TemporaryDirectory() as tmp:
            target = Path(tmp) / "d.gz"
            size, sha = pack.write_dump(
                [sys.executable, "-c", "print('CREATE TABLE t (id int);'); print('-- Dump completed on now')"], target,
            )
            raw = target.read_bytes()
            self.assertEqual(size, len(raw))
            self.assertEqual(sha, hashlib.sha256(raw).hexdigest())
            self.assertEqual(gzip.decompress(raw), b"CREATE TABLE t (id int);\n-- Dump completed on now\n")


class AttachmentsTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = Path(self.tmp.name) / "att"
        (self.root / "2026" / "01").mkdir(parents=True)
        (self.root / "2026" / "01" / "b.pdf").write_bytes(b"x" * 20)
        (self.root / "2026" / "01" / "a.pdf").write_bytes(b"x" * 10)
        (self.root / "empty.txt").write_bytes(b"")
        (self.root / "emptydir").mkdir()
        self.outside = Path(self.tmp.name) / "outside"
        self.outside.mkdir()
        (self.outside / "secret.txt").write_bytes(b"secret")

    def test_regular_files_are_listed_with_sizes(self):
        entries, symlinks, unlistable = pack.list_attachments(str(self.root))
        self.assertEqual(entries, [("2026/01/a.pdf", 10), ("2026/01/b.pdf", 20), ("empty.txt", 0)])
        self.assertEqual((symlinks, unlistable), (0, 0))

    def test_symlinks_are_counted_not_listed_or_followed(self):
        os.symlink(self.outside / "secret.txt", self.root / "link.txt")
        os.symlink(self.outside, self.root / "linkdir")
        entries, symlinks, _ = pack.list_attachments(str(self.root))
        self.assertEqual([path for path, _ in entries], ["2026/01/a.pdf", "2026/01/b.pdf", "empty.txt"])
        self.assertEqual(symlinks, 2)

    def test_name_with_line_break_is_skipped(self):
        (self.root / "bad\nname.txt").write_bytes(b"1")
        entries, _, unlistable = pack.list_attachments(str(self.root))
        self.assertEqual(len(entries), 3)
        self.assertEqual(unlistable, 1)

    def test_list_file_and_total(self):
        entries, _, _ = pack.list_attachments(str(self.root))
        target = Path(self.tmp.name) / "attachments.tsv"
        total = pack.write_attachment_list(entries, target)
        self.assertEqual(total, 30)
        self.assertEqual(target.read_bytes(), b"2026/01/a.pdf\t10\n2026/01/b.pdf\t20\nempty.txt\t0\n")

    def test_files_are_not_read(self):
        unreadable = self.root / "locked.bin"
        unreadable.write_bytes(b"x" * 5)
        unreadable.chmod(0)
        self.addCleanup(unreadable.chmod, 0o600)
        entries, _, _ = pack.list_attachments(str(self.root))
        self.assertIn(("locked.bin", 5), entries)

    def test_missing_directory(self):
        with self.assertRaises(pack.PackError):
            pack.list_attachments(str(self.root / "nope"))


class ArgumentsTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.cnf = Path(self.tmp.name) / "db.cnf"
        self.cnf.write_text("[client]\nuser=x\n")
        self.cnf.chmod(0o600)

    def args(self, **overrides):
        values = {
            "defaults_file": str(self.cnf), "database": "shop", "source_kind": "testSystem",
            "source_id": "11111111111111", "out": str(Path(self.tmp.name) / "pkg"),
        }
        values.update(overrides)
        return pack.argparse.Namespace(**values)

    def test_valid_arguments_pass(self):
        pack.check_args(self.args())

    def test_source_kind_and_id_shape(self):
        for kind in ("Old", "o", "old-shipard", "old_shipard"):
            with self.assertRaises(pack.PackError, msg=kind):
                pack.check_args(self.args(source_kind=kind))
        for source_id in ("", "a/b", "a.b", "x" * 41):
            with self.assertRaises(pack.PackError, msg=source_id):
                pack.check_args(self.args(source_id=source_id))

    def test_existing_output_is_refused(self):
        with self.assertRaises(pack.PackError):
            pack.check_args(self.args(out=self.tmp.name))

    def test_option_file_readable_by_others_is_refused(self):
        self.cnf.chmod(0o644)
        with self.assertRaises(pack.PackError):
            pack.check_args(self.args())

    def test_missing_option_file(self):
        with self.assertRaises(pack.PackError):
            pack.check_args(self.args(defaults_file=str(self.cnf) + ".missing"))


class VersionTest(unittest.TestCase):
    def test_version_needs_no_other_arguments(self):
        import subprocess
        result = subprocess.run([sys.executable, "-I", str(SCRIPT), "--version"], capture_output=True, text=True, check=False)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stdout, f"{pack.PACKER_VERSION} {pack.FORMAT}\n")
        self.assertRegex(pack.PACKER_VERSION, r"^\d+\.\d+\.\d+$")


if __name__ == "__main__":
    unittest.main()
