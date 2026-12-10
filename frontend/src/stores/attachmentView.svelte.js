// Sdílená volba zobrazení příloh — 'full' (velké náhledy) / 'grid'
// (miniatury). Explicitní volba uživatele se persistuje v localStorage
// pod jedním klíčem, takže platí napříč detaily (doklady, došlá pošta)
// i sezeními.
//
// Bez uložené volby se default odvozuje reaktivně v getteru: velké
// náhledy na desktopu, miniatury na mobilu (PDF v <iframe> na iOS
// Safari vykreslí jen první stránku, viz AttachmentGrid). Getter proto
// nesmí číst layoutStore při module-level inicializaci — initLayout()
// běží až z main.js po mountu.

import { layoutStore } from './layout.svelte.js';

const ATT_VIEW_KEY = 'shpd_att_view';

// Skrytý náhled přílohy v širokém detailu (#202 D167) — pamatuje se stejně
// jako volba Miniatury / Velké náhledy, pod vlastním klíčem. Výchozí je
// náhled zobrazený.
const ATT_PREVIEW_HIDDEN_KEY = 'shpd_att_preview_hidden';

// Jen explicitně uložená volba; null = uživatel zatím nepřepínal.
function loadStoredView() {
  try {
    const stored = localStorage.getItem(ATT_VIEW_KEY);
    if (stored === 'full' || stored === 'grid') return stored;
  } catch {
    // localStorage nedostupné -> jen default
  }
  return null;
}

function loadPreviewHidden() {
  try {
    return localStorage.getItem(ATT_PREVIEW_HIDDEN_KEY) === '1';
  } catch {
    // localStorage nedostupné -> náhled zobrazený
  }
  return false;
}

let mode = $state(loadStoredView());
let previewHidden = $state(loadPreviewHidden());

export const attachmentViewStore = {
  get mode() {
    return mode ?? (layoutStore.isMobile ? 'grid' : 'full');
  },
  toggle() {
    const next = this.mode === 'full' ? 'grid' : 'full';
    mode = next;
    try {
      localStorage.setItem(ATT_VIEW_KEY, next);
    } catch {
      // noop — volba platí jen pro aktuální sezení
    }
  },
  // Skrytý náhled = detail bez rozdělení, jako na užší šířce.
  get previewHidden() {
    return previewHidden;
  },
  togglePreview() {
    previewHidden = !previewHidden;
    try {
      if (previewHidden) {
        localStorage.setItem(ATT_PREVIEW_HIDDEN_KEY, '1');
      } else {
        localStorage.removeItem(ATT_PREVIEW_HIDDEN_KEY);
      }
    } catch {
      // noop — volba platí jen pro aktuální sezení
    }
  },
};
