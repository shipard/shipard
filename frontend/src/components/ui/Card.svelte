<script>
  // Karta v obsahu (#137 D33–D35): jedna sdílená komponenta pro kartu
  // Přehledu firmy, feedu dashboardu, stránek Nastavení, stran dokladu,
  // návrhu z pošty i náhledu importu — rámeček `--shpd-color-border`, pozadí
  // plochy, zaoblení md, odsazení md (`spacious` = lg u karet stránek
  // v Nastavení). Stín nemá: rámeček + zaoblení md = karta v obsahu,
  // zaoblení lg + stín = plovoucí plocha (Modal, Popover, StatusScreen),
  // která kartou není (D35). Vnější okraj také ne — mezery dává rodič
  // nebo `CardGrid`.
  //
  // Nadpis karty je `SectionHeading` (`title`, `headingLevel` 2–4); snippet
  // `aside` sedí vpravo v řádku nadpisu a bez `title` se nekreslí. Roli
  // nadpisu volí místo karty (D36): `titleRole` `heading` (výchozí — karta
  // uvnitř obsahu: strany dokladu, karta návrhu, karty feedu) | `title`
  // (karta jako samostatná část stránky: Přehled firmy, karty Nastavení);
  // pod nadpisem v roli title je mezera rovná odsazení karty (md, u
  // `spacious` lg). `icon` (D38) = ikona tématu před nadpisem, stejná jako
  // příslušný prohlížeč / report v menu nebo stránka v Nastavení — jen
  // u karty jako samostatné části stránky; mezinadpisy uvnitř karty jsou
  // `SectionHeading` bez ikony. Tón `success` / `warning` / `danger` mění
  // jen barvu rámečku, `info` dává tónované pozadí (AI shrnutí). `muted`
  // = tlumená karta (krok stránky modulu, na který ještě nedošlo, #194):
  // pozadí stránky a šedý text, rámeček zůstává. Kořen je flex
  // sloupec, aby v roztaženém řádku mřížky zůstal obsah nahoře a případná
  // patička mohla dostat `margin-top: auto`; `position: relative` nese
  // stavový proužek karty feedu. Vnitřní rozložení (řádek ikona + tělo)
  // patří do obsahu, ne na kořen — rodič kořen přes vlastní třídu
  // nestyluje, co karta potřebuje, je prop. Zbylé atributy (`data-testid`,
  // `role`, `aria-*`, `class` se stavovou třídou feedu) jdou na kořen.
  // Pravidla: docs/design-system.md §8 Karty.
  import SectionHeading from './SectionHeading.svelte';

  let {
    title = '',
    headingLevel = 3,
    titleRole = 'heading',
    icon = undefined,
    aside = undefined,
    tone = 'default',
    muted = false,
    spacious = false,
    as = 'section',
    class: extraClass = '',
    children,
    ...rest
  } = $props();

  const TONES = ['default', 'success', 'warning', 'danger', 'info'];
  let safeTone = $derived(TONES.includes(tone) ? tone : 'default');
  let safeTitleRole = $derived(titleRole === 'title' ? 'title' : 'heading');
  let titleSpacing = $derived(safeTitleRole === 'title' ? (spacious ? 'lg' : 'md') : 'xs');
</script>

<svelte:element
  this={as}
  class="shpd-card shpd-card--{safeTone} {extraClass}"
  class:shpd-card--spacious={spacious}
  class:shpd-card--muted={muted}
  {...rest}
>
  {#if title}
    <SectionHeading level={headingLevel} role={safeTitleRole} {icon} spacing={titleSpacing} {aside}>
      {title}
    </SectionHeading>
  {/if}
  {@render children?.()}
</svelte:element>

<style>
  .shpd-card {
    position: relative;
    display: flex;
    flex-direction: column;
    box-sizing: border-box;
    min-width: 0;
    padding: var(--shpd-space-md);
    border: 1px solid var(--shpd-color-border);
    border-radius: var(--shpd-radius-md);
    background: var(--shpd-color-bg);
    color: var(--shpd-color-text);
  }

  .shpd-card--spacious {
    padding: var(--shpd-space-lg);
  }

  /* Tón: success / warning / danger jen barva rámečku, info tónované
     pozadí. Jen tokeny — tmavý vzhled je přebarví sám. */
  .shpd-card--success {
    border-color: var(--shpd-color-success-text);
  }

  .shpd-card--warning {
    border-color: var(--shpd-color-warning-text);
  }

  .shpd-card--danger {
    border-color: var(--shpd-color-danger-text);
  }

  .shpd-card--info {
    background: var(--shpd-color-primary-soft);
    border-color: var(--shpd-color-primary-soft-2);
  }

  /* Tlumená karta: splývá s pozadím stránky, text šedě. Za tónem — tlumený
     stav má přednost před tónovaným pozadím `info`. */
  .shpd-card--muted {
    background: var(--shpd-color-bg-secondary);
    color: var(--shpd-color-text-secondary);
  }
</style>
