<?php

declare(strict_types=1);

namespace Shipard\Module\Docs\Core\Defaults;

/**
 * Kód DPH, který řádku dává jeho položka v kontextu hlavičky
 * ({@see DocRowDefaults::vatCodeFor()}, #223 D8, D10, D12) — tři výsledky,
 * které volající nesmí splést, proto je rozlišuje `source`, ne `null`:
 *
 *  - {@see RowVatCodeSource::Group} — kód dala daňová skupina položky,
 *  - {@see RowVatCodeSource::GroupWithoutCode} — skupina k datu sazby kód
 *    nemá: řádek zůstává **výslovně bez kódu** a nic se nedosazuje (D12),
 *  - {@see RowVatCodeSource::Default} — skupina se nepoužila (položka ji
 *    nemá, doklad není prodej v tuzemsku): výchozí kód jako dřív, `code`
 *    je `null`, když nabídka hlavičky žádný nemá.
 */
final readonly class RowVatCode
{
    private function __construct(
        public RowVatCodeSource $source,
        public ?string $code,
        /** Daňová skupina položky, která rozhodla; u výchozího kódu `null`. */
        public ?int $vatGroup,
        /** Datum sazby řádku, ke kterému se skupina vyhodnotila. */
        public ?string $date,
    ) {
    }

    public static function fromGroup(string $code, int $vatGroup, string $date): self
    {
        return new self(RowVatCodeSource::Group, $code, $vatGroup, $date);
    }

    public static function groupWithoutCode(int $vatGroup, string $date): self
    {
        return new self(RowVatCodeSource::GroupWithoutCode, null, $vatGroup, $date);
    }

    public static function default(?string $code): self
    {
        return new self(RowVatCodeSource::Default, $code, null, null);
    }

    /** Rozhodla daňová skupina položky — kódem, nebo tím, že žádný nemá? */
    public function decidedByGroup(): bool
    {
        return $this->source !== RowVatCodeSource::Default;
    }
}
