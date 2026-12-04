# Fixtury surové vrstvy (#185)

Všechno je syntetické — žádná data z reálného zdroje.

- `source.sql` — malá zdrojová databáze: tabulka InnoDB s diakritikou
  a binárními daty, tabulka MyISAM s nulovými daty (`0000-00-00`), tabulka
  `bank_accounts` s vymyšlenými „tajemstvími“ (D39), dvě tabulky vynechané
  profilem a pohled. Zakládá ji
  `Shipard\Tests\Fixtures\Module\Imports\Core\RawTestSourceDatabase`.
- `converter.sql`, `converter-next.sql` — dva po sobě jdoucí snímky zdroje
  pro testy převodníku: fiskální roky s měsíci, střediska, bankovní účty
  a doklady, které je používají v různých letech, a účty s deníkem pro
  převodní můstek (čísla `<syntetika>{p}`; rok 2022 má jednostranný zápis,
  takže se v něm MD a D zdroje nerovnají). `{p}` je prefix kódů, který
  test nahradí náhodnou hodnotou. Čte je konektor `testSystem`
  (`tests/Fixtures/modules/test/importConnector`).
  Fiskální roky (#185 etapa 3b): **2022** má měsíce neúplné (chybí
  červen) — konektor ho označí `createBlocked`; **2023** je standardní
  (otevření, 12 měsíců, uzavření); **2024** je prodloužený do 30. 6. 2025
  (18 měsíců). Název roku v cíli je `short_name` (`R23{p}`), klíč měsíce
  jeho `code` (`{p}2023-01`). Druhý snímek zkracuje listopad 2023, přidává
  jeho druhou půlku a ubírá uzavření roku 2023 — změna, přírůstek a řádek,
  který ve zdroji zmizel.
  Vlastní firma a registrace DPH (#185 etapa 3c-2): tabulka `persons`
  s jedinou osobou s příznakem `is_owner` (`{p}O`, vymyšlené IČO s platným
  kontrolním součtem), její adresy `person_addresses` (sídlo `{p}O-1`,
  provozovna `{p}O-2`; druhý snímek sídlo stěhuje a provozovnu ubírá)
  a `vat_registrations` (`{p}-cz` platná, `{p}-cz-old` ukončená v roce
  2019 — v převáděném období nepoužitá).
  Doklady pro oblast záznamů (#185 D113, task import-records U10): tabulky
  `rec_docs` a `rec_doc_rows` — vlastní, aby neměnily statistiky použití
  počítané z `docs`. Deset dokladů `{p}R0`–`{p}R9`: faktura vydaná
  a přijatá, účetní doklad bez řady, doklad z řady, která se nepřevádí,
  doklad ve stavu, který konektor založit neumí, doklad s osobou, kterou
  převod nevyřeší, číslo mimo vzorec řady, druh, který se nepřevádí,
  smazaný doklad a doklad před převáděným obdobím. `{yy}` v čísle dokladu
  test nahradí dvojčíslím dnešního roku (popisek roku řady se v testech
  bere z dneška). Druhý snímek jednomu dokladu mění cenu řádku a jeden
  ubírá — změna a záznam, který ze zdroje zmizel.
- `profile.json` — profil baliče k té databázi (vynechání přesným názvem
  a vzorem `LIKE`).
- `profile-redact.json` — týž profil se sloupci s tajemstvím
  (`redactColumns`), včetně tabulky, která ve zdroji není, tabulky
  vynechané z dumpu a sloupce, který neexistuje — to vše balič jen ohlásí.
- `secret-like-columns.json` — název sloupce → vypadá jako tajemství. Nad
  stejnou sadou běží test baliče (Python) i `Raw\SecretLikeColumns` (PHP),
  takže pravidlo zůstává na obou stranách stejné.
- `raw-fetch-job.php` — spouštěč úlohy na pozadí pro `FetchJobTest`: místo
  `shpd-ds` pustí skutečný příkaz `raw-fetch --job=<id>` jako odpojený
  proces, s konektorem z fixtur a obalem místo `ssh`.

Balíky pro testy validace a načtení staví
`Shipard\Tests\Fixtures\Module\Imports\Core\RawPackageBuilder` — vždy se
`synthetic: true`, dokud to test výslovně nezmění.
