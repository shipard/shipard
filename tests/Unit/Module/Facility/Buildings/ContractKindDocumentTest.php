<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Facility\Buildings;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Document\ValidationResult;
use Shipard\Module\Facility\Buildings\ContractKindDocument;

/** Spy: uložené druhy, počty smluv a kódy jiných druhů z polí. */
class TestableContractKindDocument extends ContractKindDocument
{
    /** @var array<int, array<string, mixed>> */
    public array $rows = [];
    /** @var array<int, int> id druhu → počet smluv mimo koš */
    public array $used = [];
    /** @var array<string, int> kód → id druhu, který ho má */
    public array $codes = [];
    /** @var array<int, array<string, mixed>> místa (id → docState, kind_type) */
    public array $places = [];

    protected function loadKindRow(int $id): ?array
    {
        return $this->rows[$id] ?? null;
    }

    protected function countContractsUsingKind(int $kindId): int
    {
        return $this->used[$kindId] ?? 0;
    }

    protected function findCodeOwner(string $code, ?int $excludeId): ?int
    {
        $owner = $this->codes[$code] ?? null;
        return $owner !== null && $owner !== $excludeId ? $owner : null;
    }

    protected function loadPlace(int $placeId): ?array
    {
        return $this->places[$placeId] ?? null;
    }
}

/**
 * Druh smlouvy (#174 D18): typ, vzorec čísla, zámek typu a koš použitého
 * druhu; výchozí místo podle typu druhu (#185 D129).
 */
class ContractKindDocumentTest extends TestCase
{
    use BuildingsConfig;

    private function document(): TestableContractKindDocument
    {
        $document = new TestableContractKindDocument();
        $document->setConfig($this->buildingsConfig());
        $document->places = [
            201 => ['id' => 201, 'docState' => 40, 'kind_type' => 'room'],
            50 => ['id' => 50, 'docState' => 40, 'kind_type' => 'spot'],
            60 => ['id' => 60, 'docState' => 90, 'kind_type' => 'room'],
        ];
        return $document;
    }

    /** @return array<string, mixed> */
    private static function kind(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Kancelář', 'type' => 'office', 'number_code' => 'KA',
            'number_pattern' => '%C-%Y-%4', 'reset_scope' => 'yearly', 'docState' => 10,
        ];
    }

    /** @return list<string> */
    private static function codes(ValidationResult $result): array
    {
        return array_map(static fn ($e): string => $e->column . ':' . $e->code, $result->getErrors());
    }

    public function testValidKindPasses(): void
    {
        $data = self::kind();
        $this->assertSame([], self::codes($this->document()->validate($data)));
    }

    public function testNameAndTypeAreRequiredAndTypeMustBeKnown(): void
    {
        $data = self::kind(['name' => '  ', 'type' => '']);
        $this->assertSame(['name:required', 'type:required'], self::codes($this->document()->validate($data)));

        $data = self::kind(['type' => 'cellar']);
        $this->assertSame(['type:invalid'], self::codes($this->document()->validate($data)));
    }

    public function testPatternWithCodePlaceholderNeedsTheKindCode(): void
    {
        $data = self::kind(['number_code' => '']);
        $this->assertSame(['number_code:required_for_pattern'], self::codes($this->document()->validate($data)));

        $data = self::kind(['number_code' => null, 'number_pattern' => '%Y-%4']);
        $this->assertSame([], self::codes($this->document()->validate($data)), 'vzorec bez %C kód nepotřebuje');
    }

    public function testPatternMustBeFilledKnownAndCarryASequence(): void
    {
        $data = self::kind(['number_pattern' => '']);
        $this->assertSame(['number_pattern:required'], self::codes($this->document()->validate($data)));

        $data = self::kind(['number_pattern' => '%C-%Y-%Q']);
        $this->assertSame(['number_pattern:unknown_placeholder'], self::codes($this->document()->validate($data)));

        $data = self::kind(['number_pattern' => '%C-%Y']);
        $this->assertSame(['number_pattern:sequence_required'], self::codes($this->document()->validate($data)));
    }

    public function testYearlyResetNeedsTheYearInThePattern(): void
    {
        // Bez roku by se čísla po roce opakovala — číslo smlouvy je unikátní.
        $data = self::kind(['number_pattern' => '%C-%4']);
        $this->assertSame(['number_pattern:year_required'], self::codes($this->document()->validate($data)));

        $data = self::kind(['number_pattern' => '%C-%4', 'reset_scope' => 'continuous']);
        $this->assertSame([], self::codes($this->document()->validate($data)));

        $data = self::kind(['number_pattern' => '%C%y%4']);
        $this->assertSame([], self::codes($this->document()->validate($data)));
    }

    public function testUnknownResetScopeIsAnError(): void
    {
        $data = self::kind(['reset_scope' => 'fiscal_year']);
        $this->assertContains('reset_scope:invalid', self::codes($this->document()->validate($data)));
    }

    public function testCodeOfAnotherKindIsADuplicate(): void
    {
        $document = $this->document();
        $document->codes = ['KA' => 3];

        $data = self::kind();
        $this->assertSame(['number_code:duplicate'], self::codes($document->validate($data)));

        $data = self::kind(['id' => 3]);
        $document->rows[3] = ['id' => 3, 'type' => 'office', 'docState' => 10];
        $this->assertSame([], self::codes($document->validate($data)), 'vlastní kód není duplicita');
    }

    public function testTypeIsLockedOnceTheKindLeftDraft(): void
    {
        $document = $this->document();
        $document->rows[5] = ['id' => 5, 'type' => 'office', 'docState' => 40];

        $data = self::kind(['id' => 5, 'type' => 'flat', 'docState' => 40]);
        $this->assertSame(['type:typeLocked'], self::codes($document->validate($data)));

        // Ani v opravě — smlouvy druhu si typ nesou denormalizovaný.
        $document->rows[5]['docState'] = 80;
        $data = self::kind(['id' => 5, 'type' => 'flat', 'docState' => 80]);
        $this->assertSame(['type:typeLocked'], self::codes($document->validate($data)));

        $data = self::kind(['id' => 5, 'type' => 'office', 'docState' => 80, 'name' => 'Kanceláře']);
        $this->assertSame([], self::codes($document->validate($data)), 'beze změny typu jde druh upravit');
    }

    public function testTypeOfAKindCreatedByConversionIsLocked(): void
    {
        // #185 D128: převod zakládá druh rovnou V pořádku s původem záznamu.
        // Změna vstupu Typ u převedeného druhu proto skončí nálezem převodu —
        // dokument se kvůli tomu nemění, cesta je Reset oblasti nebo Přestavět z rozhodnutí.
        $document = $this->document();
        $lineage = ['source_kind' => 'import.oldShipard', 'source_ref' => '12'];

        $data = self::kind(['docState' => 40] + $lineage);
        $this->assertSame([], self::codes($document->validate($data)), 'založení rovnou V pořádku projde');

        $document->rows[7] = ['id' => 7, 'type' => 'office', 'docState' => 40];
        $data = self::kind(['id' => 7, 'type' => 'parking', 'docState' => 40] + $lineage);
        $this->assertSame(['type:typeLocked'], self::codes($document->validate($data)), 'ani druh bez smluv');
    }

    public function testTypeOfADraftKindMayChangeUnlessAContractUsesIt(): void
    {
        $document = $this->document();
        $document->rows[5] = ['id' => 5, 'type' => 'office', 'docState' => 10];

        $data = self::kind(['id' => 5, 'type' => 'flat']);
        $this->assertSame([], self::codes($document->validate($data)));

        $document->used[5] = 1;
        $data = self::kind(['id' => 5, 'type' => 'flat']);
        $this->assertSame(['type:typeLocked'], self::codes($document->validate($data)));
    }

    public function testUsedKindCannotGoToTrashButCanBeArchived(): void
    {
        $document = $this->document();
        $document->rows[5] = ['id' => 5, 'type' => 'office', 'docState' => 40];
        $document->used[5] = 2;

        $data = self::kind(['id' => 5, 'docState' => 90]);
        $this->assertSame(['_form:in_use'], self::codes($document->validate($data)));

        $data = self::kind(['id' => 5, 'docState' => 70]);
        $this->assertSame([], self::codes($document->validate($data)), 'archivovat jde vždy');

        $document->used[5] = 0;
        $data = self::kind(['id' => 5, 'docState' => 90]);
        $this->assertSame([], self::codes($document->validate($data)), 'nepoužitý druh do koše jde');
    }

    // ── Výchozí místo (#185 D129) ───────────────────────────────────────────

    public function testDefaultPlaceMustBeOfATypeTheKindTypeAllows(): void
    {
        $data = self::kind(['default_place' => 201]);
        $this->assertSame([], self::codes($this->document()->validate($data)));

        $data = self::kind(['default_place' => 50]);
        $result = $this->document()->validate($data);
        $this->assertSame(['default_place:place_type'], self::codes($result));
        $this->assertSame('Místo typu Místo druh typu Kancelář mít nemůže.', $result->getErrors()[0]->message);

        // Typ s libovolnými místy bere každé.
        $data = self::kind(['type' => 'other', 'default_place' => 50]);
        $this->assertSame([], self::codes($this->document()->validate($data)));
    }

    public function testTrashedDefaultPlaceIsAnError(): void
    {
        $data = self::kind(['default_place' => 60]);
        $this->assertSame(['default_place:invalid_state'], self::codes($this->document()->validate($data)));
    }

    public function testKindTypeWithoutPlacesCannotHaveADefaultPlace(): void
    {
        $document = new TestableContractKindDocument();
        $document->setConfig($this->buildingsConfig([
            \Shipard\Module\Facility\Buildings\ContractTypes::CFG_ITEM => [
                'service' => ['name' => 'Služba', 'places' => 'none'],
            ],
        ]));
        $document->places = [201 => ['id' => 201, 'docState' => 40, 'kind_type' => 'room']];

        $data = self::kind(['type' => 'service', 'default_place' => 201]);
        $result = $document->validate($data);
        $this->assertSame(['default_place:not_allowed'], self::codes($result));
        $this->assertStringContainsString('Druh typu Služba výchozí místo mít nemůže', $result->getErrors()[0]->message);

        $data = self::kind(['type' => 'service', 'default_place' => null]);
        $this->assertSame([], self::codes($document->validate($data)));
    }

    public function testChangingTheTypeChecksTheStoredDefaultPlace(): void
    {
        // Uložení bez klíče místa: pravidlo čte uložené — místo nezmizí potichu.
        $document = $this->document();
        $document->rows[5] = ['id' => 5, 'type' => 'office', 'default_place' => 201, 'docState' => 10];

        $data = self::kind(['id' => 5, 'type' => 'parking']);
        $this->assertSame(['default_place:place_type'], self::codes($document->validate($data)));
        $this->assertArrayNotHasKey('default_place', $data, 'validace hodnotu nemění');

        $data = self::kind(['id' => 5, 'type' => 'parking', 'default_place' => 50]);
        $this->assertSame([], self::codes($document->validate($data)), 'se změnou místa typ změnit jde');

        $data = self::kind(['id' => 5, 'type' => 'parking', 'default_place' => null]);
        $this->assertSame([], self::codes($document->validate($data)), 'bez místa také');
    }

    public function testKindWithATrashedDefaultPlaceCanStillGoToTrash(): void
    {
        $document = $this->document();
        $document->rows[5] = ['id' => 5, 'type' => 'office', 'default_place' => 60, 'docState' => 40];

        $data = self::kind(['id' => 5, 'docState' => 40]);
        $this->assertSame(['default_place:invalid_state'], self::codes($document->validate($data)));

        $data = self::kind(['id' => 5, 'docState' => 90]);
        $this->assertSame([], self::codes($document->validate($data)));
    }

    public function testBeforeSaveEmptiesTheDefaultPlace(): void
    {
        $data = self::kind(['default_place' => '']);
        $this->document()->beforeSave($data);
        $this->assertNull($data['default_place']);

        $data = self::kind(['default_place' => '201']);
        $this->document()->beforeSave($data);
        $this->assertSame(201, $data['default_place']);

        $data = self::kind();
        $this->document()->beforeSave($data);
        $this->assertArrayNotHasKey('default_place', $data, 'chybějící klíč zůstává chybějící');
    }

    public function testBeforeSaveTrimsAndEmptiesOptionalTexts(): void
    {
        $data = self::kind(['name' => '  Kancelář ', 'number_code' => '  ', 'notice' => ' ', 'number_pattern' => ' %Y-%4 ']);
        $this->document()->beforeSave($data);

        $this->assertSame('Kancelář', $data['name']);
        $this->assertSame('%Y-%4', $data['number_pattern']);
        $this->assertNull($data['number_code']);
        $this->assertNull($data['notice']);
    }
}
