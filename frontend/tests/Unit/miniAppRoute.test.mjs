import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  appPath, documentLinks, isMiniAppId, miniAppIdFromPath, miniAppIdFromReturn,
  miniAppPath, miniAppReturnTo, signInReturnPath,
} from '../../src/utils/miniAppRoute.js';

const DS = 'abcd-ef01-gh23-ij45';

test('id miniaplikace je jedno slovo a rezervovaná id nejsou platná', () => {
  for (const id of ['clock', 'cashRegister', 'a', 'pos2']) {
    assert.equal(isMiniAppId(id), true, id);
  }
  for (const id of ['', 'Clock', '2pos', 'cash-register', 'cash_register', 'dev.clock', 'a b', 'assets', 'icons', null, undefined, 5]) {
    assert.equal(isMiniAppId(id), false, String(id));
  }
});

test('adresa /app/<id>/ je miniaplikace — s lomítkem na konci i bez', () => {
  assert.equal(miniAppIdFromPath('/app/clock/'), 'clock');
  assert.equal(miniAppIdFromPath('/app/clock'), 'clock');
  assert.equal(miniAppIdFromPath('/app/cashRegister/'), 'cashRegister');
});

test('na vývojovém serveru je před /app/ ID zdroje dat', () => {
  assert.equal(miniAppIdFromPath(`/${DS}/app/clock/`), 'clock');
  assert.equal(miniAppIdFromPath(`/${DS}/app/clock`), 'clock');
});

test('adresa hlavní aplikace miniaplikací není', () => {
  for (const path of ['/app/', '/app', `/${DS}/app/`, `/${DS}/app`, '/', '', null, undefined]) {
    assert.equal(miniAppIdFromPath(path), null, String(path));
  }
});

test('neplatné id, rezervované id a hlubší cesta vedou do hlavní aplikace', () => {
  for (const path of [
    '/app/Clock/',
    '/app/cash-register/',
    '/app/index.html',
    '/app/assets/',
    '/app/icons/',
    `/${DS}/app/assets/`,
    '/app/clock/extra/',
    '/app/clock/op/now',
    '/clock/',
    '/api/v1/clock',
    `/${DS}/clock/`,
    // ID zdroje dat jen na prvním místě cesty
    `/app/${DS}/clock/`,
    '/abcd-ef01-gh23/app/clock/',
  ]) {
    assert.equal(miniAppIdFromPath(path), null, path);
  }
});

test('návrat z přihlášení nese id miniaplikace v parametru app', () => {
  assert.equal(miniAppIdFromReturn('?login=oidc&code=abc&app=clock'), 'clock');
  assert.equal(miniAppIdFromReturn('login=oidc&code=abc&app=clock'), 'clock');
});

test('návrat bez platného id miniaplikaci neotevírá', () => {
  for (const search of [
    '',
    null,
    undefined,
    '?login=oidc&code=abc',
    '?login=oidc&code=abc&app=',
    '?login=oidc&code=abc&app=Clock',
    '?login=oidc&code=abc&app=assets',
    '?login=oidc&code=abc&app=../x',
    '?login=oidc&code=abc&op_auth=clock',
  ]) {
    assert.equal(miniAppIdFromReturn(search), null, String(search));
  }
});

test('return_to z miniaplikace projde pravidlem serveru pro návrat', () => {
  // OidcController::isValidReturnTo(): `?klíč=hodnota` z [A-Za-z0-9_-].
  const returnTo = miniAppReturnTo('cashRegister');
  assert.equal(returnTo, '?app=cashRegister');
  assert.match(returnTo, /^\?[A-Za-z0-9_-]+=[A-Za-z0-9_-]+$/);
  // Co se pošle, to se při návratu zase přečte.
  assert.equal(miniAppIdFromReturn(`?login=oidc&code=x&${returnTo.slice(1)}`), 'cashRegister');
});

test('mimo miniaplikaci se return_to neposílá', () => {
  assert.equal(miniAppReturnTo(null), null);
  assert.equal(miniAppReturnTo('assets'), null);
  assert.equal(miniAppReturnTo('Bad Id'), null);
});

test('adresa aplikace a miniaplikace s prefixem zdroje dat i bez', () => {
  assert.equal(appPath(''), '/app/');
  assert.equal(appPath(`/${DS}`), `/${DS}/app/`);
  assert.equal(miniAppPath('', 'clock'), '/app/clock/');
  assert.equal(miniAppPath(`/${DS}`, 'clock'), `/${DS}/app/clock/`);
  // Adresa, kterou navigace otevře, se na straně miniaplikace zase přečte.
  assert.equal(miniAppIdFromPath(miniAppPath(`/${DS}`, 'clock')), 'clock');
  assert.equal(miniAppIdFromPath(miniAppPath('', 'clock')), 'clock');
});

test('odkazy dokumentu jsou absolutní a míří stejně z /app/ i z /app/<id>/', () => {
  assert.deepEqual(documentLinks({ dsPrefix: '', miniAppId: null }), {
    appleTouchIcon: '/app/icons/apple-touch-icon.png',
    manifest: '/api/v1/_app/manifest',
  });
  assert.deepEqual(documentLinks({ dsPrefix: `/${DS}`, miniAppId: null }), {
    appleTouchIcon: `/${DS}/app/icons/apple-touch-icon.png`,
    manifest: `/${DS}/api/v1/_app/manifest`,
  });
});

test('miniaplikace manifest hlavní aplikace nemá', () => {
  assert.deepEqual(documentLinks({ dsPrefix: `/${DS}`, miniAppId: 'clock' }), {
    appleTouchIcon: `/${DS}/app/icons/apple-touch-icon.png`,
    manifest: null,
  });
});

test('po přihlášení v nativní aplikaci se jde tam, kam by vrátil poskytovatel', () => {
  // Bez návratových parametrů hlavní aplikace.
  assert.equal(signInReturnPath('', {}), '/app/');
  assert.equal(signInReturnPath(`/${DS}`), `/${DS}/app/`);
  // Rozjednaná transakce OP hostingu: start ji přečte z adresy hlavní aplikace.
  assert.equal(signInReturnPath('', { opAuthTxn: 'txn-1', miniAppId: null }), '/app/?op_auth=txn-1');
  assert.equal(signInReturnPath(`/${DS}`, { opAuthTxn: 'txn-1' }), `/${DS}/app/?op_auth=txn-1`);
  // Miniaplikace rovnou na svou adresu; neplatné id vede do hlavní aplikace.
  assert.equal(signInReturnPath(`/${DS}`, { opAuthTxn: null, miniAppId: 'clock' }), `/${DS}/app/clock/`);
  assert.equal(signInReturnPath('', { miniAppId: 'assets' }), '/app/');
  // Transakce OP má přednost.
  assert.equal(signInReturnPath('', { opAuthTxn: 'txn-1', miniAppId: 'clock' }), '/app/?op_auth=txn-1');
});
