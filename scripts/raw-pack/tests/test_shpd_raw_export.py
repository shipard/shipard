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


if __name__ == "__main__":
    unittest.main()
