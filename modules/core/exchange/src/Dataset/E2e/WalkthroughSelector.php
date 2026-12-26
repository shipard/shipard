<?php

declare(strict_types=1);

namespace Shipard\Module\Core\Exchange\Dataset\E2e;

use Shipard\Module\Core\Exchange\Dataset\DatasetException;
use Shipard\Module\Core\Exchange\Dataset\DatasetReader;
use Shipard\Module\Core\Exchange\Dataset\DatasetSections;

/**
 * Který průchod sada dostane (#224 U18) — jediné místo pravidla, čte ho
 * `dataset-e2e` i plán testovacího kola:
 *
 *  - sada se zprávami v `mail/` → průchod karet návrhů,
 *  - sada se soubory ve složce sekce modulu, jejíž třída nabízí průchod
 *    ({@see DatasetWalkthrough}) → průchod té sekce,
 *  - nic z toho → není co proklikat,
 *  - víc průchodů najednou → odmítnuto (jeden běh = jeden průchod a jeden
 *    adresář výstupů).
 *
 * Sekce se berou z registru **celého stromu modulů**
 * ({@see DatasetSections::forTree()}): doplněk sady zdroj dat před nahráním
 * zapnutý nemá.
 */
final class WalkthroughSelector
{
    private function __construct()
    {
    }

    /**
     * @param bool $hasMail sada má aspoň jednu zprávu s `messageId` v `mail/`
     * @throws E2eException sada bez průchodu, nebo s více průchody
     */
    public static function select(DatasetReader $reader, DatasetSections $sections, bool $hasMail): Walkthrough
    {
        $found = self::candidates($reader, $sections, $hasMail);
        if ($found === []) {
            throw new E2eException('sada nemá žádnou zprávu v mail/ ani sekci s vlastním průchodem — není co proklikat');
        }
        if (count($found) > 1) {
            $ids = implode(', ', array_map(static fn (Walkthrough $w): string => $w->isCards() ? 'karty návrhů (mail/)' : $w->id . '/', $found));
            throw new E2eException("sada má víc průchodů ({$ids}) — dataset-e2e umí jeden průchod na běh");
        }
        return $found[0];
    }

    /**
     * `messageId` zpráv sady v `mail/` — karty, které má průchod karet
     * projít. Nečitelný soubor a zpráva bez id se nepočítá.
     *
     * @return list<string>
     */
    public static function mailMessageIds(DatasetReader $reader): array
    {
        $ids = [];
        foreach ($reader->listFiles('mail') as $rel) {
            try {
                $messageId = $reader->readJsonc($rel)['messageId'] ?? null;
            } catch (DatasetException) {
                $messageId = null;
            }
            if (is_string($messageId) && $messageId !== '') {
                $ids[] = $messageId;
            }
        }
        return $ids;
    }

    /** Sada má průchod sekce modulu (a jen ten) — pro plán testovacího kola. */
    public static function sectionOnly(DatasetReader $reader, DatasetSections $sections, bool $hasMail): ?Walkthrough
    {
        try {
            $found = self::candidates($reader, $sections, $hasMail);
        } catch (E2eException) {
            return null;
        }
        return count($found) === 1 && !$found[0]->isCards() ? $found[0] : null;
    }

    /**
     * @return list<Walkthrough>
     * @throws E2eException deklarace sekce mimo pravidla
     */
    private static function candidates(DatasetReader $reader, DatasetSections $sections, bool $hasMail): array
    {
        $found = $hasMail ? [Walkthrough::cards()] : [];
        foreach ($sections->ids() as $id) {
            if ($reader->listFiles($id) === []) {
                continue;
            }
            try {
                $section = $sections->section($id);
            } catch (DatasetException $e) {
                throw new E2eException($e->getMessage());
            }
            if ($section instanceof DatasetWalkthrough) {
                $found[] = Walkthrough::ofSection($id, $section);
            }
        }
        return $found;
    }
}
