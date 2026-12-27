<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Mail;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Mail\Exception\MailComposeException;
use Shipard\Core\Mail\MailComposer;
use Shipard\Core\Mail\MailOutboxService;
use Shipard\Core\Mail\MailSafetyConfig;
use Shipard\Core\Mail\ResolvedTransport;
use Shipard\Core\Mail\TransportResolver;
use Shipard\Core\Settings\SettingsStore;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;

/**
 * Vyřízení celé fronty odchozí pošty na konci režimu převodu (#56 D13, U14):
 * každá čekající zpráva dostane pokus pod pojistkou, se kterou služba
 * vznikla — bez ohledu na termín, limit dávky i stáří zámku.
 */
class MailOutboxSettleQueueTest extends TestCase
{
    private const NOW = '2027-01-04 10:00:00';

    private MemoryOutbox $outbox;
    private DataSourceConnection&MockObject $db;
    private TransportResolver&MockObject $resolver;
    private MailComposer&MockObject $composer;
    /** @var list<Email> co dostal transport */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->outbox = new MemoryOutbox();
        $this->db = $this->createMock(DataSourceConnection::class);
        $this->outbox->attach($this->db);

        $transport = $this->createMock(TransportInterface::class);
        $transport->method('send')->willReturnCallback(function (Email $email) {
            $this->sent[] = $email;
            return null;
        });
        $this->resolver = $this->createMock(TransportResolver::class);
        $this->resolver->method('resolve')->willReturn(new ResolvedTransport($transport, 'relay:587'));
        $this->composer = $this->createMock(MailComposer::class);
    }

    private function composeAll(): void
    {
        $this->composer->method('compose')->willReturnCallback(
            static fn (array $row): Email => (new Email())
                ->from((string) $row['email_from'])
                ->to((string) $row['email_to'])
                ->subject((string) $row['subject'])
                ->text('Dobrý den.'),
        );
    }

    /** @param array<string, mixed> $section sekce `mail.safety` */
    private function service(array $section): MailOutboxService
    {
        return new MailOutboxService(
            $this->db,
            $this->resolver,
            $this->composer,
            $this->createMock(SettingsStore::class),
            MailSafetyConfig::fromServerData(['mode' => 'production', 'mail' => ['safety' => $section]]),
        );
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::NOW);
    }

    public function testDropSafetySettlesEveryWaitingMessageWithoutTheTransport(): void
    {
        $this->composeAll();
        // Termín dalšího pokusu daleko v budoucnu — běžný worker by ji minul.
        $this->outbox->add(1, 'pending', ['next_attempt' => '2027-03-01 00:00:00', 'attempt_count' => 3]);
        // Zámek starý pár vteřin — běžná obnova čeká deset minut.
        $this->outbox->add(2, 'sending', ['claimed_at' => '2027-01-04 09:59:50']);
        // Selhaná zpráva — `mail-outbox-retry` by ji po přechodu poslal ven.
        $this->outbox->add(3, 'failed', ['attempt_count' => 6, 'last_error' => 'relay down']);
        // Přes limit dávky běžného workeru (50).
        for ($id = 10; $id < 70; $id++) {
            $this->outbox->add($id);
        }
        // Co už vyřízené je, se nemění.
        $this->outbox->add(4, 'sent', ['sent_at' => '2026-12-30 12:00:00']);

        $stats = $this->service(['mode' => 'drop'])->settleQueue($this->now());

        $this->assertSame(['requeued' => 1, 'retried' => 1, 'processed' => 63, 'sent' => 63, 'left' => 0], $stats);
        $this->assertSame(['sent' => 64], $this->outbox->states());
        $this->assertSame([], $this->sent, 'transport nebyl zavolán ani jednou');
        $this->assertSame('2026-12-30 12:00:00', $this->outbox->rows[4]['sent_at']);
        // Každá zachycená zpráva nese stopu pojistky.
        foreach ([1, 2, 3, 10, 69] as $id) {
            $this->assertSame('dropped', $this->outbox->rows[$id]['safety_action'], "zpráva {$id}");
            $this->assertSame(self::NOW, $this->outbox->rows[$id]['sent_at']);
        }
        $this->assertCount(63, $this->outbox->log);
        $this->assertSame('safety:drop', $this->outbox->log[0]['transport']);
    }

    public function testRedirectSafetySendsEveryMessageToTheRedirectAddressOnly(): void
    {
        $this->composeAll();
        $this->outbox->add(1, 'pending', ['next_attempt' => '2027-03-01 00:00:00']);
        $this->outbox->add(2, 'sending', ['claimed_at' => '2027-01-04 09:59:50', 'email_to' => 'jiny@example.org']);

        $stats = $this->service(['mode' => 'redirect', 'redirectTo' => 'testy@firma.cz'])->settleQueue($this->now());

        $this->assertSame(0, $stats['left']);
        $this->assertSame(['sent' => 2], $this->outbox->states());
        $this->assertCount(2, $this->sent);
        foreach ($this->sent as $email) {
            $this->assertSame(['testy@firma.cz'], array_map(static fn ($address) => $address->getAddress(), $email->getTo()));
        }
    }

    /** Zprávu s id z `$broken` nejde sestavit (chybí příloha). */
    private function composeExcept(int ...$broken): void
    {
        $this->composer->method('compose')->willReturnCallback(static function (array $row) use ($broken): Email {
            if (in_array((int) $row['id'], $broken, true)) {
                throw new MailComposeException("Outbox #{$row['id']}: attachment 7 not found");
            }
            return (new Email())->from('noreply@firma.cz')->to((string) $row['email_to'])->subject('x')->text('y');
        });
    }

    public function testDropSafetySettlesEvenAMessageThatCannotBeComposed(): void
    {
        // Pod `drop` se zpráva zahodí, ať v ní je cokoli — nesestavuje se,
        // takže z fronty odejde i ta, kterou sestavit nejde. Jinak by přechod
        // do ostrého provozu blokovala natrvalo.
        $this->composer->expects($this->never())->method('compose');
        $this->outbox->add(1);
        $this->outbox->add(2, 'failed', ['attempt_count' => 6, 'last_error' => 'Outbox #2: attachment 7 not found']);

        $stats = $this->service(['mode' => 'drop'])->settleQueue($this->now());

        $this->assertSame(0, $stats['left']);
        $this->assertSame(['sent' => 2], $this->outbox->states());
        $this->assertSame('dropped', $this->outbox->rows[2]['safety_action']);
        $this->assertNull($this->outbox->rows[2]['last_error']);
        $this->assertSame([], $this->sent);
    }

    public function testOrdinaryAttemptUnderDropStillComposesTheMessage(): void
    {
        // Mimo vyřízení celé fronty se server s pojistkou `drop` chová jako
        // produkce: chybu sestavení ukáže a zpráva čeká na další pokus.
        $this->composeExcept(2);
        $this->outbox->add(2);

        $this->assertFalse($this->service(['mode' => 'drop'])->attemptSend(2, $this->now()));

        $this->assertSame('pending', $this->outbox->rows[2]['state']);
        $this->assertSame('Outbox #2: attachment 7 not found', $this->outbox->rows[2]['last_error']);
        $this->assertSame(1, $this->outbox->rows[2]['attempt_count']);
    }

    public function testMessageThatCannotBeSettledUnderRedirectIsLeft(): void
    {
        // Přesměrovaná zpráva se posílá doopravdy — sestavit se musí a selhat může.
        $this->composeExcept(2);
        $this->outbox->add(1);
        $this->outbox->add(2);
        $this->outbox->add(3);

        $stats = $this->service(['mode' => 'redirect', 'redirectTo' => 'testy@firma.cz'])->settleQueue($this->now());

        $this->assertSame(['requeued' => 0, 'retried' => 0, 'processed' => 3, 'sent' => 2, 'left' => 1], $stats);
        $this->assertSame(['pending' => 1, 'sent' => 2], $this->outbox->states());
        $this->assertSame('Outbox #2: attachment 7 not found', $this->outbox->rows[2]['last_error']);
        $this->assertCount(2, $this->sent);
    }

    public function testEmptyQueueIsSettled(): void
    {
        $this->outbox->add(1, 'sent');

        $this->assertSame(
            ['requeued' => 0, 'retried' => 0, 'processed' => 0, 'sent' => 0, 'left' => 0],
            $this->service(['mode' => 'drop'])->settleQueue($this->now()),
        );
    }
}
