<script>
  // Karta stránky modulu (#194 U4) na sdílené `Card`: hlavička s chevronem
  // rozbalení, názvem, podtitulem, štítky, hlavní akcí a menu; tón karty =
  // rámeček, tlumená karta (`muted`) je bez akcí. Tělo = položky
  // (`PageItemRow`) a pod nimi obsah ze sdílených typů (`ContentBlock`).
  //
  // Stav (rozbalení, líné tělo) drží `ContentPage.svelte`; karta jen kreslí.
  //
  // Props:
  //   card        karta ze serveru `{id, title, subtitle, badges, tone,
  //               muted, action, actions, lazy, items?, content?}`
  //   open        je rozbalená
  //   expandable  jde rozbalit (má tělo, nebo je líná)
  //   body        tělo k vykreslení `{items, content}` — u líné karty
  //               načtené, `null` dokud není
  //   loading     líné tělo se právě načítá
  //   error       text chyby načtení líného těla, nebo null
  //   busyKey     klíč právě běžící akce (`actionKey`)
  //   onToggle    () => void — rozbalit / sbalit
  //   onAction    (action) => void — provede akci
  //   onRetry     () => void — znovu načíst líné tělo
  import Card from '../ui/Card.svelte';
  import Badge from '../ui/Badge.svelte';
  import Button from '../ui/Button.svelte';
  import Icon from '../ui/Icon.svelte';
  import KebabMenu from '../ui/KebabMenu.svelte';
  import Notice from '../ui/Notice.svelte';
  import ContentBlock from '../content/ContentBlock.svelte';
  import PageItemRow from './PageItemRow.svelte';
  import { iconChevronDown, iconChevronRight } from '../../icons.js';
  import { t } from '../../i18n/index.js';
  import { actionKey } from '../actions/actionDispatch.js';
  import { cardTone, isEmptyBody } from './pageState.js';

  let {
    card,
    open = false,
    expandable = false,
    body = null,
    loading = false,
    error = null,
    busyKey = null,
    onToggle = () => {},
    onAction = () => {},
    onRetry = () => {},
  } = $props();

  const bodyId = $props.id();

  let badges = $derived(card.badges ?? []);
  let items = $derived(Array.isArray(body?.items) ? body.items : []);
  let showActions = $derived(!card.muted);
  let menuItems = $derived(showActions ? (card.actions ?? []).map((action) => ({
    key: actionKey(action),
    label: action.label,
    danger: action.variant === 'danger',
    disabled: busyKey !== null && busyKey === actionKey(action),
    run: () => onAction(action),
  })) : []);
</script>

<Card
  tone={cardTone(card.tone)}
  muted={card.muted === true}
  data-testid="page-card"
  data-card-id={card.id}
  data-open={open ? 'true' : 'false'}
>
  <div class="shpd-pcard__head">
    <div class="shpd-pcard__lead">
      <h2 class="shpd-pcard__heading">
        {#if expandable}
          <button
            type="button"
            class="shpd-pcard__toggle"
            aria-expanded={open}
            aria-controls={bodyId}
            data-testid="page-card-toggle"
            onclick={onToggle}
          >
            <span class="shpd-pcard__chevron">
              <Icon icon={open ? iconChevronDown : iconChevronRight} size="sm" />
            </span>
            <span class="shpd-pcard__title">{card.title}</span>
          </button>
        {:else}
          <span class="shpd-pcard__static">
            <span class="shpd-pcard__chevron" aria-hidden="true"></span>
            <span class="shpd-pcard__title">{card.title}</span>
          </span>
        {/if}
      </h2>
      {#if card.subtitle}
        <span class="shpd-pcard__subtitle">{card.subtitle}</span>
      {/if}
      {#each badges as badge, index (index)}
        <Badge style={badge.style ?? 'neutral'} label={badge.label} />
      {/each}
    </div>
    {#if showActions && (card.action || menuItems.length > 0)}
      <div class="shpd-pcard__actions">
        {#if card.action}
          <Button
            label={card.action.label}
            variant={card.action.variant ?? 'secondary'}
            size="sm"
            disabled={busyKey !== null && busyKey === actionKey(card.action)}
            onclick={() => onAction(card.action)}
          />
        {/if}
        <KebabMenu items={menuItems} placement="bottom" variant="plain" />
      </div>
    {/if}
  </div>

  {#if open}
    <div class="shpd-pcard__body" id={bodyId} data-testid="page-card-body">
      {#if error}
        <!-- Chyba načtení líného těla: hláška v kartě, zbytek stránky drží. -->
        <Notice tone="danger">
          <p class="shpd-pcard__error-text">{error}</p>
          <Button label={t('page.retry')} variant="secondary" size="sm" onclick={onRetry} />
        </Notice>
      {:else if body === null}
        <p class="shpd-pcard__state">{loading ? t('page.card.loading') : ''}</p>
      {:else if isEmptyBody(body)}
        <p class="shpd-pcard__state">{t('page.card.empty')}</p>
      {:else}
        {#if items.length > 0}
          <ul class="shpd-pcard__items">
            {#each items as item (item.id)}
              <PageItemRow {item} {busyKey} {onAction} />
            {/each}
          </ul>
        {/if}
        {#if body.content}
          <div class="shpd-pcard__content">
            <ContentBlock block={body.content} {onAction} isBusy={(action) => busyKey !== null && busyKey === actionKey(action)} />
          </div>
        {/if}
      {/if}
    </div>
  {/if}
</Card>

<style>
  /* Hlavička: text vlevo, akce vpravo; na úzké šířce se akce zalomí pod
     text. Rámeček, pozadí a odsazení dává `Card`. */
  .shpd-pcard__head {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: var(--shpd-space-xs) var(--shpd-space-md);
  }

  .shpd-pcard__lead {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    gap: var(--shpd-space-xs) var(--shpd-space-sm);
    flex: 1 1 16rem;
    min-width: 0;
  }

  /* Nadpis karty jako samostatné části stránky — role title (§11). */
  .shpd-pcard__heading {
    margin: 0;
    min-width: 0;
    font-size: var(--shpd-font-size-title);
    font-weight: var(--shpd-font-weight-strong);
    line-height: 1.3;
    color: inherit;
  }

  .shpd-pcard__toggle,
  .shpd-pcard__static {
    display: flex;
    align-items: baseline;
    gap: var(--shpd-space-sm);
    min-width: 0;
    text-align: left;
  }

  .shpd-pcard__toggle {
    padding: 0;
    border: none;
    background: none;
    font: inherit;
    color: inherit;
    cursor: pointer;
  }

  .shpd-pcard__toggle:focus-visible {
    outline: 2px solid var(--shpd-color-border-focus);
    outline-offset: 2px;
    border-radius: var(--shpd-radius-sm);
  }

  /* Místo pro chevron drží i karta, která rozbalit nejde — názvy karet
     pod sebou lícují. */
  .shpd-pcard__chevron {
    display: inline-flex;
    justify-content: center;
    flex: none;
    width: 1em;
    color: var(--shpd-color-text-secondary);
  }

  .shpd-pcard__title {
    overflow-wrap: anywhere;
  }

  .shpd-pcard__subtitle {
    font-size: var(--shpd-font-size-body);
    color: var(--shpd-color-text-secondary);
  }

  .shpd-pcard__actions {
    display: flex;
    align-items: center;
    gap: var(--shpd-space-xs);
    flex: none;
    --shpd-kebab-size: var(--shpd-control-height-sm);
  }

  .shpd-pcard__body {
    margin-top: var(--shpd-space-md);
    min-width: 0;
  }

  .shpd-pcard__items {
    list-style: none;
    margin: 0;
    padding: 0;
  }

  .shpd-pcard__items + .shpd-pcard__content {
    margin-top: var(--shpd-space-md);
  }

  .shpd-pcard__content {
    min-width: 0;
  }

  .shpd-pcard__state {
    margin: 0;
    min-height: 1.4em;
    font-size: var(--shpd-font-size-body);
    color: var(--shpd-color-text-secondary);
  }

  .shpd-pcard__error-text {
    margin: 0 0 var(--shpd-space-sm);
  }
</style>
