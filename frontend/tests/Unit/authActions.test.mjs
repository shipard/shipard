import { test } from 'node:test';
import assert from 'node:assert/strict';
import { browserSession, inviteErrorView, parseAuthAction, startScreen, tokenScreenContent } from '../../src/api/authActions.js';

test('parses set-password action with token', () => {
  assert.deepEqual(
    parseAuthAction('?auth_action=set-password&token=shpd_pt_abc-123_XY'),
    { kind: 'set-password', token: 'shpd_pt_abc-123_XY' },
  );
});

test('parses invite action with token', () => {
  assert.deepEqual(
    parseAuthAction('?auth_action=invite&token=shpd_pt_abc-123_XY'),
    { kind: 'invite', token: 'shpd_pt_abc-123_XY' },
  );
});

test('returns null without token', () => {
  assert.equal(parseAuthAction('?auth_action=set-password'), null);
  assert.equal(parseAuthAction('?auth_action=set-password&token='), null);
  assert.equal(parseAuthAction('?auth_action=invite'), null);
});

test('returns null for unknown action', () => {
  assert.equal(parseAuthAction('?auth_action=frobnicate&token=x'), null);
});

test('returns null for empty or unrelated query', () => {
  assert.equal(parseAuthAction(''), null);
  assert.equal(parseAuthAction('?login=oidc&code=abc'), null);
});

test('ignores OIDC params when auth action present (boot checks auth action first)', () => {
  assert.deepEqual(
    parseAuthAction('?auth_action=set-password&token=tok&login=oidc&code=abc'),
    { kind: 'set-password', token: 'tok' },
  );
});

// --- obsah obrazovky odkazu z e-mailu (#44 D8) ---

const google = { id: 'google', label: 'Google' };
const github = { id: 'github', label: 'GitHub' };

test('password reset shows only the password form, whatever the policy', () => {
  const expected = { invite: false, password: true, providers: [], choice: false, empty: false };
  assert.deepEqual(tokenScreenContent('set-password', { local: false, providers: [google] }), expected);
  assert.deepEqual(tokenScreenContent('set-password', null), expected);
});

test('invitation offers password and every provider of the policy', () => {
  assert.deepEqual(tokenScreenContent('invite', { local: true, providers: [google, github] }), {
    invite: true,
    password: true,
    providers: [google, github],
    choice: true,
    empty: false,
  });
});

test('invitation without local sign-in offers providers only', () => {
  const one = tokenScreenContent('invite', { local: false, providers: [google] });
  assert.equal(one.password, false);
  assert.deepEqual(one.providers, [google]);
  assert.equal(one.choice, false);

  const two = tokenScreenContent('invite', { local: false, providers: [google, github] });
  assert.equal(two.choice, true);
});

test('invitation with password only is not a choice', () => {
  assert.deepEqual(tokenScreenContent('invite', { local: true, providers: [] }), {
    invite: true,
    password: true,
    providers: [],
    choice: false,
    empty: false,
  });
});

test('invitation before the policy loads falls back to the password form', () => {
  for (const auth of [null, undefined, {}]) {
    const content = tokenScreenContent('invite', auth);
    assert.equal(content.password, true);
    assert.deepEqual(content.providers, []);
    assert.equal(content.empty, false);
  }
});

test('invitation with no way to sign in is reported as empty', () => {
  const content = tokenScreenContent('invite', { local: false, providers: [] });
  assert.equal(content.empty, true);
  assert.equal(content.password, false);
});

test('provider without id is skipped and missing label falls back to id', () => {
  const content = tokenScreenContent('invite', {
    local: false,
    providers: [{ label: 'Bez id' }, { id: '' }, null, { id: 'corp' }],
  });
  assert.deepEqual(content.providers, [{ id: 'corp', label: 'corp' }]);
});

test('providers that is not a list is treated as none', () => {
  assert.deepEqual(tokenScreenContent('invite', { local: true, providers: 'google' }).providers, []);
});

// --- výběr obrazovky a relace v prohlížeči (#44 D19) ---

test('e-mail link has priority over the session in the browser', () => {
  for (const tokenKind of ['invite', 'set-password']) {
    assert.equal(startScreen({ tokenKind, authenticated: true }), 'token');
    assert.equal(startScreen({ tokenKind, authenticated: false }), 'token');
  }
});

test('without an e-mail link the session decides', () => {
  assert.equal(startScreen({ authenticated: true }), 'app');
  assert.equal(startScreen({ authenticated: false }), 'login');
  assert.equal(startScreen({ tokenKind: 'frobnicate', authenticated: true }), 'app');
});

test('closed data source and pending OP approval keep their place', () => {
  assert.equal(startScreen({ unavailable: true, tokenKind: 'invite', authenticated: true }), 'status');
  assert.equal(startScreen({ opAuth: true, authenticated: true }), 'opAuth');
  assert.equal(startScreen({ opAuth: true, authenticated: false }), 'login');
});

test('browserSession tells another signed-in user from the invited one', () => {
  const user = { login: 'jan', full_name: 'Jan Novák' };
  assert.deepEqual(browserSession(user, 'eva'), { relation: 'other', name: 'Jan Novák' });
  assert.deepEqual(browserSession(user, 'jan'), { relation: 'same', name: 'Jan Novák' });
  assert.deepEqual(browserSession(null, 'eva'), { relation: 'none', name: '' });
  assert.deepEqual(browserSession({ login: 'jan' }, 'eva'), { relation: 'other', name: 'jan' });
});

test('confirmation of a linked account and its errors have priority over the session too', () => {
  for (const tokenKind of ['link-confirm', 'invite-error']) {
    assert.equal(startScreen({ tokenKind, authenticated: true }), 'link');
    assert.equal(startScreen({ tokenKind, authenticated: false }), 'link');
    assert.equal(startScreen({ unavailable: true, tokenKind }), 'status');
  }
});

test('inviteErrorView: own text for known codes, generic for the rest', () => {
  assert.deepEqual(inviteErrorView('oidc_identity_taken'), { textKey: 'invite.error.oidc_identity_taken', reopen: true });
  assert.deepEqual(inviteErrorView('oidc_no_such_code'), { textKey: 'invite.error.generic', reopen: true });
});

test('inviteErrorView does not advise opening an invalid invitation again', () => {
  assert.deepEqual(inviteErrorView('oidc_invite_invalid'), { textKey: 'invite.error.oidc_invite_invalid', reopen: false });
});
