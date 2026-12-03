<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Api\DocumentLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Imports\Core\Areas\AreaConverter;
use Shipard\Module\Imports\Core\Areas\AreaConvertFinding;
use Shipard\Module\Imports\Core\Areas\AreaConvertResult;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Ui\AreasViewer;
use Shipard\Module\Imports\Core\Ui\SourcesViewer;

/**
 * Oblast **Vlastní firma** (#185 etapa 3c-2, tasks/import-own-person-vat.md
 * U3, U4, U7): osoba s `is_own` vzniká převodem rovnou V pořádku i s adresami
 * a bankovními účty (D94) jako závislými záznamy, Převést znovu ji srovná podle původu a oblast bere
 * za své jen řádky ze své mapy. Vlastní firma, kterou zdroj dat už má
 * (založená lidmi), se nepřepisuje — zápis selže, nález si oblast pamatuje
 * a její detail poradí, co s ním.
 */
class OwnPersonAreaTest extends ImportMapsTestCase
{
    private const OWN = self::AREA_OWN_PERSON;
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

    private function converter(): AreaConverter
    {
        return new AreaConverter($this->db, $this->documents, $this->config, $this->dsConfig, $this->tables, ConversionPlan::fromConfig($this->config), $this->connectors());
    }

    /** @return array<string, mixed> holý řádek zdroje převodu */
    private function source(): array
    {
        $row = $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', RawRegistry::SOURCES, (int) $this->sourceRow($this->code)['id']);
        $this->assertNotNull($row);
        return $row;
    }

    /**
     * Oblast ze zdroje nad prvním snímkem; návrhy mapy schválené.
     *
     * @param bool $free vlastní firmě zdroje dat sebrat příznak (jinak ji test má dodat sám)
     */
    private function prepare(bool $free = true): void
    {
        if ($free) {
            $this->releaseOwnPerson();
        }
        $this->loadSnapshot();
        $this->openAreas(self::OWN);
        $this->areaModes()->change(self::OWN, AreaMode::Source, self::USER);
        $this->refresher()->refresh($this->code);
        $this->approveProposals();
    }

    private function approveProposals(): void
    {
        foreach ($this->entries(self::OWN) as $entry) {
            if ((string) $entry['state'] === 'proposed') {
                $this->store->updateEntry((int) $entry['id'], ['state' => 'approved']);
            }
        }
    }

    private function state(): string
    {
        return (string) $this->converter()->status($this->source())->area(self::OWN)?->state->value;
    }

    /** @return array<string, mixed>|null osoba fixtury v cíli (`<prefix>O`) */
    private function person(string $letter = 'O'): ?array
    {
        return $this->db->fetchRow('SELECT * FROM %n WHERE [person_id] = %s', self::PERSONS, $this->prefix . $letter);
    }

    /**
     * Adresy osoby: klíč ve zdroji bez prefixu (`O-1`), u adresy bez původu `#id`.
     *
     * @return array<string, array<string, mixed>>
     */
    private function addresses(int $personId): array
    {
        $addresses = [];
        foreach ($this->db->fetchAll('SELECT * FROM %n WHERE [person] = %i ORDER BY [id]', self::ADDRESSES, $personId) as $row) {
            $addresses[$row['source_ref'] === null ? '#' . $row['id'] : str_replace($this->prefix, '', (string) $row['source_ref'])] = $row;
        }
        return $addresses;
    }

    /**
     * Bankovní účty osoby podle klíče ve zdroji bez prefixu (`O-BA1`).
     *
     * @return array<string, array<string, mixed>>
     */
    private function bankAccounts(int $personId): array
    {
        $accounts = [];
        foreach ($this->db->fetchAll('SELECT * FROM %n WHERE [person] = %i ORDER BY [id]', self::PERSON_BANK_ACCOUNTS, $personId) as $row) {
            $accounts[$row['source_ref'] === null ? '#' . $row['id'] : str_replace($this->prefix, '', (string) $row['source_ref'])] = $row;
        }
        return $accounts;
    }

    /** @return array<string, int> nenulové počty skupin plánu převodu */
    private static function counts(AreaConvertResult $result): array
    {
        return array_filter($result->counts);
    }

    /** @return list<string> nálezy zkráceně: `druh klíč` bez prefixu testu */
    private function findings(AreaConvertResult $result): array
    {
        return array_map(
            fn (AreaConvertFinding $finding): string => $finding->kind . ' ' . str_replace($this->prefix, '', $finding->sourceKey),
            $result->findings,
        );
    }

    /** Vlastní firma, kterou si zdroj dat založil sám — bez původu a s jiným kódem. */
    private function manualOwnPerson(): int
    {
        return $this->db->insertRow(self::PERSONS, [
            'person_id' => $this->prefix . 'M',
            'person_type' => 2,
            'full_name' => 'Ručně založená firma',
            'last_name' => 'Ručně založená firma',
            'first_name' => '',
            'is_own' => 1,
            'docState' => 40,
            'docStateMain' => 3,
        ]);
    }

    /** Viewer oblastí nad konektorem testu — nový na každé čtení (stav plánu si pamatuje). */
    private function areasViewer(): AreasViewer
    {
        $viewer = new class ($this->db, AreaStore::TABLE, $this->connectors()) extends AreasViewer {
            public function __construct($db, string $table, private readonly ImportConnectors $registry)
            {
                parent::__construct($db, $table);
            }

            protected function connectors(): ImportConnectors
            {
                return $this->registry;
            }
        };
        $viewer->setConfig($this->config);
        $viewer->setDsConfig($this->dsConfig);
        $viewer->setLanguage('cs');
        $viewer->setTables($this->tables);
        return $viewer;
    }

    /** @return list<string> texty upozornění Přehledu oblasti */
    private function notices(): array
    {
        $detail = $this->areasViewer()->renderDetail((int) $this->area(self::OWN)['id']);
        $overview = $detail['tabs'][0]['content'];
        $texts = [];
        foreach ($overview['type'] === 'composite' ? $overview['blocks'] : [] as $block) {
            if ($block['type'] === 'notice') {
                $texts[] = (string) $block['text'];
            }
        }
        return $texts;
    }

    /** Sloupec Nálezy oblasti na záložce Kroky přehledu převodu. */
    private function findingsOnSteps(): string
    {
        $viewer = new class ($this->db, RawRegistry::SOURCES, $this->connectors()) extends SourcesViewer {
            public function __construct($db, string $table, private readonly ImportConnectors $registry)
            {
                parent::__construct($db, $table);
            }

            protected function connectors(): ImportConnectors
            {
                return $this->registry;
            }
        };
        $viewer->setConfig($this->config);
        $viewer->setDsConfig($this->dsConfig);
        $viewer->setLanguage('cs');
        $viewer->setTables($this->tables);
        $detail = $viewer->renderDetail((int) $this->sourceRow($this->code)['id']);
        foreach ($detail['tabs'] as $tab) {
            if ($tab['id'] !== 'steps') {
                continue;
            }
            foreach ($tab['content']['blocks'] as $block) {
                foreach ($block['type'] === 'table' ? $block['rows'] : [] as $row) {
                    if (($row['area'] ?? null) === 'Vlastní firma') {
                        return (string) $row['findings'];
                    }
                }
            }
        }
        $this->fail('Záložka Kroky nemá řádek oblasti Vlastní firma.');
    }

    public function testConvertCreatesTheOwnCompanyWithItsAddresses(): void
    {
        $this->prepare();
        // V období žádný doklad vlastní firmu nenese — návrh „nepoužito“ mapa přesto nedělá.
        $this->assertSame(['O' => 'approved/create/-/create'], $this->decisions(self::OWN));
        $this->assertSame(0, (int) $this->entries(self::OWN)['O']['stats']['count']);
        $converter = $this->converter();
        $this->assertSame('toConvert', $this->state());

        $plan = $converter->convert($this->source(), self::OWN, dryRun: true);
        $this->assertSame(['create' => 1, 'childCreate' => 3], self::counts($plan));
        $this->assertTrue($plan->isClean());
        $this->assertNull($this->person());

        $result = $converter->convert($this->source(), self::OWN);
        $this->assertSame([true, true], [$result->written, $result->isClean()], json_encode($this->findings($result)) ?: '');
        $this->assertSame(['create' => 1, 'childCreate' => 3], self::counts($result));

        // Osoba rovnou V pořádku, s příznakem vlastní firmy a původem.
        $person = $this->person();
        $this->assertNotNull($person);
        $this->assertSame(
            [self::KIND, $this->prefix . 'O', 40, 1, 2, "Zkušební firma {$this->prefix} s.r.o.", '52654150', 'CZ52654150'],
            [
                $person['source_kind'], $person['source_ref'], (int) $person['docState'], (int) $person['is_own'], (int) $person['person_type'],
                $person['full_name'], $person['company_id'], $person['vat_id'],
            ],
        );

        // Adresy jako závislé záznamy — cestou dokumentu adresy, s vlastním původem.
        $addresses = $this->addresses((int) $person['id']);
        $this->assertSame(['O-1', 'O-2'], array_keys($addresses));
        $this->assertSame(
            [self::KIND, 40, 1, 'Dlouhá 12', 'Zlín', '76001', 'cz'],
            [
                $addresses['O-1']['source_kind'], (int) $addresses['O-1']['docState'], (int) $addresses['O-1']['address_type'],
                $addresses['O-1']['street'], $addresses['O-1']['city'], $addresses['O-1']['zip'], $addresses['O-1']['country'],
            ],
        );
        $this->assertSame([3, 'Brno'], [(int) $addresses['O-2']['address_type'], $addresses['O-2']['city']]);

        // Bankovní účet je druhá závislá tabulka téhož převodu osoby (#185 D94).
        $accounts = $this->bankAccounts((int) $person['id']);
        $this->assertSame(['O-BA1'], array_keys($accounts));
        $this->assertSame(
            [self::KIND, 40, '19-2000145399/0800', 'CZ6508000000192000145399', 1],
            [
                $accounts['O-BA1']['source_kind'], (int) $accounts['O-BA1']['docState'], $accounts['O-BA1']['account_number'],
                $accounts['O-BA1']['iban'], (int) $accounts['O-BA1']['order_pos'],
            ],
        );

        // Oblast je převedená; druhý běh nic nezapíše.
        $this->assertSame('ready', $this->state());
        $before = [$this->person(), $this->addresses((int) $person['id']), $this->bankAccounts((int) $person['id'])];
        $again = $converter->convert($this->source(), self::OWN);
        $this->assertSame([true, true, 0], [$again->written, $again->isClean(), $again->operations()]);
        $this->assertSame(['unchanged' => 1], self::counts($again));
        $this->assertEquals($before, [$this->person(), $this->addresses((int) $person['id']), $this->bankAccounts((int) $person['id'])]);
    }

    /** Řádek, který převedla jiná oblast nad osobami, vlastní firma nearchivuje (D79). */
    public function testRowsOfAnotherAreaOverTheSameTableAreLeftAlone(): void
    {
        $this->prepare();
        $converter = $this->converter();
        $converter->convert($this->source(), self::OWN);
        $otherId = $this->db->insertRow(self::PERSONS, [
            'person_id' => $this->prefix . 'P',
            'person_type' => 2,
            'full_name' => 'Odběratel z jiné oblasti',
            'last_name' => 'Odběratel z jiné oblasti',
            'first_name' => '',
            'docState' => 40,
            'docStateMain' => 3,
            'source_kind' => self::KIND,
            'source_ref' => $this->prefix . 'P',
        ]);

        $this->assertSame('ready', $this->state());
        $again = $converter->convert($this->source(), self::OWN);
        $this->assertSame(['unchanged' => 1], self::counts($again));
        $this->assertSame(40, (int) $this->db->fetchSingle('SELECT [docState] FROM %n WHERE [id] = %i', self::PERSONS, $otherId));
    }

    public function testNewSnapshotUpdatesTheMovedAddressAndTheVanishedOneIsAFinding(): void
    {
        $this->prepare();
        $converter = $this->converter();
        $converter->convert($this->source(), self::OWN);
        $personId = (int) $this->person()['id'];
        $before = $this->addresses($personId);
        // Ručně doplněná adresa bez původu převod nezajímá.
        $manualId = $this->db->insertRow(self::ADDRESSES, [
            'person' => $personId, 'address_type' => 2, 'street' => 'Ruční 1', 'city' => 'Praha', 'zip' => '11000', 'country' => 'cz',
            'docState' => 40, 'docStateMain' => 3,
        ]);

        // Druhý snímek: sídlo se přestěhovalo, provozovna zmizela.
        $this->loadSnapshot('converter-next.sql');
        $this->refresher()->refresh($this->code);
        $this->assertSame('toConvert', $this->state());

        $result = $converter->convert($this->source(), self::OWN);
        $this->assertTrue($result->written);
        $this->assertSame(['unchanged' => 1, 'childUpdate' => 1, 'childGone' => 1], self::counts($result));
        $this->assertSame(['childGone O'], $this->findings($result));
        $this->assertStringContainsString(
            'Závislý záznam ' . $this->prefix . 'O-2 (Adresy) ve zdroji už není. Převod ho nemaže',
            $result->findings[0]->message,
        );

        $after = $this->addresses($personId);
        // Přestěhované sídlo má stejné id, zmizelá provozovna i ruční adresa zůstaly.
        $this->assertSame(['O-1', 'O-2', '#' . $manualId], array_keys($after));
        $this->assertSame([(int) $before['O-1']['id'], 'Nová 7'], [(int) $after['O-1']['id'], $after['O-1']['street']]);
        $this->assertSame('Ruční 1', $after['#' . $manualId]['street']);

        // Nález plánu převodu se do evidence neukládá — zná ho plán sám.
        $this->assertSame([], AreaStore::convertFindingsOf($this->area(self::OWN)));
        $this->assertSame('toConvert', $this->state());

        // Člověk provozovnu smaže — oblast je srovnaná.
        $this->db->deleteWhere(self::ADDRESSES, '[id] = %i', (int) $after['O-2']['id']);
        $this->assertSame('ready', $this->state());
    }

    public function testOwnCompanyAlreadyInTheTargetIsARememberedFindingWithAdvice(): void
    {
        $this->releaseOwnPerson();
        $manualId = $this->manualOwnPerson();
        $this->prepare(free: false);
        $converter = $this->converter();

        $result = $converter->convert($this->source(), self::OWN);

        // Dokument osoby druhou vlastní firmu nedovolí — oblast se vrátila celá.
        $this->assertFalse($result->written);
        $this->assertSame(['failed O'], $this->findings($result));
        $this->assertStringContainsString('nejde založit: is_own: Vlastní firma už je nastavena na jiném záznamu', $result->findings[0]->message);
        $this->assertNull($this->person());
        $manual = $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', self::PERSONS, $manualId);
        $this->assertSame([1, 'Ručně založená firma', null], [(int) $manual['is_own'], $manual['full_name'], $manual['source_kind']]);
        $this->assertNull($this->area(self::OWN)['converted_at'] ?? null);

        // Nález plán převodu nezná — oblast si ho pamatuje a detail poradí, co s ním.
        $this->assertSame('toConvert', $this->state());
        $saved = AreaStore::convertFindingsOf($this->area(self::OWN));
        $this->assertSame([[AreaConvertFinding::FAILED, $this->prefix . 'O']], array_map(static fn (array $finding): array => [$finding['kind'], $finding['sourceKey']], $saved));
        $notices = $this->notices();
        $this->assertSame(
            [
                'Poslední Převést nic nezapsal — celá oblast se vrátila. ' . $result->findings[0]->message,
                'Záznam, který nejde založit, nevznikne ani dalším Převést. Pokud ho zdroj dat už má, zvol u oblasti způsob Ručně, nebo položku zmapuj na existující záznam.',
            ],
            $notices,
        );
        $this->assertSame('1', $this->findingsOnSteps());

        // Změna způsobu nález zahodí — patřil k plnění ze zdroje.
        $this->areaModes()->change(self::OWN, AreaMode::Manual, self::USER);
        $this->assertNull($this->area(self::OWN)['convert_findings']);
        // „Ručně“ vrátilo schválené „založit“ (D86) — položka čeká na zmapování na existující firmu.
        $this->assertSame(
            ['Položky mapy čekají na rozhodnutí (1). V této oblasti se z mapy nezakládá — každou položku zmapuj na existující záznam, nebo ji nepřeváděj. Akce Rozhodnout položky je ukáže.'],
            $this->notices(),
        );
        // Zpět ze zdroje je to znovu návrh.
        $this->assertSame(['O' => 'unmapped/-/-/-'], $this->decisions(self::OWN));
        $this->areaModes()->change(self::OWN, AreaMode::Source, self::USER);
        $this->assertSame(['O' => 'proposed/create/-/create'], $this->decisions(self::OWN));
        $this->assertSame('toDecide', $this->state());
        $this->approveProposals();
        $this->assertSame('toConvert', $this->state());
        $this->assertSame('0', $this->findingsOnSteps());

        // Selhání se pamatuje znovu; čistý běh ho smaže.
        $converter->convert($this->source(), self::OWN);
        $this->assertCount(1, AreaStore::convertFindingsOf($this->area(self::OWN)));
        $this->db->updateWhere(self::PERSONS, ['is_own' => 0], '[id] = %i', $manualId);
        $result = $converter->convert($this->source(), self::OWN);
        $this->assertSame([true, true], [$result->written, $result->isClean()]);
        $this->assertNull($this->area(self::OWN)['convert_findings']);
        $this->assertSame('ready', $this->state());
    }

    /** Vlastní firma se stejným kódem v cíli: návrh „stejný kód“ i bez dokladů v období. */
    public function testOwnCompanyWithTheSameCodeIsProposedAsAMap(): void
    {
        $this->releaseOwnPerson();
        $this->db->insertRow(self::PERSONS, [
            'person_id' => $this->prefix . 'O',
            'person_type' => 2,
            'full_name' => 'Firma už v cíli',
            'last_name' => 'Firma už v cíli',
            'first_name' => '',
            'is_own' => 1,
            'docState' => 40,
            'docStateMain' => 3,
        ]);
        $this->loadSnapshot();
        $this->openAreas(self::OWN);
        $this->areaModes()->change(self::OWN, AreaMode::Source, self::USER);
        $this->refresher()->refresh($this->code);

        $this->assertSame(['O' => 'proposed/map/@O/sameCode'], $this->decisions(self::OWN));
        $this->approveProposals();

        // Zmapovaná položka nic nezakládá — osoba zůstává lidem.
        $this->assertSame('ready', $this->state());
        $result = $this->converter()->convert($this->source(), self::OWN);
        $this->assertSame([0, true], [$result->operations(), $result->isClean()]);
        $this->assertSame(['Firma už v cíli', null], [$this->person()['full_name'], $this->person()['source_kind']]);
    }
}
