<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui\Preview;

/**
 * Co náhled oblasti přečetl: bloky obsahu a počty řádků pro úvodní větu
 * ({@see PreviewSentence}).
 */
final readonly class PreviewResult
{
    /**
     * @param list<array<string, mixed>> $blocks bloky sdílených typů obsahu
     * @param int|null $rows živé řádky oblasti v cíli; `null` = oblast řádky
     *        nemá (parametry)
     * @param int|null $lineageRows z nich s původem převodu; `null` = cílová
     *        tabulka původ nenese
     */
    public function __construct(
        public array $blocks = [],
        public ?int $rows = null,
        public ?int $lineageRows = null,
    ) {
    }
}
