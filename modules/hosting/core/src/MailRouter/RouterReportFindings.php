<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\MailRouter;

/**
 * Nálezy neplatného reportu mail-routeru (#208 U16): seznam `{path, code,
 * message}` s cestou do payloadu (`dataSources.3.day`). Příznak
 * `formatUnsupported` = neznámý `format` — endpoint ho hlásí jiným kódem
 * (422 `REPORT_FORMAT_UNSUPPORTED`) a další pravidla se pak nehodnotí.
 */
final class RouterReportFindings
{
    /** @param list<array{path: string, code: string, message: string}> $findings */
    public function __construct(
        public readonly array $findings,
        public readonly bool $formatUnsupported = false,
    ) {}

    /** @return list<string> cesty nálezů v pořadí výskytu */
    public function paths(): array
    {
        return array_map(static fn (array $f): string => $f['path'], $this->findings);
    }
}
