<script lang="ts">
  interface Props {
    checked?: boolean;
    label?: string;
    disabled?: boolean;
    indeterminate?: boolean;
    /** Id nativního vstupu — pro vazbu popisku a chyby mimo komponentu. */
    id?: string;
    /** Pole má chybu: červený rámeček a `aria-invalid`. Text chyby kreslí rodič. */
    invalid?: boolean;
    /** Id prvku s textem chyby (`aria-describedby`). */
    describedby?: string;
    onchange?: (e: Event) => void;
  }

  let {
    checked = $bindable(false),
    label,
    disabled = false,
    indeterminate = false,
    id = undefined,
    invalid = false,
    describedby = undefined,
    onchange,
  }: Props = $props();
</script>

<label class="shpd-checkbox" class:shpd-checkbox--disabled={disabled} class:shpd-checkbox--invalid={invalid}>
  <input
    class="shpd-checkbox__native"
    type="checkbox"
    {id}
    aria-invalid={invalid ? 'true' : undefined}
    aria-describedby={describedby}
    bind:checked
    {indeterminate}
    {disabled}
    {onchange}
  />
  <span class="shpd-checkbox__box" aria-hidden="true"></span>
  {#if label}
    <span class="shpd-checkbox__label">{label}</span>
  {/if}
</label>

<style>
  .shpd-checkbox {
    display: inline-flex;
    align-items: center;
    gap: var(--shpd-space-sm);
    cursor: pointer;
    margin-bottom: var(--shpd-space-md);
    user-select: none;
  }

  .shpd-checkbox--disabled {
    opacity: 0.6;
    cursor: not-allowed;
  }

  .shpd-checkbox__native {
    position: absolute;
    opacity: 0;
    width: 0;
    height: 0;
    pointer-events: none;
  }

  /* Nezaškrtnuté políčko má rámeček ovládacího prvku (#156 D109) — bez něj
     je na bílém podkladu neviditelné (1,2 : 1). */
  .shpd-checkbox__box {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 1.125rem;
    height: 1.125rem;
    flex-shrink: 0;
    border: 1px solid var(--shpd-color-border-control);
    border-radius: var(--shpd-radius-sm);
    background-color: var(--shpd-color-bg);
    transition: border-color 0.15s ease, background-color 0.15s ease;
  }

  /* Neaktivní políčko zůstává na `border` (D109). */
  .shpd-checkbox__native:disabled:not(:checked):not(:indeterminate) + .shpd-checkbox__box {
    border-color: var(--shpd-color-border);
  }

  /* Pole s chybou: rámeček v barvě chyby jako u ostatních vstupů. */
  .shpd-checkbox--invalid .shpd-checkbox__native:not(:checked):not(:indeterminate) + .shpd-checkbox__box {
    border-color: var(--shpd-color-danger-text);
  }

  /* Checked state via sibling selector */
  .shpd-checkbox__native:checked + .shpd-checkbox__box {
    background-color: var(--shpd-color-primary);
    border-color: var(--shpd-color-primary);
  }

  .shpd-checkbox__native:checked + .shpd-checkbox__box::after {
    content: '';
    display: block;
    width: 0.3125rem;
    height: 0.5625rem;
    border: 2px solid white;
    border-top: none;
    border-left: none;
    transform: rotate(45deg) translateY(-1px);
  }

  /* Indeterminate (tri-state) — vodorovná čárka, vizuál jako checked. */
  .shpd-checkbox__native:indeterminate + .shpd-checkbox__box {
    background-color: var(--shpd-color-primary);
    border-color: var(--shpd-color-primary);
  }

  .shpd-checkbox__native:indeterminate + .shpd-checkbox__box::after {
    content: '';
    display: block;
    width: 0.5625rem;
    height: 0;
    border: none;
    border-top: 2px solid white;
    transform: none;
  }

  .shpd-checkbox__native:focus-visible + .shpd-checkbox__box {
    outline: none;
    border-color: var(--shpd-color-border-focus);
    box-shadow: 0 0 0 2px var(--shpd-color-focus-ring);
  }

  .shpd-checkbox__label {
    font-size: var(--shpd-font-size-control);
    color: var(--shpd-color-text);
  }
</style>
