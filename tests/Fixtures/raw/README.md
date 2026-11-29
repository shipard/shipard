# Fixtury surové vrstvy (#185)

Všechno je syntetické — žádná data z reálného zdroje.

- `source.sql` — malá zdrojová databáze: tabulka InnoDB s diakritikou
  a binárními daty, tabulka MyISAM s nulovými daty (`0000-00-00`), dvě
  tabulky vynechané profilem a pohled. Zakládá ji
  `Shipard\Tests\Fixtures\Module\Imports\Core\RawTestSourceDatabase`.
- `converter.sql`, `converter-next.sql` — dva po sobě jdoucí snímky zdroje
  pro testy převodníku: fiskální roky, střediska, bankovní účty a doklady,
  které je používají v různých letech. `{p}` je prefix kódů, který test
  nahradí náhodnou hodnotou. Čte je konektor `testSystem`
  (`tests/Fixtures/modules/test/importConnector`).
- `profile.json` — profil baliče k té databázi (vynechání přesným názvem
  a vzorem `LIKE`).

Balíky pro testy validace a načtení staví
`Shipard\Tests\Fixtures\Module\Imports\Core\RawPackageBuilder` — vždy se
`synthetic: true`, dokud to test výslovně nezmění.
