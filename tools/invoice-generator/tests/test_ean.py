from __future__ import annotations

import unittest

from invoicegen.ean import INTERNAL_PREFIX, MAX_SEQUENCE, check_digit, ean_valid, internal_ean


class CheckDigitTest(unittest.TestCase):
    def test_known_codes(self) -> None:
        # Učebnicové příklady EAN-13: prvních 12 číslic → kontrolní číslice.
        self.assertEqual(1, check_digit("400638133393"))
        self.assertEqual(7, check_digit("590123412345"))
        self.assertEqual(4, check_digit("978020137962"))
        self.assertEqual(0, check_digit("000000000000"), "součet dělitelný deseti dává nulu, ne desítku")

    def test_rejects_wrong_length_and_non_digits(self) -> None:
        for value in ("40063813339", "4006381333931", "40063813339x"):
            with self.assertRaises(ValueError):
                check_digit(value)


class InternalEanTest(unittest.TestCase):
    def test_code_starts_with_internal_prefix_and_carries_the_sequence(self) -> None:
        self.assertEqual("2000000000015", internal_ean(1))
        self.assertEqual("2000000002507", internal_ean(250))
        self.assertEqual("2099999999998", internal_ean(MAX_SEQUENCE))
        for sequence in (1, 7, 24, 250, 123456789, MAX_SEQUENCE):
            code = internal_ean(sequence)
            self.assertEqual(13, len(code))
            self.assertTrue(code.startswith(INTERNAL_PREFIX))
            self.assertEqual(sequence, int(code[2:12]))
            self.assertTrue(ean_valid(code), code)

    def test_sequence_must_be_a_positive_number_that_fits(self) -> None:
        for sequence in (0, -1, MAX_SEQUENCE + 1, "1", 1.0, True, None):
            with self.assertRaises(ValueError):
                internal_ean(sequence)

    def test_validity_notices_a_wrong_digit(self) -> None:
        self.assertTrue(ean_valid("4006381333931"))
        self.assertFalse(ean_valid("4006381333932"))
        self.assertFalse(ean_valid("2000000000016"))
        self.assertFalse(ean_valid("200000000001"))
        self.assertFalse(ean_valid(2000000000015))


if __name__ == "__main__":
    unittest.main()
