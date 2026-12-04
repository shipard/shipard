<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui\Preview;

use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\Preview\PreviewKinds;

/**
 * Náhledy oblastí převodu (#185 D99) — obsah, který stránka Převod dat
 * ukáže pod oblastí: úvodní věta ({@see PreviewSentence}) a bloky druhu,
 * který oblast deklaruje v plánu (`preview`). Oblast bez deklarace náhled
 * nemá.
 */
final class AreaPreviews
{
    /** @var array<string, class-string<AreaPreview>> druh z {@see PreviewKinds} → třída */
    public const CLASSES = [
        PreviewKinds::PARAMETERS => ParametersPreview::class,
        PreviewKinds::TABLE      => TablePreview::class,
        PreviewKinds::OWN_PERSON => OwnPersonPreview::class,
        PreviewKinds::PERSONS    => PersonsPreview::class,
        PreviewKinds::ACCOUNTS   => AccountsPreview::class,
        PreviewKinds::ITEMS      => ItemsPreview::class,
        PreviewKinds::RECORDS    => RecordsPreview::class,
    ];

    public function __construct(private readonly PreviewContext $context)
    {
    }

    /**
     * @return list<array<string, mixed>> bloky sdílených typů obsahu;
     *         prázdné = oblast náhled nemá
     */
    public function blocks(AreaStatus $status): array
    {
        $class = self::CLASSES[(string) $status->area->preview?->kind] ?? null;
        if ($class === null) {
            return [];
        }
        $result = (new $class())->read($this->context, $status);
        return [
            ['type' => 'text', 'text' => PreviewSentence::of($status, $result, $this->context->texts)],
            ...$result->blocks,
        ];
    }
}
