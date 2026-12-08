<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Docs;

use Shipard\Api\DocumentLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Tests\Integration\IntegrationTestCase;

/**
 * Použitý druh dokladu nejde do koše (#197 U8) produkční cestou: uložení
 * přes TableGateway s registrovanými dokumenty. Druh, který nese číselná
 * řada mimo koš, přechod do stavu Smazáno odmítne (`in_use`), do archivu
 * jde; po smazání řady jde do koše i druh.
 */
class DocKindTrashGatewayTest extends IntegrationTestCase
{
    private const KINDS = 'docs_core_kinds';
    private const SERIES = 'docs_core_number_series';

    private ?int $kindId = null;
    private ?int $seriesId = null;

    private function gateway(string $table): TableGateway
    {
        $resolver = new ModulePathResolver([dirname(__DIR__, 3) . '/modules']);
        return new TableGateway(
            $table,
            $this->db->getDibiConnection(),
            DocumentLoader::load($this->dsConfig, $resolver),
            $this->tables[$table]->childTables,
            ConfigRuntime::load($this->realDsPath, 'cs'),
            $this->dsConfig,
            null,
            $this->tables[$table]->docStates,
            $this->tables[$table],
        );
    }

    protected function onTearDown(): void
    {
        $dibi = $this->db->getDibiConnection();
        if ($this->seriesId !== null) {
            $dibi->delete(self::SERIES)->where('id = %i', $this->seriesId)->execute();
        }
        if ($this->kindId !== null) {
            $dibi->delete(self::KINDS)->where('id = %i', $this->kindId)->execute();
        }
    }

    public function testKindCarriedBySeriesCannotGoToTrash(): void
    {
        if (!isset($this->tables[self::KINDS])) {
            $this->markTestSkipped('Zdroj dat nemá tabulku druhů dokladu — spusť ds-upgrade');
        }
        $this->assertTrue($this->tables[self::KINDS]->stateTransitionsRunDocumentHooks);

        $kinds = $this->gateway(self::KINDS);
        $suffix = substr(uniqid(), -6);

        $created = $kinds->saveDocument([
            'name' => 'IT druh ' . $suffix, 'doc_type' => 'invno', 'docState' => 40, 'docStateMain' => 3,
        ]);
        $this->assertTrue($created->isSuccess(), 'Založení druhu: ' . json_encode($created->getValidation()?->toArray()));
        $this->kindId = (int) $created->getData()['id'];

        // Řada v archivu: druh nese (není v koši), čísla nepřiděluje a kolizi čísel nehlídá.
        $series = $this->gateway(self::SERIES)->saveDocument([
            'name' => 'IT řada ' . $suffix, 'doc_type' => 'invno',
            'doc_number_code' => '', 'doc_number_pattern' => '%D%y%C%4', 'reset_scope' => 'fiscal_year',
            'doc_kind_mode' => 'choose', 'doc_kind' => $this->kindId,
            'docState' => 70, 'docStateMain' => 4,
        ]);
        $this->assertTrue($series->isSuccess(), 'Založení řady: ' . json_encode($series->getValidation()?->toArray()));
        $this->seriesId = (int) $series->getData()['id'];

        // Přechod stavu z tlačítka: celý uložený řádek s novým stavem.
        $stored = $kinds->loadDocument($this->kindId);
        $toTrash = $kinds->saveDocument(['docState' => 90, 'docStateMain' => 5] + $stored);
        $this->assertFalse($toTrash->isSuccess());
        $errors = $toTrash->getValidation()?->toArray() ?? [];
        $this->assertSame(['_form:in_use'], array_map(
            static fn(array $e): string => $e['column'] . ':' . $e['code'],
            $errors,
        ));
        $this->assertStringContainsString('číselné řady (1)', $errors[0]['message']);

        $toArchive = $kinds->saveDocument(['docState' => 70, 'docStateMain' => 4] + $stored);
        $this->assertTrue($toArchive->isSuccess(), json_encode($toArchive->getValidation()?->toArray()));

        // Řada v koši druh nedrží.
        $this->db->getDibiConnection()->update(self::SERIES, ['docState' => 90])
            ->where('id = %i', $this->seriesId)->execute();
        $toTrash = $kinds->saveDocument(['docState' => 90, 'docStateMain' => 5] + $kinds->loadDocument($this->kindId));
        $this->assertTrue($toTrash->isSuccess(), json_encode($toTrash->getValidation()?->toArray()));
    }
}
