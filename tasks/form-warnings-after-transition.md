# Formulář — varování po přechodu stavu zůstane vidět (#180 D1–D5)

**Stav:** hotovo — 2026-11-30; ověřeno testy `formWarnings` a v prohlížeči na volném zdroji dat (Osoby a dialog bankovního účtu osoby: nový i existující záznam s varováním zůstane otevřený, bez varování se zavře); ruční proklik naostro 2026-11-30 — smlouva Budov s překryvem (koncept i nová rovnou na V pořádku, varování jednou, zavření křížkem, Opravit → V pořádku), přijatá faktura bez bankovního spojení, přechody bez varování a formulář Osob — v pořádku

> Task pro Claude Code (1 commit). Design: issue #180. Přechod stavu
> s `closeForm` (typicky *V pořádku*) dnes formulář zavře i tehdy, když
> server vrátil neblokující varování — uživatel ho nikdy neuvidí. Nově
> formulář s varováním zůstane otevřený.

## Kontext

- **Varování** (`docs/edit-forms.md` §8 → Warningy): `warnings[]`
  v úspěšné odpovědi uložení i přechodu stavu (`FormController`), stejný
  tvar jako `details[]` (`field`, `code`, `message`). Načtení formuláře
  varování nevrací — vznikají jen při uložení.
- **`FormEditor.svelte`:**
  - `warnings` state, žlutý banner nad obsahem (`Notice tone="warning"`,
    `form.warnings.bannerTitle`); `loadForm()` ho nemaže, maže ho až
    `clearValidationErrors()` na začátku dalšího uložení nebo přechodu;
  - `captureWarnings(data)` varování **přepíše** odpovědí;
  - `handleTransition(targetState, closeForm)`:
    - nový záznam — `POST save` se stavem → `captureWarnings` → `onSaved`
      → při `closeForm` `onClose({force: true})`, jinak nastaví `currentId`
      a `loadForm()`;
    - existující záznam — první `PUT` (data, jen když nejsou read-only nebo
      jsou změněná) **varování zahodí**, druhý `PUT` (`{docState}`) →
      `captureWarnings` → `onSaved` → `closeForm` ? `onClose({force: true})`
      : `loadForm()`.
- **Obaly:** `FormDialog.svelte` je jediný, kdo `FormEditor` vykresluje;
  `handleSaved` předá záznam dál a nezavírá, zavírá jen `handleClose`.
  `FormSubTable.handleDialogSaved` už dnes nechá dialog otevřený, když
  `record.warnings` není prázdné (#118); `LookupInput.handleSubDialogSaved`
  modal nezavírá, zavírá `onClose`.
- **Čisté funkce frontendu** žijí ve `frontend/src/utils/*.js`, testy
  `frontend/tests/Unit/*.test.mjs` (`npm test` = `node --test`).

## Rozhodnutí (#180, schválena 2026-11-30)

- **D1** — Přechod s `closeForm`, jehož odpověď nese varování, formulář
  **nezavře**: znovu ho načte v novém stavu (u `readOnly` stavu jen ke
  čtení) a banner zůstane. Uživatel zavře sám (křížek, Esc). Bez varování
  beze změny. Nový i existující záznam.
- **D2** — Varování z obou odpovědí (první `PUT` s daty i přechod) se
  sloučí bez duplicit (pole + kód + text). `onSaved` dostane záznam se
  sloučenými `warnings`.
- **D3** — Banner bez tlačítka Zavřít.
- **D4** — Rozsah jen `FormEditor`; logika v čisté funkci s testy.
- **D5** — Nápověda a `docs/edit-forms.md` §8.

## Před implementací přečti

- `docs/edit-forms.md` §8 (Validace a chybové stavy → Warningy)
- `frontend/src/components/form/FormEditor.svelte` (`handleTransition`,
  `captureWarnings`, `clearValidationErrors`, banner)
- `frontend/src/components/form/FormSubTable.svelte` → `handleDialogSaved`

## Co je potřeba udělat

- Nový `frontend/src/utils/formWarnings.js`:
  - `mergeWarnings(...lists)` — sloučí seznamy varování v pořadí, vyřadí
    duplicity podle `field` + `code` + `message`, ignoruje ne-pole
    a položky bez textu;
  - `closesAfterTransition(closeForm, warnings)` — `true` jen při
    `closeForm` a prázdných varováních.
- `FormEditor.svelte` → `handleTransition()`:
  - existující záznam: varování z prvního `PUT` si podržet a po přechodu
    je sloučit s varováními přechodu (`mergeWarnings`); výsledek do
    `warnings`;
  - obě větve: `onSaved` dostane `{...res.data, warnings}` se sloučenými
    varováními (klíč vynechat, když jsou prázdná — stejný kontrakt jako
    odpověď serveru);
  - obě větve: zavřít jen podle `closesAfterTransition()`; jinak jako
    přechod bez `closeForm` — u nového záznamu nastavit `currentId`
    z odpovědi, pak `loadForm()`. Formulář po novém načtení není dirty.
  - `handleSave()` a Přidat a pokračovat se nemění.
- Testy `frontend/tests/Unit/formWarnings.test.mjs`: slučování (pořadí,
  duplicita z obou odpovědí, různý kód se stejným textem zůstane, prázdné
  vstupy, `null`), `closesAfterTransition` (bez `closeForm`, s `closeForm`
  bez / s varováním).
- `docs/edit-forms.md` §8 → Warningy: odstavec „Po přechodu stavu“ (D1–D3)
  a věta, že varování z uložení dat i z přechodu se slučují. Případnou
  zmínku o `closeForm` v `docs/frontend.md` jen pokud tvrdí opak.
- Nápověda (D5):
  - `help/budovy/smlouvy.md` — odstavec „Varování po V pořádku neuvidíš“
    nahradit tím, že po **V pořádku** s varováním formulář zůstane otevřený
    s varováním a zavřeš ho sám;
  - `help/co-dnes-nejde.md` — odstavec „Varování o překryvu míst při
    potvrzení neuvidíš“ vyřadit;
  - `python3 scripts/help-index.py`.
- `npm test` (frontend), `npm run build`, `**Stav:**`,
  `python3 scripts/tasks-index.py`.
- Commit: `fix(forms): varování po přechodu stavu formulář nezavře (#180 D1–D5)`.

## Hotovo když

- [x] přechod s `closeForm` a varováním nechá formulář otevřený v novém
      stavu s bannerem — nový i existující záznam
- [x] přechod bez varování formulář zavře jako dřív
- [x] varování z uložení dat a z přechodu jsou v banneru jednou (v prohlížeči
      varování jen z uložení dat — přechod ho u Osob nevrací; shodné varování
      z obou odpovědí pokrývá test `mergeWarnings`)
- [x] dialog sub-tabulky s varováním po přechodu zůstane otevřený
- [x] testy `formWarnings`, build, nápověda, docs, `**Stav:**`

## Odchylky od zadání

- `formWarnings.js` má třetí funkci `withWarnings(record, warnings)` — záznam
  pro `onSaved` se sloučenými varováními, klíč chybí při prázdných; obě větve
  přechodu ji sdílejí a kontrakt je pod testem.
- Závěr přechodu je ve `FormEditor` jedna funkce `finishTransition()` pro
  nový i existující záznam; větev existujícího záznamu už po `onSaved()`
  nečte prop `table` (#103 D101).
- `docs/edit-forms.md`: výjimka doplněna i do kap. 18 (`closeForm`), do
  odstavce Force close a k `LookupInput` — tvrdily bezpodmínečné zavření.

## Pasti

- **Props po `onSaved()` nečíst** (#103 D101) — rodič může v callbacku
  dialog zavřít; tabulku si drž v lokální proměnné jako dnes (`tbl`).
- **Nový záznam bez zavření** potřebuje `currentId` z odpovědi dřív, než
  zavolá `loadForm()` — jinak by se načetl prázdný nový formulář.
- **Banner nesmí zmizet novým načtením** — `loadForm()` varování nemaže;
  nepřidávat tam `clearValidationErrors()`.
- **Duplicita je běžná** — překryv míst ve smlouvě Budov vrací totéž
  varování při uložení dat i při přechodu.
- **Jen ASCII uvozovky v JS** (`docs/ai-workflow.md` §4).

## Ruční ověření

- Smlouva Budov s místem, které už je v jiné platné smlouvě: koncept →
  *V pořádku* → formulář zůstane otevřený, jen ke čtení, s jedním
  varováním o překryvu; seznam smluv se obnovil.
- Totéž u nové smlouvy rovnou z nového formuláře (*V pořádku* bez
  předchozího uložení).
- Přijatá faktura bez bankovního spojení dodavatele → *V pořádku*
  s varováním zůstane otevřená.
- Přechod bez varování (smlouva bez překryvu, běžný doklad) se zavře.
- Dialog sub-tabulky s doc states (pokud existuje) a zavření křížkem bez
  dotazu na neuložené změny.
