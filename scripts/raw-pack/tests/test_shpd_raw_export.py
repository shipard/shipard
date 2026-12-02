"""Testy brány `shpd-raw-export`: `python3 -m unittest` z adresáře
`scripts/raw-pack`. Všechno běží v dočasném konfiguračním adresáři a spoolu;
skutečného `~/.ssh` ani `/etc` se testy nedotknou."""

from __future__ import annotations

import contextlib
import importlib.util
import io
import json
import os
import pwd
import shutil
import stat
import subprocess
import sys
import tempfile
import time
import unittest
from pathlib import Path

SCRIPT_DIR = Path(__file__).resolve().parent.parent
SCRIPT = SCRIPT_DIR / "shpd-raw-export.py"
PACKER = SCRIPT_DIR / "raw-pack-mysql.py"


def load(path: Path, name: str):
    spec = importlib.util.spec_from_file_location(name, path)
    module = importlib.util.module_from_spec(spec)
    sys.modules[name] = module
    spec.loader.exec_module(module)
    return module


gw = load(SCRIPT, "shpd_raw_export")

ME = pwd.getpwuid(os.getuid()).pw_name
CODE = "testSystem-11111111111111"
OTHER = "testSystem-22222222222222"
CLIENT = "shpd-dev-1"
# Skutečné veřejné klíče (soukromé části neexistují).
ED25519 = "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIGHSuoNnJUM2zrGbkOaVBqZHnZD0Gwk4jMVQAxn/0mW+"
ED25519_B = "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIIZsB6XlWjYb5oPbM8Q0CqV4kgb0J8kq7Qh6xgF4T9aB"


class GatewayTestCase(unittest.TestCase):
    """Dočasný konfigurační adresář, spool a domov uživatele brány."""

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = Path(self.tmp.name)
        self.config = self.root / "etc"
        self.spool = self.root / "spool"
        self.home = self.root / "home"
        self.home.mkdir()
        self.att = self.root / "att"
        self.att.mkdir()

        original = gw.gateway_home
        gw.gateway_home = lambda user: str(self.home)
        self.addCleanup(setattr, gw, "gateway_home", original)

    def run_gw(self, *argv: str, stdin: str = "") -> tuple[int, str, str]:
        """Pustí bránu v procesu; vrací (exit, stdout, stderr)."""
        out, err = io.StringIO(), io.StringIO()
        original = sys.stdin
        sys.stdin = io.StringIO(stdin)
        try:
            with contextlib.redirect_stdout(out), contextlib.redirect_stderr(err):
                try:
                    code = gw.main(list(argv) + ["--config-dir", str(self.config)])
                except SystemExit as e:  # argparse
                    code = e.code
        finally:
            sys.stdin = original
        return code, out.getvalue(), err.getvalue()

    def ok(self, *argv: str, stdin: str = "") -> str:
        code, out, err = self.run_gw(*argv, stdin=stdin)
        self.assertEqual(code, 0, err or out)
        return out

    def fails(self, *argv: str, stdin: str = "", exit_code: int = 1) -> str:
        code, out, err = self.run_gw(*argv, stdin=stdin)
        self.assertEqual(code, exit_code, out + err)
        return err

    def init(self):
        self.ok("init", f"--user={ME}", f"--spool-dir={self.spool}")

    def add_source(self, code: str = CODE, password: str = "s3cret", *extra: str):
        self.ok(
            "source", "set", code, "--engine=mysql", "--database=shop", "--db-user=raw_reader",
            f"--attachments-dir={self.att}", *extra, stdin=password + "\n",
        )

    def registry(self) -> dict:
        return json.loads((self.config / "registry.json").read_text(encoding="utf-8"))

    def mode(self, path: Path) -> int:
        return stat.S_IMODE(os.lstat(path).st_mode)

    def authorized_keys(self) -> Path:
        return self.home / ".ssh" / "authorized_keys"


class ShapesTest(unittest.TestCase):
    def test_code_shapes_match_the_packer(self):
        packer = load(PACKER, "raw_pack_mysql_for_gateway")
        self.assertEqual(gw.KIND_RE.pattern, packer.KIND_RE.pattern)
        self.assertEqual(gw.ID_RE.pattern, packer.ID_RE.pattern)

    def test_config_path_rule_and_limits_match_the_packer(self):
        packer = load(PACKER, "raw_pack_mysql_for_paths")
        self.assertEqual(gw.CONFIG_MAX_FILES, packer.CONFIG_MAX_FILES)
        self.assertEqual(gw.CONFIG_MAX_BYTES, packer.CONFIG_MAX_BYTES)
        samples = [
            "config/app.json", "a.json", "deep/er/file name.cfg", "-dash.json", "ž.json", "a..b", ".hidden",
            "", "/etc/passwd", "../x", "a/../b", "a/..", "./a", "a/./b", "a//b", "a/", "a\\b",
            "*.json", "a?.json", "[ab].json", "a\nb", "a\x00b", "a\x7fb", "a\tb",
        ]
        for path in samples:
            self.assertEqual(gw.is_plain_relative_path(path), packer.is_plain_relative_path(path), repr(path))
        self.assertTrue(gw.is_plain_relative_path("config/app.json"))
        self.assertFalse(gw.is_plain_relative_path("config/*.json"))

    def test_code_is_split_on_the_first_dash(self):
        self.assertEqual(gw.parse_code("oldShipard-11111111111111"), ("oldShipard", "11111111111111"))
        self.assertEqual(gw.parse_code("testSystem-a-b-c"), ("testSystem", "a-b-c"))

    def test_invalid_codes(self):
        for code in ("", "x", "oldShipard", "oldShipard-", "-123", "Old-1", "old_shipard-1", "old-1/2",
                     "old-1\n", "../etc-1", "old-" + "x" * 41, None, 5):
            self.assertIsNone(gw.parse_code(code), repr(code))

    def test_client_names(self):
        for name in ("shpd-dev-1", "a", "srv1.example.org", "0abc"):
            self.assertTrue(gw.CLIENT_RE.fullmatch(name), name)
        for name in ("", "-a", ".a", "Shpd", "a b", "a/b", "a\n", "x" * 64, "a;b", 'a"b'):
            self.assertIsNone(gw.CLIENT_RE.fullmatch(name), repr(name))

    def test_engines_have_tools_and_a_packer(self):
        self.assertEqual(sorted(gw.ENGINES), sorted(gw.ENGINE_TOOLS))
        for packer in gw.ENGINES.values():
            self.assertTrue((SCRIPT_DIR / packer).is_file(), packer)


class InitTest(GatewayTestCase):
    def test_init_creates_everything_with_the_right_modes(self):
        self.init()
        self.assertEqual(self.registry(), {
            "format": "shpd.raw.gateway.registry.v1", "gatewayUser": ME, "spoolDir": str(self.spool), "sources": {},
        })
        self.assertEqual(self.mode(self.config), 0o750)
        self.assertEqual(self.mode(self.config / "registry.json"), 0o640)
        self.assertEqual(self.mode(self.config / "cnf"), 0o700)
        self.assertEqual(self.mode(self.spool), 0o700)

    def test_repeated_init_keeps_sources_and_changes_the_spool(self):
        self.init()
        self.add_source()
        self.ok("allow", CODE, CLIENT)
        other_spool = self.root / "spool2"
        self.ok("init", f"--user={ME}", f"--spool-dir={other_spool}")
        registry = self.registry()
        self.assertEqual(registry["spoolDir"], str(other_spool))
        self.assertEqual(registry["sources"][CODE]["clients"], [CLIENT])
        self.assertEqual(self.mode(other_spool), 0o700)
        # Bez `--spool-dir` spool zůstává.
        self.ok("init", f"--user={ME}")
        self.assertEqual(self.registry()["spoolDir"], str(other_spool))

    def test_unknown_user_and_relative_spool_are_refused(self):
        self.assertIn("does not exist", self.fails("init", "--user=no-such-user-xyz"))
        self.assertIn("absolute", self.fails("init", f"--user={ME}", "--spool-dir=spool"))
        self.assertFalse((self.config / "registry.json").exists())

    def test_commands_need_the_registry(self):
        self.assertIn("run `init` first", self.fails("list"))
        self.assertIn("run `init` first", self.fails("allow", CODE, CLIENT))


class RegistryTest(GatewayTestCase):
    def setUp(self):
        super().setUp()
        self.init()

    def test_source_set_writes_the_record_and_the_option_file(self):
        self.add_source(CODE, "s3cret", "--name=Test shop", "--version=1.2", "--synthetic", "--db-host=db.local")
        self.assertEqual(self.registry()["sources"][CODE], {
            "engine": "mysql", "database": "shop", "attachmentsDir": str(self.att),
            "name": "Test shop", "version": "1.2", "synthetic": True, "clients": [],
        })
        cnf = self.config / "cnf" / f"{CODE}.cnf"
        self.assertEqual(self.mode(cnf), 0o600)
        self.assertEqual(
            cnf.read_text(encoding="utf-8"),
            '[client]\nuser="raw_reader"\npassword="s3cret"\nhost="db.local"\n',
        )
        # Heslo je jen v option file.
        self.assertNotIn("s3cret", (self.config / "registry.json").read_text(encoding="utf-8"))

    def test_source_set_stores_the_config_root_and_the_allowed_files(self):
        self.add_source(CODE, "s3cret", "--config-root=/var/www/shop",
                        "--config-file=config/appOptions.core.json", "--config-file=config/modules.json")
        self.assertEqual(self.registry()["sources"][CODE], {
            "engine": "mysql", "database": "shop", "attachmentsDir": str(self.att),
            "configRoot": "/var/www/shop",
            "configFiles": ["config/appOptions.core.json", "config/modules.json"], "clients": [],
        })
        text = self.ok("list")
        self.assertIn("config root: /var/www/shop", text)
        self.assertIn("config files: config/appOptions.core.json, config/modules.json", text)
        self.assertEqual(
            json.loads(self.ok("list", "--json"))["sources"][CODE]["configFiles"],
            ["config/appOptions.core.json", "config/modules.json"],
        )

    def test_repeated_source_set_without_config_options_removes_the_config(self):
        self.add_source(CODE, "s3cret", "--config-root=/var/www/shop", "--config-file=config/app.json")
        self.ok("allow", CODE, CLIENT)
        # `source set` záznam přepisuje celý — bez přepínačů konfigurace zmizí.
        out = self.ok("source", "set", CODE, "--engine=mysql", "--database=shop", "--db-user=u", stdin="x\n")
        self.assertIn("no longer provides config files", out)
        record = self.registry()["sources"][CODE]
        self.assertNotIn("configRoot", record)
        self.assertNotIn("configFiles", record)
        self.assertEqual(record["clients"], [CLIENT])
        text = self.ok("list")
        self.assertIn("config root: —", text)
        self.assertIn("config files: —", text)

    def test_config_root_and_config_file_go_together(self):
        base = ["source", "set", CODE, "--engine=mysql", "--database=shop", "--db-user=u"]
        self.assertIn("go together", self.fails(*base, "--config-root=/var/www/shop", stdin="x\n"))
        self.assertIn("go together", self.fails(*base, "--config-file=config/app.json", stdin="x\n"))
        self.assertEqual(self.registry()["sources"], {})
        self.assertEqual(os.listdir(self.config / "cnf"), [])

    def test_invalid_config_files_are_refused(self):
        base = ["source", "set", CODE, "--engine=mysql", "--database=shop", "--db-user=u", "--config-root=/var/www/shop"]
        for files in (
            ["/etc/passwd"], ["../secrets.json"], ["config/../../x.json"], ["./a.json"], ["config//a.json"],
            ["config/"], ["config\\a.json"], ["config/*.json"], ["a?.json"], ["[ab].json"], ["a\tb.json"], [""],
            ["a.json", "a.json"], [f"f{i}.json" for i in range(gw.CONFIG_MAX_FILES + 1)],
        ):
            err = self.fails(*base, *(f"--config-file={path}" for path in files), stdin="x\n")
            self.assertIn("--config-file", err, repr(files))
        self.assertEqual(self.registry()["sources"], {})
        # Právě dvacet souborů projde.
        self.ok(*base, *(f"--config-file=f{i}.json" for i in range(gw.CONFIG_MAX_FILES)), stdin="x\n")
        self.assertEqual(len(self.registry()["sources"][CODE]["configFiles"]), gw.CONFIG_MAX_FILES)

    def test_optional_fields_are_left_out(self):
        self.ok("source", "set", CODE, "--engine=mysql", "--database=shop", "--db-user=u", stdin="\n")
        self.assertEqual(self.registry()["sources"][CODE], {"engine": "mysql", "database": "shop", "clients": []})
        self.assertIn('password=""\nhost="localhost"\n', (self.config / "cnf" / f"{CODE}.cnf").read_text())

    def test_option_file_escapes_backslash_and_quote(self):
        password = 'a"b\\c#d \'e'
        self.add_source(CODE, password)
        text = (self.config / "cnf" / f"{CODE}.cnf").read_text(encoding="utf-8")
        self.assertIn('password="a\\"b\\\\c#d \'e"\n', text)

    @unittest.skipUnless(shutil.which("my_print_defaults"), "my_print_defaults is not installed")
    def test_database_tools_read_the_escaped_password_back(self):
        password = 'a"b\\c#d \'e'
        self.add_source(CODE, password)
        result = subprocess.run(
            ["my_print_defaults", f"--defaults-file={self.config / 'cnf' / (CODE + '.cnf')}", "client"],
            capture_output=True, text=True, check=False,
        )
        self.assertEqual(result.returncode, 0, result.stderr)
        if "--password=*" in result.stdout:
            self.skipTest("my_print_defaults hides the password")
        self.assertIn("--password=" + password + "\n", result.stdout)
        self.assertIn("--user=raw_reader\n", result.stdout)

    def test_password_comes_only_from_stdin(self):
        err = self.fails("source", "set", CODE, "--engine=mysql", "--database=shop", "--db-user=u", stdin="")
        self.assertIn("stdin", err)
        self.assertEqual(self.registry()["sources"], {})
        # Argument s heslem brána nezná.
        self.fails("source", "set", CODE, "--engine=mysql", "--database=shop", "--db-user=u",
                   "--password=x", stdin="x\n", exit_code=2)

    def test_source_set_keeps_the_clients(self):
        self.add_source()
        self.ok("allow", CODE, CLIENT)
        self.add_source(CODE, "new-password")
        self.assertEqual(self.registry()["sources"][CODE]["clients"], [CLIENT])
        self.assertIn("new-password", (self.config / "cnf" / f"{CODE}.cnf").read_text())

    def test_invalid_source_arguments(self):
        base = ["--engine=mysql", "--database=shop", "--db-user=u"]
        self.assertIn("not a source code", self.fails("source", "set", "bad code", *base, stdin="x\n"))
        self.assertIn("not a source code", self.fails("source", "set", "../../etc-1", *base, stdin="x\n"))
        self.assertIn("unknown engine", self.fails(
            "source", "set", CODE, "--engine=postgres", "--database=shop", "--db-user=u", stdin="x\n"))
        self.assertIn("--attachments-dir", self.fails("source", "set", CODE, *base, "--attachments-dir=att", stdin="x\n"))
        self.assertIn("--config-root", self.fails("source", "set", CODE, *base, "--config-root=etc", stdin="x\n"))
        self.assertIn("--config-root", self.fails("source", "set", CODE, *base, "--config-root=/a/../b", stdin="x\n"))
        self.assertIn("--db-user", self.fails(
            "source", "set", CODE, "--engine=mysql", "--database=shop", "--db-user=a\nb", stdin="x\n"))
        self.assertIn("control character", self.fails("source", "set", CODE, *base, stdin="a\tb\n"))
        self.assertEqual(self.registry()["sources"], {})
        self.assertEqual(os.listdir(self.config / "cnf"), [])

    def test_allow_and_deny_are_idempotent(self):
        self.add_source()
        self.ok("allow", CODE, CLIENT)
        self.assertIn("Nothing to change", self.ok("allow", CODE, CLIENT))
        self.ok("allow", CODE, "other-server")
        self.assertEqual(self.registry()["sources"][CODE]["clients"], [CLIENT, "other-server"])
        self.ok("deny", CODE, CLIENT)
        self.assertIn("Nothing to change", self.ok("deny", CODE, CLIENT))
        self.assertEqual(self.registry()["sources"][CODE]["clients"], ["other-server"])

    def test_allow_needs_a_known_source_and_a_valid_client(self):
        self.assertIn("not in the registry", self.fails("allow", CODE, CLIENT))
        self.add_source()
        self.assertIn("not a client name", self.fails("allow", CODE, "Bad Client"))

    def test_source_rm_removes_the_option_file_and_the_packages(self):
        self.add_source()
        self.add_source(OTHER)
        package = self.spool / CODE / "20261201T101500Z-abcdef"
        package.mkdir(parents=True)
        (package / "manifest.json").write_text("{}")
        other_package = self.spool / OTHER / "20261201T101500Z-abcdef"
        other_package.mkdir(parents=True)

        self.ok("source", "rm", CODE)
        self.assertEqual(list(self.registry()["sources"]), [OTHER])
        self.assertFalse((self.config / "cnf" / f"{CODE}.cnf").exists())
        self.assertFalse((self.spool / CODE).exists())
        self.assertTrue(other_package.is_dir())
        self.assertTrue((self.config / "cnf" / f"{OTHER}.cnf").exists())
        self.assertIn("not in the registry", self.fails("source", "rm", CODE))

    def test_list_never_shows_passwords(self):
        self.add_source(CODE, "s3cret-password", "--name=Test shop")
        self.ok("allow", CODE, CLIENT)
        text = self.ok("list")
        for expected in (CODE, "shop", str(self.att), CLIENT, "Test shop"):
            self.assertIn(expected, text)
        data = json.loads(self.ok("list", "--json"))
        self.assertEqual(data["gatewayUser"], ME)
        self.assertEqual(data["spoolDir"], str(self.spool))
        self.assertEqual(data["sources"][CODE]["database"], "shop")
        self.assertEqual(data["sources"][CODE]["clients"], [CLIENT])
        self.assertNotIn("s3cret-password", text + json.dumps(data))
        self.assertNotIn("raw_reader", text + json.dumps(data))

    def test_invalid_registry_is_an_error_of_every_command(self):
        path = self.config / "registry.json"
        valid = self.registry()
        broken = [
            "{broken",
            "[]",
            json.dumps({**valid, "format": "other"}),
            json.dumps({**valid, "spoolDir": "relative"}),
            json.dumps({**valid, "extra": 1}),
            json.dumps({**valid, "sources": {"bad code": {"engine": "mysql", "database": "x"}}}),
            json.dumps({**valid, "sources": {CODE: {"engine": "oracle", "database": "x"}}}),
            json.dumps({**valid, "sources": {CODE: {"engine": "mysql"}}}),
            json.dumps({**valid, "sources": {CODE: {"engine": "mysql", "database": "x", "password": "p"}}}),
            json.dumps({**valid, "sources": {CODE: {"engine": "mysql", "database": "x", "clients": ["Bad"]}}}),
            json.dumps({**valid, "sources": {CODE: {"engine": "mysql", "database": "x", "clients": ["a", "a"]}}}),
            json.dumps({**valid, "sources": {CODE: {"engine": "mysql", "database": "x", "attachmentsDir": "../x"}}}),
            json.dumps({**valid, "sources": {CODE: {
                "engine": "mysql", "database": "x", "configRoot": "etc", "configFiles": ["a.json"]}}}),
            # Kořen konfigurace a povolené soubory jsou buď oba, nebo žádný.
            json.dumps({**valid, "sources": {CODE: {"engine": "mysql", "database": "x", "configRoot": "/etc/x"}}}),
            json.dumps({**valid, "sources": {CODE: {"engine": "mysql", "database": "x", "configFiles": ["a.json"]}}}),
        ] + [
            json.dumps({**valid, "sources": {CODE: {
                "engine": "mysql", "database": "x", "configRoot": "/etc/x", "configFiles": files}}})
            for files in (
                [], "a.json", [1], ["/etc/passwd"], ["../x.json"], ["a/../b.json"], ["config/*.json"],
                ["config\\a.json"], ["a.json", "a.json"], [f"f{i}.json" for i in range(gw.CONFIG_MAX_FILES + 1)],
            )
        ]
        for text in broken:
            path.write_text(text, encoding="utf-8")
            for argv in (["list"], ["allow", CODE, CLIENT], ["check"]):
                code, out, err = self.run_gw(*argv)
                self.assertEqual(code, 1, text)
                self.assertRegex(out + err, "not valid", text)
            # Neplatný registr se nepřepíše.
            self.assertEqual(path.read_text(encoding="utf-8"), text)

    def test_registry_problems_are_reported_together(self):
        problems = gw.registry_problems({"format": "x", "gatewayUser": "", "spoolDir": "rel", "sources": []})
        self.assertEqual(len(problems), 4)

    def test_no_temporary_files_are_left(self):
        self.add_source()
        self.ok("allow", CODE, CLIENT)
        self.assertEqual(sorted(os.listdir(self.config)), [".lock", "cnf", "registry.json"])
        self.assertEqual(os.listdir(self.config / "cnf"), [f"{CODE}.cnf"])


class KeyTest(GatewayTestCase):
    def setUp(self):
        super().setUp()
        self.init()

    def expected_line(self, key: str, client: str = CLIENT) -> str:
        return (
            f'restrict,command="/usr/bin/python3 -I {SCRIPT} serve --client={client} '
            f'--config-dir={self.config}" {key} shpd-raw-export:{client}'
        )

    def test_key_add_writes_the_exact_line(self):
        self.ok("key", "add", CLIENT, stdin=ED25519 + " shipard@new-server\n")
        self.assertEqual(self.authorized_keys().read_text(), self.expected_line(ED25519) + "\n")
        self.assertEqual(self.mode(self.home / ".ssh"), 0o700)
        self.assertEqual(self.mode(self.authorized_keys()), 0o600)

    def test_same_client_is_replaced_and_foreign_lines_stay(self):
        ssh = self.home / ".ssh"
        ssh.mkdir(mode=0o700)
        foreign = "# my keys\nssh-rsa AAAAB3Nza admin@laptop\n\nssh-ed25519 AAAAC3Nza other shpd-raw-export-not-a-mark"
        self.authorized_keys().write_text(foreign)  # bez koncového řádku

        self.ok("key", "add", CLIENT, stdin=ED25519 + "\n")
        self.ok("key", "add", "second-server", stdin=ED25519_B + "\n")
        self.assertIn("Replaced", self.ok("key", "add", CLIENT, stdin=ED25519_B + "\n"))
        self.assertEqual(
            self.authorized_keys().read_text(),
            foreign + "\n" + self.expected_line(ED25519_B, "second-server") + "\n" + self.expected_line(ED25519_B) + "\n",
        )

        self.ok("key", "rm", CLIENT)
        self.assertEqual(
            self.authorized_keys().read_text(), foreign + "\n" + self.expected_line(ED25519_B, "second-server") + "\n",
        )
        self.assertIn("nothing to remove", self.ok("key", "rm", CLIENT))
        self.assertEqual(os.listdir(ssh), ["authorized_keys"])

    def test_key_rm_without_a_file_changes_nothing(self):
        self.assertIn("nothing to remove", self.ok("key", "rm", CLIENT))
        self.assertFalse((self.home / ".ssh").exists())

    def test_invalid_keys_are_refused(self):
        rsa_as_ed25519 = "ssh-rsa " + ED25519.split()[1]
        for key in (
            "",
            "not a key",
            "ssh-ed25519",
            "ssh-ed25519 not-base64!!",
            "ssh-dss AAAAB3NzaC1kc3M=",
            "ssh-ed25519 AAAA",
            rsa_as_ed25519,
            'command="/bin/sh" ' + ED25519,
            "restrict " + ED25519,
            ED25519 + "\n" + ED25519_B,
        ):
            err = self.fails("key", "add", CLIENT, stdin=key + "\n")
            self.assertIn("public key", err, key)
        self.assertFalse(self.authorized_keys().exists())
        self.assertIn("not a client name", self.fails("key", "add", "Bad;client", stdin=ED25519 + "\n"))

    def test_key_types(self):
        ecdsa = "ecdsa-sha2-nistp256 AAAAE2VjZHNhLXNoYTItbmlzdHAyNTYAAAAIbmlzdHAyNTYAAABBBA=="
        rsa = "ssh-rsa AAAAB3NzaC1yc2EAAAADAQABAAAAgQ=="
        self.assertEqual(gw.parse_public_key(ecdsa)[0], "ecdsa-sha2-nistp256")
        self.assertEqual(gw.parse_public_key(rsa + " comment with spaces\n"), tuple(rsa.split()))

    def test_unsafe_paths_cannot_go_into_the_forced_command(self):
        for path in ("/opt/my gateway/x.py", "/opt/$(id)/x.py", '/opt/"x".py', "/opt/x;y.py", "relative/x.py"):
            with self.assertRaises(gw.GatewayError, msg=path):
                gw.key_line(CLIENT, "ssh-ed25519", "AAAA", path, "/etc/shipard/raw-export")
            with self.assertRaises(gw.GatewayError, msg=path):
                gw.key_line(CLIENT, "ssh-ed25519", "AAAA", "/opt/x.py", path)


class CheckTest(GatewayTestCase):
    def setUp(self):
        super().setUp()
        self.init()
        self.add_source()
        self.ok("key", "add", CLIENT, stdin=ED25519 + "\n")

    def findings(self) -> str:
        """Jen nálezy tohoto prostředí — chybějící nástroje stroje (rrsync,
        klient databáze) test nezajímají."""
        code, out, _ = self.run_gw("check")
        lines = [line for line in out.splitlines() if line.startswith("- ") and "is not installed" not in line
                 and "none of the tools" not in line]
        self.assertEqual(code == 0, "OK — no findings" in out)
        return "\n".join(lines)

    def test_clean_setup_has_no_findings(self):
        self.assertEqual(self.findings(), "")

    def test_wrong_modes_are_found(self):
        os.chmod(self.config / "registry.json", 0o644)
        os.chmod(self.config / "cnf" / f"{CODE}.cnf", 0o640)
        os.chmod(self.spool, 0o755)
        found = self.findings()
        self.assertIn("registry.json' has mode 0644, expected 0640", found)
        self.assertIn(f"{CODE}.cnf' has mode 0640, expected 0600", found)
        self.assertIn("spool' has mode 0755, expected 0700", found)

    def test_missing_option_file_and_attachments_are_found(self):
        os.unlink(self.config / "cnf" / f"{CODE}.cnf")
        self.att.rmdir()
        found = self.findings()
        self.assertIn(f"source {CODE} has no option file", found)
        self.assertIn("attachments directory", found)
        self.assertEqual(found.count("\n"), 1)

    def test_missing_config_root_is_found(self):
        self.add_source(CODE, "s3cret", f"--config-root={self.root / 'nowhere'}", "--config-file=config/app.json")
        found = self.findings()
        self.assertIn(f"source {CODE}: the config root", found)
        self.assertEqual(found.count("\n"), 0)

    def config_source(self, *files: str) -> Path:
        cfg = self.root / "cfg"
        (cfg / "config").mkdir(parents=True, exist_ok=True)
        self.add_source(CODE, "s3cret", f"--config-root={cfg}", *(f"--config-file={path}" for path in files))
        return cfg

    def test_allowed_config_files_that_can_be_packed_are_no_finding(self):
        cfg = self.config_source("config/app.json", "config/limit.json", "config/gone.json", "nowhere/x.json")
        (cfg / "config" / "app.json").write_text("{}")
        (cfg / "config" / "limit.json").write_bytes(b"x" * gw.CONFIG_MAX_BYTES)
        # Soubor, který na zdroji není, balení zapíše jako chybějící.
        self.assertEqual(self.findings(), "")

    def test_allowed_config_files_that_would_fail_the_packing_are_found(self):
        cfg = self.config_source(
            "config/link.json", "config", "config/big.json", "linked/x.json", "config/dangling.json", "config/ok.json",
        )
        (cfg / "config" / "ok.json").write_text("{}")
        (cfg / "config" / "big.json").write_bytes(b"x" * (gw.CONFIG_MAX_BYTES + 1))
        os.symlink(cfg / "config" / "ok.json", cfg / "config" / "link.json")
        os.symlink(cfg / "gone", cfg / "config" / "dangling.json")
        elsewhere = self.root / "elsewhere"
        elsewhere.mkdir()
        (elsewhere / "x.json").write_text("{}")
        os.symlink(elsewhere, cfg / "linked")

        found = self.findings()
        self.assertIn(f"source {CODE}: the config file 'config/link.json' is a symlink", found)
        self.assertIn(f"source {CODE}: the config file 'config' is not a regular file", found)
        self.assertIn(f"source {CODE}: the config file 'config/big.json' is larger than", found)
        self.assertIn(f"source {CODE}: the config file 'linked/x.json' leads through a symlink", found)
        self.assertIn(f"source {CODE}: the config file 'config/dangling.json' is a symlink", found)
        self.assertNotIn("ok.json", found)
        self.assertEqual(found.count("\n"), 4)

    def test_check_and_the_packer_agree_on_config_files(self):
        """Co `check` nehlásí, balič zabalí (nebo zapíše jako chybějící);
        co hlásí, na tom balení spadne."""
        packer = load(PACKER, "raw_pack_mysql_for_check")
        cfg = self.root / "cfg"
        (cfg / "config").mkdir(parents=True)
        (cfg / "config" / "ok.json").write_text("{}")
        (cfg / "config" / "big.json").write_bytes(b"x" * (gw.CONFIG_MAX_BYTES + 1))
        os.symlink(cfg / "config" / "ok.json", cfg / "config" / "link.json")
        os.mkfifo(cfg / "pipe")
        real_root = os.path.realpath(cfg)
        for rel in ("config/ok.json", "config/gone.json", "config/big.json", "config/link.json", "config", "pipe"):
            try:
                packer.read_config_file(real_root, rel)
                fails = False
            except packer.PackError:
                fails = True
            self.assertEqual(gw.config_file_finding(real_root, rel) is not None, fails, rel)

    def test_keys_pointing_nowhere_are_found(self):
        keys = self.authorized_keys()
        keys.write_text(
            keys.read_text()
            + f'restrict,command="/usr/bin/python3 -I /nonexistent/gw.py serve --client=gone '
              f'--config-dir=/nonexistent/etc" {ED25519} shpd-raw-export:gone\n'
            + f"{ED25519} shpd-raw-export:shell\n"
            + f'restrict,command="/usr/bin/python3 -I {SCRIPT} serve --client=other '
              f'--config-dir={self.config}" {ED25519} shpd-raw-export:renamed\n'
        )
        found = self.findings()
        self.assertIn("client gone", found)
        self.assertIn("gateway '/nonexistent/gw.py' does not exist", found)
        self.assertIn("configuration directory '/nonexistent/etc' does not exist", found)
        self.assertIn("client shell", found)
        self.assertIn("may open a shell", found)
        self.assertIn("names another client", found)
        self.assertNotIn(f"client {CLIENT}", found)

    def test_user_without_a_shell_is_found(self):
        original = gw.lookup_user
        me = pwd.getpwuid(os.getuid())
        gw.lookup_user = lambda name: pwd.struct_passwd(
            (me.pw_name, me.pw_passwd, me.pw_uid, me.pw_gid, me.pw_gecos, me.pw_dir, "/usr/sbin/nologin"))
        self.addCleanup(setattr, gw, "lookup_user", original)
        self.assertIn("sshd runs the forced command through the user's shell", self.findings())


class LogLineTest(unittest.TestCase):
    def test_line_has_only_the_listed_fields(self):
        self.assertEqual(
            gw.log_line(CLIENT, "pack", CODE, "ok", 12.345),
            f"client={CLIENT} op=pack source={CODE} result=ok duration=12.3s",
        )


# Falešný balič: stejné argumenty jako `raw-pack-mysql.py`, bez databáze.
# Do manifestu zapíše, co dostal, aby to test mohl ověřit.
FAKE_PACKER = r'''#!/usr/bin/env python3
import argparse, json, os, sys, time

if sys.argv[1:] == ["--version"]:
    print("9.9.9 shpd.raw.package.v1")
    sys.exit(0)

parser = argparse.ArgumentParser()
for name in ("defaults-file", "database", "source-kind", "source-id", "source-name", "source-version",
             "profile", "attachments-dir", "config-root", "out"):
    parser.add_argument("--" + name)
parser.add_argument("--config-allow", action="append", default=[])
parser.add_argument("--synthetic", action="store_true")
args = parser.parse_args()

print("Dumping tables…")
print("WARNING: just a fake", file=sys.stderr)
os.mkdir(args.out)
with open(os.path.join(args.out, "database.sql.gz"), "wb") as f:
    f.write(b"x" * 1000)
if args.config_root:
    os.makedirs(os.path.join(args.out, "config", "sub"))
    with open(os.path.join(args.out, "config", "sub", "app.json"), "w") as f:
        f.write("{}")

wait = os.environ.get("FAKE_PACK_WAIT")
if wait:
    open(wait + ".started", "w").close()
    deadline = time.time() + 30
    while not os.path.exists(wait) and time.time() < deadline:
        time.sleep(0.05)
if os.environ.get("FAKE_PACK_FAIL"):
    # Skutečný balič po sobě uklízí; tenhle ne — uklidit musí brána.
    print("ERROR: dump failed", file=sys.stderr)
    sys.exit(1)

manifest = dict(vars(args))
with open(args.profile, encoding="utf-8") as f:
    manifest["profileContent"] = json.load(f)
manifest["profileMode"] = oct(os.stat(args.profile).st_mode & 0o777)
with open(os.path.join(args.out, "manifest.json"), "w", encoding="utf-8") as f:
    json.dump(manifest, f)
'''

# Falešný klient databáze: odpoví velikostí ze souboru.
FAKE_DB_CLIENT = '#!/bin/sh\ncat "$FAKE_DB_SIZE_FILE"\n'

# Obal místo `ssh`: zahodí jméno hostitele a pustí bránu jako sshd —
# požadavek v `SSH_ORIGINAL_COMMAND`, klient z „řádku authorized_keys“.
SSH_WRAPPER = '''#!/bin/sh
shift
SSH_ORIGINAL_COMMAND="$*" exec "$GW_PYTHON" -I "$GW_SCRIPT" serve --client="$GW_CLIENT" --config-dir="$GW_CONFIG"
'''

PROFILE = {"name": "test", "excludeTables": ["sessions"], "redactColumns": {"accounts": ["api_token"]}}
CONFIG_PROFILE = {**PROFILE, "configFiles": ["sub/app.json"]}


class ServeTestCase(unittest.TestCase):
    """Brána jako podproces, tak jak ji pouští sshd. Kopie brány leží vedle
    falešného baliče — hledá ho vedle sebe."""

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = Path(self.tmp.name)
        self.config = self.root / "etc"
        self.spool = self.root / "spool"
        self.att = self.root / "att"
        (self.att / "2026").mkdir(parents=True)
        (self.att / "2026" / "a.pdf").write_bytes(b"a" * 10)
        (self.att / "b.pdf").write_bytes(b"b" * 20)
        self.cfg = self.root / "cfg"
        self.cfg.mkdir()

        bin_dir = self.root / "bin"
        bin_dir.mkdir()
        self.gateway = bin_dir / "shpd-raw-export.py"
        shutil.copy(SCRIPT, self.gateway)
        (bin_dir / "raw-pack-mysql.py").write_text(FAKE_PACKER, encoding="utf-8")

        fake_bin = self.root / "fakebin"
        fake_bin.mkdir()
        (fake_bin / "mariadb").write_text(FAKE_DB_CLIENT)
        (fake_bin / "mariadb").chmod(0o755)
        self.db_size = self.root / "db-size"
        self.db_size.write_text("1000\n")
        self.env = dict(os.environ)
        self.env["PATH"] = f"{fake_bin}{os.pathsep}{self.env.get('PATH', '')}"
        self.env["FAKE_DB_SIZE_FILE"] = str(self.db_size)
        self.env.pop("SSH_ORIGINAL_COMMAND", None)

        self.admin("init", f"--user={ME}", f"--spool-dir={self.spool}")
        self.admin("source", "set", CODE, "--engine=mysql", "--database=shop", "--db-user=raw_reader",
                   f"--attachments-dir={self.att}", f"--config-root={self.cfg}",
                   "--config-file=sub/app.json", "--config-file=-dash.json",
                   "--name=Test shop", "--version=1.2", "--synthetic", stdin="s3cret\n")
        self.admin("source", "set", OTHER, "--engine=mysql", "--database=other", "--db-user=u", stdin="x\n")
        self.admin("allow", CODE, CLIENT)
        self.admin("allow", OTHER, "other-server")

    def admin(self, *argv: str, stdin: str = "") -> str:
        result = subprocess.run(
            [sys.executable, "-I", str(self.gateway), *argv, f"--config-dir={self.config}"],
            input=stdin, capture_output=True, text=True, env=self.env, check=False,
        )
        self.assertEqual(result.returncode, 0, result.stderr)
        return result.stdout

    def serve_argv(self, client: str = CLIENT) -> list[str]:
        return [sys.executable, "-I", str(self.gateway), "serve", f"--client={client}", f"--config-dir={self.config}"]

    def serve(self, command: str | None, client: str = CLIENT, stdin: bytes = b"", env: dict | None = None):
        full = dict(self.env)
        full.update(env or {})
        if command is not None:
            full["SSH_ORIGINAL_COMMAND"] = command
        return subprocess.run(self.serve_argv(client), input=stdin, capture_output=True, env=full, check=False)

    def refused(self, command: str | None, **kwargs) -> str:
        result = self.serve(command, **kwargs)
        self.assertEqual(result.returncode, 2, result.stdout + result.stderr)
        self.assertEqual(result.stdout, b"")
        self.assertTrue(result.stderr.startswith(b"ERROR: "), result.stderr)
        return result.stderr.decode()

    def pack(self, profile=PROFILE, **kwargs):
        stdin = profile if isinstance(profile, bytes) else json.dumps(profile).encode()
        return self.serve(f"pack {CODE}", stdin=stdin, **kwargs)

    def packed(self, **kwargs) -> dict:
        result = self.pack(**kwargs)
        self.assertEqual(result.returncode, 0, result.stderr)
        return json.loads(result.stdout)

    def packages(self, code: str = CODE) -> list[str]:
        directory = self.spool / code
        return sorted(name for name in os.listdir(directory) if name != ".lock") if directory.is_dir() else []

    def old_package(self, name: str, hours: float, code: str = CODE) -> Path:
        package = self.spool / code / name
        package.mkdir(parents=True)
        (package / "manifest.json").write_text("{}")
        when = time.time() - hours * 3600
        os.utime(package, (when, when))
        return package


class ServeRequestTest(ServeTestCase):
    def test_interactive_login_is_refused(self):
        self.assertIn("interactive login is not allowed", self.refused(None))
        self.assertIn("interactive login is not allowed", self.refused("   "))

    def test_unknown_operations_are_refused(self):
        for command in ("ls -la", "sh", "scp -t /tmp", "HELLO", "hello extra", "pack", "clean " + CODE,
                        "rsync", "'unterminated", "source set x", "init --user=root", "/bin/sh -c id"):
            self.refused(command)

    def test_invalid_client_of_the_forced_command(self):
        result = self.serve("hello", client="Bad Client")
        self.assertEqual(result.returncode, 1)

    def test_broken_registry_fails_every_operation(self):
        (self.config / "registry.json").write_text("{broken")
        result = self.serve("hello")
        self.assertEqual(result.returncode, 1)
        self.assertIn(b"not valid JSON", result.stderr)

    def test_hello_lists_only_allowed_sources(self):
        result = self.serve("hello")
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(json.loads(result.stdout), {
            "protocol": "shpd.raw.gateway.v1",
            "gateway": gw.GATEWAY_VERSION,
            "packers": {"mysql": "9.9.9"},
            "client": CLIENT,
            "sources": [{
                "code": CODE, "name": "Test shop", "synthetic": True, "hasAttachments": True,
                "configFiles": ["sub/app.json", "-dash.json"],
            }],
        })
        other = json.loads(self.serve("hello", client="other-server").stdout)
        self.assertEqual(other["sources"], [{
            "code": OTHER, "name": None, "synthetic": False, "hasAttachments": False, "configFiles": [],
        }])
        self.assertEqual(json.loads(self.serve("hello", client="stranger").stdout)["sources"], [])

    def test_hello_reports_a_missing_packer(self):
        (self.gateway.parent / "raw-pack-mysql.py").unlink()
        self.assertEqual(json.loads(self.serve("hello").stdout)["packers"], {"mysql": None})

    def test_real_packer_version_is_read(self):
        shutil.copy(PACKER, self.gateway.parent / "raw-pack-mysql.py")
        packer = load(PACKER, "raw_pack_mysql_for_hello")
        self.assertEqual(json.loads(self.serve("hello").stdout)["packers"], {"mysql": packer.PACKER_VERSION})

    def test_unknown_and_disallowed_sources_look_the_same(self):
        disallowed = self.refused(f"pack {OTHER}", stdin=b"{}")
        unknown = self.refused("pack testSystem-99999999", stdin=b"{}")
        self.assertEqual(disallowed.replace(OTHER, "X"), unknown.replace("testSystem-99999999", "X"))
        self.assertIn("not available", disallowed)
        self.refused("pack ../../etc", stdin=b"{}")
        self.refused(f"clean {OTHER} 20261201T101500Z-abcdef")
        self.assertEqual(self.packages(OTHER), [])


class ServePackTest(ServeTestCase):
    def test_pack_returns_the_package_and_passes_the_registry_to_the_packer(self):
        result = self.pack()
        self.assertEqual(result.returncode, 0, result.stderr)
        answer = json.loads(result.stdout)
        self.assertRegex(answer["package"], r"^\d{8}T\d{6}Z-[0-9a-f]{6}$")
        self.assertEqual(answer["path"], f"pkg/{CODE}/{answer['package']}/")
        self.assertEqual(answer["files"], 2)
        package = self.spool / CODE / answer["package"]
        self.assertEqual(answer["bytes"], sum(f.stat().st_size for f in package.iterdir()))
        self.assertEqual(stat.S_IMODE(package.stat().st_mode), 0o700)

        # Výstup baliče jde na stderr brány jako průběh, stdout je jen výsledek.
        progress = result.stderr.decode()
        self.assertIn("Dumping tables…", progress)
        self.assertIn("WARNING: just a fake", progress)
        # Balič běží bez bufferu — řádky průběhu chodí v pořadí, jak vznikly.
        self.assertLess(progress.index("Dumping tables…"), progress.index("WARNING: just a fake"))

        got = json.loads((package / "manifest.json").read_text())
        self.assertEqual(got["defaults_file"], str(self.config / "cnf" / f"{CODE}.cnf"))
        self.assertEqual(got["database"], "shop")
        self.assertEqual((got["source_kind"], got["source_id"]), ("testSystem", "11111111111111"))
        self.assertEqual((got["source_name"], got["source_version"]), ("Test shop", "1.2"))
        self.assertEqual(got["attachments_dir"], str(self.att))
        # Profil žádné konfigurační soubory nechce — kořen konfigurace ani
        # povolené soubory se nepředávají.
        self.assertIsNone(got["config_root"])
        self.assertEqual(got["config_allow"], [])
        self.assertTrue(got["synthetic"])
        self.assertEqual(got["out"], str(package))
        self.assertEqual(got["profileContent"], PROFILE)
        self.assertEqual(got["profileMode"], "0o600")
        # Dočasný profil po běhu ve spoolu nezůstane.
        self.assertEqual(self.packages(), [answer["package"]])

    def test_optional_arguments_are_left_out(self):
        self.admin("allow", OTHER, CLIENT)
        result = self.serve(f"pack {OTHER}", stdin=b'{"name": "p"}')
        self.assertEqual(result.returncode, 0, result.stderr)
        package = self.spool / OTHER / json.loads(result.stdout)["package"]
        got = json.loads((package / "manifest.json").read_text())
        self.assertEqual((got["source_name"], got["source_version"], got["attachments_dir"]), (None, None, None))
        self.assertFalse(got["synthetic"])

    def manifest_of(self, result, code: str = CODE) -> dict:
        self.assertEqual(result.returncode, 0, result.stderr)
        package = self.spool / code / json.loads(result.stdout)["package"]
        return json.loads((package / "manifest.json").read_text())

    def test_config_root_and_the_allowed_files_go_only_to_a_profile_with_config_files(self):
        got = self.manifest_of(self.pack(CONFIG_PROFILE))
        self.assertEqual(got["config_root"], str(self.cfg))
        # Povolené soubory jsou z registru, ne z profilu — i cesta s pomlčkou na začátku.
        self.assertEqual(got["config_allow"], ["sub/app.json", "-dash.json"])
        self.assertEqual(got["profileContent"], CONFIG_PROFILE)

        got = self.manifest_of(self.pack({**PROFILE, "configFiles": []}))
        self.assertIsNone(got["config_root"])
        self.assertEqual(got["config_allow"], [])

    def test_profile_cannot_widen_what_the_registry_allows(self):
        # Profil jmenuje soubor, který registr nepovoluje: balič dostane jen
        # seznam z registru, rozhodne podle něj.
        greedy = {**PROFILE, "configFiles": ["sub/app.json", "config/config.json"]}
        got = self.manifest_of(self.pack(greedy))
        self.assertEqual(got["config_allow"], ["sub/app.json", "-dash.json"])
        self.assertNotIn("config/config.json", got["config_allow"])

    def test_source_without_config_gets_neither_the_root_nor_the_allowed_files(self):
        # Balič pak soubory profilu zapíše jako chybějící (`notProvided`).
        self.admin("allow", OTHER, CLIENT)
        got = self.manifest_of(self.serve(f"pack {OTHER}", stdin=json.dumps(CONFIG_PROFILE).encode()), OTHER)
        self.assertIsNone(got["config_root"])
        self.assertEqual(got["config_allow"], [])

    def test_invalid_profiles_are_refused(self):
        for profile, expected in (
            ({"name": "x", "tables": ["a"]}, 'does not know: "tables"'),
            (b"[1, 2]", "must be a JSON object"),
            (b'"text"', "must be a JSON object"),
            (b"{broken", "not valid JSON"),
            (b"", "not valid JSON"),
            (b"\xff\xfe", "not valid JSON"),
            (b'{"name": "' + b"x" * (1 << 20) + b'"}', "larger than 1 MiB"),
        ):
            result = self.pack(profile)
            self.assertEqual(result.returncode, 2, expected)
            self.assertIn(expected, result.stderr.decode(), expected)
        self.assertEqual(self.packages(), [])

    def test_previous_packages_are_removed(self):
        first = self.packed()["package"]
        (self.spool / CODE / ".profile-leftover.json").write_text("{}")
        second = self.packed()["package"]
        self.assertNotEqual(first, second)
        self.assertEqual(self.packages(), [second])

    def test_failed_packer_leaves_nothing(self):
        result = self.pack(env={"FAKE_PACK_FAIL": "1"})
        self.assertEqual(result.returncode, 1)
        self.assertEqual(result.stdout, b"")
        self.assertIn("ERROR: the packer failed (exit 1)", result.stderr.decode())
        self.assertEqual(self.packages(), [])

    def test_concurrent_pack_of_one_source_is_refused(self):
        gate = self.root / "gate"
        env = dict(self.env, FAKE_PACK_WAIT=str(gate), SSH_ORIGINAL_COMMAND=f"pack {CODE}")
        first = subprocess.Popen(self.serve_argv(), stdin=subprocess.PIPE, stdout=subprocess.PIPE,
                                 stderr=subprocess.PIPE, env=env)
        try:
            first.stdin.write(json.dumps(PROFILE).encode())
            first.stdin.close()
            deadline = time.time() + 20
            while not Path(str(gate) + ".started").exists():
                self.assertLess(time.time(), deadline, "the first pack did not start")
                time.sleep(0.05)

            started = time.time()
            second = self.pack()
            self.assertEqual(second.returncode, 1)
            self.assertIn("being packed by another call", second.stderr.decode())
            self.assertLess(time.time() - started, 10, "the second pack must not wait")
            # Jiný zdroj se balí dál.
            self.admin("allow", OTHER, CLIENT)
            self.assertEqual(self.serve(f"pack {OTHER}", stdin=b'{"name": "p"}').returncode, 0)
        finally:
            gate.write_text("")
            out = first.stdout.read()
            first.stderr.close()
            first.stdout.close()
            self.assertEqual(first.wait(timeout=30), 0)
        self.assertEqual(self.packages(), [json.loads(out)["package"]])

    def test_too_little_free_space_is_refused(self):
        self.db_size.write_text(str(10 ** 24) + "\n")
        result = self.pack()
        self.assertEqual(result.returncode, 1)
        message = result.stderr.decode()
        self.assertIn("not enough free space", message)
        self.assertIn(f"the database has {10 ** 24} bytes", message)
        self.assertRegex(message, r"\d+ bytes free")
        self.assertEqual(self.packages(), [])

    def test_database_that_cannot_be_measured_fails(self):
        self.db_size.unlink()
        result = self.pack()
        self.assertEqual(result.returncode, 1)
        self.assertIn("cannot measure the database", result.stderr.decode())

    def test_interrupted_pack_cleans_up(self):
        gate = self.root / "gate"
        env = dict(self.env, FAKE_PACK_WAIT=str(gate), SSH_ORIGINAL_COMMAND=f"pack {CODE}")
        process = subprocess.Popen(self.serve_argv(), stdin=subprocess.PIPE, stdout=subprocess.PIPE,
                                   stderr=subprocess.PIPE, env=env)
        process.stdin.write(json.dumps(PROFILE).encode())
        process.stdin.close()
        deadline = time.time() + 20
        while not Path(str(gate) + ".started").exists():
            self.assertLess(time.time(), deadline)
            time.sleep(0.05)
        process.terminate()
        self.assertEqual(process.wait(timeout=30), 1)
        process.stdout.close()
        process.stderr.close()
        self.assertEqual(self.packages(), [])
        # Zámek je volný — další balení projde.
        self.packed()


class ServeSpoolTest(ServeTestCase):
    def test_packages_older_than_a_day_are_swept_before_every_operation(self):
        old = self.old_package("20261101T101500Z-aaaaaa", 25)
        fresh = self.old_package("20261130T101500Z-bbbbbb", 23)
        foreign_old = self.old_package("20261101T101500Z-cccccc", 48, OTHER)
        stray = self.spool / "not-a-source"
        stray.mkdir()
        self.assertEqual(self.serve("hello").returncode, 0)
        self.assertFalse(old.exists())
        self.assertTrue(fresh.exists())
        self.assertFalse(foreign_old.exists())
        self.assertTrue(stray.exists())

    def test_sweep_skips_a_source_that_is_being_packed(self):
        import fcntl
        old = self.old_package("20261101T101500Z-aaaaaa", 25)
        with open(self.spool / CODE / ".lock", "w") as lock:
            fcntl.flock(lock, fcntl.LOCK_EX)
            self.assertEqual(self.serve("hello").returncode, 0)
            self.assertTrue(old.exists())
        self.assertEqual(self.serve("hello").returncode, 0)
        self.assertFalse(old.exists())

    def test_clean_is_idempotent(self):
        package = self.packed()["package"]
        result = self.serve(f"clean {CODE} {package}")
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(json.loads(result.stdout), {"package": package, "removed": True})
        self.assertEqual(self.packages(), [])
        again = self.serve(f"clean {CODE} {package}")
        self.assertEqual(again.returncode, 0)
        self.assertEqual(json.loads(again.stdout), {"package": package, "removed": False})

    def test_clean_takes_only_a_package_id(self):
        self.packed()
        for package in ("..", ".", ".lock", "x/y", "20261201T101500Z-ABCDEF", "*"):
            self.refused(f"clean {CODE} {package}")
        self.assertEqual(len(self.packages()), 1)


class ServeDownloadRequestTest(ServeTestCase):
    """Odmítnutí před spuštěním `rrsync` — na něm tyto testy nezávisí."""

    OPTIONS = "-logDtpre.iLsfxCIvu --timeout=600"

    def test_paths_outside_both_shapes_are_refused(self):
        package = self.packed()["package"]
        for path in (
            ".", "/", "/etc/", "pkg/", f"pkg/{CODE}/", f"pkg/{CODE}/{package}", f"pkg/{CODE}/{package}/manifest.json",
            f"pkg/{CODE}/../{CODE}/{package}/", f"pkg/{CODE}/{package}/../", f"/pkg/{CODE}/{package}/",
            f"att/{CODE}", f"att/{CODE}/2026/", f"att/{CODE}/../", "att/../", f"/att/{CODE}/", f"cnf/{CODE}.cnf",
            f"pkg/{CODE}/20200101T000000Z-ffffff/", f"pkg/{CODE}/.lock/",
        ):
            self.refused(f"rsync --server --sender {self.OPTIONS} . {path}")

    def test_more_paths_and_missing_path_are_refused(self):
        self.assertIn("exactly one path", self.refused(
            f"rsync --server --sender {self.OPTIONS} . att/{CODE}/ att/{CODE}/"))
        self.assertIn("exactly one path", self.refused(f"rsync --server --sender {self.OPTIONS} . att/{CODE}/ /etc"))
        self.assertIn("exactly one path", self.refused(f"rsync --server --sender {self.OPTIONS} ."))
        self.refused(f"rsync --server --sender {self.OPTIONS} att/{CODE}/")

    def test_writing_to_the_source_is_refused(self):
        for command in (
            f"rsync --server {self.OPTIONS} . att/{CODE}/",
            f"rsync --server {self.OPTIONS} --sender . att/{CODE}/",
            f"rsync --sender --server {self.OPTIONS} . att/{CODE}/",
            f"rsync {self.OPTIONS} . att/{CODE}/",
        ):
            self.assertIn("only downloads are allowed", self.refused(command))

    def test_link_following_and_unsafe_options_are_refused(self):
        for option in ("--copy-unsafe-links", "--copy-links", "--copy-dirlinks"):
            self.assertIn("is not allowed", self.refused(
                f"rsync --server --sender {self.OPTIONS} {option} . att/{CODE}/"))
        for option in ("'--files-from=a b'", "--rsh=$(id)", "'--x;y'", "plain"):
            self.refused(f"rsync --server --sender {self.OPTIONS} {option} . att/{CODE}/")

    def test_foreign_source_and_source_without_attachments(self):
        self.old_package("20261201T101500Z-abcdef", 1, OTHER)
        self.assertIn("not available", self.refused(
            f"rsync --server --sender {self.OPTIONS} . pkg/{OTHER}/20261201T101500Z-abcdef/"))
        self.assertIn("not available", self.refused(f"rsync --server --sender {self.OPTIONS} . att/{OTHER}/"))
        self.assertIn("has no attachments", self.refused(
            f"rsync --server --sender {self.OPTIONS} . att/{OTHER}/", client="other-server"))

    def test_unfinished_package_cannot_be_downloaded(self):
        unfinished = self.spool / CODE / "20261201T101500Z-abcdef"
        unfinished.mkdir(parents=True)
        (unfinished / "database.sql.gz").write_bytes(b"x")
        self.assertIn("does not exist", self.refused(
            f"rsync --server --sender {self.OPTIONS} . pkg/{CODE}/20261201T101500Z-abcdef/"))

    def test_without_rrsync_the_download_fails(self):
        # PATH bez rrsync: jen falešný klient databáze a interpret.
        bare = self.root / "bare-bin"
        bare.mkdir()
        os.symlink(sys.executable, bare / "python3")
        result = self.serve(f"rsync --server --sender {self.OPTIONS} . att/{CODE}/", env={"PATH": str(bare)})
        self.assertEqual(result.returncode, 1)
        self.assertIn("rrsync is not installed", result.stderr.decode())


@unittest.skipUnless(shutil.which("rsync") and shutil.which("rrsync"), "rsync or rrsync is not installed")
class ServeDownloadTest(ServeTestCase):
    """Celá cesta přes skutečný `rsync` a `rrsync`, bez sshd."""

    def setUp(self):
        super().setUp()
        self.wrapper = self.root / "ssh-wrapper"
        self.wrapper.write_text(SSH_WRAPPER)
        self.wrapper.chmod(0o755)
        self.env.update({
            "GW_PYTHON": sys.executable, "GW_SCRIPT": str(self.gateway),
            "GW_CLIENT": CLIENT, "GW_CONFIG": str(self.config),
        })
        self.target = self.root / "target"
        self.target.mkdir()
        self.outside = self.root / "outside-secret.txt"
        self.outside.write_text("secret")

    def rsync(self, *argv: str, client: str = CLIENT):
        env = dict(self.env, GW_CLIENT=client)
        return subprocess.run(["rsync", "-e", str(self.wrapper), *argv], capture_output=True, text=True, env=env, check=False)

    def test_package_is_downloaded(self):
        package = self.packed()["package"]
        result = self.rsync("-a", "--partial-dir=.rsync-partial", "--timeout=600",
                            f"gw:pkg/{CODE}/{package}/", f"{self.target}/")
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(sorted(os.listdir(self.target)), ["database.sql.gz", "manifest.json"])
        self.assertEqual((self.target / "database.sql.gz").read_bytes(), b"x" * 1000)
        # Stažení balík na zdroji nemění; uklízí ho až `clean`.
        self.assertEqual(self.packages(), [package])

    def test_config_files_are_downloaded_with_the_package(self):
        package = self.packed(profile=CONFIG_PROFILE)["package"]
        result = self.rsync("-a", f"gw:pkg/{CODE}/{package}/", f"{self.target}/")
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(sorted(os.listdir(self.target)), ["config", "database.sql.gz", "manifest.json"])
        self.assertEqual((self.target / "config" / "sub" / "app.json").read_text(), "{}")

    def test_attachments_are_downloaded_without_following_links_out(self):
        os.symlink(self.outside, self.att / "link-out.txt")
        result = self.rsync("-a", "--safe-links", "--partial-dir=.rsync-partial", "--timeout=600",
                            f"gw:att/{CODE}/", f"{self.target}/")
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual((self.target / "2026" / "a.pdf").read_bytes(), b"a" * 10)
        self.assertEqual((self.target / "b.pdf").read_bytes(), b"b" * 20)
        self.assertFalse(os.path.lexists(self.target / "link-out.txt"))

    def test_link_out_cannot_be_read_as_a_file(self):
        os.symlink(self.outside, self.att / "link-out.txt")
        for option in ("--copy-unsafe-links", "-L"):
            result = self.rsync("-a", option, f"gw:att/{CODE}/", f"{self.target}/")
            self.assertNotEqual(result.returncode, 0, option)
            self.assertEqual(os.listdir(self.target), [], option)

    def test_writing_to_the_source_is_refused(self):
        package = self.packed()["package"]
        upload = self.root / "upload.txt"
        upload.write_text("x")
        for destination in (f"gw:att/{CODE}/", f"gw:pkg/{CODE}/{package}/"):
            result = self.rsync("-a", str(upload), destination)
            self.assertNotEqual(result.returncode, 0)
            self.assertIn("only downloads are allowed", result.stderr)
        self.assertFalse((self.att / "upload.txt").exists())
        self.assertFalse((self.spool / CODE / package / "upload.txt").exists())
        # Ani mazání na zdroji přes stažení s `--remove-source-files`.
        result = self.rsync("-a", "--remove-source-files", f"gw:att/{CODE}/", f"{self.target}/")
        self.assertNotEqual(result.returncode, 0)
        self.assertTrue((self.att / "b.pdf").exists())

    def test_other_client_gets_nothing(self):
        package = self.packed()["package"]
        for source in (f"gw:pkg/{CODE}/{package}/", f"gw:att/{CODE}/"):
            result = self.rsync("-a", source, f"{self.target}/", client="other-server")
            self.assertNotEqual(result.returncode, 0)
            self.assertIn("not available", result.stderr)
        self.assertEqual(os.listdir(self.target), [])

    def test_files_outside_the_directory_cannot_be_reached(self):
        for source in (f"gw:att/{CODE}/../", "gw:/etc/", f"gw:att/{CODE}/ /etc/hostname"):
            result = self.rsync("-a", source, f"{self.target}/")
            self.assertNotEqual(result.returncode, 0, source)
        self.assertEqual(os.listdir(self.target), [])


if __name__ == "__main__":
    unittest.main()
