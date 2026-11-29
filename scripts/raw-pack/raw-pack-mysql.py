#!/usr/bin/env python3
"""Balič surové vrstvy pro zdroje na MariaDB / MySQL (#185 D17, D21, D28).

Vyrobí balík `shpd.raw.package.v1` — adresář s `manifest.json`, dumpem
databáze `database.sql.gz` a (volitelně) seznamem příloh `attachments.tsv`.
Balík načte Nový Shipard příkazem `shpd-ds raw-load`.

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

Exit: 0 = balík hotový, 1 = chyba (rozpracovaný balík se smaže), 2 = špatné
argumenty.
"""

from __future__ import annotations

import argparse
import datetime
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

FORMAT = "shpd.raw.package.v1"
DUMP_FILE = "database.sql.gz"
LIST_FILE = "attachments.tsv"
MANIFEST_FILE = "manifest.json"
DUMP_END_MARKER = b"-- Dump completed"

KIND_RE = re.compile(r"^[a-z][A-Za-z0-9]{1,30}$")
ID_RE = re.compile(r"^[A-Za-z0-9-]{1,40}$")

CHUNK = 1 << 20
TAIL_BYTES = 4096


class PackError(Exception):
    """Chyba, po které balík nevznikne."""


# ── Profil ───────────────────────────────────────────────────────────────


def load_profile(path: str) -> dict:
    """Načte profil `{"name", "excludeTables", "excludeTablePatterns"}`."""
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
    return profile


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


def list_base_tables(client: str, defaults_file: str, database: str) -> list[tuple[str, str]]:
    """Seznam `(tabulka, engine)` — jen `BASE TABLE`, pohledy do dumpu nejdou."""
    sql = (
        "SELECT TABLE_NAME, IFNULL(ENGINE, '') FROM information_schema.TABLES "
        "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME"
    )
    # `--defaults-file` musí být první přepínač.
    argv = [client, f"--defaults-file={defaults_file}", "--batch", "--skip-column-names",
            "--default-character-set=utf8mb4", "-e", sql, database]
    result = subprocess.run(argv, capture_output=True, text=True, encoding="utf-8", errors="surrogateescape", check=False)
    if result.returncode != 0:
        raise PackError("cannot list tables: " + (result.stderr.strip() or f"client exited with {result.returncode}"))

    tables = []
    for line in result.stdout.splitlines():
        if line == "":
            continue
        name, _, engine = line.partition("\t")
        tables.append((unescape_batch(name), unescape_batch(engine)))
    return tables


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


# ── Balík ────────────────────────────────────────────────────────────────


def parse_args(argv: list[str]) -> argparse.Namespace:
    parser = argparse.ArgumentParser(
        prog="raw-pack-mysql.py",
        description=__doc__,
        formatter_class=argparse.RawDescriptionHelpFormatter,
    )
    parser.add_argument("--defaults-file", required=True, help="option file with database access (mode 0600)")
    parser.add_argument("--database", required=True, help="database to dump")
    parser.add_argument("--source-kind", required=True, help="kind of the source system, e.g. oldShipard")
    parser.add_argument("--source-id", required=True, help="ID of the source in its system")
    parser.add_argument("--source-name", help="human name of the source (optional)")
    parser.add_argument("--source-version", help="version of the source system (optional)")
    parser.add_argument("--profile", required=True, help="profile JSON: which tables to leave out")
    parser.add_argument("--attachments-dir", help="root of attachments; only their list goes into the package")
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

    out = Path(args.out)
    os.umask(0o077)  # balík nese reálná data
    out.mkdir(parents=False)
    try:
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
    if "attachments" in manifest:
        print(f"Attachments:  {manifest['attachments']['files']} files, {manifest['attachments']['bytes']} bytes (list only)")

    if non_transactional:
        warn(
            f"{len(non_transactional)} tables are not InnoDB — their snapshot may not be consistent "
            "with the rest: " + ", ".join(non_transactional)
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
