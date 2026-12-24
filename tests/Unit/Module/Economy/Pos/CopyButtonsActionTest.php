<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Document\DocumentResult;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\Document\ValidationResult;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Economy\Pos\Actions\CopyButtonsAction;
use Shipard\Module\Economy\Pos\ButtonAvailability;

/**
 * Akce Převzít tlačítka (#222 D5, U10): jen kasa v Konceptu a V opravě se
 * zdrojem, dialog s výběrem kasy a upozorněním na zdvojení, skupiny
 * a tlačítka cestou dokumentů v pořadí zdroje, neprodejné tlačítko se
 * nepřevezme a neúspěšné uložení převzetí zastaví.
 */
class CopyButtonsActionTest extends TestCase
{
    use PosTestSupport;

    private const string TABLE = 'economy_pos_registers';

    private const array SOURCES = [
        3 => ['name' => 'Bar', 'groups' => 2, 'buttons' => 3],
        5 => ['name' => 'Terasa', 'groups' => 1, 'buttons' => 0],
    ];

    private const array GROUPS = [
        ['name' => 'Nápoje', 'buttons' => [
            ['item' => 7, 'label' => null, 'color' => 'gray', 'ask' => 'none'],
            ['item' => 8, 'label' => 'Čaj velký', 'color' => 'green', 'ask' => 'quantity'],
        ]],
        ['name' => 'Jídlo', 'buttons' => [
            ['item' => 9, 'label' => null, 'color' => 'red', 'ask' => 'price'],
        ]],
    ];

    /** @var list<array{string, array<string, mixed>}> uložené dokumenty: tabulka, data */
    private array $saved = [];

    private function context(): RecordActionContext
    {
        return new RecordActionContext(self::TABLE, $this->createMock(DataSourceConnection::class), $this->posConfig(), language: 'cs');
    }

    /**
     * @param array<int, array{name: string, groups: int, buttons: int}> $sources
     * @param array<int, array<string, mixed>>|null $items položky podle id
     * @param string|null $failOn název skupiny nebo text tlačítka, jehož uložení selže
     */
    private function action(
        array $sources = self::SOURCES,
        int $ownGroups = 0,
        ?array $items = null,
        ?string $failOn = null,
    ): CopyButtonsAction {
        $availability = $this->availability($items ?? [7 => self::item(), 8 => self::item(), 9 => self::item(['sales_price_with_vat' => null])]);
        $nextId = 100;
        $gateway = function (string $table) use (&$nextId, $failOn): TableGateway {
            $mock = $this->createMock(TableGateway::class);
            $mock->method('saveDocument')->willReturnCallback(function (array $data) use ($table, &$nextId, $failOn): DocumentResult {
                if ($failOn !== null && in_array($failOn, [$data['name'] ?? null, $data['label'] ?? null], true)) {
                    $validation = new ValidationResult();
                    $validation->addError('label', 'Text tlačítka je moc dlouhý.', 'too_long');
                    return DocumentResult::validationFailed($validation);
                }
                $this->saved[] = [$table, $data];
                return DocumentResult::ok(['id' => $nextId++] + $data);
            });
            return $mock;
        };

        return new class($sources, $ownGroups, self::GROUPS, $availability, $gateway) extends CopyButtonsAction {
            public int $sourceQueries = 0;
            public int $transactions = 0;

            public function __construct(
                private readonly array $testSources,
                private readonly int $testOwnGroups,
                private readonly array $testGroups,
                private readonly ButtonAvailability $testAvailability,
                private readonly \Closure $testGateway,
            ) {
            }

            protected function sources(RecordActionContext $context, int $registerId): array
            {
                $this->sourceQueries++;
                $sources = $this->testSources;
                unset($sources[$registerId]);
                return $sources;
            }

            protected function ownGroupCount(RecordActionContext $context, int $registerId): int
            {
                return $this->testOwnGroups;
            }

            protected function loadGroups(RecordActionContext $context, int $sourceId): array
            {
                return $sourceId === 3 ? $this->testGroups : [['name' => 'Prázdná', 'buttons' => []]];
            }

            protected function availability(RecordActionContext $context): ButtonAvailability
            {
                return $this->testAvailability;
            }

            protected function gateway(string $table, RecordActionContext $context): TableGateway
            {
                return ($this->testGateway)($table);
            }

            protected function transaction(RecordActionContext $context, callable $work): void
            {
                $this->transactions++;
                $work();
            }
        };
    }

    private function copy(CopyButtonsAction $action, int $source = 3, int $register = 4): RecordActionResult
    {
        return $action->execute(self::TABLE, ['id' => $register, 'docState' => 10], new RecordActionInput(['source' => $source]), $this->context());
    }

    public function testActionIsOfferedOnlyOnAnEditableRegisterWithASource(): void
    {
        $action = $this->action();
        $context = $this->context();

        $this->assertTrue($action->available(self::TABLE, ['id' => 4, 'docState' => 10], $context));
        $this->assertTrue($action->available(self::TABLE, ['id' => 4, 'docState' => 80], $context));
        foreach ([40, 70, 90] as $state) {
            $this->assertFalse($action->available(self::TABLE, ['id' => 4, 'docState' => $state], $context), "stav {$state}");
        }
        $this->assertFalse($this->action(sources: [])->available(self::TABLE, ['id' => 4, 'docState' => 10], $context), 'není odkud převzít');
        // Jediná kasa se skupinami je kasa sama.
        $this->assertFalse($this->action(sources: [4 => self::SOURCES[3]])->available(self::TABLE, ['id' => 4, 'docState' => 10], $context));
    }

    public function testDialogOffersSourcesAndWarnsAboutDoubling(): void
    {
        $action = $this->action();
        $context = $this->context();
        $record = ['id' => 4, 'docState' => 10];
        $action->available(self::TABLE, $record, $context);

        $descriptor = $action->describe(self::TABLE, $record, $context)->toArray();

        $this->assertSame(1, $action->sourceQueries, 'dostupnost a popis sdílí jeden dotaz na zdroje');
        $this->assertSame('Převzít tlačítka', $descriptor['label']);
        $this->assertSame('copy', $descriptor['icon']);
        $dialog = $descriptor['dialog'];
        $this->assertSame('Převzít tlačítka z jiné kasy', $dialog['title']);
        $this->assertSame('Skupiny s tlačítky se přidají za stávající. Nic se nepřepisuje ani nemaže.', $dialog['intro']);
        $this->assertCount(1, $dialog['fields'], 'kasa bez skupin upozornění nemá');
        $this->assertSame(
            [
                ['value' => 3, 'label' => 'Bar — skupin: 2, tlačítek: 3'],
                ['value' => 5, 'label' => 'Terasa — skupin: 1, tlačítek: 0'],
            ],
            $dialog['fields'][0]['options'],
        );
        $this->assertTrue($dialog['fields'][0]['required']);

        $withGroups = $this->action(sources: [3 => self::SOURCES[3]], ownGroups: 2)->describe(self::TABLE, $record, $context)->toArray()['dialog'];
        $this->assertSame(3, $withGroups['fields'][0]['default'] ?? null, 'jediný zdroj je předvybraný');
        $this->assertSame('notice', $withGroups['fields'][1]['type']);
        $this->assertSame(
            'Kasa už skupiny má (2). Převzaté přibudou za ně — opakované převzetí téže kasy je zdvojí.',
            $withGroups['fields'][1]['text'] ?? $withGroups['fields'][1]['label'],
        );
    }

    public function testGroupsAndButtonsAreSavedThroughDocumentsInSourceOrder(): void
    {
        $action = $this->action();

        $result = $this->copy($action);

        $this->assertSame('success', $result->toArray()['level']);
        $this->assertSame('Převzato skupin: 2, tlačítek: 3.', $result->toArray()['message']);
        $this->assertSame(1, $action->transactions);
        $this->assertSame(
            [
                ['economy_pos_groups', ['register' => 4, 'name' => 'Nápoje']],
                ['economy_pos_buttons', ['button_group' => 100, 'item' => 7, 'label' => null, 'color' => 'gray', 'ask' => 'none']],
                ['economy_pos_buttons', ['button_group' => 100, 'item' => 8, 'label' => 'Čaj velký', 'color' => 'green', 'ask' => 'quantity']],
                ['economy_pos_groups', ['register' => 4, 'name' => 'Jídlo']],
                ['economy_pos_buttons', ['button_group' => 103, 'item' => 9, 'label' => null, 'color' => 'red', 'ask' => 'price']],
            ],
            $this->saved,
            'pořadí nese dokument (na konec rodiče) — akce ho neposílá',
        );
    }

    public function testUnsellableButtonsAreLeftOutAndCounted(): void
    {
        $action = $this->action(items: [
            7 => self::item(['docState' => 70]),
            8 => self::item(['vat_group' => null]),
            // Položka 9 chybí úplně.
        ]);

        $result = $this->copy($action)->toArray();

        $this->assertSame('warning', $result['level']);
        $this->assertSame(
            'Převzato skupin: 2, tlačítek: 0. Nepřevzatých tlačítek: 3 — položka je v archivu (1×), bez daňové skupiny (1×), položka neexistuje (1×).',
            $result['message'],
        );
        $this->assertSame(['economy_pos_groups', 'economy_pos_groups'], array_column($this->saved, 0), 'skupiny vzniknou i bez tlačítek');
    }

    public function testGroupWithoutButtonsIsCopiedToo(): void
    {
        $result = $this->copy($this->action(), source: 5)->toArray();

        $this->assertSame('Převzato skupin: 1, tlačítek: 0.', $result['message']);
        $this->assertSame([['economy_pos_groups', ['register' => 4, 'name' => 'Prázdná']]], $this->saved);
    }

    public function testSourceWithoutGroupsOrTheRegisterItselfIsRefused(): void
    {
        foreach ([99, 4] as $source) {
            try {
                $this->copy($this->action(), source: $source);
                $this->fail("zdroj {$source} měl být odmítnut");
            } catch (RecordActionValidationException $e) {
                $this->assertSame(['source' => 'Tahle kasa nemá žádné skupiny k převzetí.'], $e->fieldErrors());
            }
        }
        $this->assertSame([], $this->saved);
    }

    public function testFailedSaveStopsTheCopyWithTheReason(): void
    {
        $action = $this->action(failOn: 'Čaj velký');

        try {
            $this->copy($action);
            $this->fail('neúspěšné uložení má převzetí zastavit');
        } catch (RecordActionValidationException $e) {
            $this->assertSame(
                ['_form' => 'Nic se nepřevzalo — skupina Nápoje: Text tlačítka je moc dlouhý.'],
                $e->fieldErrors(),
            );
        }
        // Výjimka vyšla z transakce (vrátí ji celou) a nic dalšího se neukládalo.
        $this->assertSame(1, $action->transactions);
        $this->assertCount(2, $this->saved, 'skupina a první tlačítko před chybou; druhá skupina už ne');
    }
}
