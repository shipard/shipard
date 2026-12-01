<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Transport;

use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Connector\TransportOffer;
use Shipard\Module\Imports\Core\Connector\TransportOffering;
use Shipard\Module\Imports\Core\Raw\SourceCode;

/**
 * Jediné místo, kde se párování zdroje převodu ověřuje proti konektoru
 * a registru přenosů (#185 D51, D54, task U4, U7 krok 1). Sdílí ho zápis
 * (`raw-source set`), přehledy i `raw-fetch`:
 *
 *  1. druh zdroje má ve zdroji dat konektor,
 *  2. konektor tento druh přenosu nabízí,
 *  3. druh přenosu je v registru `importTransports`,
 *  4. parametry z nabídky konektoru přenosu vyhovují,
 *  5. nastavení párování přenosu vyhovuje.
 *
 * Nic nezapisuje a na zdroj nesahá.
 */
final readonly class PairingResolver
{
    public function __construct(
        private ImportConnectors $connectors,
        private ImportTransports $transports,
    ) {
    }

    /**
     * Druhy přenosu, které konektor druhu zdroje nabízí. `null` = druh
     * nemá konektor; prázdný seznam = konektor umí jen ruční načtení.
     *
     * @return list<string>|null
     */
    public function offeredTypes(string $kind): ?array
    {
        $connector = $this->connectors->get($kind);
        if ($connector === null) {
            return null;
        }
        return array_keys($this->offersOf($kind));
    }

    /**
     * Ověří párování, které se teprve má zapsat.
     *
     * @param array<string, string> $settings
     */
    public function check(SourceCode $code, string $transportType, array $settings): ResolvedPairing
    {
        $problems = [];
        $offer = null;

        if (!$this->connectors->has($code->kind)) {
            $problems[] = "source kind '{$code->kind}' has no connector in this data source"
                . ' — enable the module that declares it (shpd-ds ds-module enable <id>)';
        } else {
            $offers = $this->offersOf($code->kind);
            $offer = $offers[$transportType] ?? null;
            if ($offer === null) {
                $problems[] = "the connector of source kind '{$code->kind}' does not offer the transport '{$transportType}' — "
                    . ($offers === []
                        ? 'it offers no transport, its snapshots are loaded by hand (shpd-ds raw-load)'
                        : 'it offers: ' . implode(', ', array_keys($offers)));
            }
        }

        $transport = $this->transports->get($transportType);
        if ($transport === null) {
            $known = $this->transports->types();
            $problems[] = "transport '{$transportType}' is not registered in this data source"
                . ($known === [] ? '' : ' — registered: ' . implode(', ', $known));
        }

        if ($transport !== null && $offer !== null) {
            foreach ($transport->checkOffer($offer->params) as $problem) {
                $problems[] = "offer of the connector for '{$transportType}': {$problem}";
            }
        }
        if ($transport !== null) {
            foreach ($transport->checkSettings($settings) as $problem) {
                $problems[] = $problem;
            }
        }

        return new ResolvedPairing($code, $transportType, $settings, $transport, $offer, $problems);
    }

    /**
     * Párování zdroje podle `main.json`; `null` = zdroj spárovaný není.
     * Položka neplatného tvaru se vrací s jejími problémy.
     */
    public function resolve(SourceCode $code, ImportSourceSettings $settings): ?ResolvedPairing
    {
        $pairing = $settings->get($code);
        if ($pairing !== null) {
            return $this->check($code, $pairing->transport, $pairing->settings);
        }
        $problems = $settings->problemsOf($code);
        if ($problems === []) {
            return null;
        }
        return new ResolvedPairing(
            $code,
            null,
            [],
            null,
            null,
            array_map(static fn (string $problem): string => 'importSources in config/main.json: ' . $problem, $problems),
        );
    }

    /** @return array<string, TransportOffer> druh přenosu → první položka nabídky */
    private function offersOf(string $kind): array
    {
        $connector = $this->connectors->get($kind);
        if (!$connector instanceof TransportOffering) {
            return [];
        }
        $offers = [];
        foreach ($connector->transports() as $offer) {
            $offers[$offer->type] ??= $offer;
        }
        return $offers;
    }
}
