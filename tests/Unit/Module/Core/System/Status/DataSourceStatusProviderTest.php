<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Core\System\Status;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\DataSourceState;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Mail\MailSafetyConfig;
use Shipard\Core\Status\StatusContext;
use Shipard\Core\Status\StatusItem;
use Shipard\Module\Core\System\Status\DataSourceStatusProvider;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;

/**
 * Položky jádra ve stavovém řádku (#128 U2): kopie reálných dat, pojistka
 * pošty, jen ke čtení, cron vypnutý — podmínky, skupiny, tóny a texty
 * z katalogu.
 */
final class DataSourceStatusProviderTest extends TestCase
{
    public function testQuietStateGivesNoItems(): void
    {
        $this->assertSame([], $this->collect(mode: 'production', safety: 'off', free: false));
        $this->assertSame([], $this->collect(mode: 'development', safety: 'off', free: true));
    }

    public function testAllFourItemsWithGroupsAndTones(): void
    {
        $items = $this->collect(
            mode: 'development', safety: 'drop', free: false,
            dsState: DataSourceState::READ_ONLY, cronEnabled: false,
        );

        $this->assertSame(
            [
                ['core.realCopy', 'environment', 'warning', 'database', 'Real data copy'],
                ['core.mailSafety', 'environment', 'info', 'shield', 'Mail safety'],
                ['core.readOnly', 'dataSource', 'warning', 'lock', 'Read-only'],
                ['core.cronOff', 'dataSource', 'info', 'clock', 'Cron off'],
            ],
            array_map(
                static fn (StatusItem $i): array => [$i->id, $i->group, $i->tone, $i->icon, $i->label],
                $items,
            ),
        );
        foreach ($items as $item) {
            $this->assertSame([], $item->actions);
            $this->assertNull($item->progress);
        }
    }

    public function testTrialModeIsShownToEveryoneAsAnInfoItem(): void
    {
        // #56 D11: zkušební režim — data jdou smazat; nic dalšího neomezuje.
        $items = $this->collect(mode: 'production', trial: true);

        $this->assertSame(
            [['core.trial', 'dataSource', 'info', 'info', 'Trial mode']],
            array_map(static fn (StatusItem $i): array => [$i->id, $i->group, $i->tone, $i->icon, $i->label], $items),
        );
        $this->assertSame('The data source is in the trial mode — its data are for trying things out and can be deleted.', $items[0]->text);
        $this->assertSame([], $items[0]->actions);

        // Před položkami téže skupiny; pošta se ve zkušebním režimu nezadržuje.
        $this->assertSame(
            ['core.trial', 'core.readOnly', 'core.cronOff'],
            self::ids($this->collect(trial: true, dsState: DataSourceState::READ_ONLY, cronEnabled: false)),
        );
        // Režim převodu štítek zkušebního režimu nemá.
        $this->assertNotContains('core.trial', self::ids($this->collect(conversion: true)));
    }

    public function testRealCopyNeverShowsInProduction(): void
    {
        $this->assertSame([], self::ids($this->collect(mode: 'production', safety: 'off', free: false)));
        $this->assertSame(['core.realCopy'], self::ids($this->collect(mode: 'development', safety: 'off', free: false)));
        $this->assertSame([], self::ids($this->collect(mode: 'development', safety: 'off', free: true)));
    }

    /** @return iterable<string, array{string, string}> */
    public static function safetyModes(): iterable
    {
        yield 'redirect'  => ['redirect', 'Mail on this server is redirected — nothing reaches the real recipients.'];
        yield 'allowlist' => ['allowlist', 'Mail on this server is limited to allowed addresses — nothing reaches other recipients.'];
        yield 'drop'      => ['drop', 'Mail on this server is held — nothing reaches the real recipients.'];
    }

    #[DataProvider('safetyModes')]
    public function testMailSafetyTextFollowsTheMode(string $mode, string $text): void
    {
        $items = $this->collect(mode: 'production', safety: $mode, free: true);

        $this->assertSame(['core.mailSafety'], self::ids($items));
        $this->assertSame($text, $items[0]->text);
    }

    /** Režim převodu na serveru bez pojistky má vlastní větu (#191 D33). */
    public function testConversionModeHasItsOwnSentence(): void
    {
        $items = $this->collect(mode: 'production', safety: 'off', conversion: true);

        $this->assertSame(['core.mailSafety'], self::ids($items));
        $this->assertSame('The data source is in the conversion mode — mail is held, nothing reaches the real recipients.', $items[0]->text);
    }

    public function testDataSourceSectionSpeaksAboutTheDataSource(): void
    {
        $items = $this->collect(mode: 'production', safety: 'off', dsSafety: ['mode' => 'redirect', 'redirectTo' => 'catch@test.example']);

        $this->assertSame(['core.mailSafety'], self::ids($items));
        $this->assertSame('Mail of this data source is redirected — nothing reaches the real recipients.', $items[0]->text);
    }

    public function testServerSafetyKeepsTheServerSentenceInTheConversionMode(): void
    {
        $items = $this->collect(mode: 'development', safety: 'drop', conversion: true);

        $this->assertSame('Mail on this server is held — nothing reaches the real recipients.', $items[0]->text);
    }

    public function testReadOnlyAndCronAreIndependent(): void
    {
        $this->assertSame(['core.readOnly'], self::ids($this->collect(dsState: DataSourceState::READ_ONLY)));
        $this->assertSame(['core.cronOff'], self::ids($this->collect(cronEnabled: false)));
        $this->assertSame([], self::ids($this->collect(dsState: DataSourceState::ACTIVE, cronEnabled: true)));
    }

    public function testTextsComeFromTheCatalogInTheUserLanguage(): void
    {
        $config = ConfigRuntimeFactory::fromItems([DataSourceStatusProvider::TEXTS_ITEM => [
            'readOnly.label' => ['text' => 'Jen ke čtení'],
            'readOnly.text'  => ['text' => 'Zdroj dat je jen pro čtení — změny nelze ukládat.'],
        ]]);

        $items = $this->collect(dsState: DataSourceState::READ_ONLY, config: $config);

        $this->assertSame('Jen ke čtení', $items[0]->label);
        $this->assertSame('Zdroj dat je jen pro čtení — změny nelze ukládat.', $items[0]->text);
    }

    /** @return list<StatusItem> */
    private function collect(
        string $mode = 'production',
        string $safety = 'off',
        bool $free = true,
        string $dsState = DataSourceState::ACTIVE,
        bool $cronEnabled = true,
        mixed $config = null,
        bool $conversion = false,
        ?array $dsSafety = null,
        bool $trial = false,
    ): array {
        $serverData = ['mode' => $mode, 'mail' => ['safety' => ['mode' => $safety]
            + ($safety === 'redirect' ? ['redirectTo' => 'catch@test.example'] : [])
            + ($safety === 'allowlist' ? ['allow' => ['*@test.example']] : [])]];
        $safetyConfig = MailSafetyConfig::fromServerData($serverData);
        $this->assertSame($safety, $safetyConfig->mode, (string) $safetyConfig->problem);

        $server = $this->createStub(ServerConfig::class);
        $server->method('getMode')->willReturn($mode);
        $server->method('getMailSafety')->willReturn($safetyConfig);

        $ds = $this->createStub(DataSourceConfig::class);
        $ds->method('isFree')->willReturn($free);
        $ds->method('isConversion')->willReturn($conversion);
        $ds->method('isTrial')->willReturn($trial);
        $ds->method('getMailSafetySection')->willReturn(
            MailSafetyConfig::dataSourceSection($dsSafety !== null ? ['safety' => $dsSafety] : null),
        );

        return (new DataSourceStatusProvider())->collect(new StatusContext(
            $this->createStub(DataSourceConnection::class),
            $config,
            $ds,
            $server,
            'cs',
            $dsState,
            $cronEnabled,
        ));
    }

    /**
     * @param list<StatusItem> $items
     * @return list<string>
     */
    private static function ids(array $items): array
    {
        return array_map(static fn (StatusItem $i): string => $i->id, $items);
    }
}
