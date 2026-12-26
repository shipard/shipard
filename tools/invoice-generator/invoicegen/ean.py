"""Čárové kódy EAN-13 z vnitřního rozsahu (#224 U12). Kód začíná `20` —
rozsah `20`–`29` je vyhrazený pro vlastní použití v prodejně, takže
nepatří žádnému skutečnému zboží. Příběh nese jen pořadové číslo;
kontrolní číslici dopočítává generátor."""

from __future__ import annotations

INTERNAL_PREFIX = "20"
SEQUENCE_DIGITS = 12 - len(INTERNAL_PREFIX)
MAX_SEQUENCE = 10 ** SEQUENCE_DIGITS - 1
# Pořadové číslo, které žádná položka nést nesmí — stránka s čárovými kódy
# z něj dělá „neznámý kód“ pro ověření hlášky kasy.
UNKNOWN_SEQUENCE = MAX_SEQUENCE


def check_digit(first12: str) -> int:
    """Kontrolní číslice EAN-13: číslice na lichých pozicích zleva mají
    váhu 1, na sudých 3; číslice doplňuje součet na násobek deseti."""
    if len(first12) != 12 or not first12.isdigit():
        raise ValueError(f"EAN-13 bez kontrolní číslice má 12 číslic, ne {first12!r}")
    total = sum(int(ch) * (3 if index % 2 else 1) for index, ch in enumerate(first12))
    return (10 - total % 10) % 10


def internal_ean(sequence: int) -> str:
    """EAN-13 vnitřního rozsahu pro pořadové číslo 1..9 999 999 999."""
    if isinstance(sequence, bool) or not isinstance(sequence, int) or not 1 <= sequence <= MAX_SEQUENCE:
        raise ValueError(f"pořadové číslo čárového kódu musí být 1..{MAX_SEQUENCE}, ne {sequence!r}")
    first12 = f"{INTERNAL_PREFIX}{sequence:0{SEQUENCE_DIGITS}d}"
    return first12 + str(check_digit(first12))


def ean_valid(code: str) -> bool:
    return isinstance(code, str) and len(code) == 13 and code.isdigit() and check_digit(code[:12]) == int(code[12])
