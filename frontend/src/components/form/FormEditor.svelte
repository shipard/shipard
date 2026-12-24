<script>
  import { tick, untrack, getContext, setContext } from 'svelte';
  import { get, post, put } from '../../api/client.js';
  import FormTab from './FormTab.svelte';
  import AttachmentPanel from './AttachmentPanel.svelte';
  import { previewModel, previewState, formPreviewSource, wantsFormPreview } from '../viewer/detailPreview.js';
  import ViewToggle from '../ui/ViewToggle.svelte';
  import FormStateBar from './FormStateBar.svelte';
  import DocumentLockBanner from '../ui/DocumentLockBanner.svelte';
  import Notice from '../ui/Notice.svelte';
  import { t } from '../../i18n/index.js';
  import { translateError } from '../../i18n/errors.js';
  import { FORM_DATA_CONTEXT } from './formContext.js';
  import { multiLookupErrorColumn, joinFieldError, sameList } from '../../utils/multiLookup.js';
  import { mergeWarnings, closesAfterTransition, withWarnings } from '../../utils/formWarnings.js';
  import { uploadAttachment, notifyAttachmentChange } from '../../api/attachments.js';
  import { uploadPending } from '../../utils/pendingAttachments.js';
  import { noticeStore } from '../../stores/notice.svelte.js';
  import { attachmentViewStore } from '../../stores/attachmentView.svelte.js';

  let {
    table,
    recordId = null,
    onClose,
    onSaved,
    onFormLoaded,
    onDirtyChange,
    defaultData = {},
    /** Jen k prohlížení (řádek read-only rodiče ze sub-tabulky): všechna pole
     *  vypnutá, nikdy dirty, FormStateBar bez Uložit a přechodů. */
    readOnly = false,
    /** Nový sub-záznam: FormStateBar ukáže Přidat + Přidat a pokračovat.
     *  Volá se po uložení a resetu formuláře na další nový záznam. */
    onSaveAndContinue,
    /** Hostitel je dost široký na náhled přílohy vedle polí (#209 U3).
     *  Měří hostitel (FormDialog — šířku karty modalu), ne formulář:
     *  formulář je v rozděleném modalu jen levý sloupec. */
    wide = false,
    /** Zděděný zdroj náhledu `{table, id}` (#209 D175, U5): dialog řádku
     *  ukazuje přílohy záznamu, ze kterého byl otevřen. */
    previewSource = null,
    /** Stav náhledu pro hostitele: `{split, preview}` — náhled se má
     *  kreslit a co do něj patří. Sloupec náhledu kreslí hostitel (U1);
     *  velikost modalu na formuláři nezávisí (D178). */
    onPreviewChange,
  } = $props();

  // Kořenový element — fokus prvního pole po Přidat a pokračovat.
  let rootEl = $state(null);

  let formDef = $state(null);
  let formData = $state({});

  // Data formuláře pro potomky (formContext.js): vlastní živá data a context
  // formuláře, ze kterého byl tento otevřen (sub-tabulka řádků → hlavička).
  // getContext musí proběhnout PŘED setContext — jinak by formulář viděl
  // jako rodiče sám sebe.
  const parentFormContext = getContext(FORM_DATA_CONTEXT) ?? null;
  setContext(FORM_DATA_CONTEXT, {
    data: () => formData,
    parent: parentFormContext,
  });
  // Chyby vázané na konkrétní pole formuláře (column → hláška). Zobrazují se
  // vedle inputu, aktivují tabovou tečku a vykreslí se i v banneru s labelem.
  let fieldErrors = $state({});
  // Form-level chyby ze serveru (`_form`, neznámý/prázdný field). Nemají vazbu
  // na konkrétní pole — žijí jen v banneru nad tabbarem. {message, code}.
  let formErrors = $state([]);
  // Neblokující doporučení serveru z úspěšné save response (`warnings[]`,
  // docs/edit-forms.md § 8). Záznam JE uložený — banner jen upozorní, že
  // něco nesedí (např. rekapitulace DPH proti řádkům dokladu). Drží se do
  // dalšího pokusu o uložení, protože popisuje stav, který se právě uložil.
  let warnings = $state([]);
  // Map column → {id, primary, secondary} pre-resolved lookup popisů.
  // Při (re)loadu a po recalculate/save nahrazujeme celým státem ze serveru
  // (server vrací autoritativní obraz pro všechna lookup pole — chybějící klíč
  // znamená, že dané pole v `data` nemá hodnotu, tj. resolved má zmizet).
  // Výběr v LookupInput aktualizuje per-column přes handleResolveChange.
  let dataResolved = $state({});
  let activeTabId = $state(null);
  let saving = $state(false);
  let recalculating = $state(false);
  let loadError = $state(null);
  // currentId sleduje aktuální ID záznamu — může se změnit po uložení nového záznamu
  let currentId = $state(null);
  // Snapshot dat po posledním načtení/uložení — slouží k detekci dirty stavu
  let loadedDataSnapshot = $state(null);
  // Header info ze serveru — aktualizuje se jen v loadForm (z formDef.header_info),
  // NE v handleTrigger. Tím hlavička modalu odráží uložená data, ne neuložené změny.
  let savedHeaderInfo = $state(null);
  // Čekající přílohy nového záznamu (#199 D19): soubory vybrané na záložce
  // Přílohy dřív, než záznam existuje. Plní je AttachmentPanel přes
  // `bind:pending`, nahrává `uploadPendingAttachments()` hned po insertu.
  // Pole se nikdy nemění v místě — `File` je neměnný objekt a proxy Svelte
  // by mutaci pole nemusela dát vědět vazbě.
  let pendingAttachments = $state([]);
  const hasPendingAttachments = $derived(pendingAttachments.length > 0);

  const formTitle = $derived(
    currentId != null
      ? (formDef?.title ?? '')
      : (formDef?.title_new ?? t('form.titleNew'))
  );

  // Read-only = externí prop (prohlížení) NEBO read-only stav dokumentu.
  // isDisabled navíc zahrnuje probíhající save/recalculate — sub-tabulka
  // dostává obojí zvlášť, aby během ukládání rodiče nepřepínala Upravit/Smazat
  // na Zobrazit (jen je dočasně vypne).
  // Zámek záznamu (documentLockProviders, #55 D24): server ho posílá
  // v doc_states.lock a zároveň nastaví read_only — formulář je jen
  // k prohlížení a nad tab-contentem visí banner s důvody.
  const documentLock = $derived(formDef?.doc_states?.lock ?? null);
  const isReadOnly = $derived(readOnly || (formDef?.doc_states?.read_only ?? false) || (documentLock?.locked ?? false));
  const isDisabled = $derived(saving || recalculating || isReadOnly);

  // Sloupce editovatelné i v read-only stavu dokumentu
  // (doc_states.editable_columns ← TableForm::getReadOnlyEditableColumns):
  // jejich inputy zůstávají aktivní a Uložit pošle jen je. Externí prop
  // `readOnly` (prohlížení) je přebíjí; během save/recalculate se zamykají
  // jako ostatní.
  const readOnlyEditable = $derived(formDef?.doc_states?.editable_columns ?? []);
  const unlockedColumns = $derived(
    isReadOnly && !readOnly && !saving && !recalculating ? readOnlyEditable : [],
  );

  // Notifikuje rodiče (FormDialog) o aktuálním titulku a stavu — header modalu
  // tak může zobrazit titulek, FormStateBadge a subtitle z header_info.
  $effect(() => {
    if (formDef) {
      onFormLoaded?.({
        title: formTitle,
        docStates: formDef.doc_states ?? null,
        headerInfo: savedHeaderInfo,
        // Formulář má vlastní sub-tabulku — řádek, pod kterým se zakládají
        // další řádky (skupina → tlačítka), viz FormSubTable.
        hasSubtables: (formDef.tabs ?? []).some((tab) => tab.type === 'subtable'),
      });
    }
  });

  // Detekce dirty stavu — porovnání aktuálních dat se snapshotem po posledním
  // načtení / uložení. ReadOnly formuláře nikdy nejsou dirty (uživatel nemůže nic změnit).
  // Recalculate NEAKTUALIZUJE snapshot — přepočítaná data nejsou uložená v DB,
  // takže změna spuštěná triggerem zachová dirty stav (uživatel musí Uložit).
  const isDirty = $derived.by(() => {
    if (!loadedDataSnapshot) return false;
    if (isReadOnly) {
      // Read-only formulář je dirty jen v odemčených sloupcích.
      if (readOnly || readOnlyEditable.length === 0) return false;
      return !shallowEqual(pickColumns(formData, readOnlyEditable), pickColumns(loadedDataSnapshot, readOnlyEditable));
    }
    return !shallowEqual(formData, loadedDataSnapshot);
  });

  function pickColumns(data, columns) {
    const out = {};
    for (const c of columns) out[c] = data?.[c];
    return out;
  }

  // Propagace dirty stavu do rodiče (FormDialog) — používá se při pokusu o zavření.
  // Čekající přílohy se počítají taky (zavření by je zahodilo), ale jen
  // tady: `isDirty` samotné čte i reload po změně sub-tabulky a přechod
  // stavu, kde jde o neuložená pole.
  $effect(() => {
    onDirtyChange?.(isDirty || hasPendingAttachments);
  });

  function shallowEqual(a, b) {
    if (a === b) return true;
    if (!a || !b) return false;
    const keysA = Object.keys(a);
    const keysB = Object.keys(b);
    if (keysA.length !== keysB.length) return false;
    for (const k of keysA) {
      if (a[k] !== b[k]) {
        // Speciální případ: null vs '' z formuláře — nepovažujeme za změnu.
        // Server vrací null u nullable polí, formulář je interně reprezentuje jako ''.
        if ((a[k] == null || a[k] === '') && (b[k] == null || b[k] === '')) continue;
        // Seznamy (multilookup, multiselect) se porovnávají podle obsahu
        // a pořadí, ne podle reference — přepočet i každý výběr dávají nové pole.
        if (sameList(a[k], b[k]) === true) continue;
        return false;
      }
    }
    return true;
  }

  // ── Náhled přílohy vedle polí (#202 D165, #209 D171–D175) ──────────────────
  //
  // Náhled je pravý sloupec přes celou výšku modalu (D172) — formulář je
  // v rozděleném modalu jen levý sloupec, takže sloupec náhledu nekreslí
  // a svou šířku neměří: měřit sebe by rozdělení samo zrušilo (formulář se
  // rozdělením zúží pod práh, U3). Šířku hlásí hostitel propem `wide`
  // a formulář mu zpět hlásí stav náhledu (`onPreviewChange`). Tady zůstává
  // logika: zdroj náhledu, načtení skupin příloh, jejich obnova a volba
  // Skrýt / Zobrazit náhled.

  // Zdroj náhledu — záznam, jehož přílohy se ukazují: zděděný od rodiče
  // (dialog řádku, U5), jinak vlastní existující záznam formuláře s
  // povoleným náhledem. Tentýž zdroj dostávají dialogy řádků sub-tabulek.
  let source = $derived(formPreviewSource(formDef, table, currentId, previewSource));

  // Skupiny příloh zdroje ze serveru (#202 U8) — tytéž jako v detailu,
  // včetně příloh zdrojové zprávy u dokladu z pošty. Formulář se ptá, jen
  // když zdroj má a hostitel je dost široký.
  let attachmentGroups = $state([]);
  // Pořadí dotazů: odpověď staršího dotazu (jiný záznam, mezitím obnova)
  // se zahodí.
  let previewRequest = 0;

  async function loadAttachmentGroups(tbl, id) {
    const request = ++previewRequest;
    let groups = [];
    try {
      const res = await get(`/_ui/form/${tbl}/attachment-preview/${id}`);
      if (res?.success) groups = res.data?.groups ?? [];
    } catch {
      // Chyba načtení = formulář bez panelu, bez hlášky.
    }
    if (request === previewRequest) attachmentGroups = groups;
  }

  // Klíč zdroje, pro který se má náhled načíst; `null` = nenačítat.
  // Derivace nad primitivem: přepočet formuláře mění `formDef` (a s ním
  // objekt zdroje) celý, ale dotaz na přílohy se kvůli tomu neopakuje.
  // Dialog řádku má při listování ‹ › zdroj pořád stejný — náhled drží.
  let previewKey = $derived(wantsFormPreview(source, wide) ? `${source.table}:${source.id}` : null);

  $effect(() => {
    const key = previewKey;
    untrack(() => {
      // Jiný zdroj, nový záznam nebo zúžení: staré skupiny pryč hned —
      // žádné PDF cizího záznamu, ani na okamžik.
      previewRequest++;
      attachmentGroups = [];
      if (key !== null) loadAttachmentGroups(source.table, source.id);
    });
  });

  // Tab Přílohy nahlásil změnu (nahrání, smazání, přejmenování): skupiny
  // se obnoví potichu — dosavadní náhled zůstává, dokud nepřijdou nové.
  function handleAttachmentsChanged() {
    if (previewKey !== null) loadAttachmentGroups(source.table, source.id);
  }

  let preview = $derived(previewModel(attachmentGroups));
  // Skrytý náhled (U12) = formulář jako bez rozdělení. Volba je vlastní
  // formuláři, oddělená od detailu záznamu (U14), a společná s dialogy
  // řádků (#209 U5). „Zobrazit náhled“ je pak v liště tabu Přílohy,
  // u formuláře bez něj (Odeslaná pošta, dialog řádku) nad obsahem (U13).
  let previewMode = $derived(previewState(wide, preview, attachmentViewStore.formPreviewHidden));
  let split = $derived(previewMode.split);
  let offerPreview = $derived(previewMode.offer);
  let hasAttachmentsTab = $derived((formDef?.tabs ?? []).some((tab) => tab.type === 'attachments'));

  // Stav náhledu pro hostitele: má se modal rozdělit a co je ve sloupci.
  // Velikost modalu na formuláři nezávisí (D178 — jen okno), proto hostitel
  // nedostává nic o zdroji náhledu: efekt čte jen `split` a `preview`
  // a při listování řádky ‹ › (nový objekt zdroje, tentýž záznam) ani při
  // přepočtu formuláře se nespouští.
  $effect(() => {
    onPreviewChange?.({ split, preview });
  });

  // ── Load ────────────────────────────────────────────────────────────────────

  // `keepTab`: po tichém reloadu (změna řádku sub-tabulky) zůstat na aktivním
  // tabu — jinak by každé přidání řádku vrátilo uživatele na první tab.
  async function loadForm(tbl, id, { keepTab = false } = {}) {
    loadError = null;
    let path = id != null
      ? `/_ui/form/${tbl}/meta/${id}`
      : `/_ui/form/${tbl}/meta`;
    // For new records propagate defaultData (e.g. doc_type from a per-type
    // viewer) to the server so server-side form code can compute coherent
    // initial values (e.g. pre-select a matching number_series).
    if (id == null && defaultData && Object.keys(defaultData).length > 0) {
      const qs = new URLSearchParams();
      for (const [k, v] of Object.entries(defaultData)) {
        if (v == null) continue;
        // Vnořené hodnoty (řádky sub-tabulek — adresy osoby z kontroly
        // návrhu) zůstávají jen na klientovi ve formData a server je dostane
        // až v těle save (#103 D99); String(objekt) by dal "[object Object]".
        if (typeof v === 'object') continue;
        qs.append(`defaults[${k}]`, String(v));
      }
      const query = qs.toString();
      if (query) path += `?${query}`;
    }
    const res = await get(path);
    if (!res?.success) {
      loadError = res?.error ? translateError(res.error) : t('form.loadFailed');
      return;
    }
    formDef = res.data.formDefinition;
    // Header info ze serveru — null pro nový záznam, pro existující záznam
    // se aktualizuje (přepíše předchozí hodnotu) i po save → reload cyklu.
    savedHeaderInfo = formDef.header_info ?? null;
    // Sestav výchozí data: nejdřív prázdné stringy pro všechna pole,
    // pak přepiš skuteČnými daty ze serveru (včetně defaultů pro nový záznam)
    const defaults = buildDefaultData(res.data.formDefinition);
    formData = res.data.data ? { ...defaults, ...res.data.data } : defaults;
    // Pre-resolvované lookup hodnoty — server posílá map column → {id, primary, secondary}.
    // Při (re)loadu nahrazujeme celé, aby se zbavily starých keší pro pole,
    // která už nejsou v aktuálním FormDef.
    dataResolved = res.data.dataResolved ?? {};
    // Snapshot dat — po načtení formulář není dirty
    loadedDataSnapshot = { ...formData };
    const tabIds = formDef.tabs.map(t => t.id);
    if (!keepTab || !tabIds.includes(activeTabId)) {
      activeTabId = formDef.tabs[0]?.id ?? null;
    }
  }

  // Sub-tabulka nahlásila změnu řádku (přidání / úprava / smazání). Server
  // mohl přepočítat odvozené hodnoty rodiče (součty dokladu v
  // DocRowsDocument::recomputeHeader), které formulář drží v formData
  // a header_info — přenačteme je. Jen když rodič nemá neuložené změny:
  // reload by je zahodil; při dirty stavu se hodnoty obnoví po Uložit.
  async function handleSubtableChanged() {
    if (currentId == null || isDirty || saving || recalculating) return;
    await loadForm(table, currentId, { keepTab: true });
  }

  function buildDefaultData(def) {
    const data = { ...defaultData };
    for (const tab of def.tabs ?? []) {
      for (const el of tabFields(tab)) {
        if (el.column && !(el.column in data)) {
          data[el.column] = '';
        }
      }
    }
    return data;
  }

  // Klíč načtení jako odvozené hodnoty: efekt se pustí znovu jen při změně
  // hodnoty. Čtení propů napřímo by ho pustilo i při nové identitě objektu,
  // ze kterého rodič prop počítá (`table={element.table}` v dialogu řádku —
  // rodičovský formulář se po změně řádku přenačte a dostane novou definici):
  // otevřený dialog řádku by se načetl znovu, vrátil se na první tab
  // a vnořený dialog jeho vlastní sub-tabulky by zanikl (#222).
  const loadTable = $derived(table);
  const loadRecordId = $derived(recordId);

  $effect(() => {
    const tbl = loadTable;
    const id = loadRecordId;
    // Re-load jen na změnu (table, recordId). `untrack` zabraňuje tomu,
    // aby reaktivní reads uvnitř `loadForm` (typicky prop `defaultData`,
    // čtený synchronně před prvním `await`) přidaly do efektu skryté
    // závislosti. Bez `untrack` save nového záznamu způsobí race condition:
    // rodič po `onSaved` typicky resetuje `formDefaultData`, což spustí
    // re-run efektu, ten currentId přepíše zpět na recordId (null) a
    // souběžný `loadForm(table, null)` přepíše data uloženého záznamu
    // prázdným formulářem. Viz docs/edit-forms.md sekce 19.
    untrack(() => {
      // Jiný záznam: fronta příloh patřila tomu předchozímu.
      if (pendingAttachments.length > 0) pendingAttachments = [];
      currentId = id;
      loadForm(tbl, id);
    });
  });

  // ── Recalculate ─────────────────────────────────────────────────────────────

  async function handleTrigger(columnId) {
    recalculating = true;
    const res = await post(`/_ui/form/${table}/recalculate`, {
      id: currentId ?? null,
      changedColumn: columnId,
      data: sanitizeFormData(formData),
    });
    if (res?.success) {
      formDef = res.data.formDefinition;
      // Stejně jako v loadForm: nejdřív prázdné hodnoty pro všechna pole nové
      // FormDefinition, pak data ze serveru. Recalculate může layout rozšířit
      // o pole, která v datech nejsou (změna pohybu řádku přidá saldo identitu
      // VS/SS/KS/splatnost) — `bind:value={formData[col]}` na undefined
      // shodí Svelte (props_invalid_value: komponenta má fallback hodnotu)
      // a zbytek formuláře zůstane neaktivní.
      formData = { ...buildDefaultData(formDef), ...res.data.data };
      // dataResolved nahradíme celý — server vrací autoritativní mapu pro všechna
      // lookup pole v aktuálním form-state. Klíče chybějící v response znamenají,
      // že dané pole je null (nebo lookup neresolvoval) — display popis musí
      // zmizet, jinak by zelo cascade reset (změna partnera vynuluje
      // partner_address) přežilo staromu displej v UI.
      dataResolved = res.data.dataResolved ?? {};
      // Snapshot se NEAKTUALIZUJE — recalculate neukládá do DB, takže přepočítaná data
      // jsou stále neuložená změna. Dirty stav zůstává true a uživatel musí explicitně Uložit.
      const tabIds = formDef.tabs.map(t => t.id);
      if (!tabIds.includes(activeTabId)) activeTabId = tabIds[0] ?? null;
    }
    recalculating = false;
  }

  // Lookup výběr / clear v `LookupInput` propaguje sem přes callback. Aktualizujeme
  // per-column keš dataResolved — během editace bez recalculate je tohle jediný
  // zdroj změn; následný recalculate / save pak keš přepne na serverový stav.
  function handleResolveChange(column, resolvedItem) {
    if (!column) return;
    if (resolvedItem === null) {
      const next = { ...dataResolved };
      delete next[column];
      dataResolved = next;
    } else {
      dataResolved = { ...dataResolved, [column]: resolvedItem };
    }
  }

  // ── Save ────────────────────────────────────────────────────────────────────

  // Payload pro uložení záznamu. Read-only dokument (stav s `readOnly`)
  // s odemčenými sloupci: server pustí jen je (422 DOCUMENT_READONLY jinak),
  // takže se posílají samotné. Sdílí Uložit i přechod stavu.
  function savePayload() {
    return currentId != null && isReadOnly && readOnlyEditable.length > 0
      ? pickColumns(sanitizeFormData(formData), readOnlyEditable)
      : sanitizeFormData(formData);
  }

  // Uloží formulář (POST nový / PUT existující). Vrátí záznam ze serveru,
  // nebo null — validační i ostatní chyby zobrazí sám. Sdílené pro Uložit
  // a Přidat a pokračovat; liší se jen tím, co po uložení následuje.
  async function saveRecord() {
    clearValidationErrors();
    loadError = null;
    const isNew = currentId == null;
    const payload = savePayload();
    const res = isNew
      ? await post(`/_ui/form/${table}/save`, payload)
      : await put(`/_ui/form/${table}/save/${currentId}`, payload);

    if (res?.success) {
      captureWarnings(res.data);
      return res.data ?? {};
    }
    if (res?.error?.code === 'VALIDATION_ERROR' && res?.error?.details) {
      applyValidationErrors(res.error.details);
    } else {
      loadError = res?.error ? translateError(res.error) : t('form.saveFailed');
    }
    return null;
  }

  // Nahraje čekající přílohy k právě založenému záznamu (#199 D19). Volá se
  // po každém úspěšném insertu a PŘED `onSaved()` — formulář se zavře nebo
  // znovu načte, až když jsou soubory na serveru.
  //
  // - `newId` je id z odpovědi uložení: prop `recordId` zůstává `null`
  //   a `currentId` se nastavuje až po nahrání, takže se mezitím nespustí
  //   druhý `loadForm` (docs/edit-forms.md kap. 19).
  // - Nikdy nevyhodí výjimku. Soubor, který se nenahrál, záznam nevrací —
  //   ten už existuje — a hláška ho vyjmenuje.
  async function uploadPendingAttachments(newId) {
    const files = pendingAttachments;
    if (newId == null || files.length === 0) return;
    const tab = (formDef?.tabs ?? []).find((item) => item.type === 'attachments');
    if (!tab) return;

    const result = await uploadPending(files, (file) => uploadAttachment(tab.table_id, newId, file));
    pendingAttachments = [];
    if (result.uploaded > 0) notifyAttachmentChange(tab.change_endpoint, newId);
    if (result.failed.length > 0) {
      noticeStore.show(
        t('attachments.pendingFailed', { names: result.failed.join(', ') }),
        { level: 'warning', timeoutMs: 15000 },
      );
    }
  }

  async function handleSave() {
    saving = true;
    // Props po `onSaved()` nečíst: rodič v callbacku může dialog zavřít
    // (kontrola návrhu → `useExisting`) a gettery props už nemají nad čím
    // běžet (#103 D101, TypeError „reading 'table'“).
    const tbl = table;
    const isNew = currentId == null;
    // Formulář, který se po založení zavírá (`close_on_create`, #199 U11).
    // Čte se před uložením — po něm už může být definice jiná.
    const closeOnCreate = isNew && formDef?.close_on_create === true;
    const record = await saveRecord();
    if (record !== null) {
      if (isNew) await uploadPendingAttachments(record.id);
      // S varováním zůstává formulář otevřený, aby ho uživatel viděl —
      // stejně jako přechod s `closeForm` (#180 D1).
      if (closeOnCreate && closesAfterTransition(true, record.warnings)) {
        onSaved?.(record, { closeOnCreate: true });
        // Zavření obejde dirty check — data byla právě uložena.
        onClose?.({ force: true });
        saving = false;
        return;
      }
      onSaved?.(record);
      currentId = record.id ?? currentId;
      await loadForm(tbl, currentId);  // Reload bez zavření
    }
    saving = false;
  }

  // Přidat a pokračovat (nový sub-záznam): uložit → reset na další nový záznam
  // se stejnými defaultData (FK rodiče) → fokus do prvního pole. Záměrně
  // NEjde přes onSaved — FormSubTable by dialog zavřel; místo toho
  // onSaveAndContinue (subtable si jen přenačte řádky). Při chybě uložení
  // zůstává formulář s chybami, nic se neresetuje.
  async function handleSaveAndContinue() {
    saving = true;
    const isNew = currentId == null;
    const record = await saveRecord();
    if (record !== null) {
      // Fronta patří právě založenému záznamu; další nový začíná s prázdnou.
      if (isNew) await uploadPendingAttachments(record.id);
      await resetToNew();
      onSaveAndContinue?.(record);
    }
    saving = false;
  }

  // Nový prázdný záznam: meta pro nový záznam (defaultData → server-side
  // defaulty), nový snapshot (formulář není dirty), titulek title_new.
  async function resetToNew() {
    currentId = null;
    await loadForm(table, null);
    await tick();
    focusFirstField();
  }

  // První editovatelné pole aktivního tabu. Lookup pole se přeskočí — jeho
  // input otevírá dropdown už při fokusu (LookupInput.handleFocus) a po
  // každém uložení by vyskočilo vyhledávání.
  function focusFirstField() {
    if (!rootEl) return;
    const candidates = rootEl.querySelectorAll(
      '.shpd-form-editor__tab-content:not([hidden]) input:not([disabled]):not([type="hidden"]),'
      + ' .shpd-form-editor__tab-content:not([hidden]) select:not([disabled]),'
      + ' .shpd-form-editor__tab-content:not([hidden]) textarea:not([disabled])',
    );
    for (const el of candidates) {
      if (el.closest('.shpd-lookup')) continue;
      el.focus();
      return;
    }
  }

  // ── Doc state transition ────────────────────────────────────────────────────

  async function handleTransition(targetState, closeForm = false) {
    saving = true;
    clearValidationErrors();
    loadError = null;
    const tbl = table; // po `onSaved()` props nečíst (#103 D101, viz handleSave)

    if (currentId == null) {
      // Nový záznam: ulož celý formulář s požadovaným stavem
      const data = { ...sanitizeFormData(formData), docState: targetState };
      const res = await post(`/_ui/form/${tbl}/save`, data);
      if (res?.success) {
        await uploadPendingAttachments(res.data?.id);
        await finishTransition(tbl, res.data, mergeWarnings(res.data?.warnings), closeForm);
      } else if (res?.error?.code === 'VALIDATION_ERROR' && res?.error?.details) {
        applyValidationErrors(res.error.details);
      } else {
        loadError = res?.error ? translateError(res.error) : t('form.saveFailed');
      }
    } else {
      // Existující záznam: nejdřív ulož data, pak přechod stavu. V read-only
      // stavu (typicky Opravit ze stavu V pořádku) by celý formulář server
      // odmítl 422 DOCUMENT_READONLY — ukládají se jen odemčené sloupce,
      // a to jen když se změnily; jinak se rovnou přechází.
      // Varování z uložení dat se nezahazují — po přechodu se sloučí
      // s varováními přechodu (#180 D2).
      let saveWarnings = [];
      if (!isReadOnly || isDirty) {
        const saveRes = await put(`/_ui/form/${tbl}/save/${currentId}`, savePayload());
        if (saveRes?.success) {
          saveWarnings = saveRes.data?.warnings;
        } else {
          if (saveRes?.error?.code === 'VALIDATION_ERROR' && saveRes?.error?.details) {
            applyValidationErrors(saveRes.error.details);
          } else {
            loadError = saveRes?.error ? translateError(saveRes.error) : t('form.saveFailed');
          }
          saving = false;
          return;
        }
      }
      // Přechod stavu (DRUHÝ PUT). Dřív tahle větev rozbalování `error.details`
      // přeskakovala — validace naostro (newState !== oldState) tak skončila jen
      // generickým „Validace selhala". Teď používá stejný helper jako ostatní větve.
      const res = await put(`/_ui/form/${tbl}/save/${currentId}`, { docState: targetState });
      if (res?.success) {
        await finishTransition(tbl, res.data, mergeWarnings(saveWarnings, res.data?.warnings), closeForm);
      } else if (res?.error?.code === 'VALIDATION_ERROR' && res?.error?.details) {
        applyValidationErrors(res.error.details);
      } else {
        loadError = res?.error ? translateError(res.error) : t('form.transitionFailed');
      }
    }

    saving = false;
  }

  // Závěr úspěšného přechodu stavu, společný novému i existujícímu záznamu.
  // `merged` jsou varování všech odpovědí přechodu (#180 D2); rodič je dostane
  // v záznamu, aby se podle nich mohl rozhodnout (FormSubTable nechá dialog
  // otevřený). Přechod s `closeForm` formulář zavře jen bez varování (D1) —
  // s varováním zůstane otevřený v novém stavu a banner přežije načtení
  // (`loadForm()` varování nemaže); uživatel zavře sám.
  async function finishTransition(tbl, record, merged, closeForm) {
    warnings = merged;
    onSaved?.(withWarnings(record, merged));
    if (closesAfterTransition(closeForm, merged)) {
      // Zavření obejde dirty check — data byla právě uložena. Bypass je nutný,
      // protože Svelte 5 reaktivita je asynchronní a FormDialog ještě nevidí
      // aktualizovaný isDirty stav.
      onClose?.({ force: true });
      return;
    }
    // Nový záznam potřebuje id z odpovědi dřív, než se načte — jinak by se
    // načetl prázdný nový formulář. Po načtení formulář není dirty.
    currentId = record?.id ?? currentId;
    await loadForm(tbl, currentId);
  }

  // ── Tab error detection ─────────────────────────────────────────────────────

  // Form-level chyby, jejichž `field` odpovídá id nějakého tabu (typicky
  // subtable tab — např. `rows` → tab „Řádky"). Nemají column, ale patří
  // konkrétnímu tabu, takže ten tab zbarví tečkou i aktivují switchToErrorTab.
  function errorTabIds() {
    const tabIds = new Set((formDef?.tabs ?? []).map(t => t.id));
    const out = new Set();
    for (const err of formErrors) {
      if (err.field && tabIds.has(err.field)) out.add(err.field);
    }
    return out;
  }

  function tabHasError(tabId) {
    if (errorTabIds().has(tabId)) return true;
    const errCols = new Set(Object.keys(fieldErrors));
    if (errCols.size === 0) return false;
    const tab = formDef?.tabs?.find(t => t.id === tabId);
    if (!tab) return false;
    return tabFields(tab).some(el => el.column && errCols.has(el.column));
  }

  // Přepne na první tab (v pořadí tabů), který obsahuje field chybu NEBO
  // tab-level chybu (errorTabIds). Čte error state přímo — volá se až po jejich
  // nastavení v applyValidationErrors.
  function switchToErrorTab() {
    const colToTab = {};
    for (const tab of formDef?.tabs ?? []) {
      for (const el of tabFields(tab)) {
        if (el.column) colToTab[el.column] = tab.id;
      }
    }
    const fieldCols = Object.keys(fieldErrors);
    const tabIdsWithError = errorTabIds();
    for (const tab of formDef?.tabs ?? []) {
      if (tabIdsWithError.has(tab.id)) { activeTabId = tab.id; return; }
      if (fieldCols.some(col => colToTab[col] === tab.id)) { activeTabId = tab.id; return; }
    }
  }

  /**
   * Vrátí ploché pole field-elements pro daný tab (rozbalí inline groups).
   * Pro non-fields taby (subtable/attachments) vrací prázdné pole.
   */
  function tabFields(tab) {
    if (!tab || tab.type === 'subtable' || tab.type === 'attachments') return [];
    const out = [];
    for (const section of tab.sections ?? []) {
      for (const column of section.columns ?? []) {
        for (const el of column.elements ?? []) {
          if (el.type === 'inline') {
            for (const inner of el.elements ?? []) out.push(inner);
          } else {
            out.push(el);
          }
        }
      }
    }
    return out;
  }

  // Sestaví mapu column → element pro všechna pole ve všech tabech
  function buildElementMap() {
    const map = {};
    for (const tab of formDef?.tabs ?? []) {
      for (const el of tabFields(tab)) {
        if (el.column) map[el.column] = el;
      }
    }
    return map;
  }

  // ── Validation errors ─────────────────────────────────────────────────────

  /**
   * Rozbalí `error.details` z VALIDATION_ERROR response do field-level a
   * form-level chyb. Field je „field-level" jen pokud odpovídá nějakému
   * sloupci ve formuláři (přes buildElementMap). Vše ostatní (`_form`, `rows`,
   * prázdný field, neznámý sloupec) jde do formErrors. Čistá funkce — vrací
   * objekt, nesahá na state (testovatelná samostatně).
   *
   * Prvek `multilookup` (#176 D5) sbírá i chyby řádků své child tabulky
   * (`places.1.place` → pole `places`); víc zpráv jednoho pole se spojí.
   */
  function extractValidationErrors(details) {
    const elMap = buildElementMap();
    const fieldErrs = {};
    const formErrs = [];
    for (const d of details ?? []) {
      const multiLookupColumn = multiLookupErrorColumn(d.field, elMap);
      if (multiLookupColumn !== null) {
        fieldErrs[multiLookupColumn] = joinFieldError(fieldErrs[multiLookupColumn], d.message);
      } else if (d.field && elMap[d.field]) {
        fieldErrs[d.field] = d.message;
      } else {
        // `field` zachováváme — form-level chyba, jejíž field odpovídá id tabu
        // (typicky subtable, např. `rows`), zbarví ten tab (viz errorTabIds).
        formErrs.push({ message: d.message ?? '', code: d.code ?? '', field: d.field ?? '' });
      }
    }
    return { fieldErrors: fieldErrs, formErrors: formErrs };
  }

  // Nastaví oba error state ze serverové odpovědi a přepne na tab s field chybou.
  // Sdílí ho všechny save/transition větve — jediné místo, kde se details rozbaluje.
  function applyValidationErrors(details) {
    const extracted = extractValidationErrors(details);
    fieldErrors = extracted.fieldErrors;
    formErrors = extracted.formErrors;
    switchToErrorTab();
  }

  // Vyčistí validační state — volá se na začátku každého save/transition
  // pokusu. Warningy patří k předchozímu uložení, takže padají taky.
  function clearValidationErrors() {
    fieldErrors = {};
    formErrors = [];
    warnings = [];
  }

  // Warningy z úspěšné odpovědi (uložení i přechod stavu). Klíč v odpovědi
  // chybí, když žádné nejsou.
  function captureWarnings(data) {
    warnings = Array.isArray(data?.warnings) ? data.warnings : [];
  }

  // Položky banneru warningů: field odpovídající sloupci formuláře dostane
  // label pole, ostatní (`_form`, id tabu jako `rows`) jdou holé — stejná
  // logika jako u chyb.
  function warningEntriesForBanner() {
    const elMap = buildElementMap();
    return warnings.map(w => {
      const el = w.field ? elMap[w.field] : null;
      return { label: el?.label ?? null, message: w.message ?? '' };
    });
  }

  // Sestaví field-level položky banneru s labelem pole (fallback na column).
  function fieldEntriesForBanner() {
    const elMap = buildElementMap();
    const out = [];
    for (const [column, message] of Object.entries(fieldErrors)) {
      const el = elMap[column];
      const label = el?.label ?? column;
      out.push({ column, label, message });
    }
    return out;
  }

  // Sanitizuje data před odesláním:
  // - prázdný string → null pro non-varchar typy (date, number...)
  // - prázdný string → null pro nullable varchar pole
  // - string → number pro select s numerickými options
  function sanitizeFormData(data) {
    const elMap = buildElementMap();
    const result = {};
    for (const [key, value] of Object.entries(data)) {
      const el = elMap[key];
      if (el === undefined) {
        result[key] = value;
        continue;
      }
      // Select s numerickými options: převeď string na number
      if (el.type === 'select' && value !== null && value !== '') {
        const firstOpt = el.options?.[0];
        if (firstOpt && typeof firstOpt.value === 'number') {
          result[key] = Number(value);
          continue;
        }
      }
      // Prázdný string: pro non-text input_type a pro nullable pole → null
      if (value === '') {
        const isText = el.type === 'input' && (el.input_type === 'text' || el.input_type == null);
        if (!isText) {
          result[key] = null;
          continue;
        }
        // nullable varchar: prázdný string také jako null
        // (server akceptuje oba, ale null je čistší)
      }
      result[key] = value;
    }
    return result;
  }
</script>

<div class="shpd-form-editor" bind:this={rootEl}>

  <!-- Tělo formuláře: taby a pole. Sloupec náhledu přílohy kreslí hostitel
       vedle celého formuláře (#209 D172), tady není. -->
  <div class="shpd-form-editor__body">
    <div class="shpd-form-editor__main">

      <!-- Tab bar -->
      {#if formDef && formDef.tabs.length > 1}
        <div class="shpd-form-editor__tab-bar">
          {#each formDef.tabs as tab (tab.id)}
            <button
              class="shpd-form-editor__tab"
              class:shpd-form-editor__tab--active={activeTabId === tab.id}
              class:shpd-form-editor__tab--error={tabHasError(tab.id)}
              onclick={() => activeTabId = tab.id}
            >
              {tab.label}
              {#if tabHasError(tab.id)}
                <span class="shpd-form-editor__tab-error-dot" aria-hidden="true"></span>
              {/if}
            </button>
          {/each}
        </div>
      {/if}

      <!-- Živý pruh součtů (formDef.live_summary) — na rozdíl od header_info se
           na serveru sestavuje z aktuálních dat při každém load i recalculate,
           takže odráží neuložený stav. formDef se po recalculate nahrazuje celý,
           pruh se překreslí sám; savedHeaderInfo se nedotýká. -->
      {#if formDef?.live_summary?.length}
        <div
          class="shpd-form-editor__live-summary"
          class:shpd-form-editor__live-summary--busy={recalculating}
          data-testid="form-live-summary"
        >
          {#each formDef.live_summary as item (item.label)}
            <span class="shpd-form-editor__live-summary-label">{item.label}</span>
            <span class="shpd-form-editor__live-summary-value">{item.value}</span>
          {/each}
        </div>
      {/if}

      <!-- Banner zámku záznamu — doklad v uzamčeném období (DPH / fiskální
           měsíc). Formulář je read-only, přechody server nenabízí. -->
      <DocumentLockBanner lock={documentLock} />

      <!-- Validační banner — form-level i field-level chyby z VALIDATION_ERROR.
           Žije nad tab-content (mimo scrollovaný obsah) — je globální o formuláři,
           ne o aktuálním tabu. Form-level chyby holé, field-level s labelem pole. -->
      {#if formErrors.length > 0 || Object.keys(fieldErrors).length > 0}
        <div class="shpd-form-editor__banner">
          <Notice
            tone="danger"
            title={t('form.validation.bannerTitle')}
            items={[
              ...formErrors.map((err) => err.message),
              ...fieldEntriesForBanner().map(({ label, message }) => ({ label, text: message })),
            ]}
          />
        </div>
      {/if}

      <!-- Banner neblokujících doporučení — záznam je uložený, jen něco nesedí.
           Žije vedle validačního banneru (taky nad tab-contentem), ale žlutě
           a bez tabových teček: warningy nebrání uložení ani přechodu stavu. -->
      {#if warnings.length > 0}
        <div class="shpd-form-editor__banner">
          <Notice
            tone="warning"
            title={t('form.warnings.bannerTitle')}
            items={warningEntriesForBanner().map(({ label, message }) => ({ label, text: message }))}
          />
        </div>
      {/if}

      <!-- Skrytý náhled u formuláře bez tabu Přílohy (Odeslaná pošta, dialog
           řádku): cesta zpět k náhledu nad obsahem (#202 U13); formulář
           s tabem Přílohy ji má v jeho liště (U12). -->
      {#if offerPreview && !hasAttachmentsTab}
        <div class="shpd-form-editor__preview-offer">
          <ViewToggle
            label={t('viewer.attachments.showPreview')}
            testid="form-preview-show"
            onclick={() => attachmentViewStore.toggleFormPreview()}
          />
        </div>
      {/if}

      <!-- Content -->
      <div class="shpd-form-editor__content">
        {#if loadError}
          <div class="shpd-form-editor__banner"><Notice tone="danger">{loadError}</Notice></div>
        {/if}

        {#if !formDef}
          <div class="shpd-form-editor__loading">{t('common.loading')}</div>
        {:else}
          {#each formDef.tabs as tab (tab.id)}
            <div
              class="shpd-form-editor__tab-content"
              class:shpd-form-editor__tab-content--grid={tab.type === 'subtable'}
              hidden={tab.id !== activeTabId}
            >
              {#if tab.type === 'attachments'}
                <AttachmentPanel
                  tableId={tab.table_id}
                  recordId={currentId}
                  bind:pending={pendingAttachments}
                  disabled={isDisabled}
                  changeEndpoint={tab.change_endpoint}
                  sendFlag={tab.send_flag ?? false}
                  sendFlagDisabled={readOnly || saving}
                  onChanged={handleAttachmentsChanged}
                  onShowPreview={offerPreview ? () => attachmentViewStore.toggleFormPreview() : null}
                />
              {:else}
                <FormTab
                  {tab}
                  bind:formData
                  {fieldErrors}
                  {dataResolved}
                  disabled={isDisabled}
                  readOnly={isReadOnly}
                  {unlockedColumns}
                  onTrigger={handleTrigger}
                  onResolveChange={handleResolveChange}
                  parentId={currentId}
                  parentTable={table}
                  previewSource={source}
                  onSubtableChanged={handleSubtableChanged}
                />
              {/if}
            </div>
          {/each}
        {/if}
      </div>

    </div>
  </div>

  <!-- Bottom toolbar — patička formuláře pod poli. -->
  {#if formDef}
    <FormStateBar
      docStates={formDef.doc_states ?? null}
      {saving}
      {readOnly}
      isNew={currentId == null}
      createLabel={formDef.create_label ?? null}
      closeOnCreate={formDef.close_on_create === true}
      onSave={handleSave}
      onSaveAndContinue={onSaveAndContinue ? handleSaveAndContinue : undefined}
      onTransition={handleTransition}
    />
  {/if}

</div>

<style>
  .shpd-form-editor {
    display: flex;
    flex-direction: column;
    /* Vyplní celý dostupný prostor v Modal body. min-height: 0 je nutné,
       aby se flex children mohly správně přepočítat při overflow. */
    flex: 1;
    min-height: 0;
    overflow: hidden;
    background: var(--shpd-color-bg);
  }

  /* Tělo nad patičkou. Řetěz výšky: kořen má `overflow: hidden`, pod ním
     jen flex — tělo bere zbytek výšky a `min-height: 0` pouští rolování až
     do obsahu tabu. Sloupec náhledu přílohy je mimo formulář (sloupec
     modalu, #209 D172). */
  .shpd-form-editor__body {
    flex: 1;
    min-height: 0;
    display: flex;
    flex-direction: column;
  }

  /* `min-width: 0` — sub-tabulky a široké sekce by sloupec jinak roztáhly
     přes okraj. */
  .shpd-form-editor__main {
    flex: 1;
    display: flex;
    flex-direction: column;
    min-width: 0;
    min-height: 0;
  }

  /* „Zobrazit náhled“ nad obsahem formuláře bez tabu Přílohy (U13). */
  .shpd-form-editor__preview-offer {
    display: flex;
    justify-content: flex-end;
    flex-shrink: 0;
    padding: var(--shpd-space-xs) var(--shpd-space-md) 0;
  }

  /* Tab bar */
  .shpd-form-editor__tab-bar {
    display: flex;
    border-bottom: 1px solid var(--shpd-color-border);
    flex-shrink: 0;
    overflow-x: auto;
  }

  .shpd-form-editor__tab {
    position: relative;
    padding: var(--shpd-space-sm) var(--shpd-space-md);
    border: none;
    border-bottom: 2px solid transparent;
    background: none;
    font-family: inherit;
    font-size: var(--shpd-font-size-sm);
    color: var(--shpd-color-text-secondary);
    cursor: pointer;
    white-space: nowrap;
    transition: color 0.12s, border-color 0.12s;
  }
  .shpd-form-editor__tab:hover { color: var(--shpd-color-text); }
  .shpd-form-editor__tab--active {
    color: var(--shpd-color-primary-text);
    border-bottom-color: var(--shpd-color-primary);
    font-weight: 600;
  }
  .shpd-form-editor__tab--error { color: var(--shpd-color-danger-text); }
  .shpd-form-editor__tab--error.shpd-form-editor__tab--active {
    border-bottom-color: var(--shpd-color-danger-text);
  }

  .shpd-form-editor__tab-error-dot {
    display: inline-block;
    width: 0.375rem;
    height: 0.375rem;
    border-radius: 50%;
    background: var(--shpd-color-danger-mark);
    margin-left: var(--shpd-space-xs);
    vertical-align: middle;
  }

  /* Živý pruh součtů (Základ · DPH · Celkem): jednořádkový, zarovnaný
     vpravo jako summary v hlavičce modalu, labely tlumené, hodnoty
     tabulární číslice; během recalculate ztlumený. */
  .shpd-form-editor__live-summary {
    display: flex;
    justify-content: flex-end;
    align-items: baseline;
    gap: var(--shpd-space-sm);
    padding: var(--shpd-space-sm) var(--shpd-space-md);
    border-bottom: 1px solid var(--shpd-color-border);
    flex-shrink: 0;
    font-size: var(--shpd-font-size-sm);
    white-space: nowrap;
    overflow-x: auto;
    transition: opacity 0.12s;
  }
  .shpd-form-editor__live-summary--busy { opacity: 0.5; }
  .shpd-form-editor__live-summary-label {
    color: var(--shpd-color-text-secondary);
  }
  .shpd-form-editor__live-summary-value {
    font-weight: 600;
    color: var(--shpd-color-text);
    font-variant-numeric: tabular-nums;
  }
  .shpd-form-editor__live-summary-value:not(:last-child) {
    margin-right: var(--shpd-space-md);
  }

  /* Content */
  .shpd-form-editor__content {
    flex: 1;
    overflow-y: auto;
    min-height: 0;
  }

  /* Tab obsahující fill sloupec (např. náhledy příloh) roztáhne obsah
     na celou výšku scroll containeru — sekce končí u spodní hrany těla. */
  .shpd-form-editor__tab-content:has(:global(.shpd-form-column--fill)) {
    display: flex;
    flex-direction: column;
    min-height: 100%;
  }

  /* Tab se sub-tabulkou (datová mřížka, #133 D57) má určenou výšku oblasti
     tabu, ne min-height: `__content` je svislý scroller a s min-height by
     obsah tabu narostl, roloval by scroller a obal sub-tabulky by svisle
     nikdy nepřetekl (hlavička by nedržela). Třída podle typu tabu, ne
     `:has()` — Modal není portál a vnořený dialog se sub-tabulkou (lookup,
     dialog řádku) by přepnul i tab rodiče, nad kterým je otevřený. */
  .shpd-form-editor__tab-content--grid {
    display: flex;
    flex-direction: column;
    height: 100%;
  }

  /* display:flex výše by jinak přebil UA styl pro [hidden]. */
  .shpd-form-editor__tab-content[hidden] {
    display: none !important;
  }

  .shpd-form-editor__loading {
    padding: var(--shpd-space-lg);
    color: var(--shpd-color-text-secondary);
    font-size: var(--shpd-font-size-sm);
  }

  /* Hlášky formuláře (#137 D40) — chyba načtení, validace, varování —
     jsou sdílená Notice; obal dává jen mezeru a flex-shrink: 0 je drží nad
     scrollovaným obsahem. */
  .shpd-form-editor__banner {
    margin: var(--shpd-space-md);
    flex-shrink: 0;
  }
</style>
