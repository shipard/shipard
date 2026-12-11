// Registr pojmenovaných form komponent (element typu `component`,
// backend TabBuilder::component). Klíč = `component_name` z form definice.
// Neznámé jméno → FormElement vykreslí placeholder `[name]`.
import SentMessageTransport from './SentMessageTransport.svelte';
import PrintTextVariables from './PrintTextVariables.svelte';
import FormDocVatRecap from './FormDocVatRecap.svelte';
import FormDocParties from './FormDocParties.svelte';

// Komponenty s výškou podle vlastního obsahu (tabulka, karty). Sloupec
// složený jen z nich se **neroztahuje** na výšku tabu — fill mechanismus
// (`FormColumn`, docs/edit-forms.md §6) je pro komponenty s vlastním
// rolovacím oknem, které výšku berou od souseda. Náhled příloh mezi
// komponenty formuláře není — kreslí ho `FormEditor` vedle polí (#202 D165).
// Stav transportu odeslané zprávy je karta s výškou podle obsahu — dřív
// stála nad náhledy příloh, které sloupec vyplnily; sama by se roztáhla
// na výšku tabu.
export const flowFormComponents = new Set(['docVatRecap', 'docParties', 'sentMessageTransport']);

export const formComponents = {
  sentMessageTransport: SentMessageTransport,
  printTextVariables: PrintTextVariables,
  docVatRecap: FormDocVatRecap,
  docParties: FormDocParties,
};
