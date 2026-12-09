#!/usr/bin/env python3
"""Kontrola citlivých údajů ve staged souborech nebo v zadaných souborech.

Konvence projektu (tasks/README.md → Citlivé údaje z reálných dat):
commitované texty nesmí obsahovat identifikátory reálných datových zdrojů,
názvy firem, čísla dokladů ani id záznamů. Repozitář je veřejný.

Co skript hlídá:

1. **Vzor ID datového zdroje** (`xxxx-xxxx-xxxx-xxxx`) mimo seznam
   povolených placeholderů níže.
2. **Vlastní termíny** z nepovinného souboru `.git/sensitive-terms`
   (jeden termín na řádek, `#` = komentář). Tento soubor **není** v gitu —
   proto do něj patří skutečné názvy firem a datových zdrojů, které se
   nesmí objevit v commitu. Bez něj se kontrola termínů přeskočí.

Použití:
    python3 scripts/check-sensitive.py               # staged soubory
    python3 scripts/check-sensitive.py --all         # celý pracovní strom
    python3 scripts/check-sensitive.py <soubor>…     # právě zadané soubory

Zadaný soubor se kontroluje vždy — i mimo repozitář (text pro
`gh issue create/comment --body-file`) a bez ohledu na příponu. Filtr
přípon a adresářů platí jen pro staged soubory a `--all`.

Volá se z `pre-commit` hooku (bez argumentu).

Návratový kód: 0 = bez nálezu, 1 = nález, 2 = chyba použití nebo zadaný
soubor nejde přečíst (neexistuje, není soubor, není UTF-8).
"""

from __future__ import annotations

import argparse
import re
import subprocess
import sys
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parent.parent
TERMS_FILE = REPO_ROOT / ".git" / "sensitive-terms"

# Placeholdery, které se v dokumentaci a testech používají záměrně.
ALLOWED = {
    "a3f2-b8c1-d4e7-f9a0",
    "x9y8-w7v6-u5t4-s3r2",
    "shpd-font-size-base",
    "ab12-cd34-ef56-gh78",  # příklad --ds-id v docs/cli.md a DsCreateCommandTest
    "4l3j-z0bz-kz39-echj",  # ukázkový/testovací DS — z anonymizace vyjmutý (CLAUDE.md → Zdroje dat ve veřejných textech)
    # Testovací zdroje dat korpusu (seed sad cz-vat-payer / cz-non-payer /
    # cz-association) — jejich ID nese pole `dataSource` schváleného snímku
    # hlavní knihy (tests/corpus/cz/profiles/<profil>/approved/, kopie
    # v tests/datasets/cz/<profil>/expected/); vyjmuté stejně jako 4l3j.
    "ob9b-79rj-8ytg-45ii",
    "r1lf-wrb4-s7ed-2l0v",
    "wp66-o35z-tl9n-rt1t",
}

# Skupiny, ze kterých se skládají zjevně syntetická ID (testovací fixtures,
# příklady v dokumentaci). ID, jehož všechny čtyři skupiny jsou odsud, se
# nehlásí. Reálná ID jsou náhodná, takže sem nespadnou.
DUMMY_GROUPS = (
    {c * 4 for c in "abcdefghijklmnopqrstuvwxyz0123456789"}
    | {
        "test", "abcd", "efgh", "ijkl", "mnop", "1234", "5678",
        "dead", "beef", "shpd", "font", "size", "base", "oidc",
        "ctrl", "0001", "0002",
        "body", "meta",  # tokeny rolí --shpd-font-size-body / -meta (#135)
        "page",  # token role --shpd-font-size-page (#149 D78)
    }
)


def is_synthetic(ds_id: str) -> bool:
    if ds_id in ALLOWED:
        return True
    return all(part in DUMMY_GROUPS for part in ds_id.split("-"))


DS_ID_RE = re.compile(r"\b[a-z0-9]{4}-[a-z0-9]{4}-[a-z0-9]{4}-[a-z0-9]{4}\b")

SCAN_SUFFIXES = {
    ".md", ".jsonc", ".json", ".php", ".js", ".svelte", ".css",
    ".sh", ".py", ".conf", ".yml", ".yaml", ".txt",
}
SKIP_DIRS = {"vendor", "node_modules", "public", ".git"}


def staged_files() -> list[Path]:
    out = subprocess.run(
        ["git", "diff", "--cached", "--name-only", "--diff-filter=ACMR"],
        cwd=REPO_ROOT, capture_output=True, text=True, check=True,
    ).stdout
    return [REPO_ROOT / line for line in out.splitlines() if line]


def all_files() -> list[Path]:
    out = subprocess.run(
        ["git", "ls-files"], cwd=REPO_ROOT,
        capture_output=True, text=True, check=True,
    ).stdout
    return [REPO_ROOT / line for line in out.splitlines() if line]


def load_terms(terms_file: Path = TERMS_FILE) -> list[str]:
    if not terms_file.exists():
        return []
    terms = []
    for line in terms_file.read_text(encoding="utf-8").splitlines():
        line = line.strip()
        if line and not line.startswith("#"):
            terms.append(line)
    return terms


def scannable(path: Path) -> bool:
    if not path.is_file() or path.suffix not in SCAN_SUFFIXES:
        return False
    return not any(part in SKIP_DIRS for part in path.parts)


def parse_args(argv: list[str] | None) -> argparse.Namespace:
    parser = argparse.ArgumentParser(
        prog="check-sensitive.py",
        description="Kontrola citliv\u00fdch \u00fadaj\u016f: bez argumentu staged "
        "soubory, s --all cel\u00fd strom, se soubory pr\u00e1v\u011b zadan\u00e9 soubory.",
    )
    parser.add_argument(
        "--all", action="store_true",
        help="cel\u00fd pracovn\u00ed strom (soubory v gitu)",
    )
    parser.add_argument(
        "paths", nargs="*", metavar="soubor",
        help="soubory ke kontrole (i mimo repozit\u00e1\u0159, bez ohledu na p\u0159\u00edponu)",
    )
    args = parser.parse_args(argv)
    if args.all and args.paths:
        parser.error("--all nejde kombinovat se zadan\u00fdmi soubory")
    return args


def read_given(raw: str) -> tuple[str | None, str | None]:
    """Text výslovně zadaného souboru, nebo důvod, proč ho nejde přečíst."""
    path = Path(raw)
    if not path.exists():
        return None, "soubor neexistuje"
    if not path.is_file():
        return None, "nen\u00ed soubor"
    try:
        return path.read_text(encoding="utf-8"), None
    except UnicodeDecodeError:
        return None, "nen\u00ed text v UTF-8"
    except OSError as e:
        return None, f"nejde p\u0159e\u010d\u00edst ({e.strerror or e})"


def main(argv: list[str] | None = None, terms_file: Path = TERMS_FILE) -> int:
    args = parse_args(argv)
    terms = load_terms(terms_file)
    term_res = [
        (t, re.compile(r"\b" + re.escape(t) + r"\b", re.IGNORECASE))
        for t in terms
    ]

    # (cesta pro výpis, text)
    sources: list[tuple[str, str]] = []
    errors: list[str] = []
    if args.paths:
        for raw in args.paths:
            text, error = read_given(raw)
            if text is None:
                errors.append(f"{raw}: {error}")
            else:
                sources.append((raw, text))
    else:
        for path in (all_files() if args.all else staged_files()):
            if not scannable(path):
                continue
            try:
                text = path.read_text(encoding="utf-8")
            except (UnicodeDecodeError, OSError):
                continue
            sources.append((str(path.relative_to(REPO_ROOT)), text))

    findings: list[str] = []
    for rel, text in sources:
        for lineno, line in enumerate(text.splitlines(), 1):
            for match in DS_ID_RE.finditer(line):
                if not is_synthetic(match.group(0)):
                    findings.append(
                        f"{rel}:{lineno}: vzor ID datov\u00e9ho zdroje "
                        f"\u2192 {match.group(0)}"
                    )
            for term, rx in term_res:
                if rx.search(line):
                    findings.append(
                        f"{rel}:{lineno}: citliv\u00fd termín \u2192 {term}"
                    )

    if errors:
        print("Zadan\u00e9 soubory nejde zkontrolovat:\n", file=sys.stderr)
        for e in errors:
            print(f"  {e}", file=sys.stderr)
        if findings:
            print("", file=sys.stderr)

    if findings:
        print("Nalezeny citliv\u00e9 \u00fadaje:\n", file=sys.stderr)
        for f in findings:
            print(f"  {f}", file=sys.stderr)
        print(
            "\nAnonymizuj se zachov\u00e1n\u00edm pom\u011br\u016f "
            "(tasks/README.md \u2192 Konvence).\n"
            "Pokud je nález planý, p\u0159idej placeholder do ALLOWED "
            "ve scripts/check-sensitive.py.",
            file=sys.stderr,
        )

    if errors:
        return 2
    if findings:
        return 1

    if not terms:
        print(
            "Pozn\u00e1mka: .git/sensitive-terms neexistuje \u2014 "
            "kontrola n\u00e1zv\u016f firem se p\u0159eskakuje."
        )
    return 0


if __name__ == "__main__":
    sys.exit(main())
