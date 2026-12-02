<script>
  /**
   * Text v Markdownu jen ke čtení (#192 D9) — typ obsahu `markdown`
   * v detailu záznamu i ve formuláři (`ContentBlock`).
   *
   * Props:
   *   text      Markdown
   *   template  text je šablona Twig (D16) — značky se zvýrazní jako v editoru
   *
   * Vykresluje `utils/markdown/render.js` (líně, sdílí parser a schéma
   * s editorem): výsledek je DOM vložený přes `replaceChildren()`, žádné
   * `{@html}`. Styly obsahu jsou společné s editorem
   * (`styles/markdown-content.css`). Nepovede-li se modul načíst, zůstane
   * zdrojový text.
   */
  import '../../styles/markdown-content.css';

  let { text = '', template = false } = $props();

  let rootEl = $state(null);
  let plain = $state(false);

  $effect(() => {
    const source = text ?? '';
    const isTemplate = template;
    const root = rootEl;
    if (!root) return;
    let cancelled = false;
    import('../../utils/markdown/render.js')
      .then(({ renderMarkdown }) => {
        if (cancelled) return;
        plain = false;
        root.replaceChildren(renderMarkdown(source, { template: isTemplate }));
      })
      .catch(() => {
        if (cancelled) return;
        plain = true;
        root.textContent = source;
      });
    return () => { cancelled = true; };
  });
</script>

<div class="shpd-markdown" class:shpd-markdown-view--plain={plain} bind:this={rootEl} data-testid="markdown-view"></div>

<style>
  .shpd-markdown-view--plain {
    white-space: pre-wrap;
  }
</style>
