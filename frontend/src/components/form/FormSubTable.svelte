<script>
  /**
   * Sub-tabulka ve formuláři (tab typu `subtable`) — issue #53, fáze 1.
   *
   * Sloupce i obsah buněk definuje server (`GET /_ui/form/{parentTable}/
   * subtable/{tabId}/{parentId}`, renderer na rodičovském formu — viz
   * docs/edit-forms.md kap. 15). Tvar `columns` je shodný s gridem
   * vieweru (`id`, `label`, `align`, `grow`, `width`), buňka je string nebo
   * `{text, class}` span; klient nezná FK, enumy ani formát částek.
   *
   * Režimy:
   *   - editovatelný rodič: Přidat vlevo v toolbaru, u řádku Upravit / Smazat
   *     (Smazat potvrzuje ConfirmDialog), dvojklik = Upravit;
   *   - `disabled` (rodič se právě ukládá / přepočítává): tytéž akce, jen
   *     dočasně vypnuté — ikony nepřeskakují na Zobrazit;
   *   - `readOnly` (rodič jen pro čtení): bez Přidat / Smazat, u řádku
   *     Zobrazit — dialog řádku se otevře s vypnutými poli, bez Uložit
   *     a přechodů (FormDialog `readOnly`);
   *   - `element.independent_rows` (`subtableTab(..., independentRows:)`):
   *     řádky žijí vlastním životem — bez Přidat / Smazat / přesunu vždy,
   *     ale dialog řádku se otevře plný i u read-only rodiče a řídí se
   *     stavy a zámkem vlastní tabulky (události majetku nad kartou
   *     ve stavu V pořádku).
   *
   * Klientský filtr nad tabulkou od 11 řádků (bez diakritiky, přes texty
   * všech buněk); serverové hledání zatím ne (tasks/TODO.md).
   *
   * Dialog řádku (fáze 2): nový záznam má Přidat (uloží a zavře) a Přidat
   * a pokračovat (uloží, reset na další nový); existující záznam listuje
   * šipkami ‹ › přes `navigation` (i v read-only režimu). Dialog řádku
   * formuláře s náhledem přílohy ukazuje přílohy rodiče (`previewSource`,
   * #209 D175) — řádky se opisují z PDF dokladu.
   *
   * Dvě linky (#209 D174, U6): když server pošle `title_column` (řádky
   * dokladu → popis) a sub-tabulka je užší než `SUBTABLE_STACK_BELOW`,
   * kreslí se každý záznam jako vlastní `<tbody>` se dvěma řádky — nahoře
   * pořadí, název přes celou šířku a akce, pod tím ostatní sloupce pod
   * hlavičkou se stejnými dvěma linkami. Rozhoduje šířka sub-tabulky, ne
   * okna (formulář s náhledem přílohy je úzký i na velkém monitoru);
   * rozdělení sloupců dávají čisté funkce `subtableStack.js`. Nad prahem
   * a bez `title_column` je tabulka na jedné lince jako dřív.
   *
   * Pořadí (fáze 3): když server pošle `order_column`, řádky mají šipky
   * ▲ ▼ → `POST …/move`, server skupinu přečísluje 1..N a prohodí sousedy;
   * poté jen refetch (mění se i sloupec #). Šipky chybí u read-only rodiče
   * a při zadaném textu filtru (soused ve filtru není soused v pořadí).
   *
   * Mazání: `POST …/delete` — endpoint formuláře, který řádek maže přes
   * TableGateway dětské tabulky (zámky, beforeDelete, afterDelete = přepočet
   * hlavičky dokladu), ne generické `DELETE /{table}/{id}` (#113 bod 2).
   * Po úspěchu refetch + `onChanged`, rodič si načte přepočtenou hlavičku.
   */
  import { get, post } from '../../api/client.js';
  import Button from '../ui/Button.svelte';
  import Input from '../ui/Input.svelte';
  import Notice from '../ui/Notice.svelte';
  import ConfirmDialog from '../ui/ConfirmDialog.svelte';
  import FormDialog from './FormDialog.svelte';
  import { iconAdd, iconEdit, iconDelete, iconPreview, iconMoveUp, iconMoveDown } from '../../icons.js';
  import { normalizeSpans } from '../viewer/viewerSpans.js';
  import SpanBadge from '../viewer/SpanBadge.svelte';
  import TableScroll from '../ui/TableScroll.svelte';
  import { foldDiacritics } from '../../utils/paletteMatch.js';
  import { isNarrowViewer } from '../../utils/viewerSplit.js';
  import { SUBTABLE_STACK_BELOW } from '../../stores/layout.svelte.js';
  import { stackColumns, hasBottomLine } from './subtableStack.js';
  import { t } from '../../i18n/index.js';
  import { translateError } from '../../i18n/errors.js';

  let {
    /** `tab.subtable` z FormDefinition: { table, foreign_key, form_id?, sort? }. */
    element,
    /** Id tabu — segment cesty endpointu. */
    tabId,
    /** Tabulka rodiče — segment cesty endpointu. */
    parentTable = null,
    parentId = null,
    disabled = false,
    readOnly = false,
    /** Po uložení / smazání řádku — rodič si přenačte odvozené hodnoty (součty). */
    onChanged,
    /** Zdroj náhledu přílohy rodiče `{table, id}` (#209 D175, U5), `null` =
     *  rodič náhled nemá. Dialog řádku ho dědí beze změny — i řádek řádku
     *  ukazuje přílohy dokladu. */
    previewSource = null,
  } = $props();

  const independentRows = $derived(!!element?.independent_rows);
  /** Seznam (Přidat / Smazat / přesun) je jen ke čtení. */
  const listReadOnly = $derived(readOnly || independentRows);
  /** Dialog řádku jen ke čtení — nezávislé řádky ho mají plný vždy. */
  const dialogReadOnly = $derived(readOnly && !independentRows);

  /** Filtr se zobrazí až nad tímto počtem řádků. */
  const FILTER_THRESHOLD = 10;

  let columns = $state([]);
  let rows = $state([]);
  // Pořadový sloupec z deklarace tabu (`subtableTab(..., orderColumn:)`);
  // null = tabulka pořadí neřeší, šipky se nerenderují.
  let orderColumn = $state(null);
  // Sloupec názvu řádku (`title_column`, #209 D174); null = vždy jedna linka.
  let titleColumn = $state(null);
  // Probíhá přesun — obě šipky vypnuté proti dvojkliku.
  let moving = $state(false);
  let loading = $state(false);
  let loadError = $state(null);
  let filter = $state('');

  // Dialog řádku (nový / úprava / prohlížení)
  let dialogOpen = $state(false);
  let editRecordId = $state(null);

  // Potvrzení smazání
  let deleteId = $state(null);
  let deleting = $state(false);

  async function fetchRows() {
    if (parentId == null || !parentTable || !tabId) return;
    loading = true;
    loadError = null;
    const res = await get(`/_ui/form/${parentTable}/subtable/${tabId}/${parentId}`);
    if (res?.success) {
      columns = res.data?.columns ?? [];
      rows = res.data?.rows ?? [];
      orderColumn = res.data?.order_column ?? null;
      titleColumn = res.data?.title_column ?? null;
    } else {
      loadError = res?.error ? translateError(res.error) : t('subtable.loadFailed');
    }
    loading = false;
  }

  // ── Filtr ──────────────────────────────────────────────────────────────────

  const filterVisible = $derived(rows.length > FILTER_THRESHOLD);

  function rowText(row) {
    const parts = [];
    for (const col of columns) {
      for (const span of normalizeSpans(row.cells?.[col.id]) ?? []) {
        if (span?.text) parts.push(span.text);
      }
    }
    return foldDiacritics(parts.join(' '));
  }

  const visibleRows = $derived.by(() => {
    const q = foldDiacritics(filter.trim());
    if (!filterVisible || q === '') return rows;
    return rows.filter(row => rowText(row).includes(q));
  });

  // Reset filtru při změně rodiče — jiný záznam, jiný seznam.
  $effect(() => {
    parentId;
    filter = '';
  });

  // ── Pořadí ─────────────────────────────────────────────────────────────────

  // Zadaný text filtru = zúžený seznam; přesun by prohazoval sousedy, které
  // uživatel nevidí vedle sebe. Prázdný filtr (jen zobrazené pole) nevadí.
  const filterActive = $derived(filterVisible && filter.trim() !== '');
  const canReorder = $derived(orderColumn != null && !listReadOnly && !filterActive);

  async function moveRow(id, direction) {
    if (!canReorder || disabled || moving) return;
    moving = true;
    const res = await post(`/_ui/form/${parentTable}/subtable/${tabId}/${parentId}/move`, { id, direction });
    moving = false;
    if (!res?.success) {
      loadError = res?.error ? translateError(res.error) : t('form.saveFailed');
      return;
    }
    // Refetch, ne lokální přeuspořádání: server přečísloval celou skupinu
    // a sloupec # by jinak ukazoval stará čísla. Řádky zůstávají zobrazené,
    // tabulka nebliká. Rodič se nepřenačítá — součty na pořadí nezávisí.
    await fetchRows();
  }

  // ── Sloupce ────────────────────────────────────────────────────────────────

  /**
   * Inline styl <col>: jen pro pevnou šířku — backend ji posílá v px
   * (kontrakt beze změny), do CSS jde v rem (px / 16, #133 D46). Rostoucí sloupec záměrně
   * BEZ `width: 100%` (vzor ViewerGrid): v auto layoutu se k procentuálnímu
   * sloupci přičtou pevné šířky ostatních a tabulka přeteče doprava přes
   * padding tabu — grid to maskuje vlastním scroll kontejnerem, formulář ne.
   * Zbytek šířky dostanou automatické sloupce úměrně obsahu; číselné sloupce
   * se smrsknou na obsah přes `--num` (width: 1% + nowrap), takže text
   * (popis) dostane prakticky všechno.
   */
  function colStyle(col) {
    if (col.width) return `width: ${col.width / 16}rem;`;
    return '';
  }

  // Šířka sloupce akcí v rem — se šipkami přesunu širší.
  const actionsWidth = $derived(canReorder ? 9.25 : 4.5);

  // ── Dvě linky (#209 D174, U6) ──────────────────────────────────────────────

  // Měří se šířka kořene sub-tabulky (vzor ViewerDetail): první měření
  // synchronně, aby se tabulka nenakreslila nejdřív na jedné lince, pak
  // ResizeObserver. Šířka 0 = skrytý tab — poslední známý stav zůstává.
  // Dvě linky mění jen vnitřek kořene, jeho šířku ne — na hraně nic nekmitá.
  let rootEl = $state(null);
  let narrow = $state(false);

  $effect(() => {
    const el = rootEl;
    if (el == null || typeof ResizeObserver === 'undefined') {
      narrow = false;
      return;
    }
    const measure = () => {
      const width = el.getBoundingClientRect().width;
      if (width <= 0) return;
      const rootFontSize = parseFloat(getComputedStyle(document.documentElement).fontSize);
      narrow = isNarrowViewer(width, SUBTABLE_STACK_BELOW, rootFontSize);
    };
    measure();
    const observer = new ResizeObserver(measure);
    observer.observe(el);
    return () => observer.disconnect();
  });

  /** Rozdělení sloupců pro dvě linky; null = server název řádku neposlal. */
  const stack = $derived(stackColumns(columns, titleColumn));
  const stacked = $derived(stack != null && narrow);

  function stateClass(row) {
    return row.stateStyle ? `docState_${row.stateStyle}` : '';
  }

  // ── Akce ───────────────────────────────────────────────────────────────────

  function handleAdd() {
    if (disabled || listReadOnly) return;
    editRecordId = null;
    dialogOpen = true;
  }

  /** Upravit / Zobrazit — dialog rozliší režim přes `dialogReadOnly`. */
  function openRow(id) {
    if (disabled && !dialogReadOnly) return;
    editRecordId = id;
    dialogOpen = true;
  }

  function requestDelete(id) {
    if (disabled || listReadOnly) return;
    deleteId = id;
  }

  async function confirmDelete() {
    if (deleteId == null || deleting) return;
    deleting = true;
    // Endpoint formuláře, ne generické DELETE /{table}/{id}: mazání jde přes
    // TableGateway dětské tabulky, takže se spustí afterDelete (přepočet
    // hlavičky dokladu) a zámky — viz docs/edit-forms.md kap. 15.6.
    const res = await post(`/_ui/form/${parentTable}/subtable/${tabId}/${parentId}/delete`, { id: deleteId });
    deleting = false;
    deleteId = null;
    if (!res?.success) {
      loadError = res?.error ? translateError(res.error) : t('form.saveFailed');
    }
    await fetchRows();
    onChanged?.();
  }

  function cancelDelete() {
    if (deleting) return;
    deleteId = null;
  }

  function handleDialogClose() {
    dialogOpen = false;
    editRecordId = null;
  }

  // onSaved se volá po každém uložení včetně přechodu stavu s close_form: 0
  // (např. "Opravit" 40 → 80). Modal proto NEzavíráme bezpodmínečně — to by
  // shazovalo formulář i při Opravit, což je špatně (viz hlavní modaly, kde
  // onSaved jen refetchuje). Zavíráme u formulářů BEZ doc states — ty mají
  // jedinou akci Uložit (žádné přechody), takže po Uložit nemá smysl zůstávat
  // otevřený (jinak by šel zavřít jen křížkem) — a u NOVÉHO záznamu vždy
  // (tlačítko Přidat = uložit a zavřít; Přidat a pokračovat jde jinou cestou,
  // viz handleSaveAndContinue). Existující záznam s doc states (Kontakty,
  // Adresy …) zůstane otevřený — zavření řeší close_form / onClose.
  // Uložení s varováním (#118 D19: neplatné PSČ nebo IBAN partnera) dialog
  // nezavře nikdy — žlutý banner je v něm a zavřením by zmizel neviděn;
  // uživatel ho zavře sám.
  async function handleDialogSaved(record, info) {
    const hasWarnings = Array.isArray(record?.warnings) && record.warnings.length > 0;
    if ((!info?.hasDocStates || info?.wasNew) && !hasWarnings) {
      dialogOpen = false;
      editRecordId = null;
    } else if (info?.wasNew && hasWarnings && record?.id != null) {
      // Dialog zůstává na právě uloženém řádku (ne na dalším novém), aby šlo
      // hodnotu z varování rovnou opravit.
      editRecordId = record.id;
    }
    await fetchRows();
    onChanged?.();
  }

  // Přidat a pokračovat: řádek je uložený, dialog zůstává otevřený na dalším
  // novém záznamu (reset řeší FormEditor). Jen refetch + rodič si přepočte
  // odvozené hodnoty.
  async function handleSaveAndContinue() {
    await fetchRows();
    onChanged?.();
  }

  // Navigace Předchozí / Další v dialogu řádku (fáze 2): index
  // v NEFILTROVANÉM seřazeném seznamu `rows` — filtr je jen pro tabulku,
  // listování jde přes všechny řádky rodiče. -1 = nový záznam → dialog šipky
  // nerenderuje. Změna editRecordId → FormDialog dostane nový recordId →
  // FormEditor formulář přenačte ($effect na recordId).
  const navigation = $derived.by(() => {
    const index = editRecordId == null ? -1 : rows.findIndex(r => r.id === editRecordId);
    const count = rows.length;
    return {
      index,
      count,
      onPrev: () => {
        if (index > 0) editRecordId = rows[index - 1].id;
      },
      onNext: () => {
        if (index >= 0 && index < count - 1) editRecordId = rows[index + 1].id;
      },
    };
  });

  // Načtení při změně rodiče / tabu. Závislosti jen na primitivech — po
  // tichém reloadu rodiče přijde nový objekt `element`, ale řádky jsme si
  // už načetli sami a druhý fetch je zbytečný.
  $effect(() => {
    const pid = parentId;
    const pt = parentTable;
    const tid = tabId;
    if (pid != null && pt && tid) fetchRows();
  });
</script>

{#snippet cell(row, col)}
  {#each normalizeSpans(row.cells?.[col.id]) ?? [] as span}
    {#if span.badge}
      <span class="shpd-form-subtable__badge"><SpanBadge style={span.badge} text={span.text} /></span>
    {:else}
      <span class={span.class ? `shpd-form-subtable__span--${span.class}` : ''}>{span.text}</span>
    {/if}
  {/each}
{/snippet}

{#snippet rowActions(row, i)}
  {#if canReorder}
    <Button
      icon={iconMoveUp}
      iconOnly
      size="sm"
      variant="ghost"
      label={t('subtable.moveUp')}
      disabled={disabled || moving || i === 0}
      onclick={() => moveRow(row.id, 'up')}
      testid="subtable-row-up"
    />
    <Button
      icon={iconMoveDown}
      iconOnly
      size="sm"
      variant="ghost"
      label={t('subtable.moveDown')}
      disabled={disabled || moving || i === visibleRows.length - 1}
      onclick={() => moveRow(row.id, 'down')}
      testid="subtable-row-down"
    />
  {/if}
  {#if dialogReadOnly}
    <Button
      icon={iconPreview}
      iconOnly
      size="sm"
      variant="ghost"
      label={t('common.view')}
      onclick={() => openRow(row.id)}
      testid="subtable-row-view"
    />
  {:else if independentRows}
    <Button
      icon={iconEdit}
      iconOnly
      size="sm"
      variant="ghost"
      label={t('common.open')}
      {disabled}
      onclick={() => openRow(row.id)}
      testid="subtable-row-edit"
    />
  {:else}
    <Button
      icon={iconEdit}
      iconOnly
      size="sm"
      variant="ghost"
      label={t('common.edit')}
      {disabled}
      onclick={() => openRow(row.id)}
      testid="subtable-row-edit"
    />
    <Button
      icon={iconDelete}
      iconOnly
      size="sm"
      variant="ghost"
      label={t('common.delete')}
      {disabled}
      onclick={() => requestDelete(row.id)}
      testid="subtable-row-delete"
    />
  {/if}
{/snippet}

<div class="shpd-form-subtable" data-testid="subtable" bind:this={rootEl}>
  {#if parentId == null}
    <div class="shpd-form-subtable__info">
      {t('subtable.saveFirst')}
    </div>
  {:else}
    <div class="shpd-form-subtable__toolbar">
      <div class="shpd-form-subtable__toolbar-left">
        {#if !listReadOnly}
          <Button
            label={t('common.add')}
            icon={iconAdd}
            variant="secondary"
            size="sm"
            onclick={handleAdd}
            {disabled}
            testid="subtable-add"
          />
        {/if}
      </div>
      {#if filterVisible}
        <div class="shpd-form-subtable__filter">
          <Input
            bind:value={filter}
            placeholder={t('subtable.filterPlaceholder')}
            testid="subtable-filter"
          />
        </div>
      {/if}
    </div>

    {#if loadError}
      <div class="shpd-form-subtable__notice"><Notice tone="danger">{loadError}</Notice></div>
    {/if}

    {#if loading && rows.length === 0}
      <div class="shpd-form-subtable__status">{t('common.loading')}</div>
    {:else if rows.length === 0}
      <div class="shpd-form-subtable__status">{t('common.empty')}</div>
    {:else if visibleRows.length === 0}
      <div class="shpd-form-subtable__status">{t('subtable.noMatch')}</div>
    {:else}
      <TableScroll fill>
        {#if stacked}
          <!-- Dvě linky (#209 D174): záznam = vlastní <tbody>, název nad
               ostatními sloupci; poslední sloupec dolní linky zabírá i místo
               pod akcemi. -->
          <table class="shpd-form-subtable__table shpd-form-subtable__table--stacked">
            <colgroup>
              <col style={colStyle(stack.first)} />
              {#each stack.rest as col (col.id)}
                <col />
              {/each}
              <col style="width: {actionsWidth}rem;" />
            </colgroup>
            <thead class="shpd-form-subtable__head">
              <tr>
                <th
                  class="shpd-form-subtable__th shpd-form-subtable__th--top"
                  class:shpd-form-subtable__th--num={stack.first.align === 'right'}
                >{stack.first.label}</th>
                <th
                  class="shpd-form-subtable__th shpd-form-subtable__th--top"
                  colspan={stack.rest.length}
                >{stack.title.label}</th>
                <th class="shpd-form-subtable__th shpd-form-subtable__th--top shpd-form-subtable__th--actions"></th>
              </tr>
              <tr>
                <th class="shpd-form-subtable__th shpd-form-subtable__th--bottom"></th>
                {#each stack.rest as col, c (col.id)}
                  <th
                    class="shpd-form-subtable__th shpd-form-subtable__th--bottom"
                    class:shpd-form-subtable__th--num={col.align === 'right'}
                    colspan={c === stack.rest.length - 1 ? 2 : undefined}
                  >{col.label}</th>
                {/each}
              </tr>
            </thead>
            {#each visibleRows as row, i (row.id)}
              <tbody
                class="shpd-form-subtable__record"
                data-testid="subtable-row"
                data-row-id={row.id}
                ondblclick={() => openRow(row.id)}
              >
                <tr class="shpd-form-subtable__line {stateClass(row)}">
                  <td
                    class="shpd-form-subtable__td"
                    class:shpd-form-subtable__td--num={stack.first.align === 'right'}
                  >
                    {@render cell(row, stack.first)}
                  </td>
                  <td class="shpd-form-subtable__td shpd-form-subtable__td--title" colspan={stack.rest.length}>
                    {@render cell(row, stack.title)}
                  </td>
                  <td class="shpd-form-subtable__td shpd-form-subtable__actions">
                    {@render rowActions(row, i)}
                  </td>
                </tr>
                {#if hasBottomLine(row, stack.rest)}
                  <tr class="shpd-form-subtable__line {stateClass(row)}">
                    <td class="shpd-form-subtable__td"></td>
                    {#each stack.rest as col, c (col.id)}
                      <td
                        class="shpd-form-subtable__td"
                        class:shpd-form-subtable__td--num={col.align === 'right'}
                        colspan={c === stack.rest.length - 1 ? 2 : undefined}
                      >
                        {@render cell(row, col)}
                      </td>
                    {/each}
                  </tr>
                {/if}
              </tbody>
            {/each}
          </table>
        {:else}
          <table class="shpd-form-subtable__table">
            <colgroup>
              {#each columns as col (col.id)}
                <col style={colStyle(col)} />
              {/each}
              <col style="width: {actionsWidth}rem;" />
            </colgroup>
            <thead>
              <tr>
                {#each columns as col (col.id)}
                  <th
                    class="shpd-form-subtable__th"
                    class:shpd-form-subtable__th--num={col.align === 'right'}
                  >{col.label}</th>
                {/each}
                <th class="shpd-form-subtable__th shpd-form-subtable__th--actions"></th>
              </tr>
            </thead>
            <tbody>
              {#each visibleRows as row, i (row.id)}
                <tr
                  class="shpd-form-subtable__tr {stateClass(row)}"
                  data-testid="subtable-row"
                  data-row-id={row.id}
                  ondblclick={() => openRow(row.id)}
                >
                  {#each columns as col (col.id)}
                    <td
                      class="shpd-form-subtable__td"
                      class:shpd-form-subtable__td--num={col.align === 'right'}
                    >
                      {@render cell(row, col)}
                    </td>
                  {/each}
                  <td class="shpd-form-subtable__td shpd-form-subtable__actions">
                    {@render rowActions(row, i)}
                  </td>
                </tr>
              {/each}
            </tbody>
          </table>
        {/if}
      </TableScroll>
    {/if}
  {/if}
</div>

<FormDialog
  table={element.table}
  recordId={editRecordId}
  open={dialogOpen}
  onClose={handleDialogClose}
  onSaved={handleDialogSaved}
  onSaveAndContinue={handleSaveAndContinue}
  {navigation}
  defaultData={{ [element.foreign_key]: parentId }}
  readOnly={dialogReadOnly}
  notice={dialogReadOnly ? t('subtable.readOnlyNotice') : null}
  {previewSource}
/>

<ConfirmDialog
  open={deleteId != null}
  title={t('subtable.deleteTitle')}
  message={t('subtable.confirmDelete')}
  confirmLabel={t('common.delete')}
  variant="danger"
  busy={deleting}
  onConfirm={confirmDelete}
  onCancel={cancelDelete}
/>

<style>
  /* Datová mřížka s držící hlavičkou (#133 D57): kořen je flex sloupec
     ve výšce oblasti tabu (řetěz výšky: FormEditor `__tab-content--grid`
     → FormTab `--grid` → kořen), toolbar a stavové texty drží svou výšku
     a tabulka v `TableScroll fill` roluje v obou osách ve svém obalu —
     tab ani modal nerolují. */
  .shpd-form-subtable {
    display: flex;
    flex-direction: column;
    flex: 1;
    min-height: 0;
    width: 100%;
  }

  .shpd-form-subtable__info,
  .shpd-form-subtable__status {
    padding: var(--shpd-space-lg);
    text-align: center;
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-sm);
  }

  .shpd-form-subtable__notice {
    flex: none;
    margin-bottom: var(--shpd-space-sm);
  }

  .shpd-form-subtable__toolbar {
    display: flex;
    flex: none;
    align-items: center;
    justify-content: space-between;
    gap: var(--shpd-space-sm);
    padding: var(--shpd-space-sm) 0;
  }

  .shpd-form-subtable__toolbar-left {
    display: flex;
    gap: var(--shpd-space-sm);
  }

  .shpd-form-subtable__filter {
    width: min(17.5rem, 50%);
  }

  /* Sticky hlavička (th níže) drží vůči obalu `TableScroll fill`.
     border-collapse: separate — s collapse by bordery sticky hlavičky
     odscrollovaly s obsahem (stejný důvod jako ViewerGrid). Barva textu
     na tabulce, ne na td — globální .docState_archive / .docState_trash
     na <tr> ji přebíjí (archiv i koš tlumeně `text-secondary`, #153 D101). */
  .shpd-form-subtable__table {
    width: 100%;
    border-collapse: separate;
    border-spacing: 0;
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-text);
  }

  .shpd-form-subtable__th {
    position: sticky;
    top: 0;
    z-index: 1;
    padding: var(--shpd-space-xs) var(--shpd-space-sm);
    text-align: left;
    font-weight: 600;
    color: var(--shpd-color-text-secondary);
    background: var(--shpd-color-bg);
    border-bottom: 2px solid var(--shpd-color-border);
    white-space: nowrap;
  }

  .shpd-form-subtable__td {
    padding: var(--shpd-space-xs) var(--shpd-space-sm);
    border-bottom: 1px solid var(--shpd-color-border);
    vertical-align: middle;
  }

  /* Číselné sloupce — zarovnání + tabular-nums, hlavička i buňky.
     width: 1% + nowrap = shrink-to-fit: sloupec je jen tak široký, jak
     nejdelší částka, zbytek šířky zůstane textovým sloupcům. */
  .shpd-form-subtable__th--num,
  .shpd-form-subtable__td--num {
    text-align: right;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
    width: 1%;
  }

  .shpd-form-subtable__tr:hover > .shpd-form-subtable__td {
    background: var(--shpd-color-bg-hover);
  }

  .shpd-form-subtable__actions {
    white-space: nowrap;
    text-align: right;
    padding-top: 0;
    padding-bottom: 0;
  }

  /* ── Dvě linky (#209 D174, U6) ──────────────────────────────────────────
     Úzká sub-tabulka s názvem řádku: záznam je vlastní <tbody> se dvěma
     řádky, hlavička má tytéž dvě linky. */

  /* Hlavička drží jako celek: sticky `th` po řádcích by oba řádky přilepilo
     na `top: 0` a druhý by překryl první. */
  .shpd-form-subtable__head {
    position: sticky;
    top: 0;
    z-index: 1;
  }

  .shpd-form-subtable__table--stacked .shpd-form-subtable__th {
    position: static;
  }

  /* Užší mezery mezi sloupci: na dolní lince je sedm čísel vedle sebe
     a ve sloupci polí o šířce `36rem` (nejužší rozdělený formulář) by se
     s mezerami jedné linky nevešla. Širší tabulka si zbytek rozdělí sama. */
  .shpd-form-subtable__table--stacked .shpd-form-subtable__th,
  .shpd-form-subtable__table--stacked .shpd-form-subtable__td {
    padding-left: var(--shpd-space-xs);
    padding-right: var(--shpd-space-xs);
  }

  /* Čára jen pod dolní linkou hlavičky i záznamu. */
  .shpd-form-subtable__table--stacked .shpd-form-subtable__th--top {
    padding-bottom: 0;
    border-bottom: none;
  }

  /* Popisky čísel se smí zalomit — sloupce jsou užší než jejich názvy. */
  .shpd-form-subtable__table--stacked .shpd-form-subtable__th--bottom {
    padding-top: 0;
    font-weight: 400;
    white-space: normal;
    vertical-align: bottom;
  }

  /* Číselné sloupce si šířku rozdělí (bez `width: 1%` jedné linky) — na
     dolní lince není textový sloupec, který by zbytek šířky zabral. */
  .shpd-form-subtable__table--stacked .shpd-form-subtable__th--num,
  .shpd-form-subtable__table--stacked .shpd-form-subtable__td--num {
    width: auto;
  }

  .shpd-form-subtable__line:not(:last-child) > .shpd-form-subtable__td {
    padding-bottom: 0;
    border-bottom: none;
  }

  .shpd-form-subtable__line + .shpd-form-subtable__line > .shpd-form-subtable__td {
    padding-top: 0;
  }

  /* Dlouhé slovo v názvu nesmí tabulku roztáhnout do strany. */
  .shpd-form-subtable__td--title {
    overflow-wrap: anywhere;
  }

  .shpd-form-subtable__record:hover > .shpd-form-subtable__line > .shpd-form-subtable__td {
    background: var(--shpd-color-bg-hover);
  }

  /* Styled span variants — stejný slovník jako ViewerGrid; `muted` navíc
     kurzívou (textový řádek dokladu). */
  /* Štítky v buňce (účely kontaktu) — mezera mezi pilulkami. */
  .shpd-form-subtable__badge { display: inline-block; margin: 0.0625rem var(--shpd-space-xs) 0.0625rem 0; }
  .shpd-form-subtable__span--amount  { font-variant-numeric: tabular-nums; font-weight: 600; }
  .shpd-form-subtable__span--muted   { color: var(--shpd-color-text-secondary); font-style: italic; }
  .shpd-form-subtable__span--bold    { font-weight: 600; }
  .shpd-form-subtable__span--primary { color: var(--shpd-color-primary-text); }
  /* Klidný tón (D99): tečka před textem, text barvou řádku. */
  .shpd-form-subtable__span--success::before {
    content: '';
    display: inline-block;
    width: 0.5rem;
    height: 0.5rem;
    margin-right: var(--shpd-space-xs);
    border-radius: 50%;
    vertical-align: middle;
    background: var(--shpd-color-success-mark);
  }
  .shpd-form-subtable__span--warning { color: var(--shpd-color-warning-text); }
  .shpd-form-subtable__span--danger  { color: var(--shpd-color-danger-text); }

  .shpd-form-subtable__td > span + span {
    margin-left: var(--shpd-space-xs);
  }
</style>
