<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Base\Persons;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Viewer\ViewerFilter;
use Shipard\Module\Base\Persons\PersonsViewer;

/**
 * Filtr typu osoby (#213 U13): vlastní tlačítko lišty s volbami z cfgItem
 * `base.persons.personTypes`, podmínka nad sloupcem `person_type`.
 */
class PersonsViewerTypeFilterTest extends TestCase
{
    /** @var list<mixed> argumenty posledního fetchAll */
    private array $captured = [];

    public function testOffersPersonTypesFromConfigInTheBar(): void
    {
        $filters = $this->viewer()->getFilters();

        $this->assertSame([PersonsViewer::FILTER_PERSON_TYPE], array_column($filters, 'id'));
        $this->assertSame('select', $filters[0]['type']);
        $this->assertSame(ViewerFilter::PLACEMENT_BAR, $filters[0]['placement']);
        $this->assertSame(
            [
                ['value' => '1', 'label' => 'Fyzická osoba'],
                ['value' => '2', 'label' => 'Firma'],
                ['value' => '0', 'label' => 'Neurčeno'],
            ],
            $filters[0]['options'],
            'Neurčeno až na konci (#213, proklik)',
        );
        $this->assertArrayNotHasKey('default', $filters[0]);
    }

    public function testWithoutConfigThereIsNoFilter(): void
    {
        $viewer = new PersonsViewer($this->db(), 'base_persons_persons');

        $this->assertSame([], $viewer->getFilters());
    }

    public function testTypeFiltersByThePersonTypeColumn(): void
    {
        $this->viewer()->selectRows(null, [['id' => 'person_type', 'value' => '2']], 0);

        $this->assertStringContainsString('`person_type` = %i', $this->sql());
        $this->assertContains(2, $this->captured);
    }

    public function testUndefinedTypeIsAValueLikeAnyOther(): void
    {
        $this->viewer()->selectRows(null, [['id' => 'person_type', 'value' => '0']], 0);

        $this->assertStringContainsString('`person_type` = %i', $this->sql());
        $this->assertContains(0, $this->captured);
    }

    #[DataProvider('noTypeValues')]
    public function testAllAndInvalidTypeAddNoCondition(mixed $value): void
    {
        $filters = $value === null ? [] : [['id' => 'person_type', 'value' => $value]];
        $this->viewer()->selectRows(null, $filters, 0);

        $this->assertStringNotContainsString('`person_type` =', $this->sql());
    }

    /** @return array<string, array{mixed}> */
    public static function noTypeValues(): array
    {
        return [
            'bez filtru'      => [null],
            'Vše'             => [''],
            'typ mimo nabídku' => ['9'],
            'text'            => ['company'],
            'výraz'           => ['2 OR 1=1'],
            'pole'            => [['2']],
        ];
    }

    public function testTypeLabelComesFromTheOptions(): void
    {
        $this->assertSame(
            ['person_type' => 'Firma'],
            $this->viewer()->filterValueLabels(['person_type' => '2']),
        );
    }

    private function viewer(): PersonsViewer
    {
        $config = $this->createMock(ConfigRuntime::class);
        $config->method('cfgItem')->willReturnCallback(static fn(string $id): mixed => $id === 'base.persons.personTypes'
            ? [
                '0' => ['name' => 'Neurčeno'],
                '1' => ['name' => 'Fyzická osoba'],
                '2' => ['name' => 'Firma'],
            ]
            : null);
        $viewer = new PersonsViewer($this->db(), 'base_persons_persons');
        $viewer->setConfig($config);
        return $viewer;
    }

    private function db(): DataSourceConnection
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchAll')->willReturnCallback(function (...$args): array {
            $this->captured = $args;
            return [];
        });
        return $db;
    }

    private function sql(): string
    {
        return (string) ($this->captured[0] ?? '');
    }
}
