# Nativní aplikace — fixture podpisu z CryptoKitu na serveru a stav tasku 5a (#177)

**Stav:** hotovo — 2026-11-28 ve dvou commitech (#177 D34, U48); nad zadání `info.keyStorage` v §3.1 kontraktu ve shodě s §7.1 a komentář generátoru fixture z WebCrypto

> Task pro Claude Code (2 commity). Design: issue #177. Navazuje na task 5a
> v repu aplikace (`shipard_app:tasks/apple-phase1.md` — kód hotový, ruční
> ověření na zařízeních běží). Server tu začne ověřovat i podpis klíčem
> z CryptoKitu, stejně jako dnes ověřuje podpis z WebCrypto (simulace
> mostu). Jen test, fixture a dokumentace — kód serveru se nemění.

## Před implementací přečti

- `docs/native-bridge.md` §7.1 (klíč a podpis) a §10 (stav implementace)
- `tests/Unit/Module/Core/Devices/DeviceKeyTest.php` —
  `testWebCryptoSignaturesFromTheBridgeMockAreAccepted`
- `modules/core/devices/README.md`
- `shipard_app:testing/fixtures/devices/README.md` — odkud která fixture je

## Rozhodnutí (#177, potvrzená 2026-11-28)

- **D34** — Serverová strana tasku 5 v tomto repu: `native-app-prep.md`
  (hotový) a tenhle task po 5a.
- **U48** — Fixtures podpisu oběma směry. Zdrojem pravdy je repo, které
  fixture vyrábí: `webcrypto-es256.json` vyrábí tohle repo
  (`generate-webcrypto-fixture.mjs`), `cryptokit-es256.json` repo aplikace
  (`make-device-fixture` v `apple/ShipardKit`). Kopie se nemění, jen se
  nahradí novou kopií.

## Co je potřeba udělat

### 1. Fixture

- Kopie `cryptokit-es256.json` **beze změny** z repa aplikace:

  ```bash
  gh api repos/shipard/shipard-app/contents/testing/fixtures/devices/cryptokit-es256.json \
    -H 'Accept: application/vnd.github.raw' > tests/Fixtures/Devices/cryptokit-es256.json
  sha256sum tests/Fixtures/Devices/cryptokit-es256.json
  # 0c3e59e84662f829d675cec08e400485b0e80fab5d9adf059aab4cf1ed323d5e
  ```

  Jiný hash = fixture se v repu aplikace mezitím změnila; zastav se a řekni
  to.
- Nový `tests/Fixtures/Devices/README.md`: která fixture odkud je, kdo ji
  vyrábí, kde leží kopie
  (`shipard_app:testing/fixtures/devices/webcrypto-es256.json`) a že se
  kopie mění jen novou kopií.

### 2. Test

- `testWebCryptoSignaturesFromTheBridgeMockAreAccepted` →
  `testClientSignatureFixturesAreAccepted` s data providerem přes
  `webcrypto-es256.json` a `cryptokit-es256.json`. Kontroly zůstávají:
  algoritmus, veřejný klíč P-256, shoda `signingString`, ověření podpisu,
  jiný účel neprojde, fixture nese víc délek DER.
- Fixture z CryptoKitu nese i účel `printer-profiles` —
  `DeviceKey::verify` bere účel jako řetězec, kód se nemění.

### 3. Dokumentace

- `docs/native-bridge.md`:
  - §7.1, řádek Uložení klíče: „Secure Enclave; kde není (simulátor),
    Keychain“ — minimum aplikace je macOS 26 (#177 D36), starší Mac bez
    Secure Enclave už ji nespustí. Pod tabulku věta: interoperabilitu
    podpisu hlídají fixtures z WebCrypto (simulace) a z CryptoKitu
    (aplikace) v `tests/Fixtures/Devices/`, ověřuje je `DeviceKeyTest`.
  - §10, řádek aplikace: „rozpracováno — 5a
    `shipard_app:tasks/apple-phase1.md` implementovaný (okno s WebView,
    most s `info`, identita v Secure Enclave, `device.register`,
    `device.sync`), zbývá ruční ověření na zařízeních; 5b síťové tiskárny,
    5c Bluetooth a čtečky“.
  - Hlavička Status ve stejném duchu. Historie změn se nemění — kontrakt
    se nemění.
- `modules/core/devices/README.md` — pod tabulku Zdrojové soubory věta
  o fixtures interoperability a `DeviceKeyTest`.
- `tasks/README.md` — oddíl Nativní aplikace: řádek tohoto tasku.

## Commity

1. `test(devices): fixture podpisu z CryptoKitu v DeviceKeyTest (#177 U48)` — fixture, `tests/Fixtures/Devices/README.md`, test
2. `docs(native): stav aplikace 5a a fixtures podpisu (#177)` — bod 3, **Stav**, `python3 scripts/tasks-index.py`

## Hotovo když

- [x] `sha256sum tests/Fixtures/Devices/cryptokit-es256.json` sedí s hashem
      v bodě 1
- [x] `vendor/bin/phpunit --filter DeviceKeyTest` projde s oběma
      fixtures
- [x] dokumentace podle bodu 3, hlavička **Stav** a index tasků
      aktualizované
