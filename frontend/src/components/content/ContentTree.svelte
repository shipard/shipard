<script>
  // Strom v obsahu (blok `tree`, #194 D6) — detail záznamu, prvek formuláře
  // `content` i stránka modulu. Řádky mají tvar stromu vieweru (plochý
  // seznam v pořadí průchodu do hloubky s `depth`, `childCount`, `cells`)
  // a kreslí je `ViewerTree.svelte` jen pro čtení: bez výběru a akcí řádku.
  //
  // Rozbalení je jen lokální, nikam se neukládá. Výchozí stav říká server
  // (`expandDepth`: uzly s dětmi a `depth < expandDepth`). Po zásahu
  // uživatele se drží `snapshot` — sada rozbalených uzlů (nikdy měněná na
  // místě) a řádky, nad kterými vznikla; přijdou-li nové řádky (nové načtení
  // stránky po akci), přenese se na ně přes `carryExpanded()`.
  import ViewerTree from '../viewer/ViewerTree.svelte';
  import Button from '../ui/Button.svelte';
  import { iconExpandAll, iconCollapseAll } from '../../icons.js';
  import { t } from '../../i18n/index.js';
  import { carryExpanded, expandableIds, expandedToDepth, toggleExpanded } from '../../utils/viewerTree.js';

  let { block } = $props();

  const rows = $derived(Array.isArray(block?.rows) ? block.rows : []);
  const columns = $derived(Array.isArray(block?.columns) ? block.columns : []);
  const expandDepth = $derived(block?.expandDepth ?? 1);
  const hasExpandable = $derived(rows.some(row => row.childCount > 0));

  /** @type {{rows: Array<object>, expanded: Set<number>} | null} */
  let snapshot = $state.raw(null);

  const expanded = $derived.by(() => {
    if (snapshot === null) return expandedToDepth(rows, expandDepth);
    if (snapshot.rows === rows) return snapshot.expanded;
    return carryExpanded(snapshot.expanded, snapshot.rows, rows, expandDepth);
  });

  function setExpanded(next) {
    snapshot = { rows, expanded: next };
  }
</script>

<div class="shpd-content-tree" data-testid="content-tree">
  {#if hasExpandable}
    <div class="shpd-content-tree__tools">
      <Button
        iconOnly
        variant="ghost"
        icon={iconExpandAll}
        label={t('viewer.tree.expandAll')}
        testid="content-tree-expand-all"
        onclick={() => setExpanded(expandableIds(rows))}
      />
      <Button
        iconOnly
        variant="ghost"
        icon={iconCollapseAll}
        label={t('viewer.tree.collapseAll')}
        testid="content-tree-collapse-all"
        onclick={() => setExpanded(new Set())}
      />
    </div>
  {/if}
  <ViewerTree
    {rows}
    {columns}
    {expanded}
    readOnly
    onToggle={(row) => setExpanded(toggleExpanded(expanded, row.id))}
  />
</div>

<style>
  .shpd-content-tree {
    display: flex;
    flex-direction: column;
    min-width: 0;
  }

  /* Rozbalit vše / Sbalit vše nad stromem, u pravého okraje. */
  .shpd-content-tree__tools {
    display: flex;
    justify-content: flex-end;
    gap: var(--shpd-space-xs);
    margin-bottom: var(--shpd-space-xs);
  }
</style>
