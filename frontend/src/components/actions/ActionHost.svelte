<script>
  // Sdílený spouštěč akcí ze serveru (#194 D4, U5) — jedna obsluha pro
  // detail záznamu (`Viewer.svelte`) i stránku modulu (`ContentPage.svelte`):
  //   - navigace (`open_viewer`, `open_panel`, `open_report`, `open_page`),
  //   - read-only náhled záznamu v modalu (`open_detail`) — navigační
  //     odkazy z jeho obsahu provede týž spouštěč (#225 D24),
  //   - akce záznamu s obsluhou v modulu (`record_action`, #172 D12–D14):
  //     s dialogem obecný RecordActionDialog, s potvrzením ConfirmDialog,
  //     jinak rovnou volání; výsledek s obsahem ukáže okno výsledku
  //     RecordActionResultDialog místo oznámení (#220 D7).
  // Kterou cestou akce půjde, říká čistá `actionHandler()`.
  //
  // Hostitel drží instanci (`bind:this`) a volá `run(action)`; `false` =
  // spouštěč akci nezná a hostitel ji řeší sám.
  //
  // Props:
  //   busyActionId  (bindable) klíč právě běžící akce, nebo null. Hostitel
  //                 jím blokuje tlačítko a smí ho nastavovat i pro vlastní
  //                 akce — dokud něco běží, další akce záznamu se nespustí.
  //   keyOf         (action) => string — klíč akce pro `busyActionId`;
  //                 výchozí `action.id` (detail záznamu), stránka modulu
  //                 dává `actionKey` (tatáž akce u víc záznamů)
  //   onChanged     () => void — akce proběhla, nebo pro záznam už neplatí:
  //                 hostitel načte svůj pohled znovu
  import RecordActionDialog from '../viewer/RecordActionDialog.svelte';
  import RecordActionResultDialog from '../viewer/RecordActionResultDialog.svelte';
  import ViewerDetailModal from '../viewer/ViewerDetailModal.svelte';
  import ConfirmDialog from '../ui/ConfirmDialog.svelte';
  import { runRecordAction } from '../../api/recordActions.js';
  import { applyActionResult, requestBody } from '../viewer/recordActionRequest.js';
  import { runNavAction } from '../../utils/navActions.js';
  import { noticeStore } from '../../stores/notice.svelte.js';
  import { statusItemsStore } from '../../stores/statusItems.svelte.js';
  import { t } from '../../i18n/index.js';
  import { translateError } from '../../i18n/errors.js';
  import {
    HANDLER_CONFIRM, HANDLER_DETAIL, HANDLER_DIALOG, HANDLER_NAVIGATE, HANDLER_RUN,
    actionFailure, actionHandler, detailNavigates, detailTarget,
  } from './actionDispatch.js';

  let {
    busyActionId = $bindable(null),
    keyOf = (action) => action.id,
    onChanged = () => {},
  } = $props();

  // Otevřený dialog, resp. potvrzení akce záznamu. Drží popis akce, jak byl
  // při kliknutí — nové načtení pohledu ho nemění.
  let dialog = $state(null);
  let pendingConfirm = $state(null);
  // Read-only náhled jiného záznamu — { viewerId, recordId, tabId } | null.
  let detailModal = $state(null);
  // Výsledek akce s obsahem (#220 D7) — { title, message, level, content }
  // | null. Žije jen tady, dokud je okno otevřené: zavřením se zahodí a do
  // žádného store ani úložiště prohlížeče nejde (bývá v něm jednorázový
  // odkaz).
  let resultWindow = $state(null);

  /**
   * Provede akci. Vrací false, když ji spouštěč nezná.
   * @param {object} action akce ze serveru
   * @returns {Promise<boolean>}
   */
  export async function run(action) {
    switch (actionHandler(action)) {
      case HANDLER_NAVIGATE:
        runNavAction(action);
        return true;
      case HANDLER_DETAIL:
        openDetail(action.target);
        return true;
      case HANDLER_DIALOG:
        if (busyActionId === null) dialog = { action };
        return true;
      case HANDLER_CONFIRM:
        if (busyActionId === null) pendingConfirm = { action };
        return true;
      case HANDLER_RUN:
        await runPlain(action);
        return true;
      default:
        return false;
    }
  }

  /**
   * Otevře read-only náhled záznamu — i pro hostitele mimo akci
   * `open_detail` (záložní cesta `select_row` ve Vieweru).
   * @param {{viewerId?: string, recordId?: number|null, tabId?: string|null}} target
   */
  export function openDetail(target) {
    const resolved = detailTarget(target);
    if (resolved !== null) detailModal = resolved;
  }

  // Akce záznamu bez dialogu: po dobu volání je tlačítko zablokované
  // (busyActionId), aby ji dvojklik nespustil dvakrát.
  async function runPlain(action) {
    if (busyActionId !== null) return;
    busyActionId = keyOf(action);
    let result;
    try {
      result = await runRecordAction(action.target, action.id, requestBody([], {}));
    } finally {
      busyActionId = null;
    }
    pendingConfirm = null;
    if (result?.success) {
      handleDone(result.data, action);
    } else {
      handleFailed(result);
    }
  }

  // Úspěch: oznámení se zprávou akce — nebo okno výsledku, když výsledek
  // nese obsah (#220 D7) —, vždy nové načtení pohledu hostitele (D14)
  // a hned i stavového řádku (#185 D60) — akce mohla spustit úlohu
  // na pozadí.
  function handleDone(data, action) {
    dialog = null;
    applyActionResult(data, {
      notify: (message, options) => noticeStore.show(message, options),
      showResult: (result) => { resultWindow = result; },
      refreshView: onChanged,
      refreshStatus: () => statusItemsStore.refresh(),
    }, action);
  }

  // Chyba mimo chyby polí dialogu. Akce, která pro záznam už není (409),
  // nebo záznam zmizel (404): dialog se zavře a pohled se načte znovu, ať
  // tlačítko odpovídá stavu.
  function handleFailed(result) {
    const failure = actionFailure(result, (code) => t(`recordAction.fieldError.${code}`));
    if (failure === null) return; // 401 — klient už odhlásil
    alert(failure.messages.length > 0 ? failure.messages.join('\n') : translateError(result.error));
    if (failure.stale) {
      dialog = null;
      onChanged();
    }
  }
</script>

<RecordActionDialog
  open={dialog !== null}
  action={dialog?.action ?? null}
  onDone={(data) => handleDone(data, dialog?.action ?? null)}
  onFailed={handleFailed}
  onClose={() => { dialog = null; }}
  onPeek={(linked) => openDetail(linked.target)}
/>
<!-- Náhled záznamu za dialogem akce: otevírá se i z jeho obsahu, nad ním.
     Navigační odkazy z obsahu náhledu fungují (#225 D24) — ne však nad
     otevřeným dialogem akce: odchod by zahodil rozepsané hodnoty. -->
<ViewerDetailModal
  open={detailModal !== null}
  viewerId={detailModal?.viewerId ?? ''}
  recordId={detailModal?.recordId ?? null}
  tabId={detailModal?.tabId ?? null}
  onClose={() => { detailModal = null; }}
  onNavigate={detailNavigates(dialog !== null) ? runNavAction : null}
/>
<ConfirmDialog
  open={pendingConfirm !== null}
  title={pendingConfirm?.action.label ?? ''}
  message={pendingConfirm?.action.confirm ?? ''}
  variant={pendingConfirm?.action.variant === 'danger' ? 'danger' : 'primary'}
  busy={pendingConfirm !== null && busyActionId === keyOf(pendingConfirm.action)}
  onConfirm={() => runPlain(pendingConfirm.action)}
  onCancel={() => { pendingConfirm = null; }}
  testid="record-action-confirm"
/>
<RecordActionResultDialog result={resultWindow} onClose={() => { resultWindow = null; }} />
