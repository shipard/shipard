<script>
  // Sdílený spouštěč akcí ze serveru (#194 D4, U5) — jedna obsluha pro
  // detail záznamu (`Viewer.svelte`) i stránku modulu (`ContentPage.svelte`):
  //   - navigace (`open_viewer`, `open_panel`, `open_report`, `open_page`),
  //   - read-only náhled záznamu v modalu (`open_detail`),
  //   - akce záznamu s obsluhou v modulu (`record_action`, #172 D12–D14):
  //     s dialogem obecný RecordActionDialog, s potvrzením ConfirmDialog,
  //     jinak rovnou volání.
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
    actionFailure, actionHandler, detailTarget,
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
      handleDone(result.data);
    } else {
      handleFailed(result);
    }
  }

  // Úspěch: oznámení se zprávou akce, vždy nové načtení pohledu hostitele
  // (D14) a hned i stavového řádku (#185 D60) — akce mohla spustit úlohu
  // na pozadí.
  function handleDone(data) {
    dialog = null;
    applyActionResult(data, {
      notify: (message, options) => noticeStore.show(message, options),
      refreshView: onChanged,
      refreshStatus: () => statusItemsStore.refresh(),
    });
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

<ViewerDetailModal
  open={detailModal !== null}
  viewerId={detailModal?.viewerId ?? ''}
  recordId={detailModal?.recordId ?? null}
  tabId={detailModal?.tabId ?? null}
  onClose={() => { detailModal = null; }}
/>

<RecordActionDialog
  open={dialog !== null}
  action={dialog?.action ?? null}
  onDone={handleDone}
  onFailed={handleFailed}
  onClose={() => { dialog = null; }}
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
