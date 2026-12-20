import { defineConfig } from 'vite'
import { svelte } from '@sveltejs/vite-plugin-svelte'
import { fileURLToPath } from 'node:url'

// Balíčky editoru Markdownu (#192): ProseMirror, markdown-it a jejich
// závislosti. Do chunku `vendor` nepatří — ten se načítá hned, editor až
// s prvním polem nebo textem v Markdownu (dynamický import v
// `ui/MarkdownEditor.svelte` a `ui/MarkdownView.svelte`). Rozdělení na
// chunky tu nechává na Rollupu: co potřebuje jen editor, jde do jeho chunku,
// co i zobrazení, do společného.
const MARKDOWN_PACKAGES = /[\\/]node_modules[\\/](prosemirror-[^\\/]+|markdown-it|orderedmap|rope-sequence|w3c-keyname|linkify-it|mdurl|uc\.micro|punycode\.js|entities)[\\/]/

// Use relative base so built assets work regardless of URL prefix.
// In production the app is at /app/, in dev mode at /{ds-id}/app/.
// Relative paths (./assets/...) work correctly in both cases.
export default defineConfig({
  plugins: [svelte()],
  base: '/app/',
  resolve: {
    alias: [
      // `markdown-it` bere z balíku `entities` jen dekódování entit — to umí
      // prohlížeč sám, mapa entit (~75 kB) v balíku být nemusí. Přesná shoda
      // názvu: podcesty balíku (`entities/lib/…`) alias nechává být.
      {
        find: /^entities$/,
        replacement: fileURLToPath(new URL('./src/utils/markdown/entitiesShim.js', import.meta.url)),
      },
    ],
  },
  build: {
    outDir: '../public/app',
    emptyOutDir: true,
    // SPA za loginem, jeden vstup. Code-splitting per obrazovka hlavní
    // aplikace záměrně neděláme; dělí se jen to, co se s hlavní aplikací
    // nenačítá vždy (dynamické importy, chunky nechává na Rollupu):
    //   - obal hlavní aplikace `AppShell` × hostitel miniaplikací
    //     `MiniAppHost` — `App.svelte` načte jeden z nich podle adresy
    //     dokumentu (#184 U9); vstupní chunk nese jen to, co mají společné
    //     (přihlášení, API klient, i18n, vzhled, most, stavový řádek);
    //   - komponenty miniaplikací z registru `src/miniApps/index.js`,
    //     každá zvlášť;
    //   - editor Markdownu (#192).
    // Že miniaplikace nic z hlavní aplikace staticky neimportuje, hlídá
    // `tests/Unit/miniAppImports.test.mjs`; že ji hotový build ani
    // nepřednačítá, `scripts/check-chunks.mjs` na konci `build:app`. Chunk hlavní aplikace limit
    // varování dávno přerostl (~860 kB, 255 kB gzip) — varování při
    // sestavení je známé, limit se kvůli němu nezvedá.
    chunkSizeWarningLimit: 600,
    rollupOptions: {
      output: {
        // Vendor kód do vlastního chunku — mezi deployi se nemění,
        // takže ho prohlížeč drží v cache i po vydání nové verze appky.
        manualChunks(id) {
          if (MARKDOWN_PACKAGES.test(id)) return undefined
          if (id.includes('node_modules')) return 'vendor'
        },
      },
    },
  },
  server: {
    proxy: {
      '/api': {
        target: 'http://localhost:80',
        changeOrigin: true,
      },
    },
  },
})
