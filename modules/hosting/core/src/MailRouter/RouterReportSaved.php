<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\MailRouter;

/**
 * Výsledek `RouterReportStore::save()` — tvar odpovědi endpointu reportu
 * (`accepted` = uložené řádky, `unknownKeys` = přeskočené klíče DS).
 */
final class RouterReportSaved
{
    public function __construct(
        public readonly int $dataSources,
        public readonly int $refusals,
        public readonly int $unknownKeys,
    ) {}

    /** @return array{ok: true, accepted: array{dataSources: int, refusals: int}, unknownKeys: int} */
    public function toResponse(): array
    {
        return [
            'ok' => true,
            'accepted' => ['dataSources' => $this->dataSources, 'refusals' => $this->refusals],
            'unknownKeys' => $this->unknownKeys,
        ];
    }
}
