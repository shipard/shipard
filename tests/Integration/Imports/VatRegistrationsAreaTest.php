<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Api\DocumentLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Document\DocumentEventDispatcher;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Economy\Vat\VatRegistrationSeedHandler;
use Shipard\Module\Imports\Core\Areas\AreaConverter;
use Shipard\Module\Imports\Core\Areas\AreaConvertResult;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Raw\RawRegistry;

/**
 * Oblast **Registrace DPH** (#185 etapa 3c-2, tasks/import-own-person-vat.md
 * U7, D80): registrace vzniká převodem rovnou V pořádku cestou svého
 * dokumentu, s původem; Převést znovu nic nezapíše. Registrace ukončená
 * před převáděným obdobím dostane návrh „nepoužito“, registrace, kterou
 * konektor založit neumí, zůstane k rozhodnutí.
 */
class VatRegistrationsAreaTest extends ImportMapsTestCase
{
    private const VAT = self::AREA_VAT_REGISTRATIONS;
    private const KIND = 'import.testSystem';
    private const USER = 7;

    private ConfigRuntime $config;
    private DocumentRegistry $documents;

    protected function setUp(): void
    {
        parent::setUp();
        $this->config = ConfigRuntime::load($this->realDsPath, 'cs');
        $this->documents = DocumentLoader::load($this->dsConfig, new ModulePathResolver([dirname(__DIR__, 3) . '/modules']));
    }

    /** Převodník jako v aplikaci — s handlery událostí dokumentu (seed instancí tvrzení). */
    private function converter(bool $withHandlers = false): AreaConverter
    {
        $dispatcher = $withHandlers ? new DocumentEventDispatcher(
            [['table' => self::VAT_REGISTRATIONS, 'class' => VatRegistrationSeedHandler::class, 'events' => ['afterSave']]],
            $this->db->getDibiConnection(),
            $this->config,
            $this->dsConfig,
        ) : null;
        return new AreaConverter(
            $this->db,
            $this->documents,
            $this->config,
            $this->dsConfig,
            $this->tables,
            ConversionPlan::fromConfig($this->config),
            $this->connectors(),
            $dispatcher,
        );
    }

    /** @return array<string, mixed> holý řádek zdroje převodu */
    private function source(): array
    {
        $row = $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', RawRegistry::SOURCES, (int) $this->sourceRow($this->code)['id']);
        $this->assertNotNull($row);
        return $row;
    }

    /**
     * Oblast ze zdroje nad prvním snímkem a obnovené mapy.
     *
     * @param string|null $firstYear první převáděný rok; `null` = celá historie
     * @param array<string, string> $replace náhrady ve fixtuře snímku
     */
    private function prepare(?string $firstYear = null, array $replace = []): void
    {
        $this->loadSnapshot('converter.sql', $replace);
        $this->openAreas(self::VAT);
        $this->areaModes()->change(self::VAT, AreaMode::Source, self::USER);
        if ($firstYear !== null) {
            $this->db->updateWhere(
                RawRegistry::SOURCES,
                ['first_fiscal_year' => $firstYear, 'convert_from' => $firstYear . '-01-01'],
                '[id] = %i',
                (int) $this->sourceRow($this->code)['id'],
            );
        }
        $this->refresher()->refresh($this->code);
    }

    private function approveProposals(): void
    {
        foreach ($this->entries(self::VAT) as $entry) {
            if ((string) $entry['state'] === 'proposed') {
                $this->store->updateEntry((int) $entry['id'], ['state' => 'approved']);
            }
        }
    }

    private function state(): string
    {
        return (string) $this->converter()->status($this->source())->area(self::VAT)?->state->value;
    }

    /**
     * Registrace tohoto testu v cíli: kód bez prefixu (`-cz`) → řádek.
     *
     * @return array<string, array<string, mixed>>
     */
    private function registrations(): array
    {
        $registrations = [];
        foreach ($this->db->fetchAll('SELECT * FROM %n WHERE [code] LIKE %s ORDER BY [code]', self::VAT_REGISTRATIONS, $this->prefix . '%') as $row) {
            $registrations[str_replace($this->prefix, '', (string) $row['code'])] = $row;
        }
        return $registrations;
    }

    private function reportPeriods(int $registrationId): int
    {
        return (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n WHERE [vat_registration] = %i', self::VAT_REPORT_PERIODS, $registrationId);
    }

    private static function date(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : substr((string) $value, 0, 10);
    }

    /** @return array<string, int> nenulové počty skupin plánu převodu */
    private static function counts(AreaConvertResult $result): array
    {
        return array_filter($result->counts);
    }

    public function testConvertCreatesTheRegistrations(): void
    {
        // Bez prvního roku je převáděné období celá historie — použité jsou obě registrace.
        $this->prepare();
        $this->assertSame(
            ['-cz' => 'proposed/create/-/create', '-cz-old' => 'proposed/create/-/create'],
            $this->decisions(self::VAT),
        );
        $this->approveProposals();
        $this->assertSame('toConvert', $this->state());
        $converter = $this->converter();

        $result = $converter->convert($this->source(), self::VAT);
        $this->assertSame([true, true], [$result->written, $result->isClean()]);
        $this->assertSame(['create' => 2], self::counts($result));

        // Registrace rovnou V pořádku, s původem; správce daně převod nedodává.
        $registrations = $this->registrations();
        $this->assertSame(['-cz', '-cz-old'], array_keys($registrations));
        $current = $registrations['-cz'];
        $this->assertSame(
            [self::KIND, $this->prefix . '-cz', 40, 'DPH CZ', 'eu', 'cz', 0, 'CZ52654150', 1, 1, 1, '2020-01-01', null, null],
            [
                $current['source_kind'], $current['source_ref'], (int) $current['docState'], $current['name'], $current['region'], $current['country'],
                (int) $current['taxpayer_kind'], $current['vat_id'], (int) $current['tax_period_kind'], (int) $current['cs_period_kind'],
                (int) $current['rs_period_kind'], self::date($current['valid_from']), self::date($current['valid_to']), $current['tax_office_person'],
            ],
        );
        $old = $registrations['-cz-old'];
        $this->assertSame([2, '2015-01-01', '2019-12-31'], [(int) $old['tax_period_kind'], self::date($old['valid_from']), self::date($old['valid_to'])]);

        // Oblast je převedená; druhý běh nic nezapíše.
        $this->assertSame('ready', $this->state());
        $again = $converter->convert($this->source(), self::VAT);
        $this->assertSame([true, true, 0], [$again->written, $again->isClean(), $again->operations()]);
        $this->assertSame(['unchanged' => 2], self::counts($again));
        $this->assertEquals($registrations, $this->registrations());
    }

    /** Registrace ukončená před převáděným obdobím se v něm nepoužila — návrh je nepřevádět. */
    public function testRegistrationEndedBeforeThePeriodIsProposedAsUnused(): void
    {
        $this->prepare('2023');
        $this->assertSame(
            ['-cz' => 'proposed/create/-/create', '-cz-old' => 'proposed/skip/-/unused'],
            $this->decisions(self::VAT),
        );
        $this->approveProposals();

        $result = $this->converter()->convert($this->source(), self::VAT);
        $this->assertSame([true, true], [$result->written, $result->isClean()]);
        $this->assertSame(['-cz'], array_keys($this->registrations()));
        $this->assertSame('ready', $this->state());
    }

    /** Registraci bez začátku platnosti konektor založit neumí — nemá návrh a čeká na člověka. */
    public function testRegistrationTheConnectorCannotCreateStaysToDecide(): void
    {
        $this->prepare('2023', ["1,'2020-01-01',NULL)" => '1,NULL,NULL)']);
        $this->assertSame(
            ['-cz' => 'unmapped/-/-/-', '-cz-old' => 'proposed/skip/-/unused'],
            $this->decisions(self::VAT),
        );
        $this->approveProposals();
        $this->assertSame('toDecide', $this->state());
        $this->assertSame([], $this->registrations());
    }

    /**
     * V aplikaci jde uložení registrace přes handlery událostí dokumentu —
     * `economy.vat` k ní hned založí instance tvrzení běžného období, stejně
     * jako po uložení formuláře. Převod to nemění.
     */
    public function testConvertedRegistrationGetsItsReportPeriodsLikeAFormSave(): void
    {
        if (!isset($this->tables[self::VAT_REPORT_PERIODS])) {
            $this->markTestSkipped('Zdroj dat nemá modul economy.vat.');
        }
        $this->prepare('2023');
        $this->approveProposals();

        $result = $this->converter(withHandlers: true)->convert($this->source(), self::VAT);
        $this->assertSame([true, true], [$result->written, $result->isClean()]);
        $registration = $this->registrations()['-cz'];
        $this->assertGreaterThan(0, $this->reportPeriods((int) $registration['id']));
        // Instance tvrzení oblast nesleduje — druhý běh je beze změny.
        $again = $this->converter(withHandlers: true)->convert($this->source(), self::VAT);
        $this->assertSame(0, $again->operations());
        $this->assertSame('ready', $this->state());
    }
}
