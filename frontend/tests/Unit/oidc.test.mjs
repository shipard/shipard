import { test } from 'node:test';
import assert from 'node:assert/strict';
import { buildOidcStartUrl, parseOidcRedirect, parseOpAuth, parseSignInReturn } from '../../src/api/oidc.js';

test('buildOidcStartUrl composes start URL with encoded provider', () => {
  assert.equal(
    buildOidcStartUrl('/api/v1', 'entra'),
    '/api/v1/_auth/oidc/start?provider=entra',
  );
  assert.equal(
    buildOidcStartUrl('/4l3j-z0bz-kz39-echj/api/v1', 'my-idp'),
    '/4l3j-z0bz-kz39-echj/api/v1/_auth/oidc/start?provider=my-idp',
  );
  // encodeURIComponent na provider id (obrana, id je [a-z0-9-]+)
  assert.equal(
    buildOidcStartUrl('/api/v1', 'a b'),
    '/api/v1/_auth/oidc/start?provider=a%20b',
  );
});

test('buildOidcStartUrl appends encoded returnTo suffix', () => {
  assert.equal(
    buildOidcStartUrl('/api/v1', 'google', '?op_auth=txn-1'),
    '/api/v1/_auth/oidc/start?provider=google&return=%3Fop_auth%3Dtxn-1',
  );
  // bez returnTo (null/undefined) beze změny
  assert.equal(
    buildOidcStartUrl('/api/v1', 'google', null),
    '/api/v1/_auth/oidc/start?provider=google',
  );
});

test('parseOidcRedirect detects handoff code', () => {
  assert.deepEqual(
    parseOidcRedirect('?login=oidc&code=abc123'),
    { kind: 'handoff', code: 'abc123' },
  );
});

test('parseOidcRedirect detects login error', () => {
  assert.deepEqual(
    parseOidcRedirect('?login_error=oidc_no_account'),
    { kind: 'error', error: 'oidc_no_account' },
  );
});

test('parseOidcRedirect ignores unrelated queries', () => {
  assert.equal(parseOidcRedirect(''), null);
  assert.equal(parseOidcRedirect('?foo=bar'), null);
  // login=oidc bez kódu není handoff
  assert.equal(parseOidcRedirect('?login=oidc'), null);
  // jiný login parametr není OIDC návrat
  assert.equal(parseOidcRedirect('?login=local&code=x'), null);
});

test('parseOidcRedirect prefers handoff over error', () => {
  assert.deepEqual(
    parseOidcRedirect('?login=oidc&code=abc&login_error=oidc_denied'),
    { kind: 'handoff', code: 'abc' },
  );
});

test('parseOidcRedirect detects the pending link and its errors', () => {
  assert.deepEqual(parseOidcRedirect('?link_confirm=k1'), { kind: 'linkConfirm', code: 'k1' });
  assert.deepEqual(
    parseOidcRedirect('?invite_error=oidc_identity_taken'),
    { kind: 'inviteError', error: 'oidc_identity_taken' },
  );
  assert.equal(parseOidcRedirect('?link_confirm='), null);
  assert.equal(parseOidcRedirect('?invite_error='), null);
});

test('parseOpAuth extracts transaction token', () => {
  assert.equal(parseOpAuth('?op_auth=abc-123_XYZ'), 'abc-123_XYZ');
  assert.equal(parseOpAuth('?foo=bar&op_auth=t1'), 't1');
});

test('parseOpAuth ignores missing or empty param', () => {
  assert.equal(parseOpAuth(''), null);
  assert.equal(parseOpAuth('?foo=bar'), null);
  assert.equal(parseOpAuth('?op_auth='), null);
});

test('combined return_to arrival yields both handoff and op_auth', () => {
  const search = '?login=oidc&code=H&op_auth=T';
  assert.deepEqual(parseOidcRedirect(search), { kind: 'handoff', code: 'H' });
  assert.equal(parseOpAuth(search), 'T');
});

test('buildOidcStartUrl appends the native challenge after returnTo', () => {
  const challenge = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';
  assert.equal(
    buildOidcStartUrl('/api/v1', 'google', null, challenge),
    `/api/v1/_auth/oidc/start?provider=google&native=${challenge}`,
  );
  assert.equal(
    buildOidcStartUrl('/api/v1', 'google', '?op_auth=txn-1', challenge),
    `/api/v1/_auth/oidc/start?provider=google&return=%3Fop_auth%3Dtxn-1&native=${challenge}`,
  );
  // Bez výzvy je adresa stejná jako dřív.
  assert.equal(buildOidcStartUrl('/api/v1', 'google', null, null), '/api/v1/_auth/oidc/start?provider=google');
});

test('parseSignInReturn reads the OP transaction or the mini app', () => {
  assert.deepEqual(parseSignInReturn('?login=oidc&code=abc'), { opAuthTxn: null, miniAppId: null });
  assert.deepEqual(parseSignInReturn('?login=oidc&code=abc&op_auth=txn-1'), { opAuthTxn: 'txn-1', miniAppId: null });
  assert.deepEqual(parseSignInReturn('?login=oidc&code=abc&app=clock'), { opAuthTxn: null, miniAppId: 'clock' });
  // Transakce OP má přednost; neplatné id miniaplikace se nečte.
  assert.deepEqual(parseSignInReturn('?op_auth=txn-1&app=clock'), { opAuthTxn: 'txn-1', miniAppId: null });
  assert.deepEqual(parseSignInReturn('?app=assets'), { opAuthTxn: null, miniAppId: null });
});
