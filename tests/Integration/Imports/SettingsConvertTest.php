<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Api\DocumentLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Module\Imports\Core\Actions\ConvertAreaAction;
use Shipard\Module\Imports\Core\Areas\AreaConverter;
use Shipard\Module\Imports\Core\Areas\AreaConvertFinding;
use Shipard\Module\Imports\Core\Areas\AreaConvertResult;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\ConvertTelling;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;
use Shipard\Module\Test\ImportConnector\WithoutMaps;

/**
 * **Převést** u oblasti bez tabulky (#185 D73, task U6): nerozhodnuté
 * parametry zdroje dat s platným návrhem zdroje se zapíšou cestou
 * Nastavení; rozhodnutý parametr se nepřepíše nikdy.
 */
class SettingsConvertTest extends ImportMapsTestCase
{
    private const USER = 7;
    private const MONTH = 'economy.fiscalYearStartMonth';
    private const CURRENCY = 'economy.homeCurrency';
    private const VAT = 'economy.vatAgenda';
    private const AREA_NAME = 'Parametry zdroje dat';

    private ConfigRuntime $config;
    private DocumentRegistry $documents;

    protected function setUp(): void
    {
        parent::setUp();
        $this->config = ConfigRuntime::load($this->realDsPath, 'cs');
        $this->documents = DocumentLoader::load($this->dsConfig, new ModulePathResolver([dirname(__DIR__, 3) . '/modules']));
    }

    /**
     * Snímek s konfiguračním souborem zdroje a oblast Parametry „ze zdroje“.
     *
     * @param array<string, mixed> $options obsah `config/options.json`
     * @param array<string, string|int|bool|null> $values parametry rozhodnuté předem
     */
    private function prepare(array $options, array $values = []): void
    {
        $this->loadSnapshot(configFiles: [TestSystemConnector::OPTIONS_FILE => json_encode($options, JSON_THROW_ON_ERROR)]);
        $this->openParameters($values);
        $this->areaModes()->change(self::AREA_PARAMETERS, AreaMode::Source, self::USER);
    }

    private function converter(?ImportConnectors $connectors = null): AreaConverter
    {
        return new AreaConverter(
            $this->db,
            $this->documents,
            $this->config,
            $this->dsConfig,
            $this->tables,
            ConversionPlan::fromConfig($this->config),
            $connectors ?? $this->connectors(),
        );
    }

    /** @return array<string, mixed> holý řádek zdroje převodu */
    private function source(): array
    {
        $row = $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', RawRegistry::SOURCES, (int) $this->sourceRow($this->code)['id']);
        $this->assertNotNull($row);
        return $row;
    }

    private function convert(bool $dryRun = false): AreaConvertResult
    {
        return $this->converter()->convert($this->source(), self::AREA_PARAMETERS, $dryRun);
    }

    private function state(): ?AreaState
    {
        return $this->converter()->status($this->source())->area(self::AREA_PARAMETERS)?->state;
    }

    /** @return list<string> nálezy zkráceně: `druh klíč` */
    private static function findings(AreaConvertResult $result): array
    {
        return array_map(static fn (AreaConvertFinding $finding): string => $finding->kind . ' ' . $finding->sourceKey, $result->findings);
    }

    public function testConvertSetsTheUndecidedParameters(): void
    {
        $this->prepare(['firstFiscalYearMonth' => 4, 'currency' => 'eur', 'vatPayer' => true]);

        // Nanečisto: plán, nic se nezapíše.
        $plan = $this->convert(dryRun: true);
        $this->assertSame([true, false, ['create' => 3], []], [$plan->dryRun, $plan->written, array_filter($plan->counts), $plan->findings]);
        $this->assertSame(self::AREA_NAME . ': parametry k nastavení: 3.', ConvertTelling::result($this->config, $plan));
        $this->assertSame([self::MONTH => null, self::CURRENCY => null, self::VAT => null], $this->parameters());
        $this->assertNull($this->area(self::AREA_PARAMETERS)['converted_at']);

        // Převést: hodnoty ve tvaru, v jakém je ukládá Nastavení.
        $result = $this->convert();
        $this->assertTrue($result->written && $result->isClean());
        $this->assertSame(self::AREA_NAME . ': nastaveno 3, beze změny 0.', ConvertTelling::result($this->config, $result));
        $this->assertSame([self::MONTH => 4, self::CURRENCY => 'eur', self::VAT => true], $this->parameters());
        $this->assertNotNull($this->area(self::AREA_PARAMETERS)['converted_at']);
        $this->assertSame(AreaState::Ready, $this->state());

        // Druhý běh nic nezapíše.
        $modified = $this->db->fetchAll('SELECT [key], [modified] FROM [core_system_settings] WHERE [key] IN %in ORDER BY [key]', self::PARAMETER_KEYS);
        $again = $this->convert();
        $this->assertTrue($again->written && $again->isClean());
        $this->assertSame(['unchanged' => 3], array_filter($again->counts));
        $this->assertSame(self::AREA_NAME . ': nastaveno 0, beze změny 3.', ConvertTelling::result($this->config, $again));
        $this->assertEquals($modified, $this->db->fetchAll('SELECT [key], [modified] FROM [core_system_settings] WHERE [key] IN %in ORDER BY [key]', self::PARAMETER_KEYS));

        // Vyrovnaná oblast jde označit Hotovo.
        (new AreaStore($this->db))->setLocked(self::AREA_PARAMETERS, true, self::USER);
        $this->assertSame(AreaState::Done, $this->state());
    }

    public function testDecidedParameterIsNeverOverwritten(): void
    {
        $this->prepare(['firstFiscalYearMonth' => 4, 'currency' => 'eur', 'vatPayer' => true], [self::CURRENCY => 'czk']);

        $result = $this->convert();
        $this->assertTrue($result->written);
        $this->assertSame(['create' => 2, 'conflict' => 1], array_filter($result->counts));
        $this->assertSame(['conflict ' . self::CURRENCY], self::findings($result));
        $this->assertSame(
            'Parametr economy.homeCurrency je ve zdroji dat už rozhodnutý (czk), zdroj navrhuje eur.'
            . ' Převod rozhodnutý parametr nepřepisuje — změň ho v Nastavení, nebo oblast plň ručně.',
            $result->findings[0]->message,
        );
        $this->assertSame([self::MONTH => 4, self::CURRENCY => 'czk', self::VAT => true], $this->parameters());
        // Konflikt oblast drží mezi nepřevedenými — vyřeší ho člověk v Nastavení; Převést to nezmění (#225 D19).
        $this->assertSame(AreaState::Findings, $this->state());
        $this->assertStringContainsString('Problémů: 1.', ConvertTelling::result($this->config, $result));

        // Zamčená oblast s konfliktem: rada o rozhodnutích mapy se jí netýká.
        (new AreaStore($this->db))->setLocked(self::AREA_PARAMETERS, true, self::USER);
        $this->assertSame(AreaState::LockedToConvert, $this->state());
        $locked = $this->convert();
        $this->assertFalse($locked->hasLockedConflict());
        $this->assertNull(ConvertTelling::lockedHint($this->config, $locked));
        $this->assertSame('czk', $this->parameters()[self::CURRENCY]);
    }

    public function testInvalidAndMissingProposalsAreFindingsAndTheRestIsSet(): void
    {
        $this->prepare(['firstFiscalYearMonth' => 13, 'vatPayer' => false]);

        $result = $this->convert();
        $this->assertTrue($result->written);
        $this->assertSame(['create' => 1, 'blocked' => 2], array_filter($result->counts));
        $this->assertSame(['blocked ' . self::MONTH, 'blocked ' . self::CURRENCY], self::findings($result));
        $this->assertStringStartsWith('Hodnota 13, kterou zdroj navrhuje pro parametr economy.fiscalYearStartMonth, není platná: ', $result->findings[0]->message);
        $this->assertSame('Zdroj hodnotu parametru economy.homeCurrency nenavrhuje — rozhodni ho v Nastavení.', $result->findings[1]->message);
        $this->assertSame([self::MONTH => null, self::CURRENCY => null, self::VAT => false], $this->parameters());
        $this->assertSame(AreaState::Findings, $this->state());

        // Člověk parametry rozhodne v Nastavení: chybějící návrh už nevadí,
        // neplatný návrh zůstává nálezem — zdroj dává hodnotu, kterou nejde porovnat.
        $this->openParameters([self::MONTH => 1, self::CURRENCY => 'czk', self::VAT => false]);
        $this->areaModes()->change(self::AREA_PARAMETERS, AreaMode::Source, self::USER);
        $this->assertSame(['blocked ' . self::MONTH], self::findings($this->convert()));
        $this->assertSame(AreaState::Findings, $this->state());
        $this->assertSame(1, $this->parameters()[self::MONTH]);

        // Cesta ven: oblast plněná ručně návrhy zdroje nečte.
        $this->areaModes()->change(self::AREA_PARAMETERS, AreaMode::Manual, self::USER);
        $this->assertSame(AreaState::Ready, $this->state());
    }

    public function testAreaThatCannotBeReadIsRefused(): void
    {
        $this->prepare(['firstFiscalYearMonth' => 4]);

        // Konektor bez návrhů parametrů: oblast převést nejde.
        $connectors = new ImportConnectors([TestSystemConnector::KIND => new WithoutMaps()]);
        $result = $this->converter($connectors)->convert($this->source(), self::AREA_PARAMETERS);
        $this->assertSame([AreaRuleException::NO_SETTINGS_SOURCE, false], [$result->refused, $result->written]);
        $this->assertSame(
            'Zdroj převodu parametry oblasti ' . self::AREA_NAME . ' nenavrhuje — vyplň je ručně v Nastavení.',
            ConvertTelling::result($this->config, $result),
        );

        // Ručně plněnou oblast Převést nebere.
        $this->openParameters();
        $this->areaModes()->change(self::AREA_PARAMETERS, AreaMode::Manual, self::USER);
        $this->assertSame(AreaRuleException::NOT_SOURCE, $this->convert()->refused);
        $this->assertSame([self::MONTH => null, self::CURRENCY => null, self::VAT => null], $this->parameters());
    }

    public function testConvertAllTakesTheParametersWithTheStep(): void
    {
        $this->prepare(['firstFiscalYearMonth' => 4, 'currency' => 'eur', 'vatPayer' => true]);

        // Krok Úvodní nastavení: parametry ze zdroje, roky nerozhodnuté.
        $results = $this->converter()->convertAll($this->source());
        $this->assertSame([self::AREA_PARAMETERS], array_map(static fn (AreaConvertResult $result): string => $result->area->id, $results));
        $this->assertTrue($results[0]->written && $results[0]->isClean());
        $this->assertSame([self::MONTH => 4, self::CURRENCY => 'eur', self::VAT => true], $this->parameters());
    }

    public function testConvertActionShowsThePlanAndSetsTheParameters(): void
    {
        $this->prepare(['firstFiscalYearMonth' => 4, 'currency' => 'eur', 'vatPayer' => true], [self::VAT => true]);
        // Stav plánu si akce pamatuje po dobu jednoho vykreslení — každý krok testu má novou.
        $action = fn (): ConvertAreaAction => new class ($this->connectors(), ConversionPlan::fromConfig($this->config)) extends ConvertAreaAction {
            public function __construct(private readonly ImportConnectors $registry, private readonly ConversionPlan $thePlan)
            {
            }

            protected function connectors(RecordActionContext $context): ImportConnectors
            {
                return $this->registry;
            }

            protected function plan(RecordActionContext $context): ConversionPlan
            {
                return $this->thePlan;
            }
        };
        $context = fn (bool $execute = false): RecordActionContext => new RecordActionContext(
            AreaStore::TABLE,
            $this->db,
            $this->config,
            $this->dsConfig,
            'cs',
            userId: self::USER,
            isAdmin: true,
            documents: $execute ? $this->documents : null,
            tables: $execute ? $this->tables : [],
        );
        $record = fn (): array => (array) $this->area(self::AREA_PARAMETERS);

        $this->assertTrue($action()->available(AreaStore::TABLE, $record(), $context()));
        $descriptor = $action()->describe(AreaStore::TABLE, $record(), $context());
        $this->assertSame(['Převést', RecordActionDescriptor::PRIMARY], [$descriptor->label, $descriptor->variant]);
        $this->assertSame('Ve zdroji dat se změní: parametry k nastavení: 2. Pokračovat?', $descriptor->toArray()['confirm']);

        $result = $action()->execute(AreaStore::TABLE, $record(), new RecordActionInput([]), $context(true));
        $this->assertSame(RecordActionResult::SUCCESS, $result->level);
        $this->assertSame(self::AREA_NAME . ': nastaveno 2, beze změny 1.', $result->message);
        $this->assertSame([self::MONTH => 4, self::CURRENCY => 'eur', self::VAT => true], $this->parameters());

        // Srovnáno: není co zapsat, akce se nenabízí.
        $this->assertFalse($action()->available(AreaStore::TABLE, $record(), $context()));
    }
}
