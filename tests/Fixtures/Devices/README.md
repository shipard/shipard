# Fixtures podpisu zařízení

Klíč ECDSA P-256 a podpisy řetězce `shipard-device-v1|<účel>|<deviceId>|<výzva>`
(kontrakt [docs/native-bridge.md](../../../docs/native-bridge.md) §7.1).
Hlídají, že klient a server skládají tentýž řetězec a rozumí si ve formátu
veřejného klíče (SPKI DER v base64) i podpisu (DER v base64) — **oběma
směry** (#177 U48). Server je ověřuje v
[DeviceKeyTest](../../Unit/Module/Core/Devices/DeviceKeyTest.php)
(`testClientSignatureFixturesAreAccepted`).

| Soubor | Kdo ji vyrábí | Kde leží kopie |
|---|---|---|
| `webcrypto-es256.json` | toto repo — [generate-webcrypto-fixture.mjs](generate-webcrypto-fixture.mjs) (WebCrypto, stejná funkce jako simulace mostu `frontend/src/native/mock/deviceKey.js`) | `shipard_app:testing/fixtures/devices/webcrypto-es256.json` — ověřuje ji aplikace (`FixtureTests`) |
| `cryptokit-es256.json` | repo aplikace — `shipard_app:apple/ShipardKit`, cíl `make-device-fixture` (CryptoKit, týž `DeviceSigner` jako aplikace); zdroj `shipard_app:testing/fixtures/devices/cryptokit-es256.json` | tady — kopie beze změny |

## Pravidla

- **Zdrojem pravdy je repo, které fixture vyrábí.** Odkud fixture je, říká
  její pole `source`; pravidla druhé strany jsou v
  `shipard_app:testing/fixtures/devices/README.md`.
- **Kopie se mění jen novou kopií.** `cryptokit-es256.json` se tu ručně
  neupravuje. Novou kopii udělá:

  ```bash
  gh api repos/shipard/shipard-app/contents/testing/fixtures/devices/cryptokit-es256.json \
    -H 'Accept: application/vnd.github.raw' > tests/Fixtures/Devices/cryptokit-es256.json
  ```

- **Fixture se generuje jednou a commituje.** Nový běh generátoru dá jiný
  klíč i podpisy — `webcrypto-es256.json` bez důvodu nepřegenerovávej, kopie
  v repu aplikace by se s ní rozešla. Po přegenerování ji tam někdo musí
  zkopírovat znovu.

## Tvar

```json
{
  "source": "kdo a čím fixture vyrobil",
  "algorithm": "ES256",
  "deviceId": "UUID zařízení",
  "publicKey": "veřejný klíč, SPKI DER v base64",
  "signatures": [
    { "purpose": "účel výzvy", "challenge": "výzva", "signingString": "podepsaný řetězec", "signature": "podpis, DER v base64" }
  ]
}
```

Podpisů je víc: DER kóduje čísla `r` a `s` proměnnou délkou (úvodní nula
u čísla s nejvyšším bitem), jediný vzorek by nepokryl všechny tvary — test
proto chce ve fixture aspoň dvě délky podpisu. Fixture z WebCrypto má čtyři
kola účelů `register`, `self` a `peripherals`, fixture z CryptoKitu čtyři
kola účelů `register`, `self`, `peripherals` a `printer-profiles`.
