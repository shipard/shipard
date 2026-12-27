<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\SalesRegistration\Queue;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Module\Economy\SalesRegistration\Queue\SaleQueue;
use Shipard\Module\Economy\SalesRegistration\Queue\SaleState;
use Shipard\Tests\Unit\Module\Economy\SalesRegistration\SalesRegistrationConfig;

/**
 * Vyřízení celé fronty tržeb na konci režimu převodu (#56 D13, U14): každá
 * neuzavřená tržba dostane pokus bez ohledu na termín, limit dávky, stáří
 * zámku i předchozí selhání.
 */
class SaleQueueSettleTest extends TestCase
{
    use SalesRegistrationConfig;

    private const NOW = '2027-02-10 10:00:00';

    private MemorySaleStore $store;
    private ScriptedSender $sender;
    private SaleQueue $queue;
    private string $logFile;

    protected function setUp(): void
    {
        $this->logFile = sys_get_temp_dir() . '/salesreg-settle-' . bin2hex(random_bytes(4)) . '.log';
        ErrorLogger::setLogPath($this->logFile);

        $this->store = new MemorySaleStore();
        $this->store->registrations[1] = ['id' => 1, 'type' => 'cz.eet2', 'mode' => 'production', 'docState' => 40, 'cert_key' => 'tajné'];
        $this->sender = new ScriptedSender();
        $this->queue = new SaleQueue($this->store, $this->sender, $this->salesRegistrationConfig());
    }

    protected function tearDown(): void
    {
        ErrorLogger::setLogPath(null);
        @unlink($this->logFile);
    }

    /** Odesílač jako v převodu: každou zprávu zahodí. */
    private function dropEverything(int $times): void
    {
        $this->sender->script = array_fill(0, $times, ScriptedSender::dropped());
    }

    /** @return array<string, int> stav → počet */
    private function states(): array
    {
        $states = array_count_values(array_column($this->store->sales, 'state'));
        ksort($states);
        return $states;
    }

    public function testEveryOpenSaleIsClosedAsDropped(): void
    {
        // Termín v budoucnu — běžný běh by ji minul.
        $this->store->addSale(1, ['next_attempt' => '2027-03-01 00:00:00', 'attempt_count' => 4]);
        // Zámek starý pár vteřin — běžná obnova čeká deset minut.
        $this->store->addSale(2, ['state' => SaleState::SENDING, 'claimed_at' => '2027-02-10 09:59:55']);
        // Selhaná — Odeslat znovu by ji po přechodu poslalo do ostré evidence.
        $this->store->addSale(3, ['state' => SaleState::FAILED, 'next_attempt' => null, 'attempt_count' => 2]);
        // Přes limit dávky běžného běhu (20).
        for ($id = 10; $id < 40; $id++) {
            $this->store->addSale($id);
        }
        // Uzavřené tržby se nemění.
        $this->store->addSale(4, ['state' => SaleState::CONFIRMED, 'confirmation_code' => 'pok-9']);
        $this->dropEverything(33);

        $stats = $this->queue->settleAll(new \DateTimeImmutable(self::NOW));

        $this->assertSame(['requeued' => 1, 'processed' => 33, 'dropped' => 33, 'left' => 0], $stats);
        $this->assertSame([SaleState::CONFIRMED => 1, SaleState::DROPPED => 33], $this->states());
        $this->assertCount(33, $this->sender->messages);
        $this->assertSame('pok-9', $this->store->sales[4]['confirmation_code']);
        $this->assertNull($this->store->sales[1]['next_attempt'], 'zahozená tržba je konečná');
    }

    public function testInterruptedAttemptOfARequeuedSaleIsMarked(): void
    {
        $this->store->addSale(2, ['state' => SaleState::SENDING, 'claimed_at' => '2027-02-10 09:59:55']);
        $this->store->attempts[1] = ['id' => 1, 'sale' => 2, 'status' => SaleQueue::ATTEMPT_SENDING, 'started_at' => '2027-02-10 09:59:55', 'sent' => 0];
        $this->dropEverything(1);

        $this->queue->settleAll(new \DateTimeImmutable(self::NOW));

        $this->assertSame(SaleQueue::ATTEMPT_INTERRUPTED, $this->store->attempts[1]['status']);
        $this->assertSame(SaleState::DROPPED, $this->store->sales[2]['state']);
    }

    public function testSaleThatCannotBeClosedIsLeft(): void
    {
        // Registrace tržby 2 není V pořádku — pokus končí chybou dřív, než dojde na trasu.
        $this->store->registrations[2] = ['id' => 2, 'type' => 'cz.eet2', 'mode' => 'production', 'docState' => 80, 'cert_key' => 'tajné'];
        $this->store->addSale(1);
        $this->store->addSale(2, ['registration' => 2]);
        $this->dropEverything(1);

        $stats = $this->queue->settleAll(new \DateTimeImmutable(self::NOW));

        $this->assertSame(1, $stats['left']);
        $this->assertSame(1, $stats['dropped']);
        // Chyba na naší straně se opakuje — tržba čeká dál a přechod ji uvidí jako neuzavřenou.
        $this->assertSame(SaleState::PENDING, $this->store->sales[2]['state']);
        $this->assertSame('registration', $this->store->sales[2]['last_problem']);
    }

    public function testEmptyQueueIsSettled(): void
    {
        $this->store->addSale(4, ['state' => SaleState::DROPPED]);

        $this->assertSame(
            ['requeued' => 0, 'processed' => 0, 'dropped' => 0, 'left' => 0],
            $this->queue->settleAll(new \DateTimeImmutable(self::NOW)),
        );
        $this->assertSame([], $this->sender->messages);
    }
}
