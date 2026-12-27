<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Core\MailOutbound\GoLive;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\OperatingMode;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\DataSource\GoLiveContext;
use Shipard\Core\DataSource\GoLiveHandlers;
use Shipard\Core\Mail\MailComposer;
use Shipard\Core\Mail\MailOutboxService;
use Shipard\Core\Mail\MailSafetyConfig;
use Shipard\Core\Mail\ResolvedTransport;
use Shipard\Core\Mail\TransportResolver;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Module\Core\MailOutbound\GoLive\MailGoLiveHandler;
use Shipard\Tests\Unit\Core\DataSource\GoLiveContextFactory;
use Shipard\Tests\Unit\Core\Mail\MemoryOutbox;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;

/**
 * Fronta odchozí pošty při přechodu do ostrého provozu (#56 D13, U12, U14,
 * U15): co s čekajícími zprávami bude podle režimu, a vyřízení fronty
 * z převodu pod jeho pojistkou.
 */
class MailGoLiveHandlerTest extends TestCase
{
    use GoLiveContextFactory;

    private function config(string $language = 'cs'): ConfigRuntime
    {
        return $this->catalogConfig(MailGoLiveHandler::TEXTS_CFG_ITEM, 'modules/core/mailOutbound/config/texts.jsonc', $language);
    }

    /** Handler s pojistkou a službou z testu — bez `server.json` a skutečného transportu. */
    private function handler(?MailOutboxService $service = null, ?MailSafetyConfig $safety = null): MailGoLiveHandler
    {
        return new class($service, $safety) extends MailGoLiveHandler {
            public int $servicesCreated = 0;

            public function __construct(private readonly ?MailOutboxService $service = null, private readonly ?MailSafetyConfig $safetyConfig = null)
            {
            }

            protected function createService(GoLiveContext $context): MailOutboxService
            {
                $this->servicesCreated++;
                return $this->service ?? throw new \LogicException('no service expected');
            }

            protected function safety(GoLiveContext $context): MailSafetyConfig
            {
                return $this->safetyConfig ?? MailSafetyConfig::fromServerData(['mode' => 'production', 'mail' => ['safety' => ['mode' => 'drop']]]);
            }
        };
    }

    public function testEmptyQueueSaysNothing(): void
    {
        foreach ([OperatingMode::Conversion, OperatingMode::Trial] as $from) {
            $context = $this->goLiveContext($this->countingDb(0), $from, config: $this->config());
            $this->assertSame([], $this->handler()->check($context));
        }
    }

    public function testConversionQueueIsSettledUnderItsSafety(): void
    {
        $query = null;
        $context = $this->goLiveContext($this->countingDb(7, $query), OperatingMode::Conversion, config: $this->config());

        $findings = $this->handler()->check($context);

        $this->assertSame([[
            'severity' => 'info',
            'message' => 'Zpráv čekajících ve frontě odchozí pošty: 7. Vyřídí se před koncem režimu převodu pod jeho pojistkou pošty (drop — nothing is sent) — po přechodu už žádná z nich neodejde.',
            'count' => 7,
            'module' => null,
        ]], GoLiveHandlers::toArrays($findings));
        // Z převodu se počítají i selhané — `mail-outbox-retry` by je poslal ven.
        $this->assertStringContainsString('core_mail_outbox', (string) $query[0]);
        $this->assertSame(['pending', 'sending', 'failed'], $query[1]);
    }

    public function testConversionQueueNamesTheRedirectOfTheDataSource(): void
    {
        $safety = MailSafetyConfig::fromServerData(['mode' => 'production', 'mail' => ['safety' => ['mode' => 'redirect', 'redirectTo' => 'testy@firma.cz']]]);
        $context = $this->goLiveContext($this->countingDb(2), OperatingMode::Conversion, config: $this->config('en'), language: 'en');

        $this->assertSame(
            'Outbound messages waiting in the queue: 2. They are settled before the conversion mode ends, under its mail safety (redirect → testy@firma.cz) — none of them is sent after go-live.',
            $this->handler(safety: $safety)->check($context)[0]->message,
        );
    }

    public function testTrialQueueGoesOutAfterGoLive(): void
    {
        $query = null;
        $context = $this->goLiveContext($this->countingDb(3, $query), OperatingMode::Trial, config: $this->config());

        $findings = $this->handler()->check($context);

        $this->assertSame([[
            'severity' => 'warning',
            'message' => 'Zpráv čekajících ve frontě odchozí pošty: 3. Zkušební režim poštu nezadržuje — po přechodu odejdou.',
            'count' => 3,
            'module' => null,
        ]], GoLiveHandlers::toArrays($findings));
        $this->assertSame(['pending', 'sending'], $query[1]);
    }

    public function testQueueOfAnEmptiedDataSourceDisappearsWithTheData(): void
    {
        $context = $this->goLiveContext($this->countingDb(3), OperatingMode::Trial, empty: true, config: $this->config());

        $findings = $this->handler()->check($context);

        $this->assertSame('info', $findings[0]->severity);
        $this->assertSame('Zpráv čekajících ve frontě odchozí pošty: 3. Smažou se s daty.', $findings[0]->message);
    }

    public function testWithoutTheCatalogTextsFallBackToEnglish(): void
    {
        $context = $this->goLiveContext($this->countingDb(1), OperatingMode::Trial);

        $this->assertSame(
            'Outbound messages waiting in the queue: 1. The trial mode does not hold mail back — they are sent after go-live.',
            $this->handler()->check($context)[0]->message,
        );
    }

    public function testTrialQueueIsLeftAlone(): void
    {
        $handler = $this->handler();

        $this->assertSame([], $handler->finishPrevious($this->goLiveContext($this->countingDb(5), OperatingMode::Trial)));
        $this->assertSame(0, $handler->servicesCreated, 'zkušební režim poštu nezadržuje — fronta se nevyřizuje');
    }

    /**
     * Služba nad frontou v paměti; zprávu s id z `$broken` nejde sestavit.
     *
     * @param array<string, mixed> $section sekce `mail.safety`
     * @param list<int> $broken
     */
    private function service(MemoryOutbox $outbox, DataSourceConnection $db, array $section = ['mode' => 'drop'], array $broken = []): MailOutboxService
    {
        $composer = $this->createMock(MailComposer::class);
        $composer->method('compose')->willReturnCallback(static function (array $row) use ($broken): Email {
            if (in_array((int) $row['id'], $broken, true)) {
                throw new \RuntimeException('attachment not found');
            }
            return (new Email())->from('noreply@firma.cz')->to((string) $row['email_to'])->subject('x')->text('y');
        });
        $resolver = $this->createMock(TransportResolver::class);
        if ($section['mode'] === 'drop') {
            $resolver->expects($this->never())->method('resolve');
        } else {
            $resolver->method('resolve')->willReturn(new ResolvedTransport($this->createMock(TransportInterface::class), 'relay:587'));
        }

        return new MailOutboxService(
            $db,
            $resolver,
            $composer,
            $this->createMock(SettingsStore::class),
            MailSafetyConfig::fromServerData(['mode' => 'production', 'mail' => ['safety' => $section]]),
        );
    }

    public function testConversionQueueIsSettledBeforeTheModeEnds(): void
    {
        $outbox = new MemoryOutbox();
        $outbox->add(1, 'pending', ['next_attempt' => '2027-06-01 00:00:00']);
        $outbox->add(2, 'sending', ['claimed_at' => '2027-01-04 09:59:59']);
        $outbox->add(3, 'failed');
        $db = $this->createMock(DataSourceConnection::class);
        $outbox->attach($db);

        $findings = $this->handler($this->service($outbox, $db))
            ->finishPrevious($this->goLiveContext($db, OperatingMode::Conversion, config: $this->config()));

        $this->assertSame([], $findings);
        $this->assertSame(['sent' => 3], $outbox->states());
        $this->assertSame(self::GO_LIVE_NOW, $outbox->rows[1]['sent_at'], 'čas dává kontext');
    }

    public function testDropSafetyLeavesNothingBehindEvenWhenAMessageCannotBeComposed(): void
    {
        $outbox = new MemoryOutbox();
        $outbox->add(1);
        $outbox->add(2);
        $db = $this->createMock(DataSourceConnection::class);
        $outbox->attach($db);

        $findings = $this->handler($this->service($outbox, $db, broken: [2]))
            ->finishPrevious($this->goLiveContext($db, OperatingMode::Conversion, config: $this->config()));

        $this->assertSame([], $findings, 'z bloku vždy vede cesta: pojistka drop');
        $this->assertSame(['sent' => 2], $outbox->states());
    }

    public function testUnsettledMessageBlocksTheTransition(): void
    {
        // Vlastní pojistka zdroje dat přesměrovává — zpráva se posílá doopravdy a sestavit ji nejde.
        $outbox = new MemoryOutbox();
        $outbox->add(1);
        $outbox->add(2);
        $db = $this->createMock(DataSourceConnection::class);
        $outbox->attach($db);

        $findings = $this->handler($this->service($outbox, $db, ['mode' => 'redirect', 'redirectTo' => 'testy@firma.cz'], broken: [2]))
            ->finishPrevious($this->goLiveContext($db, OperatingMode::Conversion, config: $this->config()));

        $this->assertSame([[
            'severity' => 'block',
            'message' => 'Zpráv, které se pod pojistkou pošty režimu převodu nepodařilo vyřídit: 1. Podívej se na jejich poslední chybu ve frontě odchozí pošty a pusť přechod znovu; s pojistkou zdroje dat nastavenou na drop (shpd-ds ds-mail-safety set drop) se vyřídí každá zpráva — nesestavuje se ani neposílá.',
            'count' => 1,
            'module' => null,
        ]], GoLiveHandlers::toArrays($findings));
        $this->assertSame(['pending' => 1, 'sent' => 1], $outbox->states());
    }
}
