<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Docs\Core;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Docs\Core\NumberSeriesDocument;

/** Druh dokladů na číselné řadě (#197 D7, U1, U5): režim, výchozí druh, typ a stav druhu. */
class NumberSeriesDocumentDocKindTest extends TestCase
{
    /** Dokument, který druhy čte z pole místo z databáze. */
    private function doc(): NumberSeriesDocument
    {
        return new class extends NumberSeriesDocument {
            protected function loadDocKind(int $id): array|null|false
            {
                return [
                    11 => ['id' => 11, 'name' => 'Členské příspěvky', 'code' => 'clenske', 'doc_type' => 'invno', 'docState' => 40],
                    12 => ['id' => 12, 'name' => 'Archivní druh', 'code' => 'archiv', 'doc_type' => 'invno', 'docState' => 70],
                    13 => ['id' => 13, 'name' => 'Smazaný druh', 'code' => 'smazany', 'doc_type' => 'invno', 'docState' => 90],
                    21 => ['id' => 21, 'name' => 'Zálohy na energie', 'code' => 'energie', 'doc_type' => 'invni', 'docState' => 40],
                ][$id] ?? null;
            }
        };
    }

    /** @return array<string, mixed> */
    private function series(array $overrides = []): array
    {
        return array_merge([
            'name'               => 'Faktury vydané',
            'doc_type'           => 'invno',
            'doc_number_code'    => 'A',
            'doc_number_pattern' => '%D%y%C%4',
            'reset_scope'        => 'fiscal_year',
        ], $overrides);
    }

    /** @return list<string> kódy chyb pole `doc_kind` */
    private function kindErrors(array &$data, string $column = 'doc_kind'): array
    {
        $errors = array_filter(
            $this->doc()->validate($data)->toArray(),
            static fn (array $e): bool => $e['column'] === $column,
        );
        return array_values(array_column($errors, 'code'));
    }

    public function testSeriesWithoutKindSettingsIsValid(): void
    {
        $data = $this->series();
        $this->assertSame([], $this->kindErrors($data));
    }

    public function testFixedModeRequiresKind(): void
    {
        $data = $this->series(['doc_kind_mode' => 'fixed', 'doc_kind' => null]);
        $this->assertSame(['required'], $this->kindErrors($data));

        $data = $this->series(['doc_kind_mode' => 'fixed', 'doc_kind' => 11]);
        $this->assertSame([], $this->kindErrors($data));
    }

    public function testChooseModeAllowsEmptyKind(): void
    {
        $data = $this->series(['doc_kind_mode' => 'choose', 'doc_kind' => '']);
        $this->assertSame([], $this->kindErrors($data));
        $this->assertNull($data['doc_kind'], 'prázdná hodnota se ukládá jako NULL');
    }

    public function testKindMustHaveTheTypeOfTheSeries(): void
    {
        $data = $this->series(['doc_kind_mode' => 'choose', 'doc_kind' => 21]);
        $this->assertSame(['doc_kind_type_mismatch'], $this->kindErrors($data));
    }

    /** U5: smazaný druh je chyba, archivovaný projde. */
    public function testDeletedKindFailsArchivedPasses(): void
    {
        $data = $this->series(['doc_kind_mode' => 'fixed', 'doc_kind' => 13]);
        $this->assertSame(['invalid_state'], $this->kindErrors($data));

        $data = $this->series(['doc_kind_mode' => 'fixed', 'doc_kind' => 12]);
        $this->assertSame([], $this->kindErrors($data));

        $data = $this->series(['doc_kind_mode' => 'fixed', 'doc_kind' => 99]);
        $this->assertSame(['not_found'], $this->kindErrors($data));
    }

    public function testModeWithoutKindsClearsTheKind(): void
    {
        $data = $this->series(['doc_kind_mode' => 'none', 'doc_kind' => 21]);
        $this->assertSame([], $this->kindErrors($data), 'druh se zahodí, jeho typ se nekontroluje');
        $this->assertNull($data['doc_kind']);
    }

    public function testUnknownModeIsRejected(): void
    {
        $data = $this->series(['doc_kind_mode' => 'sometimes']);
        $this->assertSame(['invalid_value'], $this->kindErrors($data, 'doc_kind_mode'));
    }
}
