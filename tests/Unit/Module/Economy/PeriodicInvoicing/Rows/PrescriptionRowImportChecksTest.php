<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\PeriodicInvoicing\Rows;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Economy\PeriodicInvoicing\Rows\PrescriptionRowImportChecks;

/**
 * Společné kontroly řádku předpisu při importu (#185 D130): kódy DPH země
 * výchozí registrace pro směr dokladu, pohyb cílového dokladu a degradace
 * bez databáze nebo konfigurace. Jednotku hledá `UnitResolver` (vlastní
 * testy) — textem podle kódu, číslem podle id (#185 D139).
 */
class PrescriptionRowImportChecksTest extends TestCase
{
    private const OPERATIONS = [
        'sale.service'   => ['name' => 'Prodej služby', 'docTypes' => ['invno' => ['order' => 1], 'invpo' => ['order' => 1]]],
        'purchase.goods' => ['name' => 'Nákup zboží', 'docTypes' => ['invni' => ['order' => 1]]],
        'asset.depr'     => ['name' => 'Odpis', 'system' => true, 'docTypes' => ['invno' => ['order' => 9]]],
    ];

    private function config(): ConfigRuntime
    {
        $root = dirname(__DIR__, 6);
        $config = $this->createMock(ConfigRuntime::class);
        $config->method('cfgItem')->willReturnMap([
            [PrescriptionRowImportChecks::ROW_OPERATIONS_CFG_ITEM, self::OPERATIONS],
            ['docs.core.docTypes', JsoncParser::parseFile($root . '/modules/docs/core/config/docTypes.jsonc')],
            ['world.vat.cz', JsoncParser::parseFile($root . '/modules/world/vat/config/vat-cz.jsonc')],
        ]);
        return $config;
    }

    private function dbWithRegistration(?string $country): \Dibi\Connection
    {
        $db = $this->createMock(\Dibi\Connection::class);
        $db->method('fetchSingle')->willReturnCallback(function (string $sql) use ($country): ?string {
            $this->assertStringContainsString('FROM [economy_codebooks_vat_registrations]', $sql);
            return $country;
        });
        return $db;
    }

    public function testVatCodesAreThoseOfTheRegistrationCountryForTheDocumentDirection(): void
    {
        $codes = new PrescriptionRowImportChecks($this->dbWithRegistration('cz'), $this->config())->vatCodes('invno');

        $this->assertContains('cz-120', $codes, 'tuzemský kód výstupu');
        $this->assertContains('cz-202', $codes, 'kód EU služeb — místo plnění se neřeší');
        $this->assertNotContains('cz-110', $codes, 'kód vstupu k vydané faktuře nepatří');
    }

    public function testVatCodesAreUnknownWithoutContext(): void
    {
        $config = $this->config();

        $this->assertSame([], new PrescriptionRowImportChecks(null, $config)->vatCodes('invno'), 'bez databáze');
        $this->assertSame([], new PrescriptionRowImportChecks($this->dbWithRegistration('cz'), null)->vatCodes('invno'), 'bez konfigurace');
        $this->assertSame([], new PrescriptionRowImportChecks($this->dbWithRegistration('cz'), $config)->vatCodes(null), 'bez typu dokladu');
        $this->assertSame([], new PrescriptionRowImportChecks($this->dbWithRegistration(null), $config)->vatCodes('invno'), 'bez registrace DPH');
    }

    public function testUnitIsUnknownWithoutDatabase(): void
    {
        $this->assertNull(new PrescriptionRowImportChecks(null, $this->config())->resolveUnit('pcs'));
    }

    /** Text jde hledáním podle kódu, číslo je id aktivní jednotky; jednotka v koši ani archivu neprojde. */
    public function testUnitIsATextCodeOrTheIdOfAnActiveUnit(): void
    {
        $db = $this->createMock(\Dibi\Connection::class);
        $db->method('fetch')->willReturnCallback(function (string $sql, mixed ...$args): ?\Dibi\Row {
            $this->assertStringContainsString('FROM [core_units]', $sql);
            $this->assertStringContainsString('[docState] IN', $sql, 'jen aktivní jednotky');
            if (str_contains($sql, '[id] = %i')) {
                return $args[0] === 9 ? new \Dibi\Row(['id' => 9]) : null;
            }
            return $args[0] === 'pcs' ? new \Dibi\Row(['id' => 7]) : null;
        });
        $checks = new PrescriptionRowImportChecks($db, $this->config());

        $this->assertSame(9, $checks->resolveUnit(9));
        $this->assertNull($checks->resolveUnit(10), 'id neaktivní nebo neexistující jednotky');
        $this->assertSame(7, $checks->resolveUnit('pcs'));
        // Číslo zapsané textem je kód, ne id.
        $this->assertNull($checks->resolveUnit('9'));
    }

    public function testUnitOfTheRowIsAnIdATextOrNothing(): void
    {
        $this->assertSame(9, PrescriptionRowImportChecks::unitOf(9));
        $this->assertSame('pcs', PrescriptionRowImportChecks::unitOf(' pcs '));
        $this->assertNull(PrescriptionRowImportChecks::unitOf(null));
        $this->assertNull(PrescriptionRowImportChecks::unitOf('  '));
        $this->assertSame(
            ['Jednotka #9 v tomto zdroji dat neexistuje nebo není aktivní.', 'Jednotka „furlong“ v tomto zdroji dat neexistuje (system_code, zkratka ani název).'],
            [PrescriptionRowImportChecks::unitNotFoundMessage(9), PrescriptionRowImportChecks::unitNotFoundMessage('furlong')],
        );
    }

    public function testOperationsComeFromTheConfiguration(): void
    {
        $this->assertSame(self::OPERATIONS, new PrescriptionRowImportChecks(null, $this->config())->operations());
        $this->assertSame([], new PrescriptionRowImportChecks(null, null)->operations());
    }

    public function testOperationMustBelongToTheDocumentTypeAndNotBeSystem(): void
    {
        $this->assertTrue(PrescriptionRowImportChecks::operationAllowed('sale.service', 'invno', self::OPERATIONS));
        $this->assertFalse(PrescriptionRowImportChecks::operationAllowed('sale.service', 'invni', self::OPERATIONS));
        $this->assertFalse(PrescriptionRowImportChecks::operationAllowed('asset.depr', 'invno', self::OPERATIONS), 'systémový pohyb');
        $this->assertFalse(PrescriptionRowImportChecks::operationAllowed('nope', 'invno', self::OPERATIONS));
    }
}
