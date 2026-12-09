<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Docs\Core;

use Dibi\Connection;
use Dibi\Row;
use PHPUnit\Framework\TestCase;
use Shipard\Tests\Fixtures\Module\Docs\Core\TestableDocsHeadsDocument;

/**
 * Druh na hlavičce dokladu (#197 D7, U2, U5): musí existovat, nebýt smazaný
 * a patřit k typu dokladu; režim řady validace nevynucuje.
 */
class DocDocumentDocKindTest extends TestCase
{
    /** Dokument nad řadou vydaných faktur, druhy čte z pole. */
    private function doc(): TestableDocsHeadsDocument
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetch')->willReturnCallback(
            static fn (string $sql): ?Row => str_contains($sql, 'docs_core_number_series')
                ? new Row(['doc_type' => 'invno', 'cash_desk' => null, 'warehouse' => null])
                : new Row(['id' => 1]),
        );
        $doc = new class extends TestableDocsHeadsDocument {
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
        $doc->setDb($db);
        return $doc;
    }

    /** @return list<string> kódy chyb pole `doc_kind` */
    private function kindErrors(array &$data): array
    {
        $errors = array_filter(
            $this->doc()->validate($data)->toArray(),
            static fn (array $e): bool => $e['column'] === 'doc_kind',
        );
        return array_values(array_column($errors, 'code'));
    }

    /** @return array<string, mixed> */
    private function concept(array $overrides = []): array
    {
        return array_merge([
            'docState'        => 10,
            'number_series'   => 1,
            'issue_date'      => '2026-05-06',
            'accounting_date' => '2026-05-06',
        ], $overrides);
    }

    public function testDocumentWithoutKindIsValid(): void
    {
        $data = $this->concept();
        $this->assertSame([], $this->kindErrors($data));
        $this->assertArrayNotHasKey('doc_kind', $data, 'chybějící klíč se nepřidává');

        $data = $this->concept(['doc_kind' => '']);
        $this->assertSame([], $this->kindErrors($data));
        $this->assertNull($data['doc_kind']);
    }

    public function testKindOfTheDocumentTypePasses(): void
    {
        $data = $this->concept(['doc_kind' => 11]);
        $this->assertSame([], $this->kindErrors($data));
    }

    /** Typ dokladu je z řady (`denormalizeFromSeries`), ne z payloadu. */
    public function testKindOfAnotherTypeIsRejected(): void
    {
        $data = $this->concept(['doc_kind' => 21, 'doc_type' => 'invni']);
        $this->assertSame(['doc_kind_type_mismatch'], $this->kindErrors($data));
    }

    /** U5: smazaný druh je chyba, archivovaný projde (historie, import). */
    public function testDeletedKindFailsArchivedPasses(): void
    {
        $data = $this->concept(['doc_kind' => 13]);
        $this->assertSame(['invalid_state'], $this->kindErrors($data));

        $data = $this->concept(['doc_kind' => 12]);
        $this->assertSame([], $this->kindErrors($data));

        $data = $this->concept(['doc_kind' => 99]);
        $this->assertSame(['not_found'], $this->kindErrors($data));
    }

    public function testKindIsCheckedInImportModeToo(): void
    {
        $data = $this->concept(['doc_kind' => 21, '_importNumber' => 'FV-1']);
        $this->assertSame(['doc_kind_type_mismatch'], $this->kindErrors($data));
    }
}
