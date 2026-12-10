<script>
  /**
   * Časová osa úkolu (#199 D5, D7, U7) — typ obsahu `task-timeline`
   * v detailu vieweru Úkolů: vlevo popis úkolu, komentáře a události od
   * nejstarší a pod nimi pole pro komentář, vpravo údaje úkolu. Na úzkém
   * panelu se údaje zalomí nad osu.
   *
   * Props:
   *   block          blok ze serveru: `{taskId, items[], composer, labels, aside}`
   *   onChanged      () => void|Promise — po úspěšném zápisu (komentář,
   *                  úprava, uzavření); hostitel načte detail znovu. Bez něj
   *                  je osa jen ke čtení (modal s detailem).
   *   onDirtyChange  (dirty: boolean) => void — rozepsaný komentář nebo
   *                  rozdělaná úprava; hostitel podle toho hlídá přepnutí
   *                  na jiný záznam.
   *
   * Všechny texty osy jsou ze serveru (popisky, věty událostí, čas už
   * naformátovaný) — komponenta žádný text úkolů nezná. Komentář i popis
   * jsou Markdown: čte je `MarkdownView`, píše `MarkdownEditor`.
   */
  import MarkdownView from '../ui/MarkdownView.svelte';
  import MarkdownEditor from '../ui/MarkdownEditor.svelte';
  import KebabMenu from '../ui/KebabMenu.svelte';
  import Button from '../ui/Button.svelte';
  import SplitButton from '../ui/SplitButton.svelte';
  import Icon from '../ui/Icon.svelte';
  import Notice from '../ui/Notice.svelte';
  import ContentBlock from '../content/ContentBlock.svelte';
  import { resolveIcon, iconInfo } from '../../icons.js';
  import { translateError } from '../../i18n/errors.js';
  import { addTaskComment, editTaskComment } from '../../api/tasks.js';

  let { block, onChanged = null, onDirtyChange = null } = $props();

  let labels = $derived(block?.labels ?? {});
  let composer = $derived(block?.composer ?? null);
  let canWrite = $derived(onChanged != null && composer?.canComment === true);

  // ── Nový komentář ──────────────────────────────────────────────────
  let draft = $state('');
  let busy = $state(false);
  let error = $state(null);
  let hasText = $derived((draft ?? '').trim() !== '');

  // Akce vedle Komentovat (uzavřít / znovu otevřít): první je hlavní část
  // děleného tlačítka, další jdou do jeho nabídky (#199 D20). S rozepsaným
  // textem nesou obě popisek „Komentovat a …“.
  let mainAction = $derived(composer?.actions?.[0] ?? null);
  let moreActions = $derived((composer?.actions ?? []).slice(1));
  function actionLabel(action) {
    return hasText ? (action.labelWithText ?? action.label) : action.label;
  }

  // ── Úprava vlastního komentáře ─────────────────────────────────────
  let editingId = $state(null);
  let editText = $state('');
  // Podoba textu, jak ji editor uloží bez zásahu uživatele — s ní se
  // porovnává „rozdělaná úprava“ (editor Markdown přepisuje do své podoby).
  let editBaseline = $state('');
  let editBusy = $state(false);
  let editError = $state(null);
  let editChanged = $derived(editingId != null && (editText ?? '').trim() !== (editBaseline ?? '').trim());

  let dirty = $derived(hasText || editChanged);
  $effect(() => {
    onDirtyChange?.(dirty);
  });
  // Odmontovaná osa (jiný záznam, jiný tab) už nic rozepsaného nedrží.
  $effect(() => () => onDirtyChange?.(false));

  async function send(call) {
    const result = await call();
    if (result?.success === false) {
      throw result.error ?? {};
    }
    await onChanged?.();
  }

  /** Komentovat; s akcí (uzavřít / znovu otevřít) jde komentář v témže volání. */
  async function submit(action = null) {
    if (busy || !canWrite) return;
    const text = (draft ?? '').trim();
    if (action == null && text === '') return;

    busy = true;
    error = null;
    try {
      const body = {};
      if (text !== '') body.text = text;
      if (action?.close) body.close = action.close;
      if (action?.reopen) body.reopen = true;
      await send(() => addTaskComment(block.taskId, body));
      draft = '';
    } catch (e) {
      error = translateError(e);
    } finally {
      busy = false;
    }
  }

  function startEdit(item) {
    editingId = item.id;
    editText = item.text ?? '';
    editBaseline = item.text ?? '';
    editError = null;
  }

  function cancelEdit() {
    editingId = null;
    editText = '';
    editBaseline = '';
    editError = null;
  }

  async function saveEdit() {
    if (editBusy || editingId == null) return;
    const text = (editText ?? '').trim();
    if (text === '') return;

    editBusy = true;
    editError = null;
    try {
      await send(() => editTaskComment(editingId, text));
      cancelEdit();
    } catch (e) {
      editError = translateError(e);
    } finally {
      editBusy = false;
    }
  }
</script>

<div class="shpd-task-timeline" data-testid="task-timeline">
  <div class="shpd-task-timeline__main">
    <ol class="shpd-task-timeline__items">
      {#each block?.items ?? [] as item (item.id)}
        {#if item.kind === 'event'}
          <li class="shpd-task-timeline__event" data-testid="task-timeline-event">
            <span class="shpd-task-timeline__event-icon">
              <Icon icon={resolveIcon(item.icon, iconInfo)} size="sm" />
            </span>
            <span class="shpd-task-timeline__event-text">
              <strong>{item.author}</strong>
              {item.text}
              <span class="shpd-task-timeline__meta">· <time datetime={item.at}>{item.atText}</time></span>
            </span>
          </li>
        {:else}
          <li class="shpd-task-timeline__entry" data-testid={item.kind === 'comment' ? 'task-timeline-comment' : 'task-timeline-description'}>
            <span class="shpd-task-timeline__avatar" aria-hidden="true">{item.initials}</span>
            <div class="shpd-task-timeline__box" class:shpd-task-timeline__box--description={item.kind === 'description'}>
              <div class="shpd-task-timeline__head">
                <span class="shpd-task-timeline__byline">
                  <strong>{item.author}</strong>
                  <span class="shpd-task-timeline__meta">
                    <time datetime={item.at}>{item.atText}</time>{#if item.label}&nbsp;· {item.label}{/if}{#if item.edited}&nbsp;· {labels.edited}{/if}
                  </span>
                </span>
                {#if item.canEdit && canWrite && editingId !== item.id}
                  <span class="shpd-task-timeline__menu">
                    <KebabMenu
                      variant="plain"
                      placement="bottom"
                      testid="task-comment-menu"
                      items={[{ key: 'edit', label: labels.edit, testid: 'task-comment-edit', run: () => startEdit(item) }]}
                    />
                  </span>
                {/if}
              </div>
              <div class="shpd-task-timeline__body">
                {#if editingId === item.id}
                  <MarkdownEditor
                    bind:value={editText}
                    rows={4}
                    disabled={editBusy}
                    onNormalized={(text) => { editBaseline = text; }}
                  />
                  {#if editError}
                    <div class="shpd-task-timeline__error"><Notice tone="danger">{editError}</Notice></div>
                  {/if}
                  <div class="shpd-task-timeline__actions">
                    <Button label={labels.cancel} variant="secondary" disabled={editBusy} onclick={cancelEdit} />
                    <Button
                      label={labels.save}
                      variant="primary"
                      loading={editBusy}
                      disabled={editBusy || (editText ?? '').trim() === ''}
                      onclick={saveEdit}
                      testid="task-comment-save"
                    />
                  </div>
                {:else if (item.text ?? '') === '' && item.emptyText}
                  <span class="shpd-task-timeline__empty">{item.emptyText}</span>
                {:else}
                  <MarkdownView text={item.text} />
                {/if}
              </div>
            </div>
          </li>
        {/if}
      {/each}
    </ol>

    {#if canWrite}
      <div class="shpd-task-timeline__composer" data-testid="task-composer">
        <MarkdownEditor bind:value={draft} rows={4} disabled={busy} placeholder={composer.placeholder ?? ''} />
        {#if error}
          <div class="shpd-task-timeline__error"><Notice tone="danger">{error}</Notice></div>
        {/if}
        <div class="shpd-task-timeline__actions">
          {#if mainAction}
            <SplitButton
              label={actionLabel(mainAction)}
              variant="secondary"
              disabled={busy}
              onclick={() => submit(mainAction)}
              items={moreActions.map((action) => ({
                key: action.id,
                label: actionLabel(action),
                testid: `task-composer-${action.id}`,
                run: () => submit(action),
              }))}
              placement="top"
              testid={`task-composer-${mainAction.id}`}
            />
          {/if}
          <Button
            label={composer.submitLabel}
            variant="primary"
            loading={busy}
            disabled={busy || !hasText}
            onclick={() => submit()}
            testid="task-composer-submit"
          />
        </div>
      </div>
    {/if}
  </div>

  {#if block?.aside}
    <aside class="shpd-task-timeline__aside">
      <ContentBlock block={block.aside} />
    </aside>
  {/if}
</div>

<style>
  /* Osa vlevo, údaje vpravo; na úzkém panelu se údaje zalomí NAD osu
     (wrap-reverse) — řešitel a termín jsou vidět dřív než dlouhá diskuse.
     Ve wrap-reverse je příčná osa obrácená: `flex-end` = horní hrana,
     takže vedle sebe stojí osa i údaje nahoře. */
  .shpd-task-timeline {
    display: flex;
    flex-wrap: wrap-reverse;
    align-items: flex-end;
    gap: var(--shpd-space-lg);
  }

  .shpd-task-timeline__main {
    flex: 999 1 27.5rem;
    min-width: 0;
  }

  .shpd-task-timeline__aside {
    flex: 1 1 12.5rem;
    min-width: 0;
  }

  /* Svislá linka osy prochází středem sloupce avatarů (2rem). */
  .shpd-task-timeline__items {
    position: relative;
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-md);
    margin: 0;
    padding: 0;
    list-style: none;
  }

  .shpd-task-timeline__items::before {
    content: '';
    position: absolute;
    top: 0;
    bottom: 0;
    left: 1rem;
    border-left: 1px solid var(--shpd-color-border);
  }

  .shpd-task-timeline__entry,
  .shpd-task-timeline__event {
    position: relative;
    display: flex;
    gap: var(--shpd-space-sm);
    min-width: 0;
  }

  .shpd-task-timeline__event {
    align-items: center;
  }

  /* Avatar s iniciálami — vzhled jako v řádku seznamu (design-system §7). */
  .shpd-task-timeline__avatar {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 2rem;
    height: 2rem;
    flex-shrink: 0;
    border-radius: 50%;
    font-size: var(--shpd-font-size-meta);
    font-weight: 600;
    line-height: 1;
    letter-spacing: 0.02em;
    text-transform: uppercase;
    color: var(--shpd-color-primary-text);
    background-color: var(--shpd-color-primary-soft);
  }

  .shpd-task-timeline__box {
    flex: 1;
    min-width: 0;
    border: 1px solid var(--shpd-color-border);
    border-radius: var(--shpd-radius-md);
    background-color: var(--shpd-color-bg);
  }

  .shpd-task-timeline__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--shpd-space-sm);
    min-height: 2rem;
    padding: var(--shpd-space-xs) var(--shpd-space-sm);
    border-bottom: 1px solid var(--shpd-color-border);
    border-radius: var(--shpd-radius-md) var(--shpd-radius-md) 0 0;
    font-size: var(--shpd-font-size-body);
    background-color: var(--shpd-color-bg-secondary);
  }

  /* Popis úkolu je první položka osy — odliší ho hlavička v barvě značky. */
  .shpd-task-timeline__box--description .shpd-task-timeline__head {
    background-color: var(--shpd-color-primary-soft);
  }

  .shpd-task-timeline__byline {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    gap: 0 var(--shpd-space-sm);
    min-width: 0;
  }

  .shpd-task-timeline__meta {
    font-size: var(--shpd-font-size-meta);
    color: var(--shpd-color-text-secondary);
  }

  /* Na `primary-soft` drží 4,5 : 1 jen barva textu, ne tlumená. */
  .shpd-task-timeline__box--description .shpd-task-timeline__meta {
    color: var(--shpd-color-text);
  }

  .shpd-task-timeline__menu {
    flex-shrink: 0;
    --shpd-kebab-size: 1.5rem;
  }

  .shpd-task-timeline__body {
    padding: var(--shpd-space-sm);
    font-size: var(--shpd-font-size-body);
    overflow-wrap: anywhere;
  }

  .shpd-task-timeline__empty {
    color: var(--shpd-color-text-secondary);
  }

  /* Událost: malá ikona na lince osy a jedna věta velikosti doplňku. */
  .shpd-task-timeline__event-icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 1.5rem;
    height: 1.5rem;
    margin: 0 0.25rem;
    flex-shrink: 0;
    border: 1px solid var(--shpd-color-border);
    border-radius: 50%;
    color: var(--shpd-color-text-secondary);
    background-color: var(--shpd-color-bg-secondary);
  }

  .shpd-task-timeline__event-text {
    min-width: 0;
    font-size: var(--shpd-font-size-meta);
    color: var(--shpd-color-text);
    overflow-wrap: anywhere;
  }

  .shpd-task-timeline__composer {
    margin-top: var(--shpd-space-md);
    padding-left: calc(2rem + var(--shpd-space-sm));
  }

  .shpd-task-timeline__actions {
    display: flex;
    flex-wrap: wrap;
    justify-content: flex-end;
    gap: var(--shpd-space-sm);
    margin-top: var(--shpd-space-sm);
  }

  .shpd-task-timeline__error {
    margin-top: var(--shpd-space-sm);
  }

  /* Telefon: pole pro komentář přes celou šířku, bez odsazení o avatar. */
  @media (max-width: 48rem) {
    .shpd-task-timeline__composer {
      padding-left: 0;
    }
  }
</style>
