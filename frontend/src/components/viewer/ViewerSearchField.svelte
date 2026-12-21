<script>
  // Pole hledání vieweru s klíčovými slovy filtrů (#214, docs/frontend.md
  // § Klíčová slova v hledání). `typ:firma`, `obdobi:2026/4q`,
  // `je:po-splatnosti` — slovo se známým klíčem nastaví filtr a z pole
  // zmizí (jednosměrně, D206), zbytek textu se hledá.
  //
  // Rozklad a převod hodnot jsou čisté funkce `utils/viewerKeywords.js`;
  // tady je pole, nabídka pod ním (kombinované pole: `combobox` +
  // `listbox`) a dohledání záznamu pro filtr `lookup`. Viewer bez klíčů
  // má obyčejné pole jako dřív.
  //
  // Kdy se slovo použije (U5): mezera za ním, Enter, výběr v nabídce,
  // opuštění pole — nikdy při pauze v psaní. Rodič dostává:
  //   - `onInput(text, query)` — text pole a text pro hledání bez
  //     klíčových slov (i nedokončených);
  //   - `onKeywords({filters, viewGroup, raw, query})` — použitá slova:
  //     hodnoty filtrů `[{id, value, label}]`, skupina stavů, text pole
  //     po vymazání slov a text pro hledání. Jedno volání = jeden dotaz.
  import { tick } from 'svelte';
  import { get } from '../../api/client.js';
  import { t } from '../../i18n/index.js';
  import { openLayer } from '../../utils/layerStack.js';
  import { createLookupSearch, LOOKUP_SEARCH_DELAY } from '../../utils/lookupSearch.js';
  import { changedValues } from '../../utils/viewerFilters.js';
  import {
    keywordIndex, parseSearch, resolveKeyword, resolveLookup, suggestions, hintExamples,
    withoutTokens, replaceToken, MAX_VALUE_SUGGESTIONS,
  } from '../../utils/viewerKeywords.js';

  let {
    /** Text v poli (drží ho rodič). */
    value = '',
    /** Definice filtrů (`supportedFilters`) a jejich hodnoty id → string. */
    filters = [],
    values = {},
    /** Skupiny tlačítka stavu [{id, label}] včetně „Vše“; prázdné = bez stavu. */
    viewGroups = [],
    onInput,
    onClear,
    onKeywords,
    /** Neviditelná kopie lišty pro měření šířky — bez testid a bez nabídky. */
    measure = false,
    /** Úzká lišta a telefon: nabídka přes celou šířku lišty (kotví ji rodič). */
    wide = false,
  } = $props();

  const listId = $props.id();

  // Slova jazyka rozhraní; anglická platí vždy (utils/viewerKeywords.js).
  const words = {
    is: t('viewer.keywords.is'),
    all: t('viewer.keywords.all'),
    states: {
      active: t('viewer.keywords.state.active'),
      archive: t('viewer.keywords.state.archive'),
      trash: t('viewer.keywords.state.trash'),
      all: t('viewer.keywords.state.all'),
    },
  };

  const index = $derived(keywordIndex(filters, viewGroups, words));
  const examples = $derived(hintExamples(filters, viewGroups, words));

  // Stejné slovo pro dvě hodnoty `je:` (zaškrtávací filtr × skupina stavů
  // × datová skupina) — platí první, na zbytek se ve vývoji upozorní.
  $effect(() => {
    if (import.meta.env.DEV && !measure && index.collisions.length > 0) {
      console.warn(
        `[viewer search] slovo má dva cíle — platí první: ${index.collisions.map(c => `${c.word} (${c.kept} × ${c.dropped})`).join(', ')}`,
      );
    }
  });

  let inputEl = $state(null);
  let focused = $state(false);
  // Nabídka zavřená klávesou Esc nebo po použití slova — do dalšího psaní
  // nebo kliknutí do pole.
  let dismissed = $state(false);
  let cursor = $state(null);
  let activeIndex = $state(-1);
  // Slovo, které uživatel zkusil použít (Enter) — nejednoznačná hodnota
  // pak dostane vysvětlení i pod kurzorem.
  let attempted = $state(null);
  // Tichý focus (#215 D214): focus z kódu nabídku ani nápovědný řádek
  // neotevře — trvá, dokud uživatel do pole nesáhne (klik, psaní, šipka)
  // nebo ho neopustí. Návrat do okna prohlížeče pošle poli `focus` znovu
  // a nabídku otevřít taky nesmí.
  let quiet = false;

  // --- Dohledání záznamu pro filtr `lookup` ---
  // `lookupState.key` říká, ke kterému filtru a textu výsledky patří:
  // použije se jen odpověď na právě ten text, starší odpověď zahodí řadič.
  let lookupState = $state({ key: null, items: [], loading: false, failed: false });
  let lookupFilter = null;
  let runningKey = null;
  let lookupTimer = null;
  // Slovo čeká na odpověď: `{key, all}` — po ní se použití zkusí znovu.
  let pendingCommit = null;

  function lookupKey(filter, term) {
    return `${filter.id}\n${term}`;
  }

  const search = createLookupSearch({
    get,
    getLookup: () => lookupFilter?.lookup,
    getLimit: () => MAX_VALUE_SUGGESTIONS,
    onState: (patch) => {
      lookupState = {
        key: runningKey,
        loading: patch.loading,
        items: patch.items ?? [],
        failed: !!patch.failure,
      };
      if (!patch.loading) settleLookup(runningKey);
    },
  });

  function runLookup(filter, term) {
    clearTimeout(lookupTimer);
    lookupFilter = filter;
    runningKey = lookupKey(filter, term);
    search.run(term);
  }

  function scheduleLookup(filter, term) {
    clearTimeout(lookupTimer);
    lookupTimer = setTimeout(() => runLookup(filter, term), LOOKUP_SEARCH_DELAY);
  }

  function settleLookup(key) {
    if (pendingCommit?.key !== key) return;
    const { all } = pendingCommit;
    pendingCommit = null;
    const next = parseSearch(value, all || !focused ? null : cursor, index);
    commit(value, next.tokens.filter(token => token.keyword && token !== next.current), { wait: false });
  }

  // --- Nabídka ---

  const parsed = $derived(parseSearch(value, focused ? cursor : null, index));
  // Slovo, o kterém nabídka mluví: pod kurzorem, jinak první klíčové
  // slovo, které v poli zůstalo (neplatná nebo nejednoznačná hodnota, U6).
  const focusToken = $derived(index.empty ? null : (parsed.current ?? parsed.tokens.find(token => token.keyword) ?? null));
  const base = $derived(suggestions(focusToken, index, { values, filters }));

  $effect(() => {
    const want = base.lookup;
    if (!want || !focused) return;
    const key = lookupKey(want.filter, want.term);
    if (key === runningKey) return;
    scheduleLookup(want.filter, want.term);
    return () => clearTimeout(lookupTimer);
  });

  const menu = $derived.by(() => {
    let items = base.items;
    let note = base.note;
    let loading = false;
    let ambiguous = false;
    let invalid = null;

    if (base.lookup) {
      const { filter, term } = base.lookup;
      if (lookupState.key !== lookupKey(filter, term) || lookupState.loading) {
        loading = true;
      } else if (lookupState.failed) {
        note = { reason: 'lookupError' };
      } else {
        items = lookupState.items.slice(0, MAX_VALUE_SUGGESTIONS).map(item => ({
          kind: 'value',
          id: `lookup:${item.id}`,
          text: String(item.primary),
          detail: item.secondary ?? null,
          resolution: {
            status: 'ok', kind: 'filter', filterId: filter.id,
            value: String(item.id), label: String(item.primary),
          },
        }));
        const resolved = resolveLookup(filter, term, lookupState.items);
        if (resolved.status === 'invalid') note = resolved;
        ambiguous = resolved.status === 'ambiguous';
      }
    } else if (focusToken?.keyword) {
      const resolved = resolveKeyword(focusToken, index, { values, filters });
      ambiguous = resolved.status === 'ambiguous';
      invalid = resolved.status === 'invalid' ? resolved : null;
    }

    // Rozepsaná hodnota (`typ:f`, `obdobi:2026/`) dostane vysvětlení až po
    // pokusu slovo použít — mezera, Enter —, ne při psaní.
    const tried = focusToken !== null && (focusToken !== parsed.current || attempted === focusToken.raw);
    if (note === null && tried) {
      if (invalid) {
        note = invalid;
      } else if (ambiguous) {
        note = { reason: 'ambiguous', label: focusToken.target?.kind === 'is' ? index.isWord : focusToken.target?.filter?.label };
      }
    }
    return { items, note, loading };
  });

  const hintOnly = $derived(value.trim() === '');
  const menuVisible = $derived(
    !measure && focused && !dismissed && !index.empty
    && (menu.items.length > 0 || menu.note !== null || menu.loading || (hintOnly && examples.length > 0)),
  );

  // Jiná nabídka = žádná předvolená volba: Enter bez šipek nic nevybere,
  // jen použije úplná slova (hledané slovo se nesmí změnit v klíč).
  const itemsKey = $derived(menu.items.map(item => item.id).join('|'));
  $effect(() => {
    itemsKey;
    activeIndex = -1;
  });

  // Otevřená nabídka je dočasná vrstva: Esc zavře jen ji (#160 D121).
  $effect(() => {
    if (!menuVisible) return;
    return openLayer({ kind: 'menu', transient: true, onEscape: () => { dismissed = true; } }).remove;
  });

  function noteText(note) {
    if (note.reason === 'lookupError') return t('lookup.error');
    if (note.reason === 'ambiguous') return t('viewer.keywords.ambiguous', { label: note.label ?? '' });
    if (note.reason === 'parentFirst') {
      return t('viewer.keywords.parentFirst', { label: note.label, parent: note.parentLabel });
    }
    return t('viewer.keywords.noMatch', { label: note.label, value: note.value });
  }

  function detailOf(item) {
    if (item.isKey) return t('viewer.keywords.isDetail');
    if (item.clears) return t('viewer.keywords.clearDetail');
    return item.detail;
  }

  // --- Použití slov ---

  /**
   * Použije klíčová slova, která jdou převést; ostatní v poli zůstanou.
   * Slovo filtru `lookup` bez odpovědi na svůj text si ji vyžádá a použití
   * se po ní zopakuje (`wait`).
   *
   * @returns {boolean} bylo něco použito?
   */
  function commit(raw, tokens, { all = false, wait = true } = {}) {
    let running = values;
    const applied = [];
    const changes = [];
    let viewGroup = null;
    let waiting = null;

    for (const token of tokens) {
      let resolved = resolveKeyword(token, index, { values: running, filters });
      if (resolved.status === 'lookup') {
        const key = lookupKey(resolved.filter, resolved.term);
        if (lookupState.key === key && !lookupState.loading && !lookupState.failed) {
          resolved = resolveLookup(resolved.filter, resolved.term, lookupState.items);
        } else {
          waiting ??= { filter: resolved.filter, term: resolved.term, key };
          continue;
        }
      }
      if (resolved.status !== 'ok') continue;
      applied.push(token);
      if (resolved.kind === 'viewGroup') {
        viewGroup = resolved.viewGroup;
      } else {
        changes.push({ id: resolved.filterId, value: resolved.value, label: resolved.label });
        running = changedValues(filters, running, resolved.filterId, resolved.value);
      }
    }

    if (waiting && wait) {
      pendingCommit = { key: waiting.key, all };
      if (runningKey !== waiting.key || !lookupState.loading) runLookup(waiting.filter, waiting.term);
    }
    if (applied.length === 0) return false;
    emitKeywords(withoutTokens(raw, applied), changes, viewGroup);
    return true;
  }

  function emitKeywords(nextRaw, changes, viewGroup) {
    attempted = null;
    dismissed = true;
    onKeywords?.({
      filters: changes,
      viewGroup,
      raw: nextRaw,
      query: parseSearch(nextRaw, null, index).query,
    });
    placeCursor(nextRaw.length);
  }

  /** Kurzor na danou pozici, až pole dostane nový text. */
  function placeCursor(position) {
    cursor = position;
    tick().then(() => {
      if (inputEl && document.activeElement === inputEl) inputEl.setSelectionRange(position, position);
    });
  }

  function syncCursor() {
    if (!inputEl) return;
    cursor = inputEl.selectionStart === inputEl.selectionEnd ? inputEl.selectionStart : null;
  }

  function handleInput(e) {
    const raw = e.currentTarget.value;
    cursor = e.currentTarget.selectionStart;
    quiet = false;
    dismissed = false;
    attempted = null;
    pendingCommit = null;
    const next = parseSearch(raw, cursor, index);
    // Slova, za kterými už kurzor není: mezera za slovem, vložený text.
    const done = next.tokens.filter(token => token.keyword && token !== next.current);
    if (done.length > 0 && commit(raw, done)) return;
    onInput?.(raw, next.query);
  }

  function pick(item) {
    if (!focusToken) return;
    if (item.kind === 'key') {
      const next = replaceToken(value, focusToken, item.insert);
      onInput?.(next.text, parseSearch(next.text, next.cursor, index).query);
      placeCursor(next.cursor);
      return;
    }
    const resolved = item.resolution;
    emitKeywords(
      withoutTokens(value, [focusToken]),
      resolved.kind === 'viewGroup' ? [] : [{ id: resolved.filterId, value: resolved.value, label: resolved.label }],
      resolved.kind === 'viewGroup' ? resolved.viewGroup : null,
    );
  }

  function handleKeydown(e) {
    if (e.key === 'Enter') {
      // Enter v poli nikdy nic neodesílá ani nespouští akci lišty.
      e.preventDefault();
      if (menuVisible && activeIndex >= 0 && menu.items[activeIndex]) {
        pick(menu.items[activeIndex]);
        return;
      }
      const tokens = parsed.tokens.filter(token => token.keyword);
      if (tokens.length === 0) return;
      attempted = focusToken?.raw ?? null;
      dismissed = false;
      commit(value, tokens, { all: true });
      return;
    }
    if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
    if (index.empty) return;
    if (!menuVisible) {
      if (dismissed) {
        quiet = false;
        dismissed = false;
        e.preventDefault();
      }
      return;
    }
    const count = menu.items.length;
    if (count === 0) return;
    e.preventDefault();
    activeIndex = e.key === 'ArrowDown'
      ? (activeIndex + 1) % count
      : (activeIndex <= 0 ? count - 1 : activeIndex - 1);
  }

  function handleFocus() {
    focused = true;
    dismissed = quiet;
    syncCursor();
  }

  function handleBlur() {
    // Okno prohlížeče ztratilo focus = pole zůstává aktivním prvkem
    // a tichý focus trvá; opuštění pole ho ukončí.
    if (document.activeElement !== inputEl) quiet = false;
    focused = false;
    activeIndex = -1;
    attempted = null;
    // Opuštění pole použije úplná slova (U5).
    const tokens = parseSearch(value, null, index).tokens.filter(token => token.keyword);
    if (tokens.length > 0) commit(value, tokens, { all: true });
  }

  function handleClick() {
    syncCursor();
    quiet = false;
    dismissed = false;
  }

  /** Je pole vidět? Viewer skrytý pod záložkou AI wild shellu focus nedostane. */
  function visible() {
    return inputEl != null && inputEl.getClientRects().length > 0;
  }

  /**
   * Focus z kódu (po otevření vieweru, #215 D214): nabídku ani nápovědný
   * řádek neotevře, dokud uživatel nezačne psát nebo do pole neklikne.
   *
   * @returns {boolean} má pole focus?
   */
  export function focusSilently() {
    if (!visible()) return false;
    if (document.activeElement === inputEl) return true;
    quiet = true;
    inputEl.focus();
    if (document.activeElement !== inputEl) quiet = false;
    return document.activeElement === inputEl;
  }

  /**
   * Focus na žádost uživatele (zkratka `/`, #215 D215): chová se jako
   * kliknutí do pole — prázdné pole ukáže nápovědný řádek — a text označí,
   * aby šlo rovnou psát nový.
   *
   * @returns {boolean} má pole focus?
   */
  export function focusAndSelect() {
    if (!visible()) return false;
    quiet = false;
    inputEl.focus();
    if (document.activeElement !== inputEl) return false;
    inputEl.select();
    syncCursor();
    dismissed = false;
    return true;
  }
</script>

<div class="shpd-viewer-search" class:shpd-viewer-search--wide={wide}>
  <div class="shpd-viewer-search__field">
    <input
      bind:this={inputEl}
      class="shpd-viewer-search__input"
      data-testid={measure ? undefined : 'viewer-search'}
      type="text"
      {value}
      placeholder={t('viewer.search.placeholder')}
      aria-label={t('viewer.search.placeholder')}
      role={index.empty ? undefined : 'combobox'}
      aria-autocomplete={index.empty ? undefined : 'list'}
      aria-expanded={index.empty ? undefined : menuVisible && menu.items.length > 0}
      aria-controls={menuVisible && menu.items.length > 0 ? listId : undefined}
      aria-activedescendant={menuVisible && activeIndex >= 0 ? `${listId}-${activeIndex}` : undefined}
      oninput={handleInput}
      onkeydown={handleKeydown}
      onkeyup={syncCursor}
      onclick={handleClick}
      onfocus={handleFocus}
      onblur={handleBlur}
      autocorrect="off" autocapitalize="off" spellcheck="false" autocomplete="off"
    />
    {#if value}
      <!-- mousedown bez ztráty focusu: opuštění pole by slova nejdřív použilo. -->
      <button
        type="button"
        class="shpd-viewer-search__clear"
        tabindex="-1"
        onmousedown={(e) => e.preventDefault()}
        onclick={() => onClear?.()}
        aria-label={t('viewer.search.clear')}
      >×</button>
    {/if}
  </div>

  {#if menuVisible}
    <div class="shpd-viewer-search__menu" data-testid="viewer-search-menu">
      {#if menu.note}
        <div class="shpd-viewer-search__note" role="status" aria-live="polite" data-testid="viewer-search-note">
          {noteText(menu.note)}
        </div>
      {/if}
      {#if menu.loading}
        <div class="shpd-viewer-search__status" role="status" aria-live="polite">{t('lookup.loading')}</div>
      {/if}
      {#if menu.items.length > 0}
        <div class="shpd-viewer-search__list" role="listbox" id={listId} aria-label={t('viewer.keywords.menuLabel')}>
          {#each menu.items as item, i (item.id)}
            {@const detail = detailOf(item)}
            <button
              type="button"
              class="shpd-viewer-search__item"
              class:shpd-viewer-search__item--active={i === activeIndex}
              role="option"
              id="{listId}-{i}"
              aria-selected={i === activeIndex}
              tabindex="-1"
              data-testid="viewer-search-option"
              onmouseenter={() => { activeIndex = i; }}
              onmousedown={(e) => { e.preventDefault(); pick(item); }}
            >
              <span class="shpd-viewer-search__item-text" class:shpd-viewer-search__item-text--key={item.kind === 'key'}>{item.text}</span>
              {#if detail}
                <span class="shpd-viewer-search__item-detail">{detail}</span>
              {/if}
            </button>
          {/each}
        </div>
      {/if}
      {#if examples.length > 0}
        <div class="shpd-viewer-search__hint" data-testid="viewer-search-hint">
          {t('viewer.keywords.hint')}
          {#each examples as example, i (example)}
            {#if i > 0}<span class="shpd-viewer-search__hint-dot" aria-hidden="true">·</span>{/if}<code>{example}</code>
          {/each}
        </div>
      {/if}
    </div>
  {/if}
</div>

<style>
  .shpd-viewer-search {
    position: relative;
    width: 100%;
    min-width: 0;
  }

  /* Úzká lišta a telefon: nabídku kotví lišta, ne pole — je přes celou
     její šířku (D209). */
  .shpd-viewer-search--wide {
    position: static;
  }

  .shpd-viewer-search__field {
    position: relative;
  }

  /* Výška, písmo a rámeček ovládacího prvku z tokenů (#156 D106–D109). */
  .shpd-viewer-search__input {
    width: 100%;
    box-sizing: border-box;
    height: var(--shpd-control-height);
    padding: 0 var(--shpd-space-sm);
    padding-right: 1.75rem;
    font-family: inherit;
    font-size: var(--shpd-font-size-field);
    border: 1px solid var(--shpd-color-border-control);
    border-radius: var(--shpd-radius-md);
    background-color: var(--shpd-color-bg);
    color: var(--shpd-color-text);
    outline: none;
    transition: border-color 0.15s, box-shadow 0.15s;
  }

  .shpd-viewer-search__input:focus {
    border-color: var(--shpd-color-border-focus);
    box-shadow: 0 0 0 2px var(--shpd-color-focus-ring);
  }

  .shpd-viewer-search__clear {
    position: absolute;
    right: 0.25rem;
    top: 50%;
    transform: translateY(-50%);
    width: 1.25rem;
    height: 1.25rem;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 0;
    border: none;
    background: none;
    font-size: var(--shpd-font-size-base);
    color: var(--shpd-color-text-secondary);
    cursor: pointer;
    border-radius: var(--shpd-radius-sm);
  }

  .shpd-viewer-search__clear:hover {
    color: var(--shpd-color-text);
    background-color: var(--shpd-color-bg-hover);
  }

  /* Nabídka pod polem — vzhled jako nabídka `LookupInput`. V plné liště
     smí být širší než pole (vpravo od hledání jsou tlačítka filtrů). */
  .shpd-viewer-search__menu {
    position: absolute;
    top: 100%;
    left: 0;
    z-index: 10;
    display: flex;
    flex-direction: column;
    min-width: 100%;
    width: max-content;
    max-width: 28rem;
    max-height: min(22rem, 50dvh);
    margin-top: 0.125rem;
    background-color: var(--shpd-color-bg);
    border: 1px solid var(--shpd-color-border);
    border-radius: var(--shpd-radius-md);
    box-shadow: var(--shpd-shadow-md);
  }

  .shpd-viewer-search--wide .shpd-viewer-search__menu {
    right: 0;
    width: auto;
    min-width: 0;
    max-width: none;
    max-height: 50dvh;
    margin: 0.125rem var(--shpd-space-sm) 0;
  }

  .shpd-viewer-search__list {
    overflow-y: auto;
    min-height: 0;
  }

  .shpd-viewer-search__item {
    display: flex;
    align-items: baseline;
    gap: var(--shpd-space-sm);
    width: 100%;
    padding: var(--shpd-space-xs) var(--shpd-space-sm);
    border: none;
    border-radius: 0;
    background: transparent;
    color: var(--shpd-color-text);
    font-family: var(--shpd-font-family);
    font-size: var(--shpd-font-size-field);
    text-align: left;
    cursor: pointer;
  }

  .shpd-viewer-search__item--active {
    background-color: var(--shpd-color-primary-soft);
  }

  .shpd-viewer-search__item-text {
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .shpd-viewer-search__item-text--key {
    font-family: var(--shpd-font-family-mono);
  }

  .shpd-viewer-search__item-detail {
    flex-shrink: 0;
    margin-left: auto;
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-sm);
  }

  .shpd-viewer-search__note,
  .shpd-viewer-search__status {
    padding: var(--shpd-space-xs) var(--shpd-space-sm);
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-text-secondary);
  }

  .shpd-viewer-search__note {
    color: var(--shpd-color-text);
    border-bottom: 1px solid var(--shpd-color-border);
  }

  /* Nápovědný řádek (D208) — šedý, není to volba. */
  .shpd-viewer-search__hint {
    flex-shrink: 0;
    padding: var(--shpd-space-xs) var(--shpd-space-sm);
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-text-secondary);
  }

  .shpd-viewer-search__list + .shpd-viewer-search__hint,
  .shpd-viewer-search__status + .shpd-viewer-search__hint {
    border-top: 1px solid var(--shpd-color-border);
  }

  .shpd-viewer-search__hint-dot {
    margin: 0 var(--shpd-space-xs);
  }

  .shpd-viewer-search__hint code {
    font-family: var(--shpd-font-family-mono);
    white-space: nowrap;
  }
</style>
