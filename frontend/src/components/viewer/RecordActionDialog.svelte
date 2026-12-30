<script>
  /**
   * Obecný dialog akce záznamu s obsluhou v modulu (`kind: "record_action"`,
   * #172 D12–D14). Pole kreslí podle popisu akce z detailu
   * (`action.dialog.fields`), po odeslání volá jediný endpoint akcí
   * (`api/recordActions.js`) a chyby polí z 422 ukáže u polí; chyby bez
   * vazby na pole nad nimi.
   *
   * Hodnoty drží jen lokálně a při každém otevření i zavření je zahodí —
   * heslo ani vybraný soubor nepřežijí mezi akcemi. Po dobu volání je
   * odeslání zablokované a dialog nejde zavřít (Esc, ×, Zrušit).
   *
   * Výsledek hlásí rodiči: `onDone(data)` po úspěchu (`{message, level}`,
   * s obsahem výsledku i `content` — okno výsledku otevírá rodič, #220 D7),
   * `onFailed(result)` u chyby mimo validaci (rodič ji ohlásí a rozhodne,
   * jestli dialog zavře).
   *
   * **Živý dialog** (`dialog.live`, #225 D1): při změně pole pošle rozepsané
   * hodnoty serveru a překreslí se podle nového popisu — která pole jsou
   * vidět, která jsou zakázaná a s jakou hodnotou, co říká obsah vedle
   * polí. Závislosti počítá jen server. Odpovědi se číslují a platí jen
   * poslední; odeslat jde, až když poslední změna má odpověď, a po chybě
   * až po dalším úspěšném pokusu. Vlastní volbu u zakázaného pole si dialog
   * pamatuje a vrátí ji, až pole server zase povolí. Logika je v čistých
   * funkcích `liveDialog.js`.
   *
   * Po neúspěšném odeslání (#225 D23) dialog odroluje na první pole
   * s chybou a dá mu fokus; chyba mimo pole odroluje na začátek. Platí pro
   * chyby z prohlížeče i ze serveru, v běžném i pevně vysokém dialogu —
   * žádné odeslání neskončí bez viditelného důvodu.
   *
   * **Potvrzení před odesláním** (`dialog.confirm`, #225 D23): tlačítko
   * odeslání nejdřív otevře `ConfirmDialog` nad dialogem s textem ze
   * serveru; Zrušit se vrací k rozepsaným hodnotám beze změny, potvrzení
   * odešle hodnoty a vedle nich jméno potvrzení. Pravidlo drží server —
   * odmítne-li potvrzené odeslání, živý dialog si řekne o nový popis,
   * a nese-li ten jiné potvrzení (stav se mezitím změnil), zeptá se znovu.
   *
   * Dialog `size: "wide"` má pole vlevo a obsah `side` vpravo (na úzké
   * obrazovce pod sebou); běžný dialog kreslí `side` pod poli. Široký
   * **živý** dialog má pevnou výšku obsahových modalů (`dialogSize()`,
   * #225 D17): pole a obsah vedle nich rolují každý zvlášť a tlačítka
   * jsou stále vidět; na telefonu roluje celé tělo jako dřív.
   *
   * Pole `select` s `display: "radio"` kreslí volby pod sebou jako
   * volitelné řádky (`OptionRow`), každou s větou `description` (#225 D12).
   */
  import Modal from '../ui/Modal.svelte';
  import ConfirmDialog from '../ui/ConfirmDialog.svelte';
  import Button from '../ui/Button.svelte';
  import Input from '../ui/Input.svelte';
  import TextArea from '../ui/TextArea.svelte';
  import NumberInput from '../ui/NumberInput.svelte';
  import DateInput from '../ui/DateInput.svelte';
  import Checkbox from '../ui/Checkbox.svelte';
  import Select from '../ui/Select.svelte';
  import Notice from '../ui/Notice.svelte';
  import LookupInput from '../ui/LookupInput.svelte';
  import SegmentedControl from '../ui/SegmentedControl.svelte';
  import OptionRow from '../ui/OptionRow.svelte';
  import SectionHeading from '../ui/SectionHeading.svelte';
  import ContentBlock from '../content/ContentBlock.svelte';
  import { t } from '../../i18n/index.js';
  import { translateError } from '../../i18n/errors.js';
  import { describeRecordAction, runRecordAction } from '../../api/recordActions.js';
  import { appInfoStore } from '../../stores/appInfo.svelte.js';
  import {
    clientErrors, dialogFields, errorTarget, errorText, initialValues, isInvalid, requestBody, responseErrors,
  } from './recordActionRequest.js';
  import { tick, untrack } from 'svelte';
  import {
    asksAgain, canSubmit, confirmOf, describesOnOpen, createLiveSequence, describeDelay, describeValues, dialogSize,
    groupedFields, mergeValues, seenTypes, shownValue, shownValues,
  } from './liveDialog.js';
  import { contentModalSize } from '../ui/contentModalSize.js';
  import { CONTENT_MODAL_LIMITS } from '../../stores/layout.svelte.js';

  let {
    open = false,
    /** Popis akce z `detail.actions` (id, label, variant, dialog, target). */
    action = null,
    onDone = () => {},
    onFailed = () => {},
    onClose = () => {},
    /** Náhled jiného záznamu z obsahu vedle polí (`rows[]._action` druhu
     *  `open_detail`) — hostitel ho otevře jen ke čtení nad dialogem;
     *  bez něj zůstává odkaz prostým textem. */
    onPeek = null,
  } = $props();

  // Obsah dialogu jinou akci nespouští — otevře jen náhled záznamu.
  function peek(linked) {
    if (linked?.kind === 'open_detail') onPeek(linked);
  }

  let values = $state({});
  let files = $state({});
  let errors = $state({});
  let formErrors = $state([]);
  let submitting = $state(false);
  /** Kořen těla dialogu — hledá se v něm pole s chybou. */
  let bodyEl = $state(null);
  /** Potvrzení čekající v okně nad dialogem (#225 D23), nebo `null`. */
  let confirming = $state(null);

  // Živý dialog: poslední popis od serveru (dokud žádný nepřišel, platí
  // popis z detailu), běžící požadavek a jeho chyba.
  // Popis vybraného záznamu polí `lookup` (#225 D9) — výchozí dává server,
  // další si pole doplní výběrem.
  let resolvedOf = $state({});

  let liveDialog = $state(null);
  let livePending = $state(false);
  let liveError = $state(null);
  let seen = {};
  let describeTimer = null;
  const sequence = createLiveSequence();

  let dialog = $derived(liveDialog ?? action?.dialog ?? null);
  let fields = $derived(Array.isArray(dialog?.fields) ? dialog.fields : []);
  let rows = $derived(groupedFields(fields));
  let live = $derived(action?.dialog?.live === true);
  let wide = $derived(dialog?.size === 'wide');
  let side = $derived(Array.isArray(dialog?.side) ? dialog.side : []);
  // Výška podle okna jako u formulářů — šířka okna hned při vzniku, písmo
  // kořene při každém přepočtu (prahy jsou v rem).
  let innerWidth = $state(typeof window === 'undefined' ? 0 : window.innerWidth);
  let size = $derived(dialogSize({ wide, live }, contentModalSize(
    innerWidth,
    parseFloat(getComputedStyle(document.documentElement).fontSize),
    CONTENT_MODAL_LIMITS,
  )));
  // Zástupný popis (`deferred`): dokud nepřijde skutečný, dialog jen čeká.
  let awaiting = $derived(describesOnOpen(action?.dialog) && liveDialog === null);
  let submittable = $derived(canSubmit({
    live,
    pending: livePending || awaiting,
    failed: liveError !== null,
    submitting,
    blocked: dialog?.submitDisabled === true,
  }));

  const translateCode = (code) => t(`recordAction.fieldError.${code}`);

  function reset() {
    values = {};
    files = {};
    errors = {};
    formErrors = [];
    confirming = null;
    liveDialog = null;
    livePending = false;
    liveError = null;
    seen = {};
    clearTimeout(describeTimer);
    sequence.cancel();
  }

  /** Hodnota, kterou pole ukazuje — zakázané hodnotu serveru. */
  function shown(field, fallback) {
    return shownValue(field, values) ?? fallback;
  }

  /** Změna pole uživatelem; u živého dialogu si řekne o nový popis. */
  function change(field, value) {
    values[field.id] = value;
    if (!live) return;
    livePending = true;
    clearTimeout(describeTimer);
    describeTimer = setTimeout(requestDescription, describeDelay(field));
  }

  async function requestDescription() {
    if (!action) return;
    const current = action;
    const number = sequence.begin();
    livePending = true;
    const result = await describeRecordAction(current.target, current.id, describeValues(values, seen));
    // Platí jen odpověď na poslední požadavek (a jen pro otevřený dialog).
    if (!sequence.isCurrent(number)) return;
    livePending = false;
    const described = result?.success ? result.data?.dialog : null;
    if (described && Array.isArray(described.fields)) {
      liveError = null;
      liveDialog = described;
      seen = seenTypes(seen, described.fields);
      values = mergeValues(values, described.fields, new Date(), appInfoStore.timeZone);
      return;
    }
    liveError = translateError(result?.error) || t('recordAction.liveFailed');
  }

  // Čisté hodnoty při každém otevření (výchozí hodnoty, "now" = teď)
  // a zahození při zavření — heslo ani soubor v paměti nezůstávají.
  // Efekt běží až po prvním vykreslení polí, proto mají vazby níže getter
  // s výchozí hodnotou (bind na `undefined` Svelte 5 odmítá).
  $effect(() => {
    if (open && action) {
      reset();
      values = initialValues(dialogFields(action), new Date(), appInfoStore.timeZone);
      seen = seenTypes({}, dialogFields(action));
      resolvedOf = Object.fromEntries(
        dialogFields(action).filter((field) => field.type === 'lookup' && field.resolved).map((field) => [field.id, field.resolved]),
      );
      // Mimo sledování efektu — požadavek čte hodnoty, které sám přepíše.
      if (describesOnOpen(action.dialog)) untrack(requestDescription);
    } else {
      reset();
    }
  });

  function handleClose() {
    if (submitting) return;
    onClose();
  }

  function pickFile(field, event) {
    const file = event.currentTarget.files?.[0] ?? null;
    files = { ...files, [field.id]: file };
    // Velikost hned po výběru — server kontroluje znovu.
    const { [field.id]: _removed, ...rest } = errors;
    const sizeError = clientErrors([field], {}, { [field.id]: file })[field.id];
    errors = sizeError === 'file_too_large' ? { ...rest, [field.id]: translateCode(sizeError) } : rest;
  }

  /** Co v poli dostane fokus: první ovládací prvek, který ho přijme. */
  const FOCUSABLE = 'input:not([type="hidden"]):not(:disabled), select:not(:disabled), textarea:not(:disabled), '
    + 'button:not(:disabled), [tabindex]:not([tabindex="-1"])';

  /**
   * Ukáže, proč se neodeslalo (#225 D23): první pole s chybou do zorného
   * pole a fokus na něj, jinak začátek dialogu s chybami mimo pole.
   * `scrollIntoView` posune rolovací oblast, ve které prvek leží — tělo
   * modalu u běžného dialogu, sloupec polí u pevně vysokého.
   */
  async function revealErrors() {
    await tick();
    const target = errorTarget(fields, errors, formErrors);
    if (target === null || !bodyEl) return;
    if (target.form) {
      bodyEl.querySelector('.shpd-record-action__fields')?.firstElementChild?.scrollIntoView({ block: 'nearest' });
      return;
    }
    const row = bodyEl.querySelector(`[data-testid="record-action-field-${CSS.escape(target.field)}"]`);
    if (!row) return;
    row.scrollIntoView({ block: 'nearest' });
    row.querySelector(FOCUSABLE)?.focus({ preventScroll: true, focusVisible: true });
  }

  async function submit() {
    if (!submittable || !action) return;

    formErrors = [];
    const sent = shownValues(fields, values);
    const found = clientErrors(fields, sent, files);
    if (Object.keys(found).length > 0) {
      errors = Object.fromEntries(
        Object.entries(found).map(([id, code]) => [id, errorText(code, translateCode) ?? code]),
      );
      revealErrors();
      return;
    }
    errors = {};

    // Dialog s potvrzením (#225 D23): nejdřív okno, odeslání až z něj.
    const confirm = confirmOf(dialog);
    if (confirm !== null) {
      confirming = confirm;
      return;
    }
    await send(sent, null);
  }

  /** Potvrzeno v okně: hodnoty, jak je uživatel vidí, a jméno potvrzení. */
  function confirmSubmit() {
    const confirm = confirming;
    confirming = null;
    if (confirm === null || !submittable) return;
    send(shownValues(fields, values), confirm.name);
  }

  /**
   * Odešle dialog. `confirmName` je jméno potvrzení z okna, nebo `null`.
   */
  async function send(sent, confirmName) {
    formErrors = [];
    submitting = true;
    let result;
    try {
      result = await runRecordAction(action.target, action.id, requestBody(fields, sent, files, undefined, confirmName));
    } finally {
      submitting = false;
    }

    if (result?.success) {
      onDone(result.data);
      return;
    }
    if (isInvalid(result)) {
      const parsed = responseErrors(result, fields, translateCode);
      errors = parsed.fields;
      formErrors = parsed.form;
      // Odmítnuté potvrzené odeslání živého dialogu: stav se mohl změnit.
      // Nový popis s jiným potvrzením = zeptat se znovu, s novým textem.
      if (live && confirmName !== null) {
        await requestDescription();
        if (asksAgain(confirmName, dialog)) {
          // Odmítnutí patřilo starému potvrzení — o novém rozhodne okno.
          formErrors = [];
          confirming = confirmOf(dialog);
          return;
        }
      }
      revealErrors();
      return;
    }
    onFailed(result);
  }

  function submitOnEnter(event) {
    if (event.key === 'Enter') {
      event.preventDefault();
      submit();
    }
  }
</script>

<svelte:window bind:innerWidth />

<Modal
  title={dialog?.title ?? action?.label ?? ''}
  open={open && action !== null}
  onClose={handleClose}
  width={size.width}
  height={size.height}
  maxHeight={size.maxHeight}
  testid="record-action-dialog"
>
  <div
    class="shpd-record-action"
    bind:this={bodyEl}
    class:shpd-record-action--wide={wide}
    class:shpd-record-action--fixed={size.fixed}
    data-live-pending={live && livePending ? 'true' : undefined}
  >
   <div class="shpd-record-action__fields">
    {#if dialog?.intro}
      <p class="shpd-record-action__intro">{dialog.intro}</p>
    {/if}

    {#if formErrors.length > 0}
      <Notice tone="danger" items={formErrors} data-testid="record-action-form-errors" />
    {/if}

    {#if liveError !== null}
      <Notice tone="danger" data-testid="record-action-live-error">
        {liveError}
        <button type="button" class="shpd-record-action__retry" onclick={requestDescription}>{t('recordAction.liveRetry')}</button>
      </Notice>
    {/if}

    {#if awaiting && liveError === null}
      <p class="shpd-record-action__intro" data-testid="record-action-loading">{t('common.loading')}</p>
    {/if}

    {#each rows as { field, heading } (field.id)}
      {@const inputId = `shpd-record-action-${field.id}`}
      {@const error = errors[field.id] ?? null}
      {@const off = submitting || field.disabled === true}
      {#if heading !== null}
        <div class="shpd-record-action__group">
          <SectionHeading level={3}>{heading}</SectionHeading>
        </div>
      {/if}
      <div
        class="shpd-record-action__field"
        class:shpd-record-action__field--indent={field.indent === true}
        data-testid={`record-action-field-${field.id}`}
      >
        {#if field.type === 'notice'}
          <Notice tone="info">{field.text}</Notice>
        {:else if field.type === 'checkbox'}
          <div class="shpd-record-action__check">
            <Checkbox
              id={inputId}
              label={field.label}
              bind:checked={() => shown(field, false) === true, (v) => change(field, v)}
              disabled={off}
              invalid={!!error}
              describedby={error ? `${inputId}-error` : undefined}
            />
            {#if field.meta}<span class="shpd-record-action__meta">{field.meta}</span>{/if}
          </div>
          {#if error}
            <span class="shpd-record-action__error" id={`${inputId}-error`} data-testid={`record-action-error-${field.id}`}>{error}</span>
          {/if}
        {:else}
          <div class="shpd-record-action__label-row">
            <label class="shpd-record-action__label" for={inputId}>
              {field.label}{#if field.required}<span class="shpd-record-action__required" aria-hidden="true"> *</span>{/if}
            </label>
            {#if field.meta}<span class="shpd-record-action__meta">{field.meta}</span>{/if}
          </div>
          {#if field.type === 'textarea'}
            <TextArea id={inputId} bind:value={() => shown(field, ''), (v) => change(field, v)} required={field.required ?? false} disabled={off} {error} />
          {:else if field.type === 'password'}
            <Input
              id={inputId}
              type="password"
              autocomplete="new-password"
              bind:value={() => shown(field, ''), (v) => change(field, v)}
              required={field.required ?? false}
              disabled={off}
              {error}
              onkeydown={submitOnEnter}
            />
          {:else if field.type === 'number'}
            <NumberInput
              id={inputId}
              bind:value={() => shown(field, null), (v) => change(field, v)}
              required={field.required ?? false}
              disabled={off}
              min={field.min}
              max={field.max}
              step={field.step}
              {error}
            />
          {:else if field.type === 'date'}
            <DateInput id={inputId} bind:value={() => shown(field, ''), (v) => change(field, v)} required={field.required ?? false} disabled={off} {error} />
          {:else if field.type === 'datetime'}
            <Input
              id={inputId}
              type="datetime-local"
              bind:value={() => shown(field, ''), (v) => change(field, v)}
              required={field.required ?? false}
              disabled={off}
              {error}
            />
          {:else if field.type === 'select' && field.display === 'segmented'}
            <SegmentedControl
              options={field.options ?? []}
              value={shown(field, null)}
              label={field.label}
              disabled={off}
              onchange={(v) => change(field, v)}
            />
            {#if error}
              <span class="shpd-record-action__error">{error}</span>
            {/if}
          {:else if field.type === 'select' && field.display === 'radio'}
            <div class="shpd-record-action__options" role="radiogroup" aria-label={field.label}>
              {#each field.options ?? [] as option (option.value)}
                {#snippet optionDescription()}{option.description}{/snippet}
                <OptionRow
                  name={inputId}
                  value={String(option.value)}
                  selected={shown(field, null) === option.value}
                  disabled={off}
                  onselect={() => change(field, option.value)}
                  description={option.description ? optionDescription : undefined}
                  data-testid={`record-action-option-${field.id}-${option.value}`}
                >
                  {option.label}
                </OptionRow>
              {/each}
            </div>
            {#if error}
              <span class="shpd-record-action__error">{error}</span>
            {/if}
          {:else if field.type === 'select'}
            <Select
              id={inputId}
              bind:value={() => shown(field, null), (v) => change(field, v)}
              options={field.options ?? []}
              required={field.required ?? false}
              disabled={off}
              {error}
            />
          {:else if field.type === 'lookup'}
            <LookupInput
              id={inputId}
              bind:value={() => shown(field, null), (v) => change(field, v)}
              bind:resolved={() => resolvedOf[field.id] ?? null, (r) => { resolvedOf[field.id] = r; }}
              lookup={field.lookup}
              required={field.required ?? false}
              disabled={off}
              {error}
            />
          {:else if field.type === 'file'}
            <input
              id={inputId}
              class="shpd-record-action__file"
              class:shpd-record-action__file--error={!!error}
              type="file"
              accept={field.accept ?? undefined}
              disabled={submitting}
              onchange={(event) => pickFile(field, event)}
            />
            {#if error}
              <span class="shpd-record-action__error">{error}</span>
            {/if}
          {:else}
            <Input
              id={inputId}
              bind:value={() => shown(field, ''), (v) => change(field, v)}
              required={field.required ?? false}
              disabled={off}
              {error}
              onkeydown={submitOnEnter}
            />
          {/if}
        {/if}
        {#if field.disabled === true && field.disabledReason}
          <span class="shpd-record-action__hint" data-testid={`record-action-reason-${field.id}`}>{field.disabledReason}</span>
        {/if}
        {#if field.hint}
          <span class="shpd-record-action__hint">{field.hint}</span>
        {/if}
      </div>
    {/each}
   </div>

    {#if side.length > 0}
      <div class="shpd-record-action__side" data-testid="record-action-side" aria-live="polite">
        {#each side as block}
          <div class="shpd-record-action__side-block" class:shpd-record-action__side-block--heading={block?.type === 'heading'}>
            <ContentBlock {block} onAction={typeof onPeek === 'function' ? peek : null} />
          </div>
        {/each}
      </div>
    {/if}
  </div>

  {#snippet footer()}
    <Button label={t('common.cancel')} variant="secondary" dismiss disabled={submitting} onclick={handleClose} />
    <Button
      label={submitting ? t('recordAction.running') : (dialog?.submitLabel ?? t('recordAction.submit'))}
      variant={action?.variant === 'danger' ? 'danger' : 'primary'}
      disabled={!submittable}
      onclick={submit}
      testid="record-action-submit"
    />
  {/snippet}
</Modal>

<!-- Potvrzení před odesláním (#225 D23) — nad dialogem; Zrušit se vrací
     k rozepsaným hodnotám. -->
<ConfirmDialog
  open={open && confirming !== null}
  title={confirming?.title ?? ''}
  message={confirming?.text ?? ''}
  items={confirming?.items ?? []}
  confirmLabel={confirming?.submitLabel ?? dialog?.submitLabel ?? t('recordAction.submit')}
  variant={action?.variant === 'danger' ? 'danger' : 'primary'}
  onConfirm={confirmSubmit}
  onCancel={() => { confirming = null; }}
  testid="record-action-submit-confirm"
/>

<style>
  .shpd-record-action,
  .shpd-record-action__fields {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-md);
  }

  /* Široký dialog (#225 D1): pole vlevo, obsah `side` vpravo; pod šířkou
     shellu pod sebou. */
  .shpd-record-action--wide {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
    gap: var(--shpd-space-xl);
    align-items: start;
  }

  @media (max-width: 48rem) {
    .shpd-record-action--wide {
      grid-template-columns: minmax(0, 1fr);
      gap: var(--shpd-space-lg);
    }
  }

  .shpd-record-action__side {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-md);
  }

  /* Široký živý dialog s pevnou výškou (#225 D17): mřížka vyplní tělo
     modalu a sloupce rolují každý zvlášť — tělo samo ne, patička s tlačítky
     zůstává vidět. Vnitřní odsazení sloupce polí nechává místo obrysu
     fokusu, který by rolovací oblast jinak ořízla. */
  .shpd-record-action--fixed {
    flex: 1;
    min-height: 0;
    grid-template-rows: minmax(0, 1fr);
    align-items: stretch;
  }

  .shpd-record-action--fixed > .shpd-record-action__fields,
  .shpd-record-action--fixed > .shpd-record-action__side {
    min-height: 0;
    overflow-y: auto;
  }

  .shpd-record-action--fixed > .shpd-record-action__fields {
    margin: calc(-1 * var(--shpd-space-xs));
    padding: var(--shpd-space-xs);
    padding-right: var(--shpd-space-sm);
  }

  /* Pole ve sloupci s vlastním rolováním se nesmějí smrštit pod obsah. */
  .shpd-record-action--fixed > .shpd-record-action__fields > :global(*),
  .shpd-record-action--fixed > .shpd-record-action__side > :global(*) {
    flex-shrink: 0;
  }

  /* Telefon beze změny: sloupce pod sebou, roluje celé tělo modalu. */
  @media (max-width: 48rem) {
    .shpd-record-action--fixed {
      flex: none;
      grid-template-rows: none;
    }

    .shpd-record-action--fixed > .shpd-record-action__fields,
    .shpd-record-action--fixed > .shpd-record-action__side {
      overflow-y: visible;
    }

    .shpd-record-action--fixed > .shpd-record-action__fields {
      margin: 0;
      padding: 0;
    }
  }

  /* Volby pod sebou (`display: "radio"`). */
  .shpd-record-action__options {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-sm);
  }

  .shpd-record-action--wide > .shpd-record-action__side {
    padding: var(--shpd-space-md);
    border-radius: var(--shpd-radius-md);
    background: var(--shpd-color-bg-secondary);
  }

  /* Blok `heading` je nadpis bloku pod sebou — mezera mezi nimi je menší. */
  .shpd-record-action__side-block--heading {
    margin-bottom: calc(-1 * var(--shpd-space-sm));
  }

  /* Nadpis skupiny polí; první skupina bez mezery navíc. */
  .shpd-record-action__group {
    margin-top: var(--shpd-space-sm);
  }

  .shpd-record-action__fields > .shpd-record-action__group:first-child {
    margin-top: 0;
  }

  .shpd-record-action__field--indent {
    margin-left: var(--shpd-space-xl);
  }

  /* Zaškrtávací pole a popisek s krátkým textem vpravo (počet). */
  .shpd-record-action__check,
  .shpd-record-action__label-row {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: var(--shpd-space-md);
  }

  /* Checkbox má vlastní spodní okraj pro formuláře — v řádku dialogu ho
     dává mezera mezi poli. */
  .shpd-record-action__check :global(.shpd-checkbox) {
    margin-bottom: 0;
  }

  .shpd-record-action__meta {
    flex-shrink: 0;
    font-size: var(--shpd-font-size-sm);
    font-variant-numeric: tabular-nums;
    color: var(--shpd-color-text-secondary);
  }

  .shpd-record-action__retry {
    margin-left: var(--shpd-space-sm);
    padding: 0;
    border: none;
    background: transparent;
    font: inherit;
    color: inherit;
    text-decoration: underline;
    cursor: pointer;
  }

  .shpd-record-action__intro {
    margin: 0;
    color: var(--shpd-color-text);
  }

  .shpd-record-action__field {
    display: flex;
    flex-direction: column;
  }

  .shpd-record-action__label {
    margin-bottom: var(--shpd-space-xs);
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-text-secondary);
  }

  .shpd-record-action__required {
    color: var(--shpd-color-danger-text);
  }

  .shpd-record-action__hint {
    margin-top: var(--shpd-space-xs);
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-text-secondary);
  }

  /* Nativní pole souboru: písmo a rámeček z tokenů ovládacího prvku. */
  .shpd-record-action__file {
    width: 100%;
    box-sizing: border-box;
    padding: var(--shpd-space-xs) var(--shpd-space-sm);
    border: 1px solid var(--shpd-color-border-control);
    border-radius: var(--shpd-radius-md);
    font-family: var(--shpd-font-family);
    font-size: var(--shpd-font-size-field);
    color: var(--shpd-color-text);
    background-color: var(--shpd-color-bg);
  }

  .shpd-record-action__file--error {
    border-color: var(--shpd-color-danger-text);
  }

  .shpd-record-action__error {
    margin-top: var(--shpd-space-xs);
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-danger-text);
  }
</style>
