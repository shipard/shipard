<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw;

/**
 * Kód zdroje převodu `<kind>-<id>` (#185 task U2): klíč zdroje v evidenci
 * a zároveň název adresáře `raw/<kód>/`. `kind` říká, z jakého systému zdroj
 * je (`oldShipard`), `id` je jeho ID v tom systému.
 *
 * Jediné místo tvaru kódu — `kind` pomlčku nenese, takže kód se dělí na
 * první pomlčce a rozklad je jednoznačný.
 */
final readonly class SourceCode
{
    public const KIND_PATTERN = '/^[a-z][A-Za-z0-9]{1,30}\z/';
    public const ID_PATTERN = '/^[A-Za-z0-9-]{1,40}\z/';

    private function __construct(
        public string $kind,
        public string $id,
    ) {
    }

    /** @throws \InvalidArgumentException když druh nebo ID neodpovídá tvaru */
    public static function fromParts(string $kind, string $id): self
    {
        if (preg_match(self::KIND_PATTERN, $kind) !== 1) {
            throw new \InvalidArgumentException("Invalid source kind '{$kind}': expected a letter followed by 1-30 letters or digits");
        }
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new \InvalidArgumentException("Invalid source ID '{$id}': expected 1-40 letters, digits or dashes");
        }
        return new self($kind, $id);
    }

    /** @throws \InvalidArgumentException když text není kód `<kind>-<id>` */
    public static function parse(string $code): self
    {
        $dash = strpos($code, '-');
        if ($dash === false) {
            throw new \InvalidArgumentException("Invalid source code '{$code}': expected <kind>-<id>");
        }
        return self::fromParts(substr($code, 0, $dash), substr($code, $dash + 1));
    }

    public function code(): string
    {
        return $this->kind . '-' . $this->id;
    }

    public function __toString(): string
    {
        return $this->code();
    }
}
