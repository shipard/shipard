// Startup auth akce: mailový link (?auth_action=set-password|invite&token=…)
// a návrat připojení účtu pozvánkou (#44 D17) — `link-confirm` s kódem
// potvrzení (?link_confirm=…), `invite-error` s kódem chyby (?invite_error=…).
// Plní ji main.js při bootu (před mountem, URL se hned čistí přes
// history.replaceState — token nesmí přežít reload ani zůstat v historii),
// čte App.svelte. Jen in-memory — reload = čistý stav.

let action = $state(null);

export const authAction = {
  get kind() { return action?.kind ?? null; },
  get token() { return action?.token ?? null; },
  get code() { return action?.code ?? null; },
  set(value) { action = value; },
  clear() { action = null; },
};
