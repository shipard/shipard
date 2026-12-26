<script>
  // Výběr kasy (#222 U24) — když prohlížeč žádnou nepamatuje a použitelných
  // je víc. Velká tlačítka s názvem kasy a její pokladnou.
  //
  //
  // Zařízení (U22, U23): kasa zařízení, která teď neprodává, platí jako
  // nevyplněná a výběr to řekne; pokladna zařízení nabídku zúží na své kasy.
  //
  // Props:
  //   registers  `[{id, name, cashDesk}]`
  //   notes      `{registerUnavailable, cashDesk}` z `deviceNotes()`
  //   onPick     dostane id kasy
  import Notice from '../../components/ui/Notice.svelte';
  import { t } from '../../i18n/index.js';

  let { registers = [], notes = { registerUnavailable: false, cashDesk: null }, onPick } = $props();
</script>

<div class="shpd-pos-choice" data-testid="pos-register-choice">
  <h1 class="shpd-pos-choice__title">{t('posApp.choice.title')}</h1>
  {#if notes.registerUnavailable || notes.cashDesk !== null}
    <div class="shpd-pos-choice__notes">
      {#if notes.registerUnavailable}
        <Notice tone="warning" data-testid="pos-device-register-unavailable">
          {t('posApp.device.registerUnavailable')}
        </Notice>
      {/if}
      {#if notes.cashDesk !== null}
        <Notice tone="info" data-testid="pos-device-cash-desk">
          {t('posApp.device.cashDesk', { name: notes.cashDesk })}
        </Notice>
      {/if}
    </div>
  {/if}
  <ul class="shpd-pos-choice__list">
    {#each registers as register (register.id)}
      <li>
        <button type="button" class="shpd-pos-choice__item" onclick={() => onPick?.(register.id)} data-testid="pos-pick-register-{register.id}">
          <span class="shpd-pos-choice__name" data-testid="pos-pick-register-name">{register.name}</span>
          {#if register.cashDesk}
            <span class="shpd-pos-choice__desk">{t('posApp.choice.cashDesk', { name: register.cashDesk })}</span>
          {/if}
        </button>
      </li>
    {/each}
  </ul>
</div>

<style>
  .shpd-pos-choice {
    box-sizing: border-box;
    width: min(100%, 35rem);
    margin: 0 auto;
    padding: var(--shpd-space-xl) var(--shpd-space-md);
  }

  .shpd-pos-choice__title {
    margin: 0 0 var(--shpd-space-md);
    font-size: var(--shpd-font-size-page);
    font-weight: var(--shpd-font-weight-strong);
  }

  .shpd-pos-choice__notes {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-sm);
    margin-bottom: var(--shpd-space-md);
  }

  .shpd-pos-choice__list {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-sm);
    margin: 0;
    padding: 0;
    list-style: none;
  }

  .shpd-pos-choice__item {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-xs);
    justify-content: center;
    width: 100%;
    min-height: 4rem;
    padding: var(--shpd-space-sm) var(--shpd-space-md);
    background-color: var(--shpd-color-bg);
    border: 1px solid var(--shpd-color-border-control);
    border-radius: var(--shpd-radius-md);
    color: var(--shpd-color-text);
    font: inherit;
    text-align: left;
    cursor: pointer;
    touch-action: manipulation;
  }

  .shpd-pos-choice__item:hover {
    background-color: var(--shpd-color-bg-hover);
  }

  .shpd-pos-choice__item:focus-visible {
    outline: 2px solid var(--shpd-color-border-focus);
    outline-offset: 2px;
  }

  .shpd-pos-choice__name {
    font-size: var(--shpd-font-size-title);
    font-weight: var(--shpd-font-weight-strong);
  }

  .shpd-pos-choice__desk {
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-body);
  }
</style>
