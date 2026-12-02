<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;
use Shipard\Module\Imports\Core\Raw\RawSnapshotUnavailable;

/**
 * Volitelné rozhraní konektoru (#185 D73, task U4): návrhy hodnot parametrů
 * zdroje dat (vrstva C) pro oblasti `settings` plánu převodu — začátek
 * fiskálního roku, domácí měna, agenda DPH.
 *
 * Návrh se nikam neukládá: počítá se z aktivního snímku při každém čtení
 * stavu plánu, takže metoda musí být levná (konfigurační soubor snímku,
 * nejvýš pár dotazů do surové vrstvy). Bez rozhraní nejde oblast dát do
 * způsobu „ze zdroje“.
 *
 * Pravidla návrhů hlídá {@see SettingsSourceRules}: klíč jen z oblastí
 * `settings` plánu, nejvýš jednou, s neprázdným důvodem. Hodnotu, která
 * neprojde validací Nastavení, konektor nevyhazuje — plán převodu ji ukáže
 * jako blokovanou s hláškou validace. Parametr, pro který zdroj nic nemá,
 * konektor prostě nenavrhne.
 */
interface SettingsSource
{
    /**
     * @return list<SettingProposal>
     * @throws RawSnapshotUnavailable podklad ve snímku nejde přečíst (konfigurační soubor není platný JSON)
     */
    public function settingProposals(RawSnapshotReader $raw): array;
}
