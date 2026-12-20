// Přihlášení přes externího poskytovatele v nativní aplikaci (#177 U79, U83):
// výzva z verifieru, rozbor `callbackUrl`, kdo jde přes most a průběh
// s výměnou kódu. `window` je v Node holý EventTarget, most maketa.

import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';

globalThis.window = new EventTarget();

const { resetNativeInfo } = await import('../../../src/native/bridge.js');
const { buildOidcStartUrl } = await import('../../../src/api/oidc.js');
const {
  HOSTING_PROVIDER_ID, challengeOf, createVerifier, parseCallbackUrl,
  signInExternally, startProviderSignIn, usesExternalAuth,
} = await import('../../../src/native/externalAuth.js');

// RFC 7636, příloha B.
const RFC_VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
const RFC_CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

const ORIGIN = 'https://firma.example.com';
const startUrl = (returnTo = null) => (challenge) => buildOidcStartUrl('/api/v1', 'google', returnTo, challenge);

/** Most, který si pamatuje volání; `external` = co udělá s `auth.external`. */
function installBridge({ capabilities = ['auth.external'], external = async () => ({}), info = null } = {}) {
  const calls = [];
  window.shipardNative = {
    async call(method, params) {
      calls.push({ method, params });
      if (method === 'info') return info ? info() : { apiVersion: 1, capabilities };
      return external(params);
    },
  };
  return calls;
}

const externalCalls = (calls) => calls.filter((c) => c.method === 'auth.external').map((c) => c.params);

/** Spustí přihlášení z obrazovky; vrací výsledek, navigace a výměny kódu. */
async function start({ providerId = 'google', returnTo = null, exchange = async () => ({ success: true, data: { token: 'shpd_st_x' } }) } = {}) {
  const navigated = [];
  const exchanged = [];
  const result = await startProviderSignIn({
    providerId,
    startUrl: (challenge) => buildOidcStartUrl('/api/v1', providerId, returnTo, challenge),
    origin: ORIGIN,
    navigate: (url) => navigated.push(url),
    exchange: async (code, verifier) => {
      exchanged.push({ code, verifier });
      return exchange(code, verifier);
    },
  });
  return { result, navigated, exchanged };
}

beforeEach(() => {
  delete window.shipardNative;
  resetNativeInfo();
});

test('výzva z verifieru odpovídá vektoru z RFC 7636', async () => {
  assert.equal(await challengeOf(RFC_VERIFIER), RFC_CHALLENGE);
});

test('verifier je 43 znaků base64url a pokaždé jiný', async () => {
  const a = createVerifier();
  const b = createVerifier();
  assert.match(a, /^[A-Za-z0-9_-]{43}$/);
  assert.notEqual(a, b);
  assert.match(await challengeOf(a), /^[A-Za-z0-9_-]{43}$/);
});

test('callbackUrl úspěchu nese kód a návratové parametry', () => {
  assert.deepEqual(parseCallbackUrl('shipard://auth?login=oidc&code=Zk3v_T8-q'), {
    kind: 'handoff', code: 'Zk3v_T8-q', opAuthTxn: null, miniAppId: null,
  });
  assert.deepEqual(parseCallbackUrl('shipard://auth?login=oidc&code=Zk3v&op_auth=txn-1'), {
    kind: 'handoff', code: 'Zk3v', opAuthTxn: 'txn-1', miniAppId: null,
  });
  assert.deepEqual(parseCallbackUrl('shipard://auth?login=oidc&code=Zk3v&app=clock'), {
    kind: 'handoff', code: 'Zk3v', opAuthTxn: null, miniAppId: 'clock',
  });
});

test('transakce hostingu má před miniaplikací přednost a neplatné id miniaplikace se nečte', () => {
  assert.deepEqual(parseCallbackUrl('shipard://auth?login=oidc&code=Zk3v&op_auth=txn-1&app=clock'), {
    kind: 'handoff', code: 'Zk3v', opAuthTxn: 'txn-1', miniAppId: null,
  });
  assert.equal(parseCallbackUrl('shipard://auth?login=oidc&code=Zk3v&app=assets').miniAppId, null);
});

test('callbackUrl chyby nese kód chyby přihlášení', () => {
  assert.deepEqual(parseCallbackUrl('shipard://auth?login_error=oidc_no_account'), {
    kind: 'error', error: 'oidc_no_account',
  });
});

test('tvar adresy: lomítko před dotazem, fragment a velikost písmen schématu', () => {
  assert.equal(parseCallbackUrl('shipard://auth/?login=oidc&code=Zk3v').code, 'Zk3v');
  assert.equal(parseCallbackUrl('shipard://auth?login=oidc&code=Zk3v#x').code, 'Zk3v');
  assert.equal(parseCallbackUrl('SHIPARD://auth?login=oidc&code=Zk3v').code, 'Zk3v');
});

test('cizí schéma, jiná cesta, chybějící kód a cizí parametry jsou chyba', () => {
  for (const url of [
    'https://firma.example.com/app/?login=oidc&code=Zk3v',
    'shipardx://auth?login=oidc&code=Zk3v',
    'shipard://other?login=oidc&code=Zk3v',
    'shipard://authority?login=oidc&code=Zk3v',
    'shipard://auth/path?login=oidc&code=Zk3v',
    'shipard://auth',
    'shipard://auth?',
    'shipard://auth?login=oidc',
    'shipard://auth?login=oidc&code=',
    'shipard://auth?code=Zk3v',
    'shipard://auth?link_confirm=abc',
    'shipard://auth?invite_error=oidc_identity_taken',
    '',
    null,
    undefined,
    42,
    { callbackUrl: 'shipard://auth?login=oidc&code=Zk3v' },
  ]) {
    assert.equal(parseCallbackUrl(url), null, String(url));
  }
});

test('bez mostu a bez capability přihlášení naviguje jako dřív', async () => {
  const plain = await start({ returnTo: '?op_auth=txn-1' });
  assert.deepEqual(plain.result, { status: 'navigated' });
  assert.deepEqual(plain.navigated, [buildOidcStartUrl('/api/v1', 'google', '?op_auth=txn-1')]);
  assert.ok(!plain.navigated[0].includes('native='));

  const calls = installBridge({ capabilities: ['device', 'hosting'] });
  const older = await start();
  assert.deepEqual(older.result, { status: 'navigated' });
  assert.deepEqual(older.navigated, ['/api/v1/_auth/oidc/start?provider=google']);
  assert.deepEqual(externalCalls(calls), []);
  assert.deepEqual(older.exchanged, []);
});

test('most, jehož info selže, přihlášení nemění', async () => {
  installBridge({ info: () => { throw { code: 'INTERNAL_ERROR', message: 'boom' }; } });
  assert.equal(await usesExternalAuth('google'), false);
  assert.deepEqual((await start()).navigated, ['/api/v1/_auth/oidc/start?provider=google']);
});

test('Shipard ID přes most nejde ani s capability', async () => {
  const calls = installBridge();
  assert.equal(HOSTING_PROVIDER_ID, 'shipard-id');
  assert.equal(await usesExternalAuth('shipard-id'), false);
  assert.equal(await usesExternalAuth('google'), true);

  const { result, navigated } = await start({ providerId: 'shipard-id', returnTo: '?app=clock' });
  assert.deepEqual(result, { status: 'navigated' });
  assert.deepEqual(navigated, ['/api/v1/_auth/oidc/start?provider=shipard-id&return=%3Fapp%3Dclock']);
  assert.deepEqual(externalCalls(calls), []);
});

test('s capability jde poskytovatel mostem a kód se vymění s verifierem', async () => {
  let sent;
  const calls = installBridge({
    external: async (params) => {
      sent = params;
      return { callbackUrl: 'shipard://auth?login=oidc&code=Zk3v&op_auth=txn-1' };
    },
  });

  const { result, navigated, exchanged } = await start({ returnTo: '?op_auth=txn-1' });

  assert.deepEqual(navigated, []);
  assert.equal(externalCalls(calls).length, 1);
  assert.equal(sent.callbackScheme, 'shipard');

  // Adresa je absolutní na originu stránky a nese výzvu k verifieru, se
  // kterým se kód vyměnil; verifier sám v adrese není.
  const url = new URL(sent.url);
  assert.equal(url.origin, ORIGIN);
  assert.equal(url.pathname, '/api/v1/_auth/oidc/start');
  assert.equal(url.searchParams.get('provider'), 'google');
  assert.equal(url.searchParams.get('return'), '?op_auth=txn-1');
  assert.equal(exchanged.length, 1);
  assert.equal(exchanged[0].code, 'Zk3v');
  assert.equal(url.searchParams.get('native'), await challengeOf(exchanged[0].verifier));
  assert.ok(!sent.url.includes(exchanged[0].verifier));

  assert.deepEqual(result, {
    status: 'signedIn',
    response: { success: true, data: { token: 'shpd_st_x' } },
    opAuthTxn: 'txn-1',
    miniAppId: null,
  });
});

test('zavřené okno nic nehlásí, ostatní chyby mostu jsou obecná chyba', async () => {
  installBridge({ external: async () => { throw { code: 'CANCELLED', message: 'User closed the window' }; } });
  assert.deepEqual((await start()).result, { status: 'cancelled' });

  for (const code of ['INVALID_PARAMS', 'NOT_SUPPORTED', 'INTERNAL_ERROR']) {
    resetNativeInfo();
    installBridge({ external: async () => { throw { code, message: code }; } });
    const { result, exchanged, navigated } = await start();
    assert.deepEqual(result, { status: 'failed' }, code);
    assert.deepEqual(exchanged, []);
    assert.deepEqual(navigated, []);
  }
});

test('login_error z návratové adresy se ukáže jako chyba přihlášení bez výměny kódu', async () => {
  installBridge({ external: async () => ({ callbackUrl: 'shipard://auth?login_error=oidc_denied' }) });
  const { result, exchanged } = await start();
  assert.deepEqual(result, { status: 'error', error: 'oidc_denied' });
  assert.deepEqual(exchanged, []);
});

test('adresa mimo kontrakt a výsledek bez callbackUrl jsou obecná chyba', async () => {
  for (const answer of [
    { callbackUrl: 'https://evil.example/?login=oidc&code=Zk3v' },
    { callbackUrl: 'shipard://auth?login=oidc' },
    {},
  ]) {
    resetNativeInfo();
    installBridge({ external: async () => answer });
    const { result, exchanged } = await start();
    assert.deepEqual(result, { status: 'failed' });
    assert.deepEqual(exchanged, []);
  }
});

test('odmítnutá a nepovedená výměna kódu hlásí stejné kódy jako návrat v prohlížeči', async () => {
  installBridge({ external: async () => ({ callbackUrl: 'shipard://auth?login=oidc&code=Zk3v' }) });

  const refused = await start({ exchange: async () => ({ success: false, error: { code: 'UNAUTHORIZED' } }) });
  assert.deepEqual(refused.result, { status: 'error', error: 'oidc_invalid_state' });

  const offline = await start({ exchange: async () => { throw new TypeError('fetch failed'); } });
  assert.deepEqual(offline.result, { status: 'error', error: 'oidc_provider_error' });
});

test('signInExternally bez WebCrypto skončí obecnou chybou, ne výjimkou', async () => {
  installBridge();
  const result = await signInExternally({ startUrl: startUrl(), exchange: async () => ({ success: true }), crypto: {} });
  assert.deepEqual(result, { status: 'failed' });
});
