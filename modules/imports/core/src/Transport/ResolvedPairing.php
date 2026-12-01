<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Transport;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Module\Imports\Core\Connector\TransportOffer;
use Shipard\Module\Imports\Core\Raw\RawPaths;
use Shipard\Module\Imports\Core\Raw\SourceCode;

/**
 * Párování zdroje převodu ověřené proti konektoru a registru přenosů
 * (#185 D51, D54): druh přenosu, jeho instance, položka nabídky konektoru
 * a nastavení — nebo seznam toho, proč párování použít nejde.
 */
final readonly class ResolvedPairing
{
    /**
     * @param string|null $transportType `null` = položka v `main.json` nemá platný tvar
     * @param array<string, string> $settings
     * @param list<string> $problems prázdné = párování jde použít
     */
    public function __construct(
        public SourceCode $source,
        public ?string $transportType,
        public array $settings,
        public ?ImportTransport $transport,
        public ?TransportOffer $offer,
        public array $problems,
    ) {
    }

    public function usable(): bool
    {
        return $this->problems === [] && $this->transport !== null && $this->offer !== null;
    }

    /** @throws \LogicException párování s problémy kontext nemá */
    public function context(
        DataSourceConfig $dsConfig,
        RawPaths $paths,
        bool $expectsAttachments = false,
        ?int $attachmentsBytes = null,
    ): FetchContext {
        if (!$this->usable()) {
            throw new \LogicException("The pairing of source {$this->source} is not usable");
        }
        return new FetchContext($this->source, $this->settings, $this->offer->params, $dsConfig, $paths, $expectsAttachments, $attachmentsBytes);
    }
}
