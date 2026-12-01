<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Transport;

use Shipard\Module\Imports\Core\Raw\AttachmentCheckResult;
use Shipard\Module\Imports\Core\Maps\RefreshResult;
use Shipard\Module\Imports\Core\Raw\Load\LoadResult;
use Shipard\Module\Imports\Core\Raw\SourceCode;

/**
 * Výsledek `raw-fetch` (#185 task U7). Vrací se i tehdy, když se po
 * přepnutí snímku něco nepovedlo (přílohy) — nový snímek už platí a člověk
 * má vidět jeho souhrn; co se nepovedlo, nese {@see $attachmentsError}.
 */
final readonly class FetchResult
{
    /**
     * @param int|null $snapshotId aktivní snímek po běhu; `null` u `--dry-run` bez snímku
     * @param LoadResult|null $load nově načtený snímek; `null` u `--dry-run` a `--att`
     * @param AttachmentCheckResult|null $attachments kontrola příloh; `null`, když snímek seznam nemá nebo kontrola neproběhla
     * @param list<string> $info co o sobě řekl přenos při kontrole
     * @param list<string> $warnings co se nepovedlo, ale běh nezastavilo (úklid na zdroji)
     * @param list<array{step: string, seconds: float}> $steps trvání kroků v pořadí běhu
     * @param RefreshResult|null $maps obnova map po novém snímku (D62); `null`, když neproběhla
     * @param string|null $mapsNote proč obnova map neproběhla (zdroj nemá konektor) — není to chyba
     */
    public function __construct(
        public SourceCode $source,
        public bool $dryRun,
        public ?int $snapshotId,
        public ?LoadResult $load,
        public ?AttachmentCheckResult $attachments,
        public ?string $attachmentsError,
        public array $info,
        public array $warnings,
        public array $steps,
        public ?RefreshResult $maps = null,
        public ?string $mapsNote = null,
    ) {
    }

    /** Hotovo a přílohy kompletní (nebo snímek žádné nemá). */
    public function ok(): bool
    {
        return $this->attachmentsError === null && ($this->attachments === null || $this->attachments->isComplete());
    }
}
