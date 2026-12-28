<?php

declare(strict_types=1);

namespace Shipard\Core\RecordAction;

/**
 * Akce záznamu s **živým dialogem** (#225 D1): podoba dialogu závisí na
 * tom, co uživatel právě vyplnil — které pole je vidět, které je zakázané
 * a s jakou hodnotou, co říká obsah vedle polí. Závislosti počítá jen
 * server: frontend při každé změně pole pošle rozepsané hodnoty
 * (`POST /_ui/record-action/{table}/{id}/{akce}/describe`) a dialog
 * překreslí podle odpovědi; žádné pravidlo akce si nekopíruje.
 *
 * `describe()` dává popis pro otevření dialogu (výchozí hodnoty) —
 * typicky `describeFor()` s prázdnými hodnotami. Akce, jejíž popis něco
 * stojí, vrátí z `describe()` jen zástupný dialog s
 * {@see RecordActionDialog::$deferred} — frontend si pak o skutečný popis
 * řekne při otevření (`describeFor()` s prázdnými hodnotami) a detail ani
 * stránka ho neplatí při každém vykreslení. Popis v detailu pak nese
 * `dialog.live: true`. Při provedení složí endpoint popis znovu přes
 * `describeFor()` s poslanými hodnotami a vstup validuje proti němu,
 * takže pole, které dialog pro tyto hodnoty nemá, akce nedostane
 * a u zakázaného pole platí hodnota serveru.
 */
interface LiveRecordAction extends RecordAction
{
    /**
     * Popis dialogu pro rozepsané hodnoty. **Nic nezapisuje** a běží při
     * každé změně pole, takže má být levný.
     *
     * `$values` jsou hodnoty z prohlížeče, jak je uživatel má — podle id
     * pole, jen skaláry a `null`, nezvalidované a bez kontroly povinnosti
     * (hodnota může být cokoli, i pro pole, které dialog nemá). Akce je
     * čte shovívavě: neznámou nebo nesmyslnou hodnotu bere jako výchozí.
     * Heslo ani soubor mezi nimi nejsou.
     *
     * @param array<string, mixed> $record
     * @param array<string, string|int|float|bool|null> $values
     */
    public function describeFor(
        string $table,
        array $record,
        array $values,
        RecordActionContext $context,
    ): RecordActionDescriptor;
}
