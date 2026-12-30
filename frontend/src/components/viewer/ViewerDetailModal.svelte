<script>
  // Read-only detail záznamu v modalu — třetí hostitel ViewerDetail (vedle
  // inline panelu ve Viewer.svelte a ViewerDetailDrawer). Otevírá ho dashboard
  // akce kind `open_detail`; uživatel zůstává na dashboardu (D1).
  //
  // Fetchuje GET /_ui/viewer/{viewerId}/detail/{recordId}. `toolbar`
  // z odpovědi se ignoruje celý a `onAction`/`onRefresh` se do ViewerDetail
  // nepředávají — modal je čistě čtecí (D3). Volitelný `tabId` ořeže detail
  // na jediný tab (D2); hlavička (title/subtitle/badges/icon) zůstává vždy.
  //
  // Nepovinné `onNavigate(action)` (#225 D24): navigační odkaz z obsahu
  // (`open_viewer`, `open_page`, `open_panel`, `open_report`) modal zavře
  // a akci předá hostiteli. Čtecí zůstává — akce záznamu, úpravy ani další
  // náhled dál nenabízí. Bez něj jsou odkazy obsahu prostý text jako dřív.

  import Modal from '../ui/Modal.svelte';
  import Notice from '../ui/Notice.svelte';
  import ViewerDetail from './ViewerDetail.svelte';
  import { contentHasAttachments } from './detailContent.js';
  import { contentModalSize } from '../ui/contentModalSize.js';
  import { CONTENT_MODAL_LIMITS } from '../../stores/layout.svelte.js';
  import { get } from '../../api/client.js';
  import { t } from '../../i18n/index.js';
  import { translateError } from '../../i18n/errors.js';

  let {
    open = false,
    viewerId = '',
    recordId = null,
    tabId = null,
    onClose = () => {},
    onNavigate = null,
  } = $props();

  // Odchod z náhledu: nejdřív zavřít, pak navigovat — hostitel tak nemá
  // otevřený modal nad jiným pohledem.
  function navigate(action) {
    onClose();
    onNavigate?.(action);
  }

  let loading = $state(false);
  let error = $state(null);
  let detail = $state(null);

  // Velikost jen podle okna, stejným pravidlem jako editační formulář
  // (#209 D179). Šířka okna hned při vzniku komponenty — s nulou by se
  // modal na první snímek otevřel v běžné velikosti. Písmo kořene se čte
  // při každém přepočtu, prahy jsou v rem.
  let innerWidth = $state(typeof window === 'undefined' ? 0 : window.innerWidth);
  const size = $derived(contentModalSize(
    innerWidth,
    parseFloat(getComputedStyle(document.documentElement).fontSize),
    CONTENT_MODAL_LIMITS,
  ));

  // Guard proti out-of-order odpovědím při přepnutí recordId bez zavření —
  // get() nemá AbortSignal, stale odpověď se zahazuje porovnáním tokenu.
  let fetchToken = 0;

  $effect(() => {
    if (open && viewerId && recordId !== null && recordId !== undefined) {
      void loadDetail(viewerId, recordId, tabId);
    } else {
      fetchToken++;
      detail = null;
      error = null;
      loading = false;
    }
  });

  async function loadDetail(vId, rId, tId) {
    const token = ++fetchToken;
    loading = true;
    error = null;
    detail = null;

    const result = await get(`/_ui/viewer/${vId}/detail/${rId}`);
    if (token !== fetchToken) return;

    if (result?.success) {
      // Akce detailu (Tisk, Přeúčtovat…) do čtecího modalu nepatří — bez
      // `onAction` by to byla mrtvá tlačítka.
      const { actions: _actions, ...d } = result.data?.detail ?? {};
      detail = tId ? restrictToTab(d, tId) : d;
    } else {
      error = t('viewer.detailModal.loadFailed', { msg: translateError(result?.error) });
    }
    loading = false;
  }

  // Ořez na jediný tab (D2). Sdílená sekce příloh a Odeslaná pošta patří
  // jen pod Přehled (první tab, #136 D21–D22) — ořezaný detail by je
  // ViewerDetail nakreslil pod cizím tabem, protože ten je teď první.
  // `attachments` zůstávají, když je ořezaný tab sám tabem Přílohy
  // (obsah typu `attachments`), jinak by neměl co ukázat.
  function restrictToTab(d, tId) {
    const allTabs = d.tabs ?? [];
    const tabs = allTabs.filter(tab => tab.id === tId);
    if (tId === allTabs[0]?.id) return { ...d, tabs };
    const { attachments, sentMessages: _sent, ...rest } = d;
    return tabs.some(tab => contentHasAttachments(tab.content))
      ? { ...rest, attachments, tabs }
      : { ...rest, tabs };
  }
</script>

<svelte:window bind:innerWidth />

<!-- Rozměry shodné s FormDialog — obsahové modaly mají v aplikaci
     jednotnou velikost (řešeno opakovaně, nezmenšovat). Oba ji berou
     z `contentModalSize()`: velký modal podle šířky okna (#209 D179).
     Rozvržení detailu se nemění — detail měří svou šířku a s přílohou
     k zobrazení se rozdělí sám (#202 D162). -->
<Modal
  title={t('viewer.detailModal.title')}
  {open}
  {onClose}
  width={size.width}
  height={size.height}
  maxHeight={size.maxHeight}
  flush
>
  {#if error}
    <!-- Chyba načtení místo obsahu (#133 D60): Notice nahoře v těle modalu. -->
    <div class="shpd-detail-modal__notice"><Notice tone="danger">{error}</Notice></div>
  {:else}
    <div class="shpd-detail-modal__body">
      <ViewerDetail {detail} {loading} hideSingleTabBar onNavigate={onNavigate ? navigate : null} />
    </div>
  {/if}
</Modal>

<style>
  /* Stejný výškový kontrakt jako .shpd-drawer__body — ViewerDetail má
     height: 100% a scroll si řeší uvnitř (.shpd-detail__content). */
  .shpd-detail-modal__body {
    flex: 1;
    min-height: 0;
    overflow: hidden;
  }

  /* Modal je `flush` — odsazení hlášky od krajů dává obal. */
  .shpd-detail-modal__notice {
    padding: var(--shpd-space-md);
  }
</style>
