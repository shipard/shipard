<script lang="ts">
  import { type Snippet } from 'svelte';
  import Modal from '../ui/Modal.svelte';
  import Icon from '../ui/Icon.svelte';
  import Button from '../ui/Button.svelte';
  import ConfirmDialog from '../ui/ConfirmDialog.svelte';
  import FormEditor from './FormEditor.svelte';
  import FormStateBadge from './FormStateBadge.svelte';
  import AttachmentPreviewColumn from '../viewer/AttachmentPreviewColumn.svelte';
  import { resolveIcon, iconChevronLeft, iconChevronRight } from '../../icons.js';
  import { t } from '../../i18n/index.js';
  import { attachmentViewStore } from '../../stores/attachmentView.svelte.js';
  import { DETAIL_SPLIT_MIN, CONTENT_MODAL_LIMITS } from '../../stores/layout.svelte.js';
  import { isWideDetail } from '../../utils/viewerSplit.js';
  import { contentModalSize } from '../ui/contentModalSize.js';

  type HeaderInfoItem = { label: string; value: string };
  type HeaderInfo = {
    title: string;
    info: HeaderInfoItem[];
    icon: string | null;
    summary: HeaderInfoItem[];
  };

  type Navigation = {
    /** 0-based index aktuálního záznamu v seznamu; -1 = nový záznam → šipky se nerenderují. */
    index: number;
    count: number;
    onPrev: () => void;
    onNext: () => void;
  };

  /** Zdroj náhledu přílohy — záznam, jehož přílohy se ukazují vedle polí. */
  type PreviewSource = { table: string; id: number };
  /** Stav náhledu hlášený formulářem (FormEditor `onPreviewChange`). */
  type PreviewInfo = {
    split: boolean;
    preview: { items: unknown[]; others: unknown[] };
  };

  interface Props {
    table: string;
    recordId?: number | null;
    open: boolean;
    onClose: () => void;
    /** `wasNew` = záznam byl při uložení nový (dialog otevřený bez recordId);
     *  `hasSubtables` = formulář má vlastní sub-tabulku. */
    onSaved?: (
      record: Record<string, unknown>,
      info?: { hasDocStates: boolean; wasNew: boolean; closeOnCreate: boolean; hasSubtables: boolean },
    ) => void;
    defaultData?: Record<string, unknown>;
    /** Nenápadná informační notice nad formulářem (neutrální, ne error). */
    notice?: string | null;
    /** Jen k prohlížení: pole vypnutá, bez Uložit a přechodů, zavření bez
     *  dotazu na neuložené změny. Používá FormSubTable pro řádky read-only
     *  rodiče (issue #53). */
    readOnly?: boolean;
    /** Listování sousedními záznamy seznamu (sub-tabulka): šipky ‹ › a
     *  pozice v hlavičce, Alt+←/→. Bez `navigation` vypadá dialog jako
     *  dnes (top-level). Navigaci vlastní volající — má seřazený seznam. */
    navigation?: Navigation | null;
    /** Nový sub-záznam: vedle Přidat i „Přidat a pokračovat" — po uložení se
     *  formulář resetuje na další nový záznam a zavolá se tento callback
     *  (nikoli onSaved, které by dialog zavřelo). */
    onSaveAndContinue?: (record: Record<string, unknown>) => void;
    /** Zděděný zdroj náhledu přílohy (#209 D175, U5): dialog řádku otevřený
     *  ze sub-tabulky formuláře s náhledem ukazuje přílohy záznamu rodiče.
     *  Předává jen FormSubTable — lookup otevírá jiný záznam a zdroj
     *  nedostává. */
    previewSource?: PreviewSource | null;
  }

  let {
    table,
    recordId = null,
    open,
    onClose,
    onSaved,
    defaultData = {},
    notice = null,
    readOnly = false,
    navigation = null,
    onSaveAndContinue,
    previewSource = null,
  }: Props = $props();

  // Aktuální titulek a doc_states z formuláře — aktualizuje se přes onFormLoaded
  // callback z FormEditor po každém (re)loadu formuláře.
  let currentTitle = $state('');
  let currentDocStates = $state<Record<string, unknown> | null>(null);
  let currentHasSubtables = $state(false);
  // Strukturovaná hlavička (title + info + icon + summary). Nastavuje se jen
  // při load/save, ne při recalculate — header odráží uložená data, ne živý formData.
  let savedHeaderInfo = $state<HeaderInfo | null>(null);

  // Dirty stav formuláře — propagován z FormEditor přes onDirtyChange callback.
  // Při pokusu o zavření (Esc, klik na overlay, křížek) se zobrazí potvrzovací dialog.
  let isDirty = $state(false);

  $effect(() => {
    if (open) {
      currentTitle = '';
      currentDocStates = null;
      currentHasSubtables = false;
      savedHeaderInfo = null;
      isDirty = false;
      previewInfo = NO_PREVIEW;
    }
  });

  // ── Velký modal a náhled přílohy přes celou výšku (#209 D172, D173, D178) ──
  //
  // Velikost modalu a rozdělení jsou dvě otázky a žádná nezávisí na
  // rozdělení samém (U3) — jinak by se rozložení na hraně samo rušilo:
  //  - VELIKOST řídí JEN OKNO (D178): každý formulář — nový i uložený
  //    záznam, dialog řádku, formulář z lookupu, i malý číselník — je velký,
  //    když je okno dost široké na kartu o šířce prahu s okrajem. Nezávisí
  //    na definici, záznamu ani přílohách: dřív (D171) se modal zvětšil až
  //    po načtení definice a nový doklad po prvním uložení, a to bliklo.
  //    Teď je velikost známá před prvním vykreslením a už se nemění; po
  //    prvním uložení dokladu s přílohou se jen přidá sloupec náhledu.
  //    Stejným pravidlem se řídí modal detailu (`contentModalSize()`, D179).
  //  - ROZDĚLENÍ: měřená šířka KARTY modalu je aspoň práh. Neměří se
  //    formulář — ten je po rozdělení jen levý sloupec a pod práh by spadl
  //    vždy. Vnořený dialog (o hloubku užší) se proto těsně nad prahem
  //    nerozdělí a zůstane bez náhledu; nic nepřeteče. Sloupec se kreslí
  //    jen se zdrojem náhledu a přílohou k zobrazení (U4, U5) — to hlásí
  //    formulář.
  // Pod prahem (telefon, úzké okno) není velký modal ani náhled (D177).

  const NO_PREVIEW: PreviewInfo = { split: false, preview: { items: [], others: [] } };
  // `$state.raw`: stav náhledu je hotový objekt od formuláře a nemění se po
  // částech. Hluboká reaktivita by přílohy při každém hlášení zabalila do
  // nových proxy objektů — sloupec náhledu by dostal „jiné“ přílohy, i když
  // jde o tytéž (#209, probliknutí PDF).
  let previewInfo = $state.raw<PreviewInfo>(NO_PREVIEW);

  // Šířka okna hned při vzniku komponenty — s nulou by se modal na první
  // snímek otevřel v běžné velikosti.
  let innerWidth = $state(typeof window === 'undefined' ? 0 : window.innerWidth);
  let cardWidth = $state<number | undefined>(undefined);

  // Sloupce 1 : 1 nad minimy polí a stránky A4 (D173); minima se vejdou
  // pod práh rozdělení.
  const SIDE_COLUMNS = 'minmax(36rem, 1fr) minmax(30rem, 1fr)';

  // Písmo kořene se čte při každém přepočtu — prahy jsou v rem.
  function rootFontSize(): number {
    return parseFloat(getComputedStyle(document.documentElement).fontSize);
  }

  const size = $derived(contentModalSize(innerWidth, rootFontSize(), CONTENT_MODAL_LIMITS));
  const wide = $derived(isWideDetail(cardWidth ?? NaN, DETAIL_SPLIT_MIN, rootFontSize()));

  function handlePreviewChange(info: PreviewInfo) {
    previewInfo = info;
  }

  // Akce čekající na potvrzení „Neuložené změny" (zavření nebo Předchozí/
  // Další). Non-null = ConfirmDialog otevřený; Zahodit ji spustí, Zůstat zruší.
  let pendingAction = $state<(() => void) | null>(null);

  // Sdílená ochrana neuložených změn pro zavření i navigaci: bez dirty
  // rovnou `then()`, s dirty ConfirmDialog (Zahodit → then, Zůstat → nic).
  // Nahrazuje dřívější window.confirm.
  function guardDirty(then: () => void) {
    if (!isDirty) {
      then();
      return;
    }
    pendingAction = then;
  }

  function discardPending() {
    const run = pendingAction;
    pendingAction = null;
    isDirty = false;
    run?.();
  }

  function stayPending() {
    pendingAction = null;
  }

  function handleClose(opts?: { force?: boolean }) {
    // force=true — přeskočí dirty kontrolu. Používá se po úspěšném save+closeForm,
    // kde FormEditor ví, že data jsou uložená, a nesmí se zobrazit confirm.
    if (opts?.force) {
      isDirty = false;
      onClose();
      return;
    }
    guardDirty(() => {
      isDirty = false;
      onClose();
    });
  }

  function handleSaved(record: Record<string, unknown>, editorInfo?: { closeOnCreate?: boolean }) {
    // Druhý argument informuje konzumenta (např. FormSubTable), zda má
    // formulář doc states a zda byl záznam nový. Formuláře bez doc states
    // mají jedinou akci Uložit (žádné přechody s close_form), takže subtable
    // je po Uložit zavře; nový záznam se zavírá i s doc states (Přidat).
    // Existující záznam s doc states zůstane otevřený — zavření řeší
    // close_form / onClose, stejně jako u hlavních modalů. currentDocStates
    // je v okamžiku save spolehlivě naplněný (onFormLoaded proběhl při loadu).
    // `recordId` (prop) zůstává null po celou dobu dialogu nového záznamu.
    // `closeOnCreate` = formulář se po tomto založení sám zavírá
    // (`close_on_create` definice, #199 U11) — viewer nový záznam vybere.
    onSaved?.(record, {
      hasDocStates: currentDocStates != null,
      wasNew: recordId == null,
      closeOnCreate: editorInfo?.closeOnCreate === true,
      hasSubtables: currentHasSubtables,
    });
    // Nezavíráme formulář zde — o zavření rozhoduje FormEditor sám
    // na základě closeForm flagu nebo akce uživatele
  }

  // ── Navigace Předchozí / Další ──────────────────────────────────────────────

  const showNav = $derived(!!navigation && navigation.index >= 0 && navigation.count > 0);
  const canPrev = $derived(showNav && (navigation?.index ?? 0) > 0);
  const canNext = $derived(showNav && (navigation?.index ?? 0) < (navigation?.count ?? 0) - 1);

  function goPrev() {
    if (!canPrev) return;
    guardDirty(() => navigation?.onPrev());
  }

  function goNext() {
    if (!canNext) return;
    guardDirty(() => navigation?.onNext());
  }

  // Fokus v textovém poli: na macOS Alt+šipka skáče po slovech a dotaz na
  // neuložené změny uprostřed psaní by rušil — tam klávesy nechytáme.
  function isTextEditing(el: Element | null): boolean {
    if (!el) return false;
    if (el instanceof HTMLTextAreaElement) return true;
    if ((el as HTMLElement).isContentEditable) return true;
    if (el instanceof HTMLInputElement) {
      return !['checkbox', 'radio', 'button', 'submit', 'reset', 'range', 'color', 'file'].includes(el.type);
    }
    return false;
  }

  // Alt+← / Alt+→ = Předchozí / Další. Volá Modal jen na vrcholu stacku.
  // preventDefault brání tomu, aby Alt+← udělalo „zpět" v historii prohlížeče.
  function handleKeydown(e: KeyboardEvent) {
    if (!showNav || !e.altKey || e.ctrlKey || e.metaKey || e.shiftKey) return;
    if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
    if (isTextEditing(document.activeElement)) return;
    e.preventDefault();
    if (e.key === 'ArrowLeft') goPrev();
    else goNext();
  }

  // Volá FormEditor po načtení / přepočtu formuláře. Aktualizuje header modalu.
  function handleFormLoaded(info: {
    title: string;
    docStates: Record<string, unknown> | null;
    headerInfo: HeaderInfo | null;
    hasSubtables?: boolean;
  }) {
    currentTitle = info.title;
    currentDocStates = info.docStates;
    currentHasSubtables = info.hasSubtables === true;
    savedHeaderInfo = info.headerInfo;
  }

  // Volá FormEditor při změně dirty stavu (po editaci polí nebo po načtení/uložení).
  function handleDirtyChange(dirty: boolean) {
    isDirty = dirty;
  }

  // Modal nesmí zůstat s prázdným titulem dokud se formDef nenačte. Pokud
  // server pošle strukturované header_info, jeho `title` má přednost před
  // generickým `currentTitle` (formDef.title — typicky „Osoba", „Faktura"…).
  const headerTitle = $derived(
    savedHeaderInfo?.title || currentTitle || t('common.loading')
  );

  // Spojený řádek info pro subtitle: „IČO 68253848 · Kód osoby TEST-0098".
  // Prázdný `label` znamená „jen hodnota bez prefixu" (např. „Přijatá faktura"
  // u dokladu — typ je samopopisný, žádný „Typ:" prefix tam nepatří).
  // Renderuje se jen pokud máme aspoň jednu položku info — jinak subtitle
  // snippet vrátí prázdno a Modal subtitle row je vidět jen kvůli badge (pokud je).
  const subtitleText = $derived(
    savedHeaderInfo && savedHeaderInfo.info.length > 0
      ? savedHeaderInfo.info.map(i => i.label ? `${i.label} ${i.value}` : i.value).join(' · ')
      : ''
  );

  // Subtitle row se renderuje, jen když máme strukturovanou hlavičku. Tím se
  // zachovává původní layout (badge vedle titulku, jednořádková hlavička) pro
  // formuláře bez `buildHeaderInfo()` override (typicky JSONC sub-formy).
  const hasHeaderInfo = $derived(savedHeaderInfo !== null);
  const hasSummary = $derived((savedHeaderInfo?.summary?.length ?? 0) > 0);
  const hasIcon = $derived(!!savedHeaderInfo?.icon);
</script>

{#snippet subtitleSnippet()}
  {#if subtitleText}
    {subtitleText}
  {/if}
{/snippet}

{#snippet iconSnippet()}
  {#if savedHeaderInfo?.icon}
    <Icon icon={resolveIcon(savedHeaderInfo.icon)} />
  {/if}
{/snippet}

{#snippet summarySnippet()}
  {#if savedHeaderInfo}
    {#each savedHeaderInfo.summary as item (item.label)}
      <span>{item.label}</span>
      <span>{item.value}</span>
    {/each}
  {/if}
{/snippet}

{#snippet headerExtraSnippet()}
  {#if currentDocStates}
    <FormStateBadge docStates={currentDocStates} />
  {/if}
{/snippet}

{#snippet headerNavSnippet()}
  {#if navigation}
    <Button
      icon={iconChevronLeft}
      iconOnly
      variant="ghost"
      label={t('form.navPrev')}
      disabled={!canPrev}
      onclick={goPrev}
      testid="form-nav-prev"
    />
    <span class="shpd-form-dialog__nav-pos" data-testid="form-nav-pos">
      {t('form.navPosition', { index: navigation.index + 1, count: navigation.count })}
    </span>
    <Button
      icon={iconChevronRight}
      iconOnly
      variant="ghost"
      label={t('form.navNext')}
      disabled={!canNext}
      onclick={goNext}
      testid="form-nav-next"
    />
  {/if}
{/snippet}

<!-- Sloupec náhledu přes celou výšku modalu (#209 D172): tatáž komponenta
     jako v detailu, křížek modalu v její liště. Kód zdrojové zprávy je tu
     jen text — odkaz by odešel z rozepsaného formuláře. -->
{#snippet previewSide(closeButton: Snippet)}
  <AttachmentPreviewColumn
    preview={previewInfo.preview}
    linkable={false}
    testid="form-preview"
    onHide={() => attachmentViewStore.toggleFormPreview()}
    headEnd={closeButton}
  />
{/snippet}

<svelte:window bind:innerWidth />

{#if open}
  <Modal
    title={headerTitle}
    open={true}
    onClose={handleClose}
    width={size.width}
    height={size.height}
    maxHeight={size.maxHeight}
    side={previewInfo.split ? previewSide : undefined}
    sideColumns={SIDE_COLUMNS}
    bind:cardWidth
    subtitle={hasHeaderInfo ? subtitleSnippet : undefined}
    iconSlot={hasIcon ? iconSnippet : undefined}
    summary={hasSummary ? summarySnippet : undefined}
    headerExtra={headerExtraSnippet}
    headerNav={showNav ? headerNavSnippet : undefined}
    onKeydown={handleKeydown}
    testid="form-dialog"
    flush
  >
    {#if notice}
      <div class="shpd-form-dialog__notice" role="status">{notice}</div>
    {/if}
    <FormEditor
      {table}
      {recordId}
      onClose={handleClose}
      onSaved={handleSaved}
      onFormLoaded={handleFormLoaded}
      onDirtyChange={handleDirtyChange}
      {defaultData}
      {readOnly}
      {onSaveAndContinue}
      {wide}
      {previewSource}
      onPreviewChange={handlePreviewChange}
    />
  </Modal>

  <ConfirmDialog
    open={pendingAction !== null}
    title={t('form.unsavedTitle')}
    message={t('form.unsavedChanges')}
    confirmLabel={t('form.unsavedDiscard')}
    cancelLabel={t('form.unsavedStay')}
    variant="danger"
    onConfirm={discardPending}
    onCancel={stayPending}
    testid="unsaved-dialog"
  />
{/if}

<style>
  .shpd-form-dialog__nav-pos {
    min-width: 3.5em;
    text-align: center;
  }

  /* Neutrální informační pruh nad formulářem — na rozdíl od červených
     validačních bannerů ve FormEditor nesignalizuje chybu. */
  .shpd-form-dialog__notice {
    padding: var(--shpd-space-sm) var(--shpd-space-md);
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-text-secondary);
    background: var(--shpd-color-bg);
    border-bottom: 1px solid var(--shpd-color-border);
  }
</style>
