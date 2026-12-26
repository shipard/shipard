// Konfigurace proklikání datových sad (#103 F7a, D89). Vstupy jen z
// prostředí — nastavuje je `shpd-ds dataset-e2e` (docs/test-corpus.md § 19):
//   SHPD_E2E_APP_URL        adresa aplikace zdroje dat (…/<ds-id>/app/)
//   SHPD_E2E_STORAGE_STATE  soubor Playwright storageState se session (0600)
//   SHPD_E2E_OUTPUT_DIR     adresář běhu (report.json, playwright-report/, traces/,
//                           walkthrough.json); ručně výchozí tests/e2e/.out
//   SHPD_E2E_SPEC           soubor scénáře v tomto adresáři (#224 U18); bez něj
//                           průchod karet návrhů (dataset-walkthrough.spec.mjs)
//   SHPD_E2E_DATASET_DIR    složka sady — scénář sekce z ní čte názvy a kódy
//   SHPD_E2E_EXPECTED_CARDS počet zpráv sady s otevřeným návrhem (jen průchod karet)
//   SHPD_E2E_PROGRESS_FILE  volitelně JSON řádky průběhu (`card` události)
//   SHPD_E2E_HOST_RESOLVER_RULES  volitelně připíchnutá adresa hostu
//                           (`MAP <host> <ip>`, D97) → Chromium --host-resolver-rules
//   SHPD_E2E_IGNORE_HTTPS_ERRORS  `1` u https adresy (#183 U13): vývojový https
//                           vstup má self-signed certifikát; cíl ověřil a připíchl
//                           `dataset-e2e` na tento server
// Chybějící povinná proměnná shodí už sběr testů s jejím jménem (D95 —
// selhání je nález, ne tichý běh nad ničím).
import { defineConfig } from '@playwright/test';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import { readEnv, testTimeoutMs, specMatcher } from './lib/walkthrough.mjs';

const here = path.dirname(fileURLToPath(import.meta.url));
const env = readEnv(process.env, { defaultOutputDir: path.join(here, '.out') });

export default defineConfig({
  testDir: here,
  // Jeden běh = jeden scénář: druhý soubor v adresáři se nesbírá.
  testMatch: specMatcher(env.spec),
  outputDir: path.join(env.outputDir, 'test-results'),
  // Jeden projekt, jeden worker, žádné opakování: selhání je nález, ne
  // nestabilita (D89). Trace řídí spec sám po kartách (I2) — zde vypnutý.
  fullyParallel: false,
  workers: 1,
  retries: 0,
  forbidOnly: true,
  reportSlowTests: null,
  timeout: testTimeoutMs(env),
  expect: { timeout: 15_000 },
  reporter: [
    ['list'],
    ['json', { outputFile: path.join(env.outputDir, 'report.json') }],
    ['html', { outputFolder: path.join(env.outputDir, 'playwright-report'), open: 'never' }],
  ],
  use: {
    baseURL: env.appUrl,
    storageState: env.storageState,
    channel: 'chromium',
    headless: true,
    locale: 'cs-CZ',
    timezoneId: 'Europe/Prague',
    viewport: { width: 1440, height: 900 },
    actionTimeout: 15_000,
    navigationTimeout: 30_000,
    trace: 'off',
    screenshot: 'off',
    video: 'off',
    ignoreHTTPSErrors: env.ignoreHttpsErrors,
    // Ověřená adresa hostu od `dataset-e2e` (D97): jméno serveru se v prohlížeči
    // nepřekládá znovu, aby ho mezi ověřením a během nešlo přesměrovat.
    launchOptions: env.hostResolverRules === null
      ? {}
      : { args: [`--host-resolver-rules=${env.hostResolverRules}`] },
  },
});
