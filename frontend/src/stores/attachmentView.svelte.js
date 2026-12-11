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
import { readStoredFlag, writeStoredFlag } from '../utils/storedFlag.js';

const ATT_VIEW_KEY = 'shpd_att_view';

// Skrytý náhled přílohy vedle údajů (#202 D167) — pamatuje se stejně jako
// volba Miniatury / Velké náhledy. Detail záznamu (panel vieweru, drawer,
// read-only modal) a editační formulář mají každý svou volbu pod vlastním
// klíčem (U14): kdo si náhled schová při prohlížení, chce ho při opisování
// údajů ve formuláři dál vidět, a naopak. Výchozí je náhled zobrazený.
const ATT_PREVIEW_HIDDEN_KEY = 'shpd_att_preview_hidden';
const ATT_FORM_PREVIEW_HIDDEN_KEY = 'shpd_att_form_preview_hidden';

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

let mode = $state(loadStoredView());
let previewHidden = $state(readStoredFlag(ATT_PREVIEW_HIDDEN_KEY));
let formPreviewHidden = $state(readStoredFlag(ATT_FORM_PREVIEW_HIDDEN_KEY));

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
    writeStoredFlag(ATT_PREVIEW_HIDDEN_KEY, previewHidden);
  },
  // Totéž pro editační formulář — samostatná volba (U14).
  get formPreviewHidden() {
    return formPreviewHidden;
  },
  toggleFormPreview() {
    formPreviewHidden = !formPreviewHidden;
    writeStoredFlag(ATT_FORM_PREVIEW_HIDDEN_KEY, formPreviewHidden);
  },
};
