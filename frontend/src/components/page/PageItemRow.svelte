<script>
  // Položka karty stránky modulu (#194 U4): název (odkaz, má-li položka
  // `link`), štítky, meta sekundárním textem, vpravo hlavní akce a menu,
  // pod řádkem obsah ze sdílených typů (`ContentBlock`). Na úzké šířce se
  // řádek zalomí: název se štítky, meta, pod nimi akce.
  //
  // Props:
  //   item          položka ze serveru `{id, title, link, meta, badges,
  //                 action, secondary, actions, content}` — `secondary`
  //                 je druhé viditelné tlačítko před hlavním (#225 D11)
  //   busyKey       klíč právě běžící akce (`actionKey`) — její tlačítko
  //                 je zablokované
  //   onAction      (action) => void — provede akci (sdílený spouštěč)
  import Badge from '../ui/Badge.svelte';
  import Button from '../ui/Button.svelte';
  import KebabMenu from '../ui/KebabMenu.svelte';
  import ContentBlock from '../content/ContentBlock.svelte';
  import { actionKey } from '../actions/actionDispatch.js';

  let { item, busyKey = null, onAction = () => {} } = $props();

  let badges = $derived(item.badges ?? []);
  let menuItems = $derived((item.actions ?? []).map((action) => ({
    key: actionKey(action),
    label: action.label,
    danger: action.variant === 'danger',
    disabled: busyKey !== null && busyKey === actionKey(action),
    run: () => onAction(action),
  })));
</script>

<li class="shpd-pitem" data-testid="page-item" data-item-id={item.id}>
  <div class="shpd-pitem__row">
    <div class="shpd-pitem__main">
      <div class="shpd-pitem__head">
        {#if item.link}
          <button type="button" class="shpd-pitem__title shpd-pitem__title--link" onclick={() => onAction(item.link)}>
            {item.title}
          </button>
        {:else}
          <span class="shpd-pitem__title">{item.title}</span>
        {/if}
        {#each badges as badge, index (index)}
          <Badge style={badge.style ?? 'neutral'} label={badge.label} />
        {/each}
      </div>
      {#if item.meta}
        <div class="shpd-pitem__meta">{item.meta}</div>
      {/if}
    </div>
    {#if item.action || menuItems.length > 0}
      <div class="shpd-pitem__actions">
        {#if item.action && item.secondary}
          <Button
            label={item.secondary.label}
            variant={item.secondary.variant ?? 'secondary'}
            size="sm"
            disabled={busyKey !== null && busyKey === actionKey(item.secondary)}
            onclick={() => onAction(item.secondary)}
          />
        {/if}
        {#if item.action}
          <Button
            label={item.action.label}
            variant={item.action.variant ?? 'secondary'}
            size="sm"
            disabled={busyKey !== null && busyKey === actionKey(item.action)}
            onclick={() => onAction(item.action)}
          />
        {/if}
        <KebabMenu items={menuItems} placement="bottom" variant="plain" />
      </div>
    {/if}
  </div>
  {#if item.content}
    <div class="shpd-pitem__content">
      <ContentBlock block={item.content} {onAction} isBusy={(action) => busyKey !== null && busyKey === actionKey(action)} />
    </div>
  {/if}
</li>

<style>
  .shpd-pitem {
    padding: var(--shpd-space-sm) 0;
    min-width: 0;
  }

  .shpd-pitem + :global(.shpd-pitem) {
    border-top: 1px solid var(--shpd-color-border-subtle);
  }

  /* Řádek: text vlevo, akce vpravo; když se vedle sebe nevejdou (telefon),
     akce se zalomí pod text. */
  .shpd-pitem__row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: var(--shpd-space-xs) var(--shpd-space-md);
  }

  .shpd-pitem__main {
    flex: 1 1 16rem;
    min-width: 0;
  }

  .shpd-pitem__head {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: var(--shpd-space-xs) var(--shpd-space-sm);
  }

  .shpd-pitem__title {
    font-size: var(--shpd-font-size-body);
    color: var(--shpd-color-text);
    text-align: left;
    overflow-wrap: anywhere;
  }

  .shpd-pitem__title--link {
    background: none;
    border: none;
    padding: 0;
    font: inherit;
    font-size: var(--shpd-font-size-body);
    cursor: pointer;
    color: var(--shpd-color-primary-text);
    text-decoration: underline;
    text-decoration-color: transparent;
    transition: text-decoration-color 0.15s;
  }

  .shpd-pitem__title--link:hover,
  .shpd-pitem__title--link:focus-visible {
    text-decoration-color: currentColor;
  }

  .shpd-pitem__meta {
    margin-top: 0.125rem;
    font-size: var(--shpd-font-size-meta);
    color: var(--shpd-color-text-secondary);
  }

  .shpd-pitem__actions {
    display: flex;
    align-items: center;
    gap: var(--shpd-space-xs);
    flex: none;
    --shpd-kebab-size: var(--shpd-control-height-sm);
  }

  .shpd-pitem__content {
    margin-top: var(--shpd-space-sm);
    min-width: 0;
  }
</style>
