<script>
  /**
   * Pole s textem v Markdownu (#192 D2, D3, D8): píše se v něm jako ve
   * Wordu, ukládá se Markdown. Prvek formuláře `markdown` (`FormElement`)
   * a tělo e-mailu v dialogu Odeslat.
   *
   * Props:
   *   id           id kořene pole — podle něj ho najde nabídka proměnných
   *   value        Markdown (bindable); `null` se čte jako prázdný text
   *   template     text je šablona Twig (sloupec `format: markdownTemplate`,
   *                D16): značky `{{ … }}`, `{% … %}`, `{# … #}` zůstávají
   *                znak po znaku a zvýrazní se
   *   disabled     jen ke čtení
   *   required     povinné pole (jen pro čtečky, validuje server)
   *   error        chybová věta pod polem
   *   placeholder  zástupný text prázdného pole
   *   labelledBy   id popisku pole
   *   rows         nejmenší výška pole v řádcích
   *   onNormalized (text) => void — text v podobě, v jaké ho editor uloží;
   *                volá se po načtení a po každém převzetí hodnoty zvenku
   *
   * Editor ukládá Markdown ve své podobě (`-` u odrážek, `##`, zarovnané
   * tabulky). `value` proto mění **jen úprava uživatele** — po připojení ani
   * po načtení hodnoty zvenku se nepřepisuje, jinak by formulář hlásil
   * změnu hned po otevření. Kdo porovnává „upraveno“ s vlastní předlohou,
   * vezme její podobu z `onNormalized`.
   *
   * ProseMirror se načítá líně (`utils/markdown/editor.js`) — do hlavního
   * balíku aplikace nepatří. Nepovede-li se načíst, zůstane pole se
   * zdrojovým Markdownem. DOM uvnitř `__mount` vlastní ProseMirror, Svelte
   * do něj nic nevykresluje.
   *
   * `template`, `placeholder` a `labelledBy` se čtou při vytvoření editoru.
   */
  import { onMount, tick as domTick } from 'svelte';
  import Icon from './Icon.svelte';
  import Popover from './Popover.svelte';
  import Button from './Button.svelte';
  import Input from './Input.svelte';
  import { t } from '../../i18n/index.js';
  import { language } from '../../stores/language.svelte.js';
  import {
    iconTextBold, iconTextItalic, iconTextStrike, iconTextBulletList, iconTextOrderedList, iconTextQuote,
    iconTextLink, iconTextUnlink, iconTextUndo, iconTextRedo, iconTextSource,
    iconTextAlignLeft, iconTextAlignCenter, iconTextAlignRight,
    iconTable, iconDelete,
    iconTableRowAbove, iconTableRowBelow, iconTableColumnLeft, iconTableColumnRight,
    iconTableRowDelete, iconTableColumnDelete,
  } from '../../icons.js';
  import '../../styles/markdown-content.css';

  let {
    id = undefined,
    value = $bindable(''),
    template = false,
    disabled = false,
    required = false,
    error = null,
    placeholder = '',
    labelledBy = null,
    rows = 6,
    onNormalized = null,
  } = $props();

  // Lišta podle D3: nadpisy | písmo | bloky, odkaz, tabulka | zpět, znovu.
  // `toggle` = přepínač (nese `aria-pressed`), `block` = v tabulce vypnuto.
  const MAIN_GROUPS = [
    [
      { key: 'h2', text: 'H2', title: 'markdownEditor.heading2', toggle: true, block: true },
      { key: 'h3', text: 'H3', title: 'markdownEditor.heading3', toggle: true, block: true },
    ],
    [
      { key: 'strong', icon: iconTextBold, title: 'markdownEditor.bold', toggle: true },
      { key: 'em', icon: iconTextItalic, title: 'markdownEditor.italic', toggle: true },
      { key: 'strike', icon: iconTextStrike, title: 'markdownEditor.strike', toggle: true },
    ],
    [
      { key: 'bulletList', icon: iconTextBulletList, title: 'markdownEditor.bulletList', toggle: true, block: true },
      { key: 'orderedList', icon: iconTextOrderedList, title: 'markdownEditor.orderedList', toggle: true, block: true },
      { key: 'quote', icon: iconTextQuote, title: 'markdownEditor.quote', toggle: true, block: true },
      { key: 'link', icon: iconTextLink, title: 'markdownEditor.link.button', toggle: true },
      { key: 'insertTable', icon: iconTable, title: 'markdownEditor.table.insert', block: true },
    ],
    [
      { key: 'undo', icon: iconTextUndo, title: 'markdownEditor.undo' },
      { key: 'redo', icon: iconTextRedo, title: 'markdownEditor.redo' },
    ],
  ];

  // Kontextový řádek tabulky — ikona s textem, na úzkém poli jen ikona.
  const TABLE_GROUPS = [
    [
      { key: 'addRowBefore', icon: iconTableRowAbove, title: 'markdownEditor.table.rowAbove' },
      { key: 'addRowAfter', icon: iconTableRowBelow, title: 'markdownEditor.table.rowBelow' },
      { key: 'addColumnBefore', icon: iconTableColumnLeft, title: 'markdownEditor.table.columnLeft' },
      { key: 'addColumnAfter', icon: iconTableColumnRight, title: 'markdownEditor.table.columnRight' },
    ],
    [
      { key: 'alignLeft', icon: iconTextAlignLeft, title: 'markdownEditor.table.alignLeft', toggle: true },
      { key: 'alignCenter', icon: iconTextAlignCenter, title: 'markdownEditor.table.alignCenter', toggle: true },
      { key: 'alignRight', icon: iconTextAlignRight, title: 'markdownEditor.table.alignRight', toggle: true },
    ],
    [
      { key: 'deleteRow', icon: iconTableRowDelete, title: 'markdownEditor.table.deleteRow' },
      { key: 'deleteColumn', icon: iconTableColumnDelete, title: 'markdownEditor.table.deleteColumn' },
      { key: 'deleteTable', icon: iconDelete, title: 'markdownEditor.table.deleteTable' },
    ],
  ];

  const ALL_ITEMS = [...MAIN_GROUPS, ...TABLE_GROUPS].flat();

  // Modul editoru a jeho instance nejsou reaktivní stav — o změně říká
  // `ready` a čítač `stateTick`.
  let mod = null;
  let editor = null;
  let ready = $state(false);
  let failed = $state(false);
  let stateTick = $state(0);
  let stateCount = 0;

  // Hodnota, kterou editor zná: naposledy vydaná, nebo naposledy převzatá.
  // Jiná `value` = změna zvenku (načtení záznamu, `reload` formuláře).
  let synced;

  let sourceMode = $state(false);
  let sourceText = $state('');
  let sourceEntered = '';

  let rootEl = $state(null);
  let mountEl = $state(null);
  let toolbarEl = $state(null);
  let sourceEl = $state(null);
  let lastTool = null;

  let linkOpen = $state(false);
  let linkAnchor = $state(null);
  let linkHref = $state('');
  let linkExisting = $state(false);
  let linkError = $state(null);
  let linkBoxEl = $state(null);
  const linkInputId = `shpd-mdlink-${Math.random().toString(36).slice(2, 10)}`;

  onMount(() => {
    let destroyed = false;
    (async () => {
      try {
        mod = await import('../../utils/markdown/editor.js');
      } catch {
        if (destroyed) return;
        // Bez editoru zůstává zdrojový text — pole jde dál číst i upravit.
        synced = value;
        sourceText = value ?? '';
        sourceMode = true;
        failed = true;
        return;
      }
      if (destroyed) return;
      editor = mod.createEditor(mountEl, {
        markdown: value ?? '',
        template,
        placeholder,
        labelledBy,
        lang: language.current,
        editable: !disabled,
        required,
        onChange: (markdown) => {
          synced = markdown;
          value = markdown;
        },
        onState: () => { stateTick = ++stateCount; },
        onLinkRequest: openLink,
      });
      synced = value;
      ready = true;
      onNormalized?.(editor.getMarkdown());
    })();
    return () => {
      destroyed = true;
      editor?.destroy();
      editor = null;
    };
  });

  // Hodnota změněná zvenku → nový dokument bez historie.
  $effect(() => {
    const current = value;
    if (!ready && !failed) return;
    if (current === synced) return;
    synced = current;
    if (failed) {
      sourceText = current ?? '';
      return;
    }
    editor.load(current ?? '');
    const normalized = editor.getMarkdown();
    if (sourceMode) {
      sourceText = normalized;
      sourceEntered = normalized;
    }
    onNormalized?.(normalized);
  });

  $effect(() => {
    const editable = !disabled;
    if (ready) editor?.setEditable(editable);
  });

  // Vložení textu zvenku (nabídka proměnných, D12) a klik na popisek pole.
  $effect(() => {
    const root = rootEl;
    if (!root) return;
    const label = labelledBy ? document.getElementById(labelledBy) : null;
    const focusField = () => (sourceMode ? sourceEl?.focus() : editor?.focus());
    root.addEventListener('shpd-insert-text', insertFromEvent);
    label?.addEventListener('click', focusField);
    return () => {
      root.removeEventListener('shpd-insert-text', insertFromEvent);
      label?.removeEventListener('click', focusField);
    };
  });

  function insertFromEvent(event) {
    const text = event.detail?.text;
    if (typeof text !== 'string' || text === '' || disabled) return;
    if (sourceMode) {
      const field = sourceEl;
      if (!field) return;
      const start = field.selectionStart ?? field.value.length;
      const end = field.selectionEnd ?? start;
      field.focus();
      field.setRangeText(text, start, end, 'end');
      field.dispatchEvent(new Event('input', { bubbles: true }));
      return;
    }
    if (ready) editor.run(mod.commands.insertText(text));
  }

  function commandOf(key) {
    const c = mod.commands;
    switch (key) {
      case 'h2': return c.heading(2);
      case 'h3': return c.heading(3);
      case 'alignLeft': return c.align('left');
      case 'alignCenter': return c.align('center');
      case 'alignRight': return c.align('right');
      // Jen dotaz „jde sem dát odkaz“; adresu dodá bublina.
      case 'link': return c.setLink('#');
      default: return c[key];
    }
  }

  function isActive(key, state) {
    const { nodes, marks } = mod.schema;
    switch (key) {
      case 'h2': return mod.blockActive(state, nodes.heading, { level: 2 });
      case 'h3': return mod.blockActive(state, nodes.heading, { level: 3 });
      case 'strong': return mod.markActive(state, marks.strong);
      case 'em': return mod.markActive(state, marks.em);
      case 'strike': return mod.markActive(state, marks.strike);
      case 'bulletList': return mod.listActive(state, nodes.bullet_list);
      case 'orderedList': return mod.listActive(state, nodes.ordered_list);
      case 'quote': return mod.inBlockquote(state);
      case 'link': return mod.linkTarget(state).href !== null;
      case 'alignLeft': return mod.columnAlign(state) === 'left';
      case 'alignCenter': return mod.columnAlign(state) === 'center';
      case 'alignRight': return mod.columnAlign(state) === 'right';
      default: return false;
    }
  }

  // Stav lišty: které přepínače jsou stisknuté a co jde v místě kurzoru použít.
  const ui = $derived.by(() => {
    void stateTick;
    const live = ready && !sourceMode && !disabled;
    const state = live ? editor.view.state : null;
    const inTable = live ? mod.isInTable(state) : false;
    const tools = {};
    for (const item of ALL_ITEMS) {
      tools[item.key] = {
        active: live ? isActive(item.key, state) : false,
        enabled: live && !(item.block && inTable) && editor.can(commandOf(item.key)),
      };
    }
    return { tools, inTable };
  });

  function runTool(key) {
    if (!ready || sourceMode || disabled) return;
    if (key === 'link') {
      openLink();
      return;
    }
    editor.run(commandOf(key));
  }

  // Tlačítko lišty nesmí editoru vzít výběr.
  function keepSelection(event) {
    event.preventDefault();
  }

  // ── Lišta z klávesnice: jedna zastávka tabulátoru, šipky mezi tlačítky ──

  function toolButtons() {
    return toolbarEl ? [...toolbarEl.querySelectorAll('button')] : [];
  }

  function syncTabStops() {
    const buttons = toolButtons();
    const enabled = buttons.filter((button) => !button.disabled);
    const keep = enabled.includes(lastTool) ? lastTool : (enabled[0] ?? null);
    for (const button of buttons) button.tabIndex = button === keep ? 0 : -1;
  }

  $effect(() => {
    void ui;
    void sourceMode;
    void failed;
    syncTabStops();
  });

  function onToolbarFocus(event) {
    const button = event.target?.closest?.('button');
    if (!button) return;
    lastTool = button;
    syncTabStops();
  }

  function onToolbarKey(event) {
    const step = { ArrowRight: 1, ArrowLeft: -1 }[event.key];
    if (step === undefined && event.key !== 'Home' && event.key !== 'End') return;
    const enabled = toolButtons().filter((button) => !button.disabled);
    if (enabled.length === 0) return;
    const index = enabled.indexOf(document.activeElement);
    let next;
    if (event.key === 'Home') next = 0;
    else if (event.key === 'End') next = enabled.length - 1;
    else next = (index + step + enabled.length) % enabled.length;
    event.preventDefault();
    enabled[next].focus();
  }

  // ── Zdrojový Markdown ──

  async function toggleSource() {
    if (!ready) return;
    if (!sourceMode) {
      linkOpen = false;
      sourceEntered = editor.getMarkdown();
      sourceText = sourceEntered;
      sourceMode = true;
      await domTick();
      sourceEl?.focus();
      return;
    }
    sourceMode = false;
    // Zpět do editoru s historií — úpravu ve zdroji jde vrátit Ctrl+Z.
    if (sourceText !== sourceEntered) editor.replaceMarkdown(sourceText);
    await domTick();
    editor?.focus();
  }

  function onSourceInput(event) {
    const text = event.currentTarget.value;
    synced = text;
    value = text;
  }

  // ── Odkaz ──

  function openLink() {
    if (!ready || sourceMode || disabled || !ui.tools.link.enabled) return;
    const target = mod.linkTarget(editor.view.state);
    linkHref = target.href ?? '';
    linkExisting = target.href !== null;
    linkError = null;
    linkAnchor = toolbarEl?.querySelector('[data-tool="link"]') ?? rootEl;
    linkOpen = true;
  }

  $effect(() => {
    if (!linkOpen || !linkBoxEl) return;
    const input = linkBoxEl.querySelector('input');
    input?.focus();
    input?.select();
  });

  function closeLink() {
    if (!linkOpen) return;
    linkOpen = false;
    editor?.focus();
  }

  function applyLink() {
    const href = mod.resolveHref(linkHref, { template });
    if (!href) {
      linkError = t('markdownEditor.link.invalid');
      return;
    }
    linkOpen = false;
    editor.run(mod.commands.setLink(href));
  }

  function removeLink() {
    linkOpen = false;
    editor.run(mod.commands.removeLink);
  }

  function onLinkKey(event) {
    if (event.key !== 'Enter') return;
    // Enter potvrdí adresu — formulář pod bublinou se neodešle.
    event.preventDefault();
    applyLink();
  }
</script>

{#snippet tool(item, labelled)}
  <button
    type="button"
    class="shpd-md-editor__btn"
    class:shpd-md-editor__btn--active={ui.tools[item.key].active}
    data-tool={item.key}
    title={t(item.title)}
    aria-label={t(item.title)}
    aria-pressed={item.toggle ? ui.tools[item.key].active : undefined}
    disabled={!ui.tools[item.key].enabled}
    onmousedown={keepSelection}
    onclick={() => runTool(item.key)}
  >
    {#if item.icon}
      <Icon icon={item.icon} />
    {:else}
      <span class="shpd-md-editor__btn-text">{item.text}</span>
    {/if}
    {#if labelled}
      <span class="shpd-md-editor__btn-label">{t(item.title)}</span>
    {/if}
  </button>
{/snippet}

<div
  class="shpd-md-editor"
  class:shpd-md-editor--error={!!error}
  class:shpd-md-editor--disabled={disabled}
  {id}
  data-disabled={disabled ? 'true' : undefined}
  data-testid="markdown-editor"
  style:--shpd-md-rows={rows}
  bind:this={rootEl}
>
  {#if !failed}
    <div
      class="shpd-md-editor__toolbar"
      role="toolbar"
      aria-label={t('markdownEditor.toolbar')}
      aria-orientation="horizontal"
      tabindex="-1"
      bind:this={toolbarEl}
      onfocusin={onToolbarFocus}
      onkeydown={onToolbarKey}
    >
      <div class="shpd-md-editor__row">
        {#each MAIN_GROUPS as group}
          <div class="shpd-md-editor__group">
            {#each group as item (item.key)}
              {@render tool(item, false)}
            {/each}
          </div>
        {/each}
        <button
          type="button"
          class="shpd-md-editor__btn shpd-md-editor__btn--source"
          class:shpd-md-editor__btn--active={sourceMode}
          data-tool="source"
          title={t('markdownEditor.source.title')}
          aria-label={t('markdownEditor.source.title')}
          aria-pressed={sourceMode}
          disabled={!ready}
          onmousedown={keepSelection}
          onclick={toggleSource}
        >
          <Icon icon={iconTextSource} />
          <span class="shpd-md-editor__btn-label">{t('markdownEditor.source.label')}</span>
        </button>
      </div>
      {#if ui.inTable}
        <div class="shpd-md-editor__row" data-testid="markdown-editor-table-tools">
          {#each TABLE_GROUPS as group}
            <div class="shpd-md-editor__group">
              {#each group as item (item.key)}
                {@render tool(item, true)}
              {/each}
            </div>
          {/each}
        </div>
      {/if}
    </div>
  {/if}

  <div class="shpd-md-editor__mount" hidden={sourceMode} bind:this={mountEl}></div>

  {#if sourceMode}
    <textarea
      class="shpd-md-editor__source"
      bind:this={sourceEl}
      bind:value={sourceText}
      oninput={onSourceInput}
      {disabled}
      {rows}
      aria-labelledby={labelledBy ?? undefined}
      aria-label={labelledBy ? undefined : t('markdownEditor.source.field')}
      data-testid="markdown-editor-source"
    ></textarea>
  {/if}

  <Popover open={linkOpen} anchor={linkAnchor} placement="bottom" width="22rem" onClose={closeLink} testid="markdown-editor-link">
    <div class="shpd-md-editor__link" bind:this={linkBoxEl}>
      <label class="shpd-md-editor__link-label" for={linkInputId}>{t('markdownEditor.link.address')}</label>
      <Input
        id={linkInputId}
        bind:value={linkHref}
        placeholder={t('markdownEditor.link.placeholder')}
        error={linkError}
        oninput={() => { linkError = null; }}
        onkeydown={onLinkKey}
      />
      <div class="shpd-md-editor__link-actions">
        {#if linkExisting}
          <Button variant="ghost" icon={iconTextUnlink} label={t('markdownEditor.link.remove')} onclick={removeLink} />
        {/if}
        <span class="shpd-md-editor__link-spacer"></span>
        <Button variant="secondary" label={t('common.cancel')} onclick={closeLink} />
        <Button variant="primary" label={t('markdownEditor.link.apply')} onclick={applyLink} />
      </div>
    </div>
  </Popover>
</div>
{#if failed}
  <span class="shpd-md-editor__note">{t('markdownEditor.loadFailed')}</span>
{/if}
{#if error}
  <span class="shpd-md-editor__error">{error}</span>
{/if}

<style>
  /* Rámeček, fokus, chyba a stav jen ke čtení jako `ui/TextArea.svelte`.
     Kořen nesmí mít `overflow: hidden` — lišta je `sticky`. */
  .shpd-md-editor {
    border: 1px solid var(--shpd-color-border-control);
    border-radius: var(--shpd-radius-md);
    background-color: var(--shpd-color-bg);
    transition: border-color 0.15s ease;
  }

  .shpd-md-editor:focus-within {
    border-color: var(--shpd-color-border-focus);
    box-shadow: 0 0 0 2px var(--shpd-color-focus-ring);
  }

  .shpd-md-editor--error {
    border-color: var(--shpd-color-danger-text);
  }

  .shpd-md-editor--error:focus-within {
    box-shadow: 0 0 0 2px var(--shpd-color-error-ring);
  }

  .shpd-md-editor--disabled {
    opacity: 0.6;
    border-color: var(--shpd-color-border);
    background-color: var(--shpd-color-bg-secondary);
  }

  /* Lišta se lepí k hornímu okraji rolovacího předka (tělo dialogu). */
  .shpd-md-editor__toolbar {
    position: sticky;
    top: 0;
    z-index: 1;
    container: shpd-md-toolbar / inline-size;
    border-bottom: 1px solid var(--shpd-color-border);
    border-radius: var(--shpd-radius-md) var(--shpd-radius-md) 0 0;
    background: var(--shpd-color-bg-secondary);
  }

  .shpd-md-editor__row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: var(--shpd-space-xs);
    padding: var(--shpd-space-xs);
  }

  .shpd-md-editor__row + .shpd-md-editor__row {
    border-top: 1px solid var(--shpd-color-border);
  }

  .shpd-md-editor__group {
    display: flex;
    flex-wrap: wrap;
    gap: 0.125rem;
  }

  .shpd-md-editor__group + .shpd-md-editor__group {
    padding-left: var(--shpd-space-xs);
    border-left: 1px solid var(--shpd-color-border);
  }

  .shpd-md-editor__btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: var(--shpd-space-xs);
    min-width: var(--shpd-control-height-sm);
    height: var(--shpd-control-height-sm);
    padding: 0 var(--shpd-space-xs);
    border: 1px solid transparent;
    border-radius: var(--shpd-radius-sm);
    background: transparent;
    color: var(--shpd-color-text);
    font-size: var(--shpd-font-size-control-sm);
    line-height: 1;
    white-space: nowrap;
    cursor: pointer;
  }

  .shpd-md-editor__btn:hover:not(:disabled) {
    border-color: var(--shpd-color-border);
    background: var(--shpd-color-bg);
  }

  .shpd-md-editor__btn:focus-visible {
    outline: 2px solid var(--shpd-color-border-focus);
    outline-offset: 1px;
  }

  .shpd-md-editor__btn--active,
  .shpd-md-editor__btn--active:hover:not(:disabled) {
    border-color: var(--shpd-color-border-strong);
    background: var(--shpd-color-primary-soft);
    color: var(--shpd-color-primary-text);
  }

  .shpd-md-editor__btn:disabled {
    opacity: 0.45;
    cursor: default;
  }

  /* Přepínač zdroje stojí vpravo, mimo skupiny formátování. */
  .shpd-md-editor__btn--source {
    margin-left: auto;
  }

  .shpd-md-editor__btn-text {
    font-size: var(--shpd-font-size-meta);
    font-weight: var(--shpd-font-weight-strong);
  }

  /* Úzké pole: z tlačítek s textem zůstane ikona, název nese `aria-label`. */
  @container shpd-md-toolbar (max-width: 30rem) {
    .shpd-md-editor__btn-label {
      display: none;
    }
  }

  /* Výšku drží už prázdný obal — pole neposkočí, až se editor načte. */
  .shpd-md-editor__mount,
  .shpd-md-editor__source {
    min-height: calc(var(--shpd-md-rows) * 1.5 * var(--shpd-font-size-field) + 2 * var(--shpd-space-sm));
  }

  .shpd-md-editor__mount {
    cursor: text;
  }

  .shpd-md-editor__mount :global(.shpd-markdown--editor) {
    min-height: inherit;
    padding: var(--shpd-space-sm);
  }

  .shpd-md-editor--disabled .shpd-md-editor__mount {
    cursor: not-allowed;
  }

  .shpd-md-editor__source {
    display: block;
    width: 100%;
    padding: var(--shpd-space-sm);
    border: 0;
    border-radius: 0 0 var(--shpd-radius-md) var(--shpd-radius-md);
    outline: none;
    background: transparent;
    color: var(--shpd-color-text);
    font-family: var(--shpd-font-family-mono);
    font-size: var(--shpd-font-size-body);
    line-height: 1.5;
    resize: vertical;
  }

  .shpd-md-editor__link {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-sm);
  }

  .shpd-md-editor__link-label {
    font-size: var(--shpd-font-size-sm);
    font-weight: 500;
    color: var(--shpd-color-text);
  }

  .shpd-md-editor__link-actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: var(--shpd-space-sm);
  }

  .shpd-md-editor__link-spacer {
    flex: 1;
  }

  .shpd-md-editor__note,
  .shpd-md-editor__error {
    display: block;
    margin-top: var(--shpd-space-xs);
    font-size: var(--shpd-font-size-sm);
  }

  .shpd-md-editor__note {
    color: var(--shpd-color-text-secondary);
  }

  .shpd-md-editor__error {
    color: var(--shpd-color-danger-text);
  }
</style>
