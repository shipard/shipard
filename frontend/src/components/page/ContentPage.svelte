<script>
  /**
   * Stránka modulu skládaná serverem (#194 D1–D5, U4) — jedna komponenta pro
   * všechny stránky z bodu rozšíření `pages`: hlavička (titulek, podtitul,
   * štítky, akce), hlášky a karty s položkami. Co na stránce je, říká
   * server (`GET /_ui/pages/{id}`, tvar v `api/pages.js`); tady jsou jen
   * texty rozhraní. Obsah karet a položek kreslí sdílený `ContentBlock`,
   * akce provádí sdílený spouštěč `ActionHost` — tentýž jako v detailu
   * záznamu.
   *
   * - **Líné tělo karty** (D3): karta s `lazy` se načte, až ji uživatel
   *   rozbalí; karty rozbalené hned po načtení stránky se načtou hned.
   * - **Rozbalení** drží komponenta jen pro karty, na které uživatel sáhl;
   *   ostatní se řídí `open` ze serveru (`pageState.js`). Nové načtení
   *   stránky ho nemění a rozbalená líná těla načte znovu.
   * - **Po akci** se stránka načte znovu (D4); `refreshSeconds` ji načítá
   *   znovu samo, dokud ho odpověď posílá a karta prohlížeče je vidět.
   *
   * Komponenta žije pro jednu stránku — `ContentArea` ji klíčuje podle
   * `pageId`, přechod na jinou stránku je nová instance.
   */
  import { onMount } from 'svelte';
  import { t } from '../../i18n/index.js';
  import { translateError } from '../../i18n/errors.js';
  import PageHeader from '../ui/PageHeader.svelte';
  import Badge from '../ui/Badge.svelte';
  import Button from '../ui/Button.svelte';
  import KebabMenu from '../ui/KebabMenu.svelte';
  import Notice from '../ui/Notice.svelte';
  import ActionHost from '../actions/ActionHost.svelte';
  import ContentBlock from '../content/ContentBlock.svelte';
  import PageCard from './PageCard.svelte';
  import { actionKey } from '../actions/actionDispatch.js';
  import { resolveIcon } from '../../icons.js';
  import { fetchPage, fetchPageCard } from '../../api/pages.js';
  import {
    cardsToLoad, isExpandable, isLazy, isOpen, mergeOpenState, refreshDelayMs, splitActions, toggleOpen,
  } from './pageState.js';

  // Položka navigace, odkud stránka vznikla: `pageId`, název do doby, než
  // přijde titulek ze serveru, a ikona nadpisu (PageHeader, #149 D78).
  let { item = null } = $props();
  const pageId = $derived(item?.pageId ?? '');
  const pageIcon = $derived(item?.icon ? resolveIcon(item.icon) : undefined);

  let data = $state(null);
  let loading = $state(true);
  // Chyba prvního načtení (místo obsahu), resp. neúspěšná obnova už
  // vykreslené stránky (hláška nad obsahem, obsah zůstává).
  let error = $state(null);
  let refreshFailed = $state(false);
  // Volby uživatele `{<id karty>: true|false}` a líná těla
  // `{<id karty>: {body, loading, error}}`.
  let userOpen = $state({});
  let bodies = $state({});
  let busyKey = $state(null);
  let actionHost = $state(null);

  let alive = true;
  let loadToken = 0;
  const bodyTokens = new Map();
  let timer = null;
  let refreshDelay = null;

  onMount(() => {
    load();
    return () => {
      alive = false;
      clearTimeout(timer);
    };
  });

  let cards = $derived(Array.isArray(data?.cards) ? data.cards : []);
  let notices = $derived(Array.isArray(data?.notices) ? data.notices : []);
  let badges = $derived(Array.isArray(data?.badges) ? data.badges : []);
  let pageActions = $derived(splitActions(data?.actions));
  let menuItems = $derived(pageActions.menu.map((action) => ({
    key: actionKey(action),
    label: action.label,
    danger: action.variant === 'danger',
    disabled: busyKey !== null && busyKey === actionKey(action),
    testid: 'page-menu-action',
    run: () => runAction(action),
  })));

  async function load() {
    clearTimeout(timer);
    const token = ++loadToken;
    let result = null;
    try {
      result = await fetchPage(pageId);
    } catch (err) {
      console.error('Content page load failed:', err);
      result = { success: false, error: null };
    }
    if (!alive || token !== loadToken) return;
    loading = false;
    if (result === null) return; // 401 — klient už odhlásil

    if (result.success) {
      data = result.data ?? {};
      error = null;
      refreshFailed = false;
      refreshDelay = refreshDelayMs(data.refreshSeconds);
      const pageCards = Array.isArray(data.cards) ? data.cards : [];
      userOpen = mergeOpenState(userOpen, pageCards);
      reloadBodies(pageCards);
    } else if (data === null) {
      error = translateError(result.error) || t('page.error');
    } else {
      // Obnova selhala: obsah zůstává, další pokus v dosavadním intervalu.
      refreshFailed = true;
    }
    scheduleRefresh();
  }

  // Obnova po N sekundách (D4). Skrytá karta prohlížeče se neobnovuje —
  // časovač jen běží dál a načte, až bude stránka zase vidět.
  function scheduleRefresh() {
    clearTimeout(timer);
    if (refreshDelay === null) return;
    timer = setTimeout(() => {
      if (!alive) return;
      if (document.hidden) {
        scheduleRefresh();
      } else {
        load();
      }
    }, refreshDelay);
  }

  // Po načtení stránky: těla karet, které už nejsou líné nebo zmizely, se
  // zahodí; rozbalená líná těla se načtou znovu (staré tělo zůstává vidět,
  // dokud nepřijde nové), sbalená se zahodí — načtou se při rozbalení.
  function reloadBodies(pageCards) {
    const open = new Set(cardsToLoad(pageCards, userOpen));
    const kept = {};
    for (const id of open) {
      if (bodies[id]) kept[id] = bodies[id];
    }
    for (const id of Object.keys(bodies)) {
      if (!open.has(id)) bodyTokens.set(id, (bodyTokens.get(id) ?? 0) + 1);
    }
    bodies = kept;
    for (const id of open) loadBody(id);
  }

  async function loadBody(cardId) {
    const token = (bodyTokens.get(cardId) ?? 0) + 1;
    bodyTokens.set(cardId, token);
    bodies = { ...bodies, [cardId]: { body: bodies[cardId]?.body ?? null, loading: true, error: null } };
    let result = null;
    try {
      result = await fetchPageCard(pageId, cardId);
    } catch (err) {
      console.error('Content page card load failed:', err);
      result = { success: false, error: null };
    }
    if (!alive || bodyTokens.get(cardId) !== token) return;
    if (result === null) return; // 401 — klient už odhlásil
    bodies = {
      ...bodies,
      [cardId]: result.success
        ? { body: result.data ?? {}, loading: false, error: null }
        : { body: null, loading: false, error: translateError(result.error) || t('page.card.error') },
    };
  }

  function toggleCard(card) {
    userOpen = toggleOpen(userOpen, card);
    if (isLazy(card) && isOpen(card, userOpen) && !bodies[card.id]) {
      loadBody(card.id);
    }
  }

  // Tělo karty k vykreslení: líná karta z načtených těl, jinak z odpovědi
  // stránky.
  function bodyOf(card) {
    return isLazy(card) ? (bodies[card.id]?.body ?? null) : card;
  }

  async function runAction(action) {
    const handled = await actionHost?.run(action);
    if (handled === false) {
      console.warn('Unknown page action', action);
    }
  }
</script>

<div class="shpd-cpage" data-testid="content-page" data-page-id={pageId}>
  <div class="shpd-cpage__head">
    <PageHeader title={data?.title ?? item?.label ?? ''} icon={pageIcon}>
      {#snippet aside()}
        {#if pageActions.main}
          <Button
            label={pageActions.main.label}
            variant={pageActions.main.variant ?? 'secondary'}
            disabled={busyKey !== null && busyKey === actionKey(pageActions.main)}
            onclick={() => runAction(pageActions.main)}
            testid="page-main-action"
          />
        {/if}
        <KebabMenu items={menuItems} placement="bottom" testid="page-menu" />
      {/snippet}
    </PageHeader>
    {#if data?.subtitle || badges.length > 0}
      <div class="shpd-cpage__sub">
        {#if data?.subtitle}
          <span class="shpd-cpage__subtitle">{data.subtitle}</span>
        {/if}
        {#each badges as badge, index (index)}
          <Badge style={badge.style ?? 'neutral'} label={badge.label} />
        {/each}
      </div>
    {/if}
  </div>

  {#if loading && data === null}
    <p class="shpd-cpage__state">{t('page.loading')}</p>
  {:else if error && data === null}
    <!-- Chyba načtení místo obsahu (#133 D60): Notice nahoře, „Zkusit
         znovu“ jako sekundární tlačítko pod textem. -->
    <Notice tone="danger">
      <p class="shpd-cpage__notice-text">{error}</p>
      <Button label={t('page.retry')} variant="secondary" size="sm" onclick={load} />
    </Notice>
  {:else if data !== null}
    {#if refreshFailed}
      <Notice tone="warning" data-testid="page-refresh-failed">
        <p class="shpd-cpage__notice-text">{t('page.refreshFailed')}</p>
        <Button label={t('page.retry')} variant="secondary" size="sm" onclick={load} />
      </Notice>
    {/if}

    <!-- Hlášky stránky jsou bloky `notice` — kreslí je sdílený ContentBlock
         stejně jako hlášku v obsahu karty nebo detailu. -->
    {#each notices as notice, index (index)}
      <ContentBlock block={notice} />
    {/each}

    {#if cards.length === 0 && notices.length === 0}
      <p class="shpd-cpage__state">{t('page.empty')}</p>
    {/if}

    {#each cards as card (card.id)}
      <PageCard
        {card}
        open={isOpen(card, userOpen)}
        expandable={isExpandable(card)}
        body={bodyOf(card)}
        loading={bodies[card.id]?.loading === true}
        error={bodies[card.id]?.error ?? null}
        {busyKey}
        onToggle={() => toggleCard(card)}
        onAction={runAction}
        onRetry={() => loadBody(card.id)}
      />
    {/each}
  {/if}
</div>

<!-- Sdílený spouštěč akcí (D4): po akci se stránka načte znovu. Klíč běžící
     akce nese i cíl — tatáž akce záznamu bývá na stránce u víc záznamů. -->
<ActionHost bind:this={actionHost} bind:busyActionId={busyKey} keyOf={actionKey} onChanged={load} />

<style>
  .shpd-cpage {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-md);
    min-height: 100%;
    box-sizing: border-box;
    padding: var(--shpd-space-lg);
  }

  .shpd-cpage__head {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-xs);
    margin-bottom: var(--shpd-space-sm);
  }

  .shpd-cpage__sub {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: var(--shpd-space-xs) var(--shpd-space-sm);
  }

  .shpd-cpage__subtitle {
    font-size: var(--shpd-font-size-body);
    color: var(--shpd-color-text-secondary);
  }

  .shpd-cpage__state {
    margin: 0;
    padding: var(--shpd-space-xl);
    text-align: center;
    color: var(--shpd-color-text-secondary);
  }

  .shpd-cpage__notice-text {
    margin: 0 0 var(--shpd-space-sm);
  }

  /* Telefon: menší okraj stránky, karty na celou šířku. */
  @media (max-width: 48rem) {
    .shpd-cpage {
      padding: var(--shpd-space-md);
    }
  }
</style>
