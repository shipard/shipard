<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\SalesRegistration\Addon;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Module\ModuleDisableCheckContext;
use Shipard\Core\Module\ModuleDisableChecks;
use Shipard\Module\Economy\SalesRegistration\Addon\SalesDisableCheck;
use Shipard\Module\Economy\SalesRegistration\Queue\SaleState;
use Shipard\Module\Economy\SalesRegistration\RegistrationDocument;
use Shipard\Tests\Unit\Module\Economy\SalesRegistration\SalesRegistrationConfig;

/**
 * Kontrola před vypnutím doplňku Evidence tržeb (#178 D10, U5): neuzavřené
 * tržby = blok, platná registrace = varování.
 */
class SalesDisableCheckTest extends TestCase
{
    use SalesRegistrationConfig;

    /** @var list<mixed> argumenty dotazu na neuzavřené tržby */
    private array $salesQuery = [];
    /** @var list<mixed> argumenty dotazu na registrace */
    private array $registrationsQuery = [];

    /** @param list<array{valid_from: mixed, valid_to: mixed}> $registrations */
    private function context(int $openSales, array $registrations, ?ConfigRuntime $config, string $language = 'cs'): ModuleDisableCheckContext
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchSingle')->willReturnCallback(function (mixed ...$args) use ($openSales): int {
            $this->salesQuery = $args;
            return $openSales;
        });
        $db->method('fetchAll')->willReturnCallback(function (mixed ...$args) use ($registrations): array {
            $this->registrationsQuery = $args;
            return $registrations;
        });
        return new ModuleDisableCheckContext($db, $this->createMock(DataSourceConfig::class), $config, $language);
    }

    private static function day(string $modifier): string
    {
        return (new \DateTimeImmutable())->modify($modifier)->format('Y-m-d');
    }

    public function testNothingOpenAndNoRegistrationMeansNoFindings(): void
    {
        $this->assertSame([], (new SalesDisableCheck())->check($this->context(0, [], $this->salesRegistrationConfig())));
    }

    public function testOpenSalesBlockWithTheCount(): void
    {
        $findings = (new SalesDisableCheck())->check($this->context(3, [], $this->salesRegistrationConfig()));

        $this->assertSame([[
            'severity' => 'block',
            'message' => 'Tržeb, které ještě nejsou zaevidované (čekají na odeslání, odesílají se nebo selhaly): 3. S vypnutým doplňkem by se už neodeslaly.',
            'count' => 3,
            'module' => null,
        ]], ModuleDisableChecks::toArrays($findings));

        // Neuzavřené = stavy fronty, které ještě čekají na odeslání nebo zásah.
        $this->assertStringContainsString('economy_sales_registration_sales', (string) $this->salesQuery[0]);
        $this->assertSame(SaleState::OPEN, $this->salesQuery[1]);
        $this->assertSame(['pending', 'sending', 'failed'], SaleState::OPEN);
    }

    public function testValidRegistrationIsAWarning(): void
    {
        $findings = (new SalesDisableCheck())->check($this->context(0, [
            // Bez omezení platnosti.
            ['valid_from' => null, 'valid_to' => null],
            // Platnost zahrnuje dnešek (hranice včetně).
            ['valid_from' => self::day('-10 days'), 'valid_to' => self::day('today')],
            ['valid_from' => new \DateTimeImmutable('today'), 'valid_to' => null],
            // Ještě nezačala a už skončila — nepočítají se.
            ['valid_from' => self::day('+1 day'), 'valid_to' => null],
            ['valid_from' => null, 'valid_to' => self::day('-1 day')],
        ], $this->salesRegistrationConfig()));

        $this->assertSame([[
            'severity' => 'warning',
            'message' => 'Platných registrací k evidenci tržeb: 3. Tržby z dokladů se přestanou evidovat.',
            'count' => 3,
            'module' => null,
        ]], ModuleDisableChecks::toArrays($findings));

        // Jen registrace V pořádku — koncept ani archiv se neevidují.
        $this->assertStringContainsString(RegistrationDocument::TABLE, (string) $this->registrationsQuery[0]);
        $this->assertSame(RegistrationDocument::STATE_CONFIRMED, $this->registrationsQuery[1]);
    }

    public function testBlockComesBeforeTheWarning(): void
    {
        $findings = (new SalesDisableCheck())->check(
            $this->context(1, [['valid_from' => null, 'valid_to' => null]], $this->salesRegistrationConfig()),
        );

        $this->assertSame(['block', 'warning'], array_column(ModuleDisableChecks::toArrays($findings), 'severity'));
    }

    public function testWithoutCompiledConfigurationTextsAreEnglish(): void
    {
        $findings = (new SalesDisableCheck())->check($this->context(2, [['valid_from' => null, 'valid_to' => null]], null, 'en'));

        $this->assertSame(
            'Sales that are not registered yet (pending, being sent or failed): 2. With the add-on disabled they would never be sent.',
            $findings[0]->message,
        );
        $this->assertSame('Valid sales registrations: 1. Sales from documents will no longer be registered.', $findings[1]->message);
    }

    public function testDatabaseErrorIsLeftToTheRunner(): void
    {
        // Chybějící tabulka (nedokončené zapnutí) = výjimka; blokující nález
        // z ní dělá až běh kontrol (fail-closed).
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchSingle')->willThrowException(new \RuntimeException("Table 'economy_sales_registration_sales' doesn't exist"));

        $this->expectException(\RuntimeException::class);
        (new SalesDisableCheck())->check(new ModuleDisableCheckContext($db, $this->createMock(DataSourceConfig::class), null, 'en'));
    }
}
