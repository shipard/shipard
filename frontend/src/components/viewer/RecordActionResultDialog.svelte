<script>
  /**
   * Okno výsledku akce záznamu (#220 D7): výsledek, který nese obsah
   * (`{message, level, content}`), se neoznámí, ale ukáže tady — zpráva
   * jako hláška podle úrovně a pod ní bloky sdíleného obsahu (blok `code`
   * s `copy` má tlačítko Kopírovat).
   *
   * Je to místo pro to, co se ukazuje jednou (odkaz pozvánky): obsah drží
   * jen hostitel po dobu otevření okna a po zavření ho zahodí — do žádného
   * store ani `localStorage` nejde. Bloky jsou jen ke čtení (bez `onAction`).
   *
   * Props:
   *   result   `{title, message, level, content}` z `actionResultWindow()`,
   *            nebo null = zavřeno
   *   onClose  () => void — hostitel výsledek zahodí
   */
  import Modal from '../ui/Modal.svelte';
  import Button from '../ui/Button.svelte';
  import Notice from '../ui/Notice.svelte';
  import ContentBlock from '../content/ContentBlock.svelte';
  import { t } from '../../i18n/index.js';

  let { result = null, onClose = () => {} } = $props();
</script>

<Modal
  title={result?.title ?? ''}
  open={result !== null}
  {onClose}
  width="36rem"
  testid="record-action-result"
>
  <div class="shpd-record-action-result">
    {#if result?.message}
      <Notice tone={result.level} data-testid="record-action-result-message">{result.message}</Notice>
    {/if}
    {#each result?.content ?? [] as block, idx (idx)}
      <div class="shpd-record-action-result__block">
        <ContentBlock {block} />
      </div>
    {/each}
  </div>

  {#snippet footer()}
    <Button label={t('common.close')} variant="primary" onclick={onClose} testid="record-action-result-close" />
  {/snippet}
</Modal>

<style>
  .shpd-record-action-result {
    display: flex;
    flex-direction: column;
    gap: var(--shpd-space-md);
  }

  /* Blok `code` s dlouhým odkazem roluje uvnitř sebe, okno nerozšiřuje. */
  .shpd-record-action-result__block {
    min-width: 0;
  }
</style>
