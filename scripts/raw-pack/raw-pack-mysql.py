#!/usr/bin/env python3
"""Balič surové vrstvy pro zdroje na MariaDB / MySQL (#185 D17, D21, D28).

Vyrobí balík `shpd.raw.package.v1` — adresář s `manifest.json`, dumpem
databáze `database.sql.gz`, (volitelně) seznamem příloh `attachments.tsv`
a (volitelně) konfiguračními soubory zdroje v `config/`. Balík načte Nový
Shipard příkazem `shpd-ds raw-load`.

Běží na ZDROJOVÉM serveru, kde Nový Shipard není: jen Python 3 a standardní
knihovna, k tomu klient `mariadb` / `mysql` a `mariadb-dump` / `mysqldump`.
Na zdroji nic nemění — jen čte.

Použití:
    raw-pack-mysql.py --defaults-file ~/.raw-pack.cnf --database shop \\
        --source-kind oldShipard --source-id 11111111111111 \\
        --profile profile.json --attachments-dir /var/www/att --out /tmp/pkg

Heslo k databázi se bere jen z option file (`--defaults-file`, práva 0600) —
nikdy z argumentu ani z proměnné prostředí. Přílohy se NEKOPÍRUJÍ: do balíku
jde jen jejich seznam (cesta, velikost), soubory se pak synchronizují zvlášť
(viz README).

Konfigurační soubory (`configFiles` profilu, D74) se KOPÍRUJÍ beze změny
z adresáře `--config-root` do `config/<cesta>`: jen běžné soubory do 1 MB,
žádné symlinky. Soubor, který na zdroji není, se jen zapíše do manifestu jako
chybějící (`reason: absent`). Tajemství se v nich nemažou — profil smí
jmenovat jen soubory bez tajemství.

Co smí ze zdroje ven, říká strana zdroje: s aspoň jedním `--config-allow`
balič zkopíruje jen soubory profilu, které v seznamu jsou; ostatní zapíše
jako chybějící (`reason: notProvided`) a neotevře je. Přepínač předává brána
`shpd-raw-export` z registru zdroje. Bez něj (ruční balení, profil i kořen
dává člověk) jsou povolené všechny soubory profilu.

Sloupce s tajemstvím (`redactColumns` profilu, D39) balič z dumpu NEMAŽE —
`mysqldump` sloupec vynechat neumí. Zapíše je do manifestu a vynuluje je až
`raw-load`, dřív než komukoli přidělí čtení. Balík proto tajemství nese: je
čitelný jen pro vlastníka a po načtení se má smazat.

Exit: 0 = balík hotový, 1 = chyba (rozpracovaný balík se smaže), 2 = špatné
argumenty.
"""

from __future__ import annotations

import argparse
import datetime
import errno
import hashlib
import json
import os
import re
import shutil
import stat
import subprocess
import sys
import zlib
from pathlib import Path

# Balič se kopíruje i do cizích rep (#185 D53) — verzi hlásí `--version`
# a přes bránu `shpd-raw-export` operace `hello`.
PACKER_VERSION = "1.1.0"
FORMAT = "shpd.raw.package.v1"
DUMP_FILE = "database.sql.gz"
LIST_FILE = "attachments.tsv"
MANIFEST_FILE = "manifest.json"
CONFIG_DIR = "config"
CONFIG_MAX_FILES = 20
CONFIG_MAX_BYTES = 1 << 20
# Důvod chybějícího konfiguračního souboru v manifestu.
REASON_ABSENT = "absent"  # soubor na zdroji neexistuje
REASON_NOT_PROVIDED = "notProvided"  # zdroj ho neposkytuje (není povolený, nebo chybí kořen)
DUMP_END_MARKER = b"-- Dump completed"

KIND_RE = re.compile(r"^[a-z][A-Za-z0-9]{1,30}$")
ID_RE = re.compile(r"^[A-Za-z0-9-]{1,40}$")

CHUNK = 1 << 20
TAIL_BYTES = 4096


class PackError(Exception):
    """Chyba, po které balík nevznikne."""


# ── Profil ───────────────────────────────────────────────────────────────


def load_profile(path: str) -> dict:
    """Načte profil `{"name", "excludeTables", "excludeTablePatterns",
    "redactColumns", "configFiles"}` — všechno kromě názvu je nepovinné."""
    try:
        data = json.loads(Path(path).read_text(encoding="utf-8"))
    except OSError as e:
        raise PackError(f"profile: cannot read '{path}': {e.strerror}") from e
    except ValueError as e:
        raise PackError(f"profile: '{path}' is not valid JSON: {e}") from e

    if not isinstance(data, dict):
        raise PackError("profile: expected a JSON object")
    name = data.get("name")
    if not isinstance(name, str) or name == "":
        raise PackError("profile: 'name' is missing")

    profile = {"name": name}
    for key in ("excludeTables", "excludeTablePatterns"):
        value = data.get(key, [])
        if not isinstance(value, list) or not all(isinstance(v, str) and v != "" for v in value):
            raise PackError(f"profile: '{key}' must be a list of non-empty strings")
        profile[key] = value
    profile["redactColumns"] = parse_redact_columns(data.get("redactColumns", {}))
    profile["configFiles"] = parse_config_paths(data.get("configFiles", []), "profile: 'configFiles'")
    return profile


def parse_redact_columns(value: object) -> dict[str, list[str]]:
    """`redactColumns`: přesný název tabulky → neprázdný seznam přesných
    názvů sloupců s tajemstvím (D39)."""
    if not isinstance(value, dict):
        raise PackError("profile: 'redactColumns' must be an object: table name -> list of column names")
    for table, columns in value.items():
        if table == "":
            raise PackError("profile: 'redactColumns' has an empty table name")
        if not isinstance(columns, list) or not columns or not all(isinstance(c, str) and c != "" for c in columns):
            raise PackError(f"profile: 'redactColumns.{table}' must be a non-empty list of non-empty column names")
        if len(set(columns)) != len(columns):
            raise PackError(f"profile: 'redactColumns.{table}' names a column twice")
    return {table: list(columns) for table, columns in value.items()}


def is_plain_relative_path(path: str) -> bool:
    """Relativní cesta se segmenty oddělenými `/`: bez `..`, `.`, prázdných
    segmentů, zpětného lomítka, řídicích znaků a zástupných znaků."""
    if path == "" or path.startswith("/"):
        return False
    if any(ch in "\\*?[" or ord(ch) < 0x20 or ord(ch) == 0x7F for ch in path):
        return False
    return all(segment not in ("", ".", "..") for segment in path.split("/"))


def parse_config_paths(value: object, what: str) -> list[str]:
    """Seznam cest konfiguračních souborů zdroje relativně ke
    `--config-root` (D74) — vyjmenované, nejvýš 20, každá nejvýš jednou.
    Stejná pravidla pro `configFiles` profilu i pro `--config-allow`."""
    if not isinstance(value, list) or not all(isinstance(v, str) for v in value):
        raise PackError(f"{what} must be a list of relative paths")
    if len(value) > CONFIG_MAX_FILES:
        raise PackError(f"{what} names {len(value)} files — at most {CONFIG_MAX_FILES} are allowed")
    for path in value:
        if not is_plain_relative_path(path):
            raise PackError(
                f"{what} path '{path}' must be a relative path "
                "without '..', wildcards and backslashes"
            )
    if len(set(value)) != len(value):
        raise PackError(f"{what} names a file twice")
    return list(value)


def like_to_regex(pattern: str) -> re.Pattern:
    """SQL `LIKE` vzor jako regulární výraz: `%` cokoli, `_` jeden znak,
    `\\` ruší význam následujícího znaku. Bez ohledu na velikost písmen,
    stejně jako `LIKE` nad názvy tabulek."""
    out = []
    i = 0
    while i < len(pattern):
        ch = pattern[i]
        if ch == "\\" and i + 1 < len(pattern):
            out.append(re.escape(pattern[i + 1]))
            i += 2
            continue
        if ch == "%":
            out.append(".*")
        elif ch == "_":
            out.append(".")
        else:
            out.append(re.escape(ch))
        i += 1
    return re.compile("".join(out), re.IGNORECASE | re.DOTALL)


def select_tables(tables: list[str], profile: dict) -> tuple[list[str], list[str]]:
    """Rozdělí tabulky na ty, které jdou do dumpu, a vynechané profilem."""
    exact = set(profile["excludeTables"])
    patterns = [like_to_regex(p) for p in profile["excludeTablePatterns"]]
    included, excluded = [], []
    for table in tables:
        if table in exact or any(p.fullmatch(table) for p in patterns):
            excluded.append(table)
        else:
            included.append(table)
    return included, excluded


# ── Tajemství ────────────────────────────────────────────────────────────

# Sloupec vypadá jako tajemství, když jeho název obsahuje některou z těchto
# částí — bez ohledu na velikost písmen (#185 D39). Totéž pravidlo drží Nový
# Shipard (`Raw\SecretLikeColumns`); shodu obou stran hlídají testy nad
# `tests/Fixtures/raw/secret-like-columns.json`.
SECRET_LIKE_PARTS = (
    "passw", "pwd", "token", "secret", "apikey", "api_key",
    "privatekey", "private_key", "salt", "loginhash",
)

# Jen ASCII, stejně jako `strtolower()` v PHP — `str.lower()` by převáděl
# i znaky mimo ASCII (znak Kelvin na `k`) a obě strany by se rozešly.
_ASCII_LOWER = str.maketrans("ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz")


def is_secret_like(column: str) -> bool:
    lowered = column.translate(_ASCII_LOWER)
    return any(part in lowered for part in SECRET_LIKE_PARTS)


def resolve_redact_columns(
    redact: dict[str, list[str]], tables: list[str], excluded: list[str], columns: dict[str, list[str]],
) -> tuple[dict[str, list[str]], list[str]]:
    """Z `redactColumns` profilu nechá jen sloupce, které v dumpu opravdu
    jsou. Profil se používá napříč zdroji s různou sadou modulů, takže
    tabulka nebo sloupec, který tu chybí, je jen varování. Vrací (tabulka →
    sloupce, varování)."""
    dumped = set(tables)
    left_out = set(excluded)
    resolved: dict[str, list[str]] = {}
    warnings: list[str] = []
    for table, names in redact.items():
        if table not in dumped:
            reason = "is left out of the dump by the profile" if table in left_out else "is not a table of the database"
            warnings.append(f"redactColumns: table '{table}' {reason} — skipped")
            continue
        present = set(columns.get(table, []))
        kept = []
        for name in names:
            if name in present:
                kept.append(name)
            else:
                warnings.append(f"redactColumns: column '{table}.{name}' does not exist — skipped")
        if kept:
            resolved[table] = kept
    return resolved, warnings


def secret_like_columns(
    tables: list[str], columns: dict[str, list[str]], redact: dict[str, list[str]],
) -> dict[str, list[str]]:
    """Sloupce dumpovaných tabulek, které vypadají jako tajemství a v
    `redact` nejsou. Jen informace — rozhoduje až kontrola při načtení."""
    found: dict[str, list[str]] = {}
    for table in tables:
        covered = set(redact.get(table, []))
        names = [c for c in columns.get(table, []) if c not in covered and is_secret_like(c)]
        if names:
            found[table] = names
    return found


def count_columns(by_table: dict[str, list[str]]) -> int:
    return sum(len(names) for names in by_table.values())


def qualified(by_table: dict[str, list[str]]) -> list[str]:
    return [f"{table}.{name}" for table, names in by_table.items() for name in names]


# ── Databáze ─────────────────────────────────────────────────────────────


def find_tool(names: tuple[str, ...]) -> str:
    for name in names:
        path = shutil.which(name)
        if path:
            return path
    raise PackError("none of the tools found in PATH: " + ", ".join(names))


def is_mariadb_tool(tool: str) -> bool:
    """`mysqldump` z MySQL potřebuje jiné přepínače než ten z MariaDB."""
    try:
        out = subprocess.run([tool, "--version"], capture_output=True, text=True, check=False).stdout
    except OSError:
        return True
    return "mariadb" in out.lower()


def unescape_batch(value: str) -> str:
    """Hodnota z `--batch` výstupu klienta: `\\t`, `\\n`, `\\0`, `\\\\`."""
    if "\\" not in value:
        return value
    out = []
    i = 0
    while i < len(value):
        ch = value[i]
        if ch == "\\" and i + 1 < len(value):
            nxt = value[i + 1]
            out.append({"t": "\t", "n": "\n", "0": "\0", "\\": "\\"}.get(nxt, nxt))
            i += 2
            continue
        out.append(ch)
        i += 1
    return "".join(out)


def query_pairs(client: str, defaults_file: str, database: str, sql: str, what: str) -> list[tuple[str, str]]:
    """Pustí dotaz se dvěma sloupci klientem v režimu `--batch` a vrátí jeho
    řádky."""
    # `--defaults-file` musí být první přepínač.
    argv = [client, f"--defaults-file={defaults_file}", "--batch", "--skip-column-names",
            "--default-character-set=utf8mb4", "-e", sql, database]
    result = subprocess.run(argv, capture_output=True, text=True, encoding="utf-8", errors="surrogateescape", check=False)
    if result.returncode != 0:
        raise PackError(f"cannot list {what}: " + (result.stderr.strip() or f"client exited with {result.returncode}"))

    pairs = []
    # Jen `\n` — `splitlines()` by řádek rozdělil i na jiných znacích.
    for line in result.stdout.split("\n"):
        if line == "":
            continue
        first, _, second = line.partition("\t")
        pairs.append((unescape_batch(first), unescape_batch(second)))
    return pairs


def list_base_tables(client: str, defaults_file: str, database: str) -> list[tuple[str, str]]:
    """Seznam `(tabulka, engine)` — jen `BASE TABLE`, pohledy do dumpu nejdou."""
    sql = (
        "SELECT TABLE_NAME, IFNULL(ENGINE, '') FROM information_schema.TABLES "
        "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME"
    )
    return query_pairs(client, defaults_file, database, sql, "tables")


def list_columns(client: str, defaults_file: str, database: str) -> dict[str, list[str]]:
    """Tabulka → názvy sloupců v pořadí definice."""
    sql = (
        "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS "
        "WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION"
    )
    columns: dict[str, list[str]] = {}
    for table, column in query_pairs(client, defaults_file, database, sql, "columns"):
        columns.setdefault(table, []).append(column)
    return columns


def dump_argv(dump_tool: str, mariadb: bool, defaults_file: str, database: str, tables: list[str]) -> list[str]:
    """Bez `--databases` — dump nesmí obsahovat `USE` ani `CREATE DATABASE`.
    Rutiny a události se bez přepínače nedumpují, triggery se vypínají."""
    argv = [
        dump_tool,
        f"--defaults-file={defaults_file}",
        "--single-transaction",
        "--quick",
        "--skip-lock-tables",
        "--hex-blob",
        "--default-character-set=utf8mb4",
        "--skip-triggers",
        "--no-tablespaces",
    ]
    if not mariadb:
        argv += ["--set-gtid-purged=OFF", "--column-statistics=0"]
    return argv + ["--", database] + tables


def write_dump(argv: list[str], target: Path) -> tuple[int, str]:
    """Pustí dump a proudem ho komprimuje do `target`. Vrací (bajty, sha256)
    komprimovaného souboru. Dump, který neskončí značkou konce, je chyba."""
    compressor = zlib.compressobj(6, zlib.DEFLATED, 31)  # 31 = kontejner gzip
    digest = hashlib.sha256()
    written = 0
    tail = b""

    process = subprocess.Popen(argv, stdout=subprocess.PIPE)
    try:
        with open(target, "wb") as out:
            assert process.stdout is not None
            while True:
                chunk = process.stdout.read(CHUNK)
                if not chunk:
                    break
                tail = (tail + chunk)[-TAIL_BYTES:]
                data = compressor.compress(chunk)
                if data:
                    out.write(data)
                    digest.update(data)
                    written += len(data)
            data = compressor.flush()
            out.write(data)
            digest.update(data)
            written += len(data)
        code = process.wait()
    except BaseException:
        process.kill()
        process.wait()
        raise
    finally:
        if process.stdout is not None:
            process.stdout.close()

    if code != 0:
        raise PackError(f"dump failed: {os.path.basename(argv[0])} exited with {code}")
    if not dump_is_complete(tail):
        raise PackError("dump is not complete: it does not end with '-- Dump completed'")
    return written, digest.hexdigest()


def dump_is_complete(tail: bytes) -> bool:
    """Poslední neprázdný řádek dumpu začíná značkou konce."""
    lines = tail.rstrip().split(b"\n")
    return lines[-1].startswith(DUMP_END_MARKER)


# ── Přílohy ──────────────────────────────────────────────────────────────


def list_attachments(root: str) -> tuple[list[tuple[str, int]], int, int]:
    """Projde adresář příloh a vrátí (seznam `(relativní cesta, bajty)`,
    počet symlinků, počet nezapsatelných názvů). Soubory nečte ani nekopíruje
    — velikost je ze `stat`. Symlinky do seznamu nejdou (ani se
    nenásledují), jiné typy souborů se přeskakují."""
    if not os.path.isdir(root):
        raise PackError(f"attachments: '{root}' is not a directory")

    entries: list[tuple[str, int]] = []
    symlinks = 0
    unlistable = 0
    root_b = os.fsencode(os.path.abspath(root))

    for dirpath, dirnames, filenames in os.walk(root_b, followlinks=False):
        kept = []
        for name in dirnames:
            if os.path.islink(os.path.join(dirpath, name)):
                symlinks += 1
            else:
                kept.append(name)
        dirnames[:] = kept

        for name in filenames:
            full = os.path.join(dirpath, name)
            try:
                st = os.lstat(full)
            except OSError:
                continue  # soubor mezitím zmizel
            if stat.S_ISLNK(st.st_mode):
                symlinks += 1
                continue
            if not stat.S_ISREG(st.st_mode):
                continue
            rel = os.path.relpath(full, root_b)
            if os.sep != "/":
                rel = rel.replace(os.fsencode(os.sep), b"/")
            # Řádek seznamu končí znakem nového řádku — název s ním zapsat nejde.
            if b"\n" in rel or b"\r" in rel:
                unlistable += 1
                continue
            entries.append((os.fsdecode(rel), st.st_size))

    entries.sort(key=lambda e: os.fsencode(e[0]))
    return entries, symlinks, unlistable


def write_attachment_list(entries: list[tuple[str, int]], target: Path) -> int:
    """Zapíše `<relativní cesta>\\t<bajty>` a vrátí součet velikostí."""
    total = 0
    with open(target, "wb") as out:
        for rel, size in entries:
            out.write(os.fsencode(rel) + b"\t" + str(size).encode("ascii") + b"\n")
            total += size
    return total


# ── Konfigurační soubory ─────────────────────────────────────────────────


def read_config_file(real_root: str, rel: str) -> bytes | None:
    """Obsah jednoho konfiguračního souboru, nebo `None`, když na zdroji
    není. Symlink (i v cestě k souboru), jiný typ než běžný soubor a soubor
    nad limit jsou chyba balení — takový soubor do profilu nepatří."""
    full = os.path.join(real_root, *rel.split("/"))
    parent = os.path.dirname(full)
    # Symlink v nadřazeném adresáři by vedl mimo kořen konfigurace.
    if os.path.realpath(parent) != parent:
        raise PackError(f"config: '{rel}' leads through a symlink")

    try:
        st = os.lstat(full)
    except (FileNotFoundError, NotADirectoryError):
        return None
    except OSError as e:
        raise PackError(f"config: cannot read '{rel}': {e.strerror}") from e
    if stat.S_ISLNK(st.st_mode):
        raise PackError(f"config: '{rel}' is a symlink")
    if not stat.S_ISREG(st.st_mode):
        raise PackError(f"config: '{rel}' is not a regular file")

    try:
        fd = os.open(full, os.O_RDONLY | getattr(os, "O_NOFOLLOW", 0) | getattr(os, "O_NONBLOCK", 0))
    except FileNotFoundError:
        return None  # soubor mezitím zmizel
    except OSError as e:
        if e.errno == errno.ELOOP:
            raise PackError(f"config: '{rel}' is a symlink") from e
        raise PackError(f"config: cannot read '{rel}': {e.strerror}") from e
    try:
        # Rozhoduje to, co je opravdu otevřené — ne `lstat` před chvílí.
        st = os.fstat(fd)
        if not stat.S_ISREG(st.st_mode):
            raise PackError(f"config: '{rel}' is not a regular file")
        chunks = []
        size = 0
        while size <= CONFIG_MAX_BYTES:
            chunk = os.read(fd, CONFIG_MAX_BYTES + 1 - size)
            if not chunk:
                break
            chunks.append(chunk)
            size += len(chunk)
    except OSError as e:
        raise PackError(f"config: cannot read '{rel}': {e.strerror}") from e
    finally:
        os.close(fd)
    if size > CONFIG_MAX_BYTES:
        raise PackError(f"config: '{rel}' is larger than {CONFIG_MAX_BYTES} bytes")
    return b"".join(chunks)


def missing_entry(rel: str, reason: str) -> dict:
    return {"path": rel, "missing": True, "reason": reason}


def copy_config_files(
    root: str | None, files: list[str], target: Path, allow: list[str] | None = None,
) -> tuple[list[dict], list[str]]:
    """Zkopíruje konfigurační soubory z `root` do `target/<cesta>` beze
    změny a vrátí (položky manifestu, varování). Velikost a otisk jsou
    z bajtů, které se opravdu zapsaly.

    Chybějící položka nese důvod: `absent` = soubor na zdroji není,
    `notProvided` = zdroj ho neposkytuje. Bez kořene konfigurace neposkytuje
    žádný — stejný profil slouží i zdrojům, které ho nemají. S neprázdným
    `allow` poskytuje jen soubory ze seznamu; ostatní se ani neotevřou."""
    if not files:
        return [], []
    if root is None:
        return (
            [missing_entry(rel, REASON_NOT_PROVIDED) for rel in files],
            [f"the profile names {len(files)} config files but --config-root was not given — recorded as missing"],
        )
    if not os.path.isdir(root):
        raise PackError(f"--config-root: '{root}' is not a directory")

    allowed = set(allow) if allow else None
    real_root = os.path.realpath(root)
    entries: list[dict] = []
    warnings: list[str] = []
    for rel in files:
        if allowed is not None and rel not in allowed:
            entries.append(missing_entry(rel, REASON_NOT_PROVIDED))
            warnings.append(f"config file '{rel}' is not provided by the source — recorded as missing")
            continue
        data = read_config_file(real_root, rel)
        if data is None:
            entries.append(missing_entry(rel, REASON_ABSENT))
            warnings.append(f"config file '{rel}' does not exist — recorded as missing")
            continue
        destination = target.joinpath(*rel.split("/"))
        try:
            destination.parent.mkdir(parents=True, exist_ok=True)
            destination.write_bytes(data)
        except OSError as e:
            raise PackError(f"config: cannot store '{rel}': {e.strerror}") from e
        entries.append({"path": rel, "size": len(data), "sha256": hashlib.sha256(data).hexdigest()})
    return entries, warnings


# ── Balík ────────────────────────────────────────────────────────────────


def parse_args(argv: list[str]) -> argparse.Namespace:
    parser = argparse.ArgumentParser(
        prog="raw-pack-mysql.py",
        description=__doc__,
        formatter_class=argparse.RawDescriptionHelpFormatter,
    )
    # Vypíše `<verze> <formát balíku>` a skončí s 0, i bez povinných argumentů.
    parser.add_argument("--version", action="version", version=f"{PACKER_VERSION} {FORMAT}")
    parser.add_argument("--defaults-file", required=True, help="option file with database access (mode 0600)")
    parser.add_argument("--database", required=True, help="database to dump")
    parser.add_argument("--source-kind", required=True, help="kind of the source system, e.g. oldShipard")
    parser.add_argument("--source-id", required=True, help="ID of the source in its system")
    parser.add_argument("--source-name", help="human name of the source (optional)")
    parser.add_argument("--source-version", help="version of the source system (optional)")
    parser.add_argument("--profile", required=True, help="profile JSON: which tables to leave out")
    parser.add_argument("--attachments-dir", help="root of attachments; only their list goes into the package")
    parser.add_argument("--config-root", help="absolute root of the source's config files named by the profile")
    parser.add_argument(
        "--config-allow", action="append", default=[], metavar="PATH",
        help="config file the source provides, relative to --config-root (repeatable); "
             "with at least one, the other files of the profile are recorded as missing",
    )
    parser.add_argument("--out", required=True, help="package directory to create (must not exist)")
    parser.add_argument("--synthetic", action="store_true", help="the data is generated test data, not real")
    return parser.parse_args(argv)


def check_args(args: argparse.Namespace) -> None:
    if not KIND_RE.match(args.source_kind):
        raise PackError("--source-kind: expected a lowercase letter followed by 1-30 letters or digits")
    if not ID_RE.match(args.source_id):
        raise PackError("--source-id: expected 1-40 letters, digits or dashes")
    if os.path.lexists(args.out):
        raise PackError(f"--out: '{args.out}' already exists")
    if args.config_root is not None:
        if not os.path.isabs(args.config_root) or ".." in args.config_root.split("/"):
            raise PackError("--config-root: expected an absolute path without '..'")
        if not os.path.isdir(args.config_root):
            raise PackError(f"--config-root: '{args.config_root}' is not a directory")
    parse_config_paths(args.config_allow, "--config-allow:")

    try:
        st = os.stat(args.defaults_file)
    except OSError as e:
        raise PackError(f"--defaults-file: cannot read '{args.defaults_file}': {e.strerror}") from e
    if not stat.S_ISREG(st.st_mode):
        raise PackError("--defaults-file: not a regular file")
    if st.st_mode & 0o077:
        raise PackError("--defaults-file: readable by others — set its mode to 0600")


def warn(message: str) -> None:
    print("WARNING: " + message, file=sys.stderr)


def pack(args: argparse.Namespace) -> None:
    check_args(args)
    profile = load_profile(args.profile)

    client = find_tool(("mariadb", "mysql"))
    dump_tool = find_tool(("mariadb-dump", "mysqldump"))
    defaults_file = os.path.abspath(args.defaults_file)

    all_tables = list_base_tables(client, defaults_file, args.database)
    engines = dict(all_tables)
    tables, excluded = select_tables([name for name, _ in all_tables], profile)
    if not tables:
        raise PackError("no tables to dump — the database is empty or the profile excludes everything")
    non_transactional = [t for t in tables if engines[t].lower() != "innodb"]

    columns = list_columns(client, defaults_file, args.database)
    redact, redact_warnings = resolve_redact_columns(profile["redactColumns"], tables, excluded, columns)
    secret_like = secret_like_columns(tables, columns, redact)

    out = Path(args.out)
    os.umask(0o077)  # balík nese reálná data
    out.mkdir(parents=False)
    try:
        # Před dumpem: soubor, který do balíku nesmí, zastaví balení hned.
        config_entries: list[dict] = []
        config_warnings: list[str] = []
        if profile["configFiles"]:
            print(f"Copying {len(profile['configFiles'])} config files…")
            config_entries, config_warnings = copy_config_files(
                args.config_root, profile["configFiles"], out / CONFIG_DIR, args.config_allow,
            )

        snapshot_at = datetime.datetime.now().astimezone().replace(microsecond=0)
        print(f"Dumping {len(tables)} tables of '{args.database}' ({len(excluded)} left out by profile '{profile['name']}')…")
        dump_bytes, dump_sha256 = write_dump(
            dump_argv(dump_tool, is_mariadb_tool(dump_tool), defaults_file, args.database, tables),
            out / DUMP_FILE,
        )

        manifest: dict = {
            "format": FORMAT,
            "source": {"kind": args.source_kind, "id": args.source_id},
            "snapshotAt": snapshot_at.isoformat(),
            "synthetic": bool(args.synthetic),
            "profile": profile["name"],
            "database": {
                "file": DUMP_FILE,
                "bytes": dump_bytes,
                "sha256": dump_sha256,
                "tables": tables,
                "excludedTables": excluded,
                "nonTransactionalTables": non_transactional,
                # Vynuluje je až `raw-load` — dump je nese (D39).
                "redactColumns": redact,
                "secretLikeColumns": secret_like,
            },
        }
        if args.source_name:
            manifest["source"]["name"] = args.source_name
        if args.source_version:
            manifest["source"]["version"] = args.source_version

        # Seznam příloh až PO dumpu: přílohy jen přibývají, takže seznam
        # pokrývá každý soubor, na který snímek databáze odkazuje (D28).
        symlinks = unlistable = 0
        if args.attachments_dir:
            print(f"Listing attachments in '{args.attachments_dir}'…")
            entries, symlinks, unlistable = list_attachments(args.attachments_dir)
            total = write_attachment_list(entries, out / LIST_FILE)
            manifest["attachments"] = {"list": LIST_FILE, "files": len(entries), "bytes": total}

        if profile["configFiles"]:
            manifest["configFiles"] = config_entries

        (out / MANIFEST_FILE).write_text(
            json.dumps(manifest, indent=4, ensure_ascii=False) + "\n", encoding="utf-8", errors="surrogateescape",
        )
    except BaseException:
        shutil.rmtree(out, ignore_errors=True)
        raise

    print("")
    print(f"Package:      {out}")
    print(f"Source:       {args.source_kind}-{args.source_id}")
    print(f"Snapshot at:  {manifest['snapshotAt']}")
    print(f"Tables:       {len(tables)} dumped, {len(excluded)} left out")
    print(f"Dump:         {dump_bytes} bytes, sha256 {dump_sha256}")
    print(f"Secrets:      {count_columns(redact)} columns in {len(redact)} tables to be redacted by raw-load "
          "(the dump still carries them)")
    if "attachments" in manifest:
        print(f"Attachments:  {manifest['attachments']['files']} files, {manifest['attachments']['bytes']} bytes (list only)")
    if "configFiles" in manifest:
        absent = sum(1 for entry in config_entries if entry.get("reason") == REASON_ABSENT)
        not_provided = sum(1 for entry in config_entries if entry.get("reason") == REASON_NOT_PROVIDED)
        print(
            f"Config:       {len(config_entries) - absent - not_provided} files copied, "
            f"{absent} not on the source, {not_provided} not provided by the source"
        )

    if non_transactional:
        warn(
            f"{len(non_transactional)} tables are not InnoDB — their snapshot may not be consistent "
            "with the rest: " + ", ".join(non_transactional)
        )
    for message in redact_warnings:
        warn(message)
    for message in config_warnings:
        warn(message)
    if secret_like:
        warn(
            f"{count_columns(secret_like)} columns look like secrets and are not in 'redactColumns' "
            "of the profile: " + ", ".join(qualified(secret_like))
        )
    if symlinks:
        warn(f"{symlinks} symlinks in the attachments directory are not listed")
    if unlistable:
        warn(f"{unlistable} files with a line break in their name are not listed")

    print("")
    print("Next: transfer the package, run `shpd-ds raw-load <package>`, then synchronise")
    print("the attachments and run `shpd-ds raw-att-check <code>` (see README).")


def main(argv: list[str]) -> int:
    args = parse_args(argv)
    try:
        pack(args)
    except PackError as e:
        print(f"ERROR: {e}", file=sys.stderr)
        return 1
    except KeyboardInterrupt:
        print("ERROR: interrupted — the unfinished package was removed", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
