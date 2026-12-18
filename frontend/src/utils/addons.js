// Čisté funkce stránky Doplňky (#178) — bez `t()` a bez API, vše jde
// parametrem; komponenta `AddonsPanel.svelte` nad nimi jen kreslí.
// Testy: tests/Unit/addons.test.mjs.

/** Stav doplňku → styl štítku (`Badge`) a klíč textu. */
const STATE_BADGES = {
  disabled:   { style: 'neutral', labelKey: 'addons.state.disabled' },
  enabled:    { style: 'success', labelKey: 'addons.state.enabled' },
  dependency: { style: 'primary', labelKey: 'addons.state.dependency' },
  running:    { style: 'edit',    labelKey: 'addons.state.running' },
  incomplete: { style: 'danger',  labelKey: 'addons.state.incomplete' },
};

export function stateBadge(state) {
  return STATE_BADGES[state] ?? { style: 'neutral', labelKey: 'addons.state.unknown' };
}

/** Akce → tlačítko. Pořadí i varianta jsou dané tady, ne serverem. */
const ACTION_BUTTONS = {
  enable:  { id: 'enable',  variant: 'primary',   labelKey: 'addons.action.enable' },
  disable: { id: 'disable', variant: 'secondary', labelKey: 'addons.action.disable' },
  finish:  { id: 'finish',  variant: 'primary',   labelKey: 'addons.action.finish' },
};

/**
 * Tlačítka doplňku. O tom, co jde, rozhoduje server (`addon.actions`,
 * #178 D12) — stránka dostupnost ze stavu nepočítá; neznámou akci přeskočí.
 */
export function addonButtons(addon) {
  const actions = Array.isArray(addon?.actions) ? addon.actions : [];
  return ['finish', 'enable', 'disable']
    .filter((id) => actions.includes(id))
    .map((id) => ACTION_BUTTONS[id]);
}

/**
 * Doplněk spravuje správce serveru (`managed`, pole `offer: none` modulu,
 * #216 D5): klíč věty pod popisem, jinak null. Tlačítka takový doplněk nemá —
 * server mu posílá prázdné `actions`.
 */
export function managedNote(addon) {
  return addon?.managed === true ? 'addons.managed' : null;
}

/** Běží změna nebo upgrade — stránka se má sama obnovovat. */
export function needsPolling(data) {
  return data?.busy === true;
}

/**
 * Změna, kterou stránka sleduje (`watchedId` — založená tímto oknem, nebo
 * zahlédnutá jako běžící), doběhla: vrátí její řádek z historie nové
 * odpovědi, jinak null (pořád něco běží, nebo se nesleduje nic). Upgrade
 * z nasazení bez změny výsledek nemá.
 */
export function finishedChange(watchedId, next) {
  if (watchedId === null || watchedId === undefined || next?.busy === true) return null;
  return (next?.history ?? []).find((change) => change.id === watchedId) ?? null;
}

/**
 * Oznámení po doběhnutí změny: klíč textu podle akce a výsledku, název
 * doplňku jako parametr a úroveň toastu.
 */
export function changeToast(change) {
  const params = { name: change?.moduleName ?? change?.module ?? '' };
  if (change?.state === 'done') {
    const action = ['enable', 'disable'].includes(change.action) ? change.action : 'upgrade';
    return { key: 'addons.toast.' + action, params, level: 'success' };
  }
  if (change?.state === 'incomplete') {
    return { key: 'addons.toast.incomplete', params, level: 'warning' };
  }
  return { key: 'addons.toast.failed', params, level: 'warning' };
}

/**
 * Výsledek změny → tón a klíč textu (toast po doběhnutí, sloupec historie).
 * `interrupted` má přednost před uloženým stavem: proces skončil bez zápisu.
 */
export function changeOutcome(change) {
  if (!change) return { tone: 'info', labelKey: 'addons.result.unknown' };
  if (change.state === 'running') return { tone: 'info', labelKey: 'addons.result.running' };
  if (change.state === 'done') return { tone: 'success', labelKey: 'addons.result.done' };
  if (change.state === 'incomplete') {
    return change.completedLater
      ? { tone: 'success', labelKey: 'addons.result.completedLater' }
      : { tone: 'warning', labelKey: 'addons.result.incomplete' };
  }
  return change.interrupted
    ? { tone: 'danger', labelKey: 'addons.result.interrupted' }
    : { tone: 'danger', labelKey: 'addons.result.failed' };
}

/** Akce změny → klíč textu v historii. */
export function changeActionKey(change) {
  const known = ['enable', 'disable', 'upgrade'];
  return 'addons.changeAction.' + (known.includes(change?.action) ? change.action : 'unknown');
}

/**
 * Kdo změnu udělal: uživatel aplikace jménem, konzole s uživatelem systému.
 * Vrací buď hotový text (`text`), nebo klíč s parametry pro `t()`.
 */
export function changeAuthor(change) {
  if (change?.source === 'cli') {
    return change.osUser
      ? { key: 'addons.history.console', params: { user: change.osUser } }
      : { key: 'addons.history.consoleUnknown', params: {} };
  }
  return change?.userName
    ? { text: change.userName }
    : { key: 'addons.history.unknownUser', params: {} };
}

/**
 * Obsah dialogu Vypnout z odpovědi `disable-check` (i z `details` chyby
 * 409): blokující nálezy, varování, moduly, které zhasnou, a zda jde
 * potvrdit. Text nálezu je už v jazyce uživatele; počet je v něm.
 */
export function disableDialog(check) {
  const findings = Array.isArray(check?.findings) ? check.findings : [];
  const messages = (severity) => findings
    .filter((finding) => finding?.severity === severity)
    .map((finding) => String(finding.message ?? ''))
    .filter((message) => message !== '');
  const blocks = messages('block');

  return {
    blocks,
    warnings: messages('warning'),
    modules: (Array.isArray(check?.modules) ? check.modules : []).map((module) => module.name ?? module.id),
    canConfirm: blocks.length === 0,
    fingerprint: typeof check?.fingerprint === 'string' ? check.fingerprint : '',
  };
}

/**
 * Chyba pravidel (422 `ADDON_RULES`) → klíč textu podle kódu pravidla
 * a parametry (`modules` = kdo doplněk potřebuje, `prerequisites` = moduly,
 * které doplněk potřebuje a zdroj dat je nemá).
 */
export function ruleMessage(error) {
  const detail = Array.isArray(error?.details) ? error.details[0] : null;
  const known = [
    'notFound', 'notOffered', 'installModule', 'coreModule', 'notAllowed', 'alreadyActive',
    'wouldNotResolve', 'missingPrerequisite', 'notEnabled', 'notDirect', 'requiredBy',
  ];
  const code = known.includes(detail?.code) ? detail.code : 'unknown';
  const names = (modules) => (Array.isArray(modules) ? modules : [])
    .map((module) => module.name ?? module.id)
    .join(', ');
  return {
    key: 'addons.rule.' + code,
    params: { modules: names(detail?.requiredBy), prerequisites: names(detail?.prerequisites) },
  };
}
