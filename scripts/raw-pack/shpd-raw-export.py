#!/usr/bin/env python3
"""Brána surové vrstvy na zdrojovém serveru (#185 D49, D52, D53).

Snímek cizího systému si stahuje server Nového Shipardu sám. Jeho SSH klíč
tu ale nedostane shell: řádek v `authorized_keys` ho pustí jen do vynuceného
příkazu `serve` této brány, a ta umí pár pevných operací — vyrobit balík
baličem, nabídnout ho ke stažení, uklidit ho a nabídnout přílohy. Zápis na
zdroj neumí žádná.

Brána nezná formát žádného cizího systému. Zdroje jí do registru zapisuje
správce (příkazy níž), případně adaptér konkrétního systému.

Běží na ZDROJOVÉM serveru jako balič: jen Python 3 a standardní knihovna.
Balič hledá vedle sebe.

Správní příkazy (root):
    shpd-raw-export.py init --user=shpd
    echo "$HESLO" | shpd-raw-export.py source set oldShipard-11111111111111 \\
        --engine=mysql --database=shop --db-user=raw_reader \\
        --attachments-dir=/var/www/shop/att \\
        --config-root=/var/www/shop --config-file=config/appOptions.core.json
    shpd-raw-export.py allow oldShipard-11111111111111 shpd-dev-1
    shpd-raw-export.py key add shpd-dev-1 < id_ed25519.pub
    shpd-raw-export.py check

Hesla a klíče se čtou jen ze stdin, nikdy z argumentu.

Režim `serve` je vynucený příkaz klíče klienta, ručně se nepouští. Požadavek
čte ze `SSH_ORIGINAL_COMMAND`:
    hello                              verze, klient a jeho povolené zdroje (JSON)
    pack <kód>                         vyrobí balík; profil baliče na stdin
    rsync --server --sender … . <cesta>  stažení `pkg/<kód>/<id>/` nebo `att/<kód>/`
    clean <kód> <id>                   smaže balík
Protokol popisuje `docs/raw-layer.md`, kapitola Protokol brány.

Exit: 0 = v pořádku, 1 = chyba (u `check` nálezy; u `serve` operace selhala),
2 = špatné argumenty (u `serve` neplatný nebo nepovolený požadavek).
"""

from __future__ import annotations

import argparse
import base64
import binascii
import contextlib
import datetime
import fcntl
import json
import os
import pwd
import re
import secrets
import shlex
import shutil
import signal
import stat
import subprocess
import sys
import syslog
import tempfile
import time
from pathlib import Path

# Brána se kopíruje i do cizích rep (#185 D53) — verzi hlásí `--version`
# a operace `hello`.
GATEWAY_VERSION = "1.1.0"
PROTOCOL = "shpd.raw.gateway.v1"
REGISTRY_FORMAT = "shpd.raw.gateway.registry.v1"

DEFAULT_CONFIG_DIR = "/etc/shipard/raw-export"
DEFAULT_SPOOL_DIR = "/var/spool/shpd-raw-export"
REGISTRY_FILE = "registry.json"
CNF_DIR = "cnf"
LOCK_FILE = ".lock"

# Databázový stroj zdroje → balič vedle brány. Další stroj přinese další balič.
ENGINES = {"mysql": "raw-pack-mysql.py"}
# Stroj → (klient, nástroj na dump); v každé dvojici stačí jeden z názvů.
ENGINE_TOOLS = {"mysql": (("mariadb", "mysql"), ("mariadb-dump", "mysqldump"))}

# Stejné tvary jako `KIND_RE` a `ID_RE` baliče a `Raw\SourceCode` v Novém
# Shipardu — shodu s baličem hlídá test.
KIND_RE = re.compile(r"^[a-z][A-Za-z0-9]{1,30}$")
ID_RE = re.compile(r"^[A-Za-z0-9-]{1,40}$")
# Klient = jméno serveru Nového Shipardu.
CLIENT_RE = re.compile(r"^[a-z0-9][a-z0-9.-]{0,62}$")
USER_RE = re.compile(r"^[A-Za-z_][A-Za-z0-9_.-]{0,31}$")

SOURCE_KEYS = (
    "engine", "database", "attachmentsDir", "configRoot", "configFiles", "name", "version", "synthetic", "clients",
)
# Stejné meze jako v baliči (`CONFIG_MAX_FILES`, `CONFIG_MAX_BYTES`).
CONFIG_MAX_FILES = 20
CONFIG_MAX_BYTES = 1 << 20

# Interpret ve vynuceném příkazu. `-I` = izolovaný režim: bez proměnných
# `PYTHON*` a bez adresáře skriptu a uživatele v `sys.path`.
FORCED_PYTHON = "/usr/bin/python3"
KEY_MARK = "shpd-raw-export:"
KEY_TYPE_RE = re.compile(r"^(ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(256|384|521))$")
# Vynucený příkaz pouští sshd přes shell uživatele — cesta v něm nesmí nést
# nic, co by shell vyložil.
SHELL_SAFE_PATH_RE = re.compile(r"^/[A-Za-z0-9._/+-]*$")
NO_LOGIN_SHELLS = ("nologin", "false")

MIN_PYTHON = (3, 8)

# Balík ve spoolu: `<spool>/<kód>/<id>/`, id = UTC čas + 6 náhodných hex znaků.
PACKAGE_ID_RE = re.compile(r"^\d{8}T\d{6}Z-[0-9a-f]{6}$")
# Balič píše manifest jako poslední — bez něj balík hotový není.
PACKAGE_MANIFEST = "manifest.json"
PACKAGE_MAX_AGE = 24 * 3600

# Klíče profilu, které zná balič (`load_profile()`); hodnoty kontroluje on.
PROFILE_KEYS = ("name", "excludeTables", "excludeTablePatterns", "redactColumns", "configFiles")
PROFILE_MAX_BYTES = 1 << 20

PKG_PATH_RE = re.compile(r"^pkg/([^/]+)/([^/]+)/$")
ATT_PATH_RE = re.compile(r"^att/([^/]+)/$")
# `rrsync` požadavek dělí po mezerách a uvozovkám nerozumí — volba proto smí
# nést jen znaky, které žádné escapování nepotřebují.
RSYNC_OPTION_RE = re.compile(r"^-[A-Za-z0-9=.,_@%+:/-]+$")
# `rrsync -ro` je pouští, ale symlink v kořeni příloh mířící ven by přes ně
# klient přečetl jako soubor. Krátké `-L`, `-k`, `-K` zakáže rrsync sám.
RSYNC_DENIED_OPTIONS = ("--copy-unsafe-links", "--copy-links", "--copy-dirlinks")

SYSLOG_IDENT = "shpd-raw-export"

_CONTROL_RE = re.compile(r"[\x00-\x1f\x7f]")


class GatewayError(Exception):
    """Operace selhala — exit 1."""


class RequestError(GatewayError):
    """Neplatný nebo nepovolený požadavek klienta — exit 2."""


class Interrupted(Exception):
    """Proces dostal signál k ukončení."""


# ── Tvary ────────────────────────────────────────────────────────────────


def parse_code(code: object) -> tuple[str, str] | None:
    """Kód zdroje `<kind>-<id>` → (kind, id). `kind` pomlčku nemá, dělí se
    proto na první."""
    if not isinstance(code, str):
        return None
    kind, sep, source_id = code.partition("-")
    if sep and KIND_RE.fullmatch(kind) and ID_RE.fullmatch(source_id):
        return kind, source_id
    return None


def require_code(code: str) -> str:
    if parse_code(code) is None:
        raise GatewayError(
            f"'{code}' is not a source code — expected <kind>-<id>, e.g. oldShipard-11111111111111"
        )
    return code


def require_client(client: str) -> str:
    if not CLIENT_RE.fullmatch(client):
        raise GatewayError(
            f"'{client}' is not a client name — expected lowercase letters, digits, dots and dashes"
        )
    return client


def is_plain_text(value: object) -> bool:
    """Neprázdný řetězec bez řídicích znaků (konec řádku, tabulátor…)."""
    return isinstance(value, str) and value != "" and _CONTROL_RE.search(value) is None


def is_clean_abs_path(value: object) -> bool:
    return is_plain_text(value) and os.path.isabs(value) and ".." not in value.split("/")


def is_plain_relative_path(path: str) -> bool:
    """Relativní cesta se segmenty oddělenými `/`: bez `..`, `.`, prázdných
    segmentů, zpětného lomítka, řídicích znaků a zástupných znaků. Stejné
    pravidlo jako v baliči — skripty se kopírují každý zvlášť, proto kopie."""
    if path == "" or path.startswith("/"):
        return False
    if any(ch in "\\*?[" or ord(ch) < 0x20 or ord(ch) == 0x7F for ch in path):
        return False
    return all(segment not in ("", ".", "..") for segment in path.split("/"))


def config_files_problem(value: object) -> str | None:
    """Co je špatně na seznamu povolených konfiguračních souborů zdroje
    (cesty relativně ke kořeni konfigurace), nebo `None`."""
    if not isinstance(value, list) or not value or not all(isinstance(v, str) for v in value):
        return "must be a non-empty list of relative paths"
    if len(value) > CONFIG_MAX_FILES:
        return f"names {len(value)} files — at most {CONFIG_MAX_FILES} are allowed"
    for path in value:
        if not is_plain_relative_path(path):
            return f"path {json.dumps(path)} must be a relative path without '..', wildcards and backslashes"
    if len(set(value)) != len(value):
        return "names a file twice"
    return None


# ── Registr ──────────────────────────────────────────────────────────────


def registry_path(config_dir: str) -> str:
    return os.path.join(config_dir, REGISTRY_FILE)


def cnf_dir(config_dir: str) -> str:
    return os.path.join(config_dir, CNF_DIR)


def cnf_path(config_dir: str, code: str) -> str:
    """Option file zdroje. Cesta je pevná, v registru se neuvádí."""
    return os.path.join(config_dir, CNF_DIR, code + ".cnf")


def registry_problems(data: object) -> list[str]:
    """Všechny nálezy v registru najednou; prázdný seznam = platný."""
    if not isinstance(data, dict):
        return ["expected a JSON object"]

    problems = []
    for key in data:
        if key not in ("format", "gatewayUser", "spoolDir", "sources"):
            problems.append(f"unknown key '{key}'")
    if data.get("format") != REGISTRY_FORMAT:
        problems.append(f"'format' must be '{REGISTRY_FORMAT}'")
    user = data.get("gatewayUser")
    if not isinstance(user, str) or not USER_RE.fullmatch(user):
        problems.append("'gatewayUser' must be a user name")
    if not is_clean_abs_path(data.get("spoolDir")):
        problems.append("'spoolDir' must be an absolute path")

    sources = data.get("sources")
    if not isinstance(sources, dict):
        problems.append("'sources' must be an object")
        return problems
    for code, record in sources.items():
        where = f"sources.{code}"
        if parse_code(code) is None:
            problems.append(f"{where}: not a source code <kind>-<id>")
        if not isinstance(record, dict):
            problems.append(f"{where}: expected an object")
            continue
        for key in record:
            if key not in SOURCE_KEYS:
                problems.append(f"{where}: unknown key '{key}'")
        if record.get("engine") not in ENGINES:
            problems.append(f"{where}: 'engine' must be one of: " + ", ".join(sorted(ENGINES)))
        if not is_plain_text(record.get("database")):
            problems.append(f"{where}: 'database' is missing")
        for key in ("attachmentsDir", "configRoot"):
            if key in record and not is_clean_abs_path(record[key]):
                problems.append(f"{where}: '{key}' must be an absolute path")
        # O tom, co smí ze zdroje ven, rozhoduje registr — kořen bez seznamu
        # povolených souborů (a naopak) nedává smysl (D74).
        if ("configRoot" in record) != ("configFiles" in record):
            problems.append(f"{where}: 'configRoot' and 'configFiles' go together — both or neither")
        if "configFiles" in record:
            problem = config_files_problem(record["configFiles"])
            if problem is not None:
                problems.append(f"{where}: 'configFiles' {problem}")
        for key in ("name", "version"):
            if key in record and not is_plain_text(record[key]):
                problems.append(f"{where}: '{key}' must be a non-empty string")
        if "synthetic" in record and not isinstance(record["synthetic"], bool):
            problems.append(f"{where}: 'synthetic' must be true or false")
        clients = record.get("clients", [])
        if (
            not isinstance(clients, list)
            or not all(isinstance(c, str) and CLIENT_RE.fullmatch(c) for c in clients)
            or len(set(clients)) != len(clients)
        ):
            problems.append(f"{where}: 'clients' must be a list of distinct client names")
    return problems


def load_registry(config_dir: str) -> dict:
    """Neplatný nebo chybějící registr je chyba každé operace — nikdy tichý
    prázdný registr."""
    path = registry_path(config_dir)
    try:
        with open(path, encoding="utf-8") as f:
            data = json.load(f)
    except FileNotFoundError:
        raise GatewayError(f"registry '{path}' does not exist — run `init` first") from None
    except OSError as e:
        raise GatewayError(f"registry: cannot read '{path}': {e.strerror}") from e
    except ValueError as e:
        raise GatewayError(f"registry: '{path}' is not valid JSON: {e}") from e

    problems = registry_problems(data)
    if problems:
        raise GatewayError(f"registry '{path}' is not valid: " + "; ".join(problems))
    for record in data["sources"].values():
        record.setdefault("clients", [])
    return data


def write_registry(config_dir: str, registry: dict) -> None:
    problems = registry_problems(registry)
    if problems:
        raise GatewayError("registry would not be valid: " + "; ".join(problems))
    data = json.dumps(registry, indent=4, ensure_ascii=False) + "\n"
    write_atomic(registry_path(config_dir), data.encode("utf-8"), 0o640, owners(registry["gatewayUser"])["root"])


def source_record(registry: dict, code: str) -> dict:
    record = registry["sources"].get(code)
    if record is None:
        raise GatewayError(f"source '{code}' is not in the registry")
    return record


# ── Soubory a práva ──────────────────────────────────────────────────────


def lookup_user(name: str) -> pwd.struct_passwd:
    try:
        return pwd.getpwnam(name)
    except KeyError:
        raise GatewayError(f"user '{name}' does not exist") from None


def owners(user: str) -> dict[str, tuple[int, int]]:
    """Vlastníci podle tabulky práv: `root` = root se skupinou uživatele
    brány (brána čte, zapsat nemůže), `gateway` = uživatel brány."""
    pw = lookup_user(user)
    return {"root": (0, pw.pw_gid), "gateway": (pw.pw_uid, pw.pw_gid)}


def set_owner(path: str, owner: tuple[int, int]) -> None:
    """Bez roota (testy v dočasném adresáři) se vlastník nemění."""
    if os.geteuid() == 0:
        os.chown(path, owner[0], owner[1])


def write_atomic(path: str, data: bytes, mode: int, owner: tuple[int, int]) -> None:
    """Dočasný soubor vedle cíle + `rename`. Práva a vlastníka dostane ještě
    před přejmenováním, takže cíl nikdy není čitelnější, než má být."""
    fd, tmp = tempfile.mkstemp(dir=os.path.dirname(path), prefix=".tmp-")
    try:
        with os.fdopen(fd, "wb") as f:
            f.write(data)
            f.flush()
            os.fsync(f.fileno())
        os.chmod(tmp, mode)
        set_owner(tmp, owner)
        os.rename(tmp, path)
    except BaseException:
        with contextlib.suppress(OSError):
            os.unlink(tmp)
        raise


def permission_entries(config_dir: str, registry: dict) -> list[tuple[str, str, int]]:
    """Tabulka práv — jediné místo; nastavuje podle ní `init` a ověřuje
    `check`. Položka: (cesta, vlastník `root` | `gateway`, práva)."""
    entries = [
        (config_dir, "root", 0o750),
        (registry_path(config_dir), "root", 0o640),
        (cnf_dir(config_dir), "gateway", 0o700),
    ]
    for code in sorted(registry["sources"]):
        entries.append((cnf_path(config_dir, code), "gateway", 0o600))
    entries.append((registry["spoolDir"], "gateway", 0o700))
    return entries


def apply_permissions(config_dir: str, registry: dict) -> None:
    owner_of = owners(registry["gatewayUser"])
    for path, owner, mode in permission_entries(config_dir, registry):
        if os.path.lexists(path) and not os.path.islink(path):
            os.chmod(path, mode)
            set_owner(path, owner_of[owner])


@contextlib.contextmanager
def config_lock(config_dir: str):
    """Zámek správních příkazů, které zapisují — dvě souběžná `allow` by se
    jinak přepsala."""
    try:
        fd = os.open(os.path.join(config_dir, LOCK_FILE), os.O_RDWR | os.O_CREAT, 0o600)
    except FileNotFoundError:
        raise GatewayError(f"configuration directory '{config_dir}' does not exist — run `init` first") from None
    except OSError as e:
        raise GatewayError(f"cannot write to the configuration directory '{config_dir}': {e.strerror}") from e
    try:
        fcntl.flock(fd, fcntl.LOCK_EX)
        yield
    finally:
        os.close(fd)


def config_dir_of(args: argparse.Namespace) -> str:
    return os.path.abspath(args.config_dir)


# ── Zdroje ───────────────────────────────────────────────────────────────


def option_file_value(value: str) -> str:
    """Hodnota option file v uvozovkách; `\\` a `"` se escapují."""
    return '"' + value.replace("\\", "\\\\").replace('"', '\\"') + '"'


def option_file(user: str, password: str, host: str) -> str:
    return (
        "[client]\n"
        f"user={option_file_value(user)}\n"
        f"password={option_file_value(password)}\n"
        f"host={option_file_value(host)}\n"
    )


def read_password() -> str:
    """Jeden řádek ze stdin. Prázdné heslo projde, chybějící řádek ne."""
    line = sys.stdin.readline()
    if line == "":
        raise GatewayError("the database password is expected on stdin (one line)")
    password = line.rstrip("\r\n")
    if _CONTROL_RE.search(password):
        raise GatewayError("the database password contains a control character")
    return password


def cmd_init(args: argparse.Namespace) -> int:
    config_dir = config_dir_of(args)
    lookup_user(args.user)
    if not USER_RE.fullmatch(args.user):
        raise GatewayError(f"--user: '{args.user}' is not a usable user name")
    if args.spool_dir is not None and not is_clean_abs_path(args.spool_dir):
        raise GatewayError("--spool-dir: expected an absolute path")

    os.makedirs(config_dir, exist_ok=True)
    with config_lock(config_dir):
        if os.path.exists(registry_path(config_dir)):
            # Opakované spuštění: zdroje zůstávají.
            registry = load_registry(config_dir)
            created = False
        else:
            registry = {"format": REGISTRY_FORMAT, "gatewayUser": args.user, "spoolDir": DEFAULT_SPOOL_DIR, "sources": {}}
            created = True
        registry["gatewayUser"] = args.user
        if args.spool_dir is not None:
            registry["spoolDir"] = args.spool_dir

        os.makedirs(cnf_dir(config_dir), exist_ok=True)
        os.makedirs(registry["spoolDir"], exist_ok=True)
        write_registry(config_dir, registry)
        apply_permissions(config_dir, registry)

    print(("Created" if created else "Updated") + f" the registry in {config_dir}")
    print(f"Gateway user: {registry['gatewayUser']}")
    print(f"Spool:        {registry['spoolDir']}")
    if os.geteuid() != 0:
        print("Note: not running as root — owners were not changed.")
    return 0


def cmd_source_set(args: argparse.Namespace) -> int:
    config_dir = config_dir_of(args)
    code = require_code(args.code)
    if args.engine not in ENGINES:
        raise GatewayError(f"--engine: unknown engine '{args.engine}' — known: " + ", ".join(sorted(ENGINES)))
    for option, value in (("--database", args.database), ("--db-user", args.db_user), ("--db-host", args.db_host)):
        if not is_plain_text(value):
            raise GatewayError(f"{option}: expected a non-empty value without control characters")
    for option, value in (("--attachments-dir", args.attachments_dir), ("--config-root", args.config_root)):
        if value is not None and not is_clean_abs_path(value):
            raise GatewayError(f"{option}: expected an absolute path")
    if (args.config_root is not None) != bool(args.config_file):
        raise GatewayError(
            "--config-root and --config-file go together — the root of the config files "
            "and at least one file the source provides"
        )
    if args.config_file:
        problem = config_files_problem(args.config_file)
        if problem is not None:
            raise GatewayError(f"--config-file: {problem}")
    for option, value in (("--name", args.name), ("--version", args.source_version)):
        if value is not None and not is_plain_text(value):
            raise GatewayError(f"{option}: expected a non-empty value without control characters")
    password = read_password()

    with config_lock(config_dir):
        registry = load_registry(config_dir)
        previous = registry["sources"].get(code)
        record: dict = {"engine": args.engine, "database": args.database}
        if args.attachments_dir is not None:
            record["attachmentsDir"] = args.attachments_dir
        if args.config_root is not None:
            record["configRoot"] = args.config_root
            record["configFiles"] = list(args.config_file)
        if args.name is not None:
            record["name"] = args.name
        if args.source_version is not None:
            record["version"] = args.source_version
        if args.synthetic:
            record["synthetic"] = True
        # Povolení klientů přepsání záznamu přežijí.
        record["clients"] = list(previous["clients"]) if previous else []

        write_atomic(
            cnf_path(config_dir, code),
            option_file(args.db_user, password, args.db_host).encode("utf-8"),
            0o600,
            owners(registry["gatewayUser"])["gateway"],
        )
        registry["sources"][code] = record
        write_registry(config_dir, registry)

    print(("Updated" if previous else "Added") + f" source {code} (database '{args.database}')")
    if previous and "configRoot" in previous and "configRoot" not in record:
        print("The source no longer provides config files — the record is replaced as a whole.")
    if not record["clients"]:
        print(f"No client may use it yet — run `allow {code} <client>`.")
    return 0


def cmd_source_rm(args: argparse.Namespace) -> int:
    config_dir = config_dir_of(args)
    code = require_code(args.code)
    with config_lock(config_dir):
        registry = load_registry(config_dir)
        source_record(registry, code)
        del registry["sources"][code]
        write_registry(config_dir, registry)
        with contextlib.suppress(FileNotFoundError):
            os.unlink(cnf_path(config_dir, code))
        # Balíky zdroje ve spoolu.
        shutil.rmtree(os.path.join(registry["spoolDir"], code), ignore_errors=True)
    print(f"Removed source {code}, its option file and its packages")
    return 0


def cmd_allow(args: argparse.Namespace) -> int:
    return change_permission(args, allow=True)


def cmd_deny(args: argparse.Namespace) -> int:
    return change_permission(args, allow=False)


def change_permission(args: argparse.Namespace, allow: bool) -> int:
    """Idempotentní: opakované `allow` ani `deny` není chyba."""
    config_dir = config_dir_of(args)
    code = require_code(args.code)
    client = require_client(args.client)
    with config_lock(config_dir):
        registry = load_registry(config_dir)
        clients = source_record(registry, code)["clients"]
        if allow and client not in clients:
            clients.append(client)
            write_registry(config_dir, registry)
            print(f"Client {client} may now use source {code}")
        elif not allow and client in clients:
            clients.remove(client)
            write_registry(config_dir, registry)
            print(f"Client {client} may no longer use source {code}")
        else:
            print(f"Nothing to change — client {client} " + ("already may" if allow else "may not") + f" use source {code}")
    return 0


def cmd_list(args: argparse.Namespace) -> int:
    """Nikdy obsah `cnf/` — registr přístup k databázi nenese."""
    registry = load_registry(config_dir_of(args))
    sources = registry["sources"]
    if args.json:
        print(json.dumps(
            {"gatewayUser": registry["gatewayUser"], "spoolDir": registry["spoolDir"], "sources": sources},
            indent=4, ensure_ascii=False,
        ))
        return 0

    print(f"Gateway user: {registry['gatewayUser']}")
    print(f"Spool:        {registry['spoolDir']}")
    if not sources:
        print("No sources.")
        return 0
    for code in sorted(sources):
        record = sources[code]
        print("")
        print(code + (" (synthetic)" if record.get("synthetic") else ""))
        if "name" in record:
            print(f"    name:        {record['name']}")
        print(f"    engine:      {record['engine']}")
        print(f"    database:    {record['database']}")
        print(f"    attachments: {record.get('attachmentsDir', '—')}")
        print(f"    config root: {record.get('configRoot', '—')}")
        print(f"    config files: {', '.join(record.get('configFiles', [])) or '—'}")
        print(f"    clients:     {', '.join(record['clients']) or '—'}")
    return 0


# ── Klíče ────────────────────────────────────────────────────────────────


def gateway_path() -> str:
    return str(Path(__file__).resolve())


def gateway_home(user: str) -> str:
    """Domov uživatele brány. Samostatně, aby ho testy mohly nahradit
    a skutečného `~/.ssh` se nedotkly."""
    return lookup_user(user).pw_dir


def authorized_keys_path(user: str) -> str:
    return os.path.join(gateway_home(user), ".ssh", "authorized_keys")


def parse_public_key(text: str) -> tuple[str, str]:
    """Jeden řádek `<typ> <base64> [komentář]` → (typ, base64). Komentář se
    zahazuje; řádek s volbami před typem neprojde."""
    lines = [line for line in text.splitlines() if line.strip()]
    if len(lines) != 1:
        raise GatewayError("the public key is expected on stdin as exactly one line")
    fields = lines[0].split()
    if len(fields) < 2 or not KEY_TYPE_RE.fullmatch(fields[0]):
        raise GatewayError("not a public key — expected one line of type ssh-ed25519, ecdsa-sha2-* or ssh-rsa")
    key_type, encoded = fields[0], fields[1]
    try:
        blob = base64.b64decode(encoded, validate=True)
    except (binascii.Error, ValueError):
        raise GatewayError("not a public key — its second field is not valid base64") from None
    # Klíč nese svůj typ i uvnitř: délka (4 bajty) + název.
    name = key_type.encode("ascii")
    if blob[:4] != len(name).to_bytes(4, "big") or blob[4:4 + len(name)] != name or len(blob) <= 4 + len(name):
        raise GatewayError(f"not a public key — the data does not belong to type {key_type}")
    return key_type, encoded


def key_line(client: str, key_type: str, encoded: str, gateway: str, config_dir: str) -> str:
    """Řádek `authorized_keys`: klíč nedostane shell, jen `serve` brány.
    Klienta určuje tento řádek, ne požadavek."""
    for what, path in (("gateway", gateway), ("configuration directory", config_dir)):
        if not SHELL_SAFE_PATH_RE.fullmatch(path):
            raise GatewayError(
                f"the path of the {what} '{path}' cannot go into a forced command — "
                "use a path of letters, digits and . _ / + - only"
            )
    command = f"{FORCED_PYTHON} -I {gateway} serve --client={client} --config-dir={config_dir}"
    return f'restrict,command="{command}" {key_type} {encoded} {KEY_MARK}{client}'


def key_mark_of(line: bytes) -> str | None:
    """Klient, kterému řádek `authorized_keys` patří (značka je poslední pole)."""
    text = line.decode("utf-8", "replace").strip()
    if text == "" or text.startswith("#"):
        return None
    last = text.split()[-1]
    return last[len(KEY_MARK):] if last.startswith(KEY_MARK) else None


def rewrite_authorized_keys(user: str, client: str, new_line: str | None) -> int:
    """Odebere řádky klienta a případně přidá nový. Ostatní řádky nechá
    bajt po bajtu. Vrací počet odebraných řádků."""
    owner = owners(user)["gateway"]
    path = authorized_keys_path(user)
    try:
        with open(path, "rb") as f:
            existing = f.read()
    except FileNotFoundError:
        existing = b""

    kept = []
    removed = 0
    for line in existing.splitlines(keepends=True):
        if key_mark_of(line) == client:
            removed += 1
        else:
            kept.append(line)
    if new_line is None and removed == 0:
        return 0
    if kept and not kept[-1].endswith(b"\n"):
        kept[-1] += b"\n"
    if new_line is not None:
        kept.append(new_line.encode("utf-8") + b"\n")

    ssh_dir = os.path.dirname(path)
    if not os.path.isdir(ssh_dir):
        os.makedirs(ssh_dir, mode=0o700)
        os.chmod(ssh_dir, 0o700)
        set_owner(ssh_dir, owner)
    write_atomic(path, b"".join(kept), 0o600, owner)
    return removed


def cmd_key_add(args: argparse.Namespace) -> int:
    config_dir = config_dir_of(args)
    client = require_client(args.client)
    key_type, encoded = parse_public_key(sys.stdin.read())
    with config_lock(config_dir):
        registry = load_registry(config_dir)
        user = registry["gatewayUser"]
        removed = rewrite_authorized_keys(user, client, key_line(client, key_type, encoded, gateway_path(), config_dir))
    print(("Replaced" if removed else "Added") + f" the key of client {client} in {authorized_keys_path(user)}")
    print("The key opens only the `serve` command of this gateway — no shell.")
    return 0


def cmd_key_rm(args: argparse.Namespace) -> int:
    config_dir = config_dir_of(args)
    client = require_client(args.client)
    with config_lock(config_dir):
        registry = load_registry(config_dir)
        removed = rewrite_authorized_keys(registry["gatewayUser"], client, None)
    print(f"Removed the key of client {client}" if removed else f"Client {client} has no key — nothing to remove")
    return 0


# ── Kontrola ─────────────────────────────────────────────────────────────


def forced_command_of(line: str) -> list[str] | None:
    """Vynucený příkaz řádku `authorized_keys` rozdělený na slova."""
    match = re.search(r'command="((?:[^"\\]|\\.)*)"', line)
    if match is None:
        return None
    try:
        return shlex.split(re.sub(r"\\(.)", r"\1", match.group(1)))
    except ValueError:
        return None


def key_findings(user: str) -> list[str]:
    """Řádky se značkou brány musí mířit na existující bránu a existující
    konfigurační adresář."""
    path = authorized_keys_path(user)
    try:
        with open(path, "rb") as f:
            lines = f.read().splitlines()
    except FileNotFoundError:
        return []
    except OSError as e:
        return [f"cannot read '{path}': {e.strerror}"]

    findings = []
    for raw in lines:
        client = key_mark_of(raw)
        if client is None:
            continue
        who = f"key of client {client} in '{path}'"
        words = forced_command_of(raw.decode("utf-8", "replace"))
        if words is None or "serve" not in words:
            findings.append(f"{who}: the line has no forced command of the gateway — the key may open a shell")
            continue
        if not raw.decode("utf-8", "replace").lstrip().startswith("restrict,"):
            findings.append(f"{who}: the line does not start with 'restrict'")
        gateway = words[words.index("-I") + 1] if "-I" in words[:-1] else None
        if gateway is None or not os.path.isfile(gateway):
            findings.append(f"{who}: the gateway '{gateway}' does not exist")
        directory = next((w[len("--config-dir="):] for w in words if w.startswith("--config-dir=")), None)
        if directory is None or not os.path.isdir(directory):
            findings.append(f"{who}: the configuration directory '{directory}' does not exist")
        if f"--client={client}" not in words:
            findings.append(f"{who}: the forced command names another client")
    return findings


def permission_findings(config_dir: str, registry: dict, pw: pwd.struct_passwd | None) -> list[str]:
    owner_of = {"root": (0, pw.pw_gid), "gateway": (pw.pw_uid, pw.pw_gid)} if pw else None
    findings = []
    for path, owner, mode in permission_entries(config_dir, registry):
        try:
            st = os.lstat(path)
        except FileNotFoundError:
            # Chybějící option file hlásí kontrola zdrojů.
            if not path.endswith(".cnf"):
                findings.append(f"'{path}' does not exist")
            continue
        actual = stat.S_IMODE(st.st_mode)
        if actual != mode:
            findings.append(f"'{path}' has mode {actual:04o}, expected {mode:04o}")
        # Vlastníky jde nastavit jen pod rootem, jen pod ním se tedy i hlídají.
        if owner_of and os.geteuid() == 0 and (st.st_uid, st.st_gid) != owner_of[owner]:
            expected = "root" if owner == "root" else registry["gatewayUser"]
            findings.append(f"'{path}' is not owned by {expected} with the group of {registry['gatewayUser']}")
    return findings


def config_file_finding(real_root: str, rel: str) -> str | None:
    """Proč by povolený konfigurační soubor shodil balení, nebo `None`.
    Stejná pravidla jako balič: symlink (i v cestě), jiný než běžný soubor
    a soubor nad limit. Soubor, který na zdroji není, nálezem není — balení
    ho zapíše jako chybějící."""
    full = os.path.join(real_root, *rel.split("/"))
    parent = os.path.dirname(full)
    if os.path.realpath(parent) != parent:
        return f"the config file '{rel}' leads through a symlink"
    try:
        st = os.lstat(full)
    except (FileNotFoundError, NotADirectoryError):
        return None
    except OSError as e:
        return f"the config file '{rel}' cannot be read: {e.strerror}"
    if stat.S_ISLNK(st.st_mode):
        return f"the config file '{rel}' is a symlink"
    if not stat.S_ISREG(st.st_mode):
        return f"the config file '{rel}' is not a regular file"
    if st.st_size > CONFIG_MAX_BYTES:
        return f"the config file '{rel}' is larger than {CONFIG_MAX_BYTES} bytes"
    return None


def cmd_check(args: argparse.Namespace) -> int:
    config_dir = config_dir_of(args)
    findings = []

    if sys.version_info < MIN_PYTHON:
        findings.append(
            f"Python {sys.version_info[0]}.{sys.version_info[1]} is too old — "
            f"at least {MIN_PYTHON[0]}.{MIN_PYTHON[1]} is needed"
        )
    if not os.access(FORCED_PYTHON, os.X_OK):
        findings.append(f"'{FORCED_PYTHON}' is missing — the forced command of the keys runs it")
    for tool in ("rsync", "rrsync"):
        if shutil.which(tool) is None:
            findings.append(f"'{tool}' is not installed — packages and attachments cannot be downloaded")
    for engine in sorted(ENGINES):
        packer = os.path.join(os.path.dirname(gateway_path()), ENGINES[engine])
        if not os.path.isfile(packer):
            findings.append(f"the packer '{packer}' of engine '{engine}' is missing")
        for names in ENGINE_TOOLS[engine]:
            if not any(shutil.which(name) for name in names):
                findings.append(f"none of the tools of engine '{engine}' is installed: " + ", ".join(names))

    try:
        registry = load_registry(config_dir)
    except GatewayError as e:
        registry = None
        findings.append(str(e))

    if registry is not None:
        user = registry["gatewayUser"]
        try:
            pw = lookup_user(user)
        except GatewayError as e:
            pw = None
            findings.append(f"gateway user: {e}")
        if pw is not None:
            if os.path.basename(pw.pw_shell) in NO_LOGIN_SHELLS:
                findings.append(
                    f"gateway user '{user}' has the shell '{pw.pw_shell}' — sshd runs the forced command "
                    "through the user's shell, so no client can connect"
                )
            findings += key_findings(user)
        findings += permission_findings(config_dir, registry, pw)

        for code in sorted(registry["sources"]):
            record = registry["sources"][code]
            if not os.path.isfile(cnf_path(config_dir, code)):
                findings.append(f"source {code} has no option file '{cnf_path(config_dir, code)}' — run `source set` again")
            directory = record.get("attachmentsDir")
            if directory is not None and not os.path.isdir(directory):
                findings.append(f"source {code}: the attachments directory '{directory}' does not exist")
            directory = record.get("configRoot")
            if directory is not None and not os.path.isdir(directory):
                findings.append(f"source {code}: the config root '{directory}' does not exist")
            elif directory is not None:
                real_root = os.path.realpath(directory)
                for rel in record.get("configFiles", []):
                    finding = config_file_finding(real_root, rel)
                    if finding is not None:
                        findings.append(f"source {code}: {finding} — packing a profile that names it would fail")

    if os.geteuid() != 0:
        print("Note: not running as root — owners are not checked.")
    if not findings:
        print("OK — no findings")
        return 0
    for finding in findings:
        print("- " + finding)
    print(f"{len(findings)} finding" + ("" if len(findings) == 1 else "s"))
    return 1


# ── Režim `serve` (vynucený příkaz) ──────────────────────────────────────


def log_line(client: str, operation: str, code: str, result: str, seconds: float) -> str:
    """Řádek do syslogu. Nese jen klienta, operaci, kód zdroje, výsledek
    a trvání — profil ani obsah balíku nikdy."""
    return f"client={client} op={operation} source={code} result={result} duration={seconds:.1f}s"


class Call:
    """Jedno volání `serve` — co o něm půjde do syslogu. Operace a kód se
    vyplní, až když jsou ověřené, takže se do logu nedostane text klienta."""

    def __init__(self, client: str):
        self.client = client
        self.operation = "-"
        self.code = "-"
        self.started = time.monotonic()
        self.logged = False

    def log(self, result: str) -> None:
        if self.logged:
            return
        self.logged = True
        syslog.openlog(SYSLOG_IDENT, syslog.LOG_PID, syslog.LOG_DAEMON)
        syslog.syslog(
            syslog.LOG_INFO,
            log_line(self.client, self.operation, self.code, result, time.monotonic() - self.started),
        )


def original_command() -> list[str]:
    """Požadavek klienta ze `SSH_ORIGINAL_COMMAND`, rozdělený na slova."""
    command = os.environ.get("SSH_ORIGINAL_COMMAND", "")
    if command.strip() == "":
        raise RequestError("interactive login is not allowed")
    try:
        words = shlex.split(command)
    except ValueError:
        raise RequestError("the request cannot be parsed") from None
    if not words:
        raise RequestError("interactive login is not allowed")
    return words


def allowed_source(call: Call, registry: dict, code: str, client: str) -> dict:
    """Záznam zdroje, který má klient povolený. Neznámý a nepovolený zdroj
    dávají stejnou odpověď — klient nemá zjistit, jaké zdroje server má."""
    record = registry["sources"].get(code) if parse_code(code) is not None else None
    if record is None or client not in record["clients"]:
        shown = f"'{code}'" if parse_code(code) is not None else "of that code"
        raise RequestError(f"source {shown} is not available to client {client} (unknown or not allowed)")
    call.code = code
    return record


def require_package_id(package_id: str) -> str:
    if not PACKAGE_ID_RE.fullmatch(package_id):
        raise RequestError("not a package id")
    return package_id


def is_package(directory: str) -> bool:
    return (
        not os.path.islink(directory)
        and os.path.isdir(directory)
        and os.path.isfile(os.path.join(directory, PACKAGE_MANIFEST))
    )


def remove_entry(path: str) -> None:
    if os.path.islink(path) or not os.path.isdir(path):
        with contextlib.suppress(OSError):
            os.unlink(path)
    else:
        shutil.rmtree(path, ignore_errors=True)


@contextlib.contextmanager
def source_lock(source_dir: str):
    """Neblokující zámek zdroje ve spoolu. Dává deskriptor zámku, nebo
    `None`, když zdroj právě balí jiné volání."""
    fd = os.open(os.path.join(source_dir, LOCK_FILE), os.O_RDWR | os.O_CREAT, 0o600)
    try:
        try:
            fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            yield None
            return
        yield fd
    finally:
        os.close(fd)


def sweep_spool(spool: str) -> None:
    """Smaže ze spoolu, co je starší než 24 h — balíky, které klient
    neuklidil, a zbytky po zabitém balení. Zdroj, který se právě balí,
    přeskočí. Úklid nikdy neshodí operaci."""
    try:
        names = os.listdir(spool)
    except OSError:
        return
    limit = time.time() - PACKAGE_MAX_AGE
    for name in names:
        source_dir = os.path.join(spool, name)
        if parse_code(name) is None or os.path.islink(source_dir) or not os.path.isdir(source_dir):
            continue
        try:
            old = [
                entry for entry in os.listdir(source_dir)
                if entry != LOCK_FILE and os.lstat(os.path.join(source_dir, entry)).st_mtime < limit
            ]
            if not old:
                continue
            with source_lock(source_dir) as lock_fd:
                if lock_fd is None:
                    continue
                for entry in old:
                    remove_entry(os.path.join(source_dir, entry))
        except OSError:
            continue


def python_argv() -> list[str]:
    return [sys.executable or FORCED_PYTHON, "-I"]


def packer_path(engine: str) -> str:
    """Balič leží vedle brány."""
    return os.path.join(os.path.dirname(gateway_path()), ENGINES[engine])


def packer_version(engine: str) -> str | None:
    """Verze baliče jeho voláním s `--version` (`<verze> <formát>`); `None`,
    když balič chybí nebo neodpoví."""
    try:
        result = subprocess.run(
            python_argv() + [packer_path(engine), "--version"],
            stdin=subprocess.DEVNULL, capture_output=True, text=True, timeout=30, check=False,
        )
    except (OSError, subprocess.TimeoutExpired):
        return None
    words = result.stdout.split()
    return words[0] if result.returncode == 0 and words else None


def op_hello(call: Call, registry: dict, config_dir: str, client: str, words: list[str]) -> None:
    if len(words) != 1:
        raise RequestError("usage: hello")
    sources = [
        {
            "code": code,
            "name": record.get("name"),
            "synthetic": bool(record.get("synthetic", False)),
            "hasAttachments": "attachmentsDir" in record,
            # Soubory, které zdroj smí poskytnout — prázdné = žádnou konfiguraci.
            "configFiles": list(record.get("configFiles", [])),
        }
        for code, record in sorted(registry["sources"].items())
        if client in record["clients"]
    ]
    print(json.dumps({
        "protocol": PROTOCOL,
        "gateway": GATEWAY_VERSION,
        "packers": {engine: packer_version(engine) for engine in sorted(ENGINES)},
        "client": client,
        "sources": sources,
    }, ensure_ascii=False))


def read_profile() -> tuple[bytes, bool]:
    """Profil baliče ze stdin: JSON objekt jen s klíči, které balič zná.
    Hodnoty kontroluje balič sám. Vrací (bajty profilu, chce profil
    konfigurační soubory zdroje?)."""
    data = sys.stdin.buffer.read(PROFILE_MAX_BYTES + 1)
    if len(data) > PROFILE_MAX_BYTES:
        raise RequestError("the profile on stdin is larger than 1 MiB")
    try:
        profile = json.loads(data.decode("utf-8"))
    except (UnicodeDecodeError, ValueError):
        raise RequestError("the profile on stdin is not valid JSON") from None
    if not isinstance(profile, dict):
        raise RequestError("the profile on stdin must be a JSON object")
    unknown = sorted(key for key in profile if key not in PROFILE_KEYS)
    if unknown:
        raise RequestError(
            "the profile has keys the packer does not know: " + ", ".join(json.dumps(key) for key in unknown)
        )
    return data, bool(profile.get("configFiles"))


def database_bytes(engine: str, option_file_path: str, database: str) -> int:
    """Velikost databáze zdroje (`data_length + index_length`) dotazem přes
    jeho option file. Další databázový stroj přinese vlastní dotaz."""
    client = next((path for path in map(shutil.which, ENGINE_TOOLS[engine][0]) if path), None)
    if client is None:
        raise GatewayError("no database client is installed: " + ", ".join(ENGINE_TOOLS[engine][0]))
    sql = (
        "SELECT IFNULL(SUM(data_length + index_length), 0) FROM information_schema.TABLES "
        "WHERE TABLE_SCHEMA = DATABASE()"
    )
    # `--defaults-file` musí být první přepínač.
    argv = [client, f"--defaults-file={option_file_path}", "--batch", "--skip-column-names", "-e", sql, database]
    try:
        result = subprocess.run(argv, stdin=subprocess.DEVNULL, capture_output=True, text=True, timeout=300, check=False)
    except (OSError, subprocess.TimeoutExpired) as e:
        raise GatewayError(f"cannot measure the database: {e}") from e
    if result.returncode != 0:
        raise GatewayError(
            "cannot measure the database: " + (result.stderr.strip() or f"client exited with {result.returncode}")
        )
    try:
        return int(result.stdout.strip().split(".")[0])
    except ValueError:
        raise GatewayError("cannot measure the database: unexpected answer of the client") from None


def low_priority_prefix() -> list[str]:
    """Balení nemá brzdit zdrojový systém."""
    prefix = []
    nice = shutil.which("nice")
    if nice:
        prefix += [nice, "-n", "10"]
    ionice = shutil.which("ionice")
    if ionice:
        prefix += [ionice, "-c2", "-n7"]
    return prefix


def run_packer(argv: list[str], lock_fd: int) -> int:
    """Stdout i stderr baliče jdou na stderr brány — klient je ukazuje jako
    průběh, stdout brány nese jen výsledek. Balič dědí zámek zdroje: kdyby
    bránu něco zabilo, zdroj zůstane zamčený, dokud balič neskončí."""
    sys.stdout.flush()
    sys.stderr.flush()
    process = subprocess.Popen(argv, stdin=subprocess.DEVNULL, stdout=2, stderr=2, pass_fds=(lock_fd,))
    try:
        return process.wait()
    except BaseException:
        process.terminate()
        try:
            process.wait(timeout=10)
        except subprocess.TimeoutExpired:
            process.kill()
            process.wait()
        raise


def package_size(directory: str) -> tuple[int, int]:
    files = total = 0
    for dirpath, _, filenames in os.walk(directory):
        for name in filenames:
            files += 1
            total += os.lstat(os.path.join(dirpath, name)).st_size
    return files, total


def op_pack(call: Call, registry: dict, config_dir: str, client: str, words: list[str]) -> None:
    if len(words) != 2:
        raise RequestError("usage: pack <code> (the profile of the packer on stdin)")
    code = words[1]
    record = allowed_source(call, registry, code, client)
    profile, wants_config = read_profile()
    kind, source_id = parse_code(code)

    option_file_path = cnf_path(config_dir, code)
    if not os.path.isfile(option_file_path):
        raise GatewayError(f"source {code} has no option file on the source server")
    packer = packer_path(record["engine"])
    if not os.path.isfile(packer):
        raise GatewayError(f"the packer of engine '{record['engine']}' is missing on the source server")

    source_dir = os.path.join(registry["spoolDir"], code)
    os.makedirs(source_dir, mode=0o700, exist_ok=True)
    with source_lock(source_dir) as lock_fd:
        if lock_fd is None:
            raise GatewayError(f"source {code} is being packed by another call — try again later")

        # Předchozí balíky zdroje (i zbytky po zabitém balení).
        for entry in os.listdir(source_dir):
            if entry != LOCK_FILE:
                remove_entry(os.path.join(source_dir, entry))

        size = database_bytes(record["engine"], option_file_path, record["database"])
        free = shutil.disk_usage(source_dir).free
        if free < (size + 1) // 2:
            raise GatewayError(
                f"not enough free space in the spool: {free} bytes free, the database has {size} bytes "
                "and at least half of that is needed"
            )

        package_id = (
            datetime.datetime.now(datetime.timezone.utc).strftime("%Y%m%dT%H%M%SZ") + "-" + secrets.token_hex(3)
        )
        out = os.path.join(source_dir, package_id)
        profile_path = os.path.join(source_dir, f".profile-{package_id}.json")

        # `-u`: výstup baliče bez bufferu, jinak by průběh dorazil až na konci.
        argv = low_priority_prefix() + python_argv() + [
            "-u", packer,
            "--defaults-file", option_file_path,
            "--database", record["database"],
            "--source-kind", kind,
            "--source-id", source_id,
            "--profile", profile_path,
            "--out", out,
        ]
        if "attachmentsDir" in record:
            argv += ["--attachments-dir", record["attachmentsDir"]]
        # Kořen konfigurace jen pro profil, který nějaké soubory chce (D74),
        # a vždy se seznamem souborů, které zdroj smí poskytnout: bez
        # `--config-allow` by balič vzal cokoli, co profil klienta jmenuje.
        # Tvar s `=` — cesta smí začínat pomlčkou.
        allowed = record.get("configFiles", [])
        if wants_config and "configRoot" in record and allowed:
            argv += ["--config-root", record["configRoot"]]
            argv += [f"--config-allow={path}" for path in allowed]
        if "name" in record:
            argv += ["--source-name", record["name"]]
        if "version" in record:
            argv += ["--source-version", record["version"]]
        if record.get("synthetic"):
            argv.append("--synthetic")

        print(f"Packing source {code} as package {package_id}…", file=sys.stderr)
        try:
            fd = os.open(profile_path, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
            with os.fdopen(fd, "wb") as f:
                f.write(profile)
            exit_code = run_packer(argv, lock_fd)
            if exit_code != 0:
                raise GatewayError(f"the packer failed (exit {exit_code})")
            if not is_package(out):
                raise GatewayError("the packer left no package")
        except BaseException:
            # Rozpracovaný balík maže balič sám; tohle je pojistka.
            shutil.rmtree(out, ignore_errors=True)
            raise
        finally:
            with contextlib.suppress(OSError):
                os.unlink(profile_path)

        files, total = package_size(out)

    print(json.dumps({"package": package_id, "path": f"pkg/{code}/{package_id}/", "files": files, "bytes": total}))


def download_directory(call: Call, registry: dict, client: str, path: str) -> str:
    """Adresář, který požadavek smí číst: balík ve spoolu, nebo kořen příloh
    zdroje. Cesta s `..`, absolutní cesta i cokoli jiného neprojde."""
    match = PKG_PATH_RE.fullmatch(path)
    if match:
        code = match.group(1)
        allowed_source(call, registry, code, client)
        package_id = require_package_id(match.group(2))
        directory = os.path.join(registry["spoolDir"], code, package_id)
        if not is_package(directory):
            raise RequestError(f"package {package_id} of source {code} does not exist")
        return directory

    match = ATT_PATH_RE.fullmatch(path)
    if match:
        code = match.group(1)
        record = allowed_source(call, registry, code, client)
        directory = record.get("attachmentsDir")
        if directory is None:
            raise RequestError(f"source {code} has no attachments")
        if not os.path.isdir(directory):
            raise GatewayError(f"the attachments directory of source {code} does not exist on the source server")
        return directory

    raise RequestError("the path must be pkg/<code>/<package>/ or att/<code>/")


def op_rsync(call: Call, registry: dict, config_dir: str, client: str, words: list[str]) -> None:
    """Stažení balíku nebo příloh. Brána ověří tvar a cestu, cestu přepíše
    na `.` a předá řízení `rrsync -ro <adresář>` — volby rsync hlídá on."""
    # `--sender` = server posílá, tedy čtení ze zdroje.
    if words[1:3] != ["--server", "--sender"]:
        raise RequestError("only downloads are allowed (rsync --server --sender …)")
    try:
        dot = words.index(".", 3)
    except ValueError:
        raise RequestError("not an rsync download request") from None
    options, paths = words[3:dot], words[dot + 1:]
    if len(paths) != 1:
        raise RequestError("exactly one path is allowed")
    for option in options:
        if not RSYNC_OPTION_RE.fullmatch(option):
            raise RequestError("the request has an rsync option the gateway does not accept")
        if option.split("=", 1)[0] in RSYNC_DENIED_OPTIONS:
            raise RequestError(f"rsync option {option.split('=', 1)[0]} is not allowed")

    directory = download_directory(call, registry, client, paths[0])
    rrsync = shutil.which("rrsync")
    if rrsync is None:
        # Žádný záložní holý rsync — bez rrsync by klient nebyl omezený na adresář.
        raise GatewayError("rrsync is not installed on the source server — nothing can be downloaded")

    env = dict(os.environ)
    env["SSH_ORIGINAL_COMMAND"] = " ".join(["rsync", "--server", "--sender"] + options + [".", "."])
    call.log("download")
    sys.stdout.flush()
    sys.stderr.flush()
    os.execvpe(rrsync, ["rrsync", "-ro", directory], env)


def op_clean(call: Call, registry: dict, config_dir: str, client: str, words: list[str]) -> None:
    """Idempotentní: balík, který neexistuje, je v pořádku."""
    if len(words) != 3:
        raise RequestError("usage: clean <code> <package>")
    code = words[1]
    allowed_source(call, registry, code, client)
    package_id = require_package_id(words[2])
    directory = os.path.join(registry["spoolDir"], code, package_id)
    removed = os.path.isdir(directory) and not os.path.islink(directory)
    if removed:
        shutil.rmtree(directory)
    print(json.dumps({"package": package_id, "removed": removed}))


OPERATIONS = {"hello": op_hello, "pack": op_pack, "rsync": op_rsync, "clean": op_clean}


def raise_interrupted(signum, frame) -> None:
    raise Interrupted()


def cmd_serve(args: argparse.Namespace) -> int:
    os.umask(0o077)
    # Klienta určuje řádek `authorized_keys`, požadavek ho nemění.
    client = args.client if CLIENT_RE.fullmatch(args.client) else None
    call = Call(client or "invalid")
    try:
        # Ukončení (zavřené spojení, kill) má uklidit dočasný profil a balič.
        signal.signal(signal.SIGTERM, raise_interrupted)
        signal.signal(signal.SIGHUP, raise_interrupted)
        if client is None:
            raise GatewayError("the forced command names an invalid client")
        words = original_command()
        operation = OPERATIONS.get(words[0])
        if operation is None:
            raise RequestError("unknown operation — the gateway knows hello, pack, clean and rsync downloads")
        call.operation = words[0]

        config_dir = config_dir_of(args)
        registry = load_registry(config_dir)
        sweep_spool(registry["spoolDir"])
        operation(call, registry, config_dir, client, words)
        sys.stdout.flush()
    except RequestError as e:
        call.log("refused")
        print(f"ERROR: {e}", file=sys.stderr)
        return 2
    except GatewayError as e:
        call.log("failed")
        print(f"ERROR: {e}", file=sys.stderr)
        return 1
    except (Interrupted, KeyboardInterrupt):
        call.log("interrupted")
        with contextlib.suppress(OSError):
            print("ERROR: interrupted", file=sys.stderr)
        return 1
    except OSError as e:
        call.log("failed")
        with contextlib.suppress(OSError):
            print(f"ERROR: {e.strerror or e}", file=sys.stderr)
        return 1
    call.log("ok")
    return 0


# ── Příkazová řádka ──────────────────────────────────────────────────────


def build_parser() -> argparse.ArgumentParser:
    common = argparse.ArgumentParser(add_help=False)
    common.add_argument(
        "--config-dir", default=DEFAULT_CONFIG_DIR,
        help=f"configuration directory with the registry (default {DEFAULT_CONFIG_DIR})",
    )

    parser = argparse.ArgumentParser(
        prog="shpd-raw-export",
        description=__doc__,
        formatter_class=argparse.RawDescriptionHelpFormatter,
    )
    # Vypíše `<verze> <protokol>`.
    parser.add_argument("--version", action="version", version=f"{GATEWAY_VERSION} {PROTOCOL}")
    commands = parser.add_subparsers(dest="command", metavar="<command>")
    commands.required = True

    init = commands.add_parser("init", parents=[common], help="create the configuration directory, the registry and the spool")
    init.add_argument("--user", required=True, help="user the gateway runs as (the one clients connect to)")
    init.add_argument("--spool-dir", help=f"directory for packages (default {DEFAULT_SPOOL_DIR})")
    init.set_defaults(func=cmd_init)

    source = commands.add_parser("source", help="add, change or remove a source")
    source_commands = source.add_subparsers(dest="source_command", metavar="set|rm")
    source_commands.required = True
    source_set = source_commands.add_parser("set", parents=[common], help="add or replace a source; the database password is read from stdin")
    source_set.add_argument("code", help="source code <kind>-<id>")
    source_set.add_argument("--engine", required=True, help="database engine: " + ", ".join(sorted(ENGINES)))
    source_set.add_argument("--database", required=True, help="database of the source")
    source_set.add_argument("--db-user", required=True, help="database account (SELECT on the database is enough)")
    source_set.add_argument("--db-host", default="localhost", help="database host (default localhost)")
    source_set.add_argument("--attachments-dir", help="root of the attachments of the source")
    source_set.add_argument(
        "--config-root",
        help="root of the config files of the source (for 'configFiles' of the profile); needs --config-file. "
             "The record is replaced as a whole: without both options the source stops providing config files",
    )
    source_set.add_argument(
        "--config-file", action="append", default=[], metavar="PATH",
        help="config file the source may provide, relative to --config-root (repeatable, at most "
             f"{CONFIG_MAX_FILES}); files of a profile that are not listed here never leave the source. "
             "Repeat every one of them whenever you run `source set` again",
    )
    source_set.add_argument("--name", help="human name of the source")
    source_set.add_argument("--version", dest="source_version", help="version of the source system")
    source_set.add_argument("--synthetic", action="store_true", help="the data is generated test data, not real")
    source_set.set_defaults(func=cmd_source_set)
    source_rm = source_commands.add_parser("rm", parents=[common], help="remove a source, its option file and its packages")
    source_rm.add_argument("code")
    source_rm.set_defaults(func=cmd_source_rm)

    for name, func, text in (
        ("allow", cmd_allow, "let a client use a source"),
        ("deny", cmd_deny, "stop a client from using a source"),
    ):
        permission = commands.add_parser(name, parents=[common], help=text)
        permission.add_argument("code")
        permission.add_argument("client")
        permission.set_defaults(func=func)

    listing = commands.add_parser("list", parents=[common], help="list the sources and the clients allowed to use them")
    listing.add_argument("--json", action="store_true")
    listing.set_defaults(func=cmd_list)

    key = commands.add_parser("key", help="install or remove the SSH key of a client")
    key_commands = key.add_subparsers(dest="key_command", metavar="add|rm")
    key_commands.required = True
    key_add = key_commands.add_parser("add", parents=[common], help="install the public key of a client; the key is read from stdin")
    key_add.add_argument("client")
    key_add.set_defaults(func=cmd_key_add)
    key_rm = key_commands.add_parser("rm", parents=[common], help="remove the key of a client")
    key_rm.add_argument("client")
    key_rm.set_defaults(func=cmd_key_rm)

    check = commands.add_parser("check", parents=[common], help="verify the prerequisites, the permissions and the keys")
    check.set_defaults(func=cmd_check)

    serve = commands.add_parser("serve", parents=[common], help="forced command of a client key — not meant to be run by hand")
    serve.add_argument("--client", required=True, help="client the key belongs to")
    serve.set_defaults(func=cmd_serve)

    return parser


def main(argv: list[str]) -> int:
    args = build_parser().parse_args(argv)
    try:
        return args.func(args)
    except GatewayError as e:
        print(f"ERROR: {e}", file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
