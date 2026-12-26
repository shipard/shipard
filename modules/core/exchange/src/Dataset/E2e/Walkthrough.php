<?php

declare(strict_types=1);

namespace Shipard\Module\Core\Exchange\Dataset\E2e;

/**
 * Průchod vybraný pro sadu ({@see WalkthroughSelector}): buď dnešní průchod
 * karet návrhů (sada s poštou), nebo průchod sekce modulu
 * ({@see DatasetWalkthrough}). Nese jméno souboru scénáře v `tests/e2e/`
 * a u průchodu sekce i její třídu pro ověření na serveru.
 */
final readonly class Walkthrough
{
    public const string KIND_CARDS = 'cards';
    public const string KIND_SECTION = 'section';

    /** Scénář průchodu karet návrhů (#103 F7a). */
    public const string CARDS_SPEC = 'dataset-walkthrough.spec.mjs';

    /** Tvar jména souboru scénáře — jen jméno, žádná cesta. */
    public const string SPEC_PATTERN = '/^[a-z0-9][a-z0-9-]*\.spec\.mjs\z/';

    private function __construct(
        public string $kind,
        /** `cards`, nebo id sekce (= složka v sadě). */
        public string $id,
        public string $spec,
        public ?DatasetWalkthrough $section,
    ) {}

    public static function cards(): self
    {
        return new self(self::KIND_CARDS, self::KIND_CARDS, self::CARDS_SPEC, null);
    }

    /** @throws E2eException jméno scénáře mimo tvar */
    public static function ofSection(string $sectionId, DatasetWalkthrough $section): self
    {
        $spec = $section->specFile();
        if (!self::isValidSpec($spec)) {
            throw new E2eException("Sekce '{$sectionId}': jméno scénáře '{$spec}' není jméno souboru *.spec.mjs v tests/e2e/");
        }
        return new self(self::KIND_SECTION, $sectionId, $spec, $section);
    }

    public static function isValidSpec(string $spec): bool
    {
        return preg_match(self::SPEC_PATTERN, $spec) === 1;
    }

    public function isCards(): bool
    {
        return $this->kind === self::KIND_CARDS;
    }

    /** @return array{kind: string, id: string, spec: string} */
    public function toArray(): array
    {
        return ['kind' => $this->kind, 'id' => $this->id, 'spec' => $this->spec];
    }
}
