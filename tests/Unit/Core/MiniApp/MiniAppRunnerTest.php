<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\MiniApp;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\MiniApp\MiniAppContext;
use Shipard\Core\MiniApp\MiniAppOutcome;
use Shipard\Core\MiniApp\MiniAppRegistry;
use Shipard\Core\MiniApp\MiniAppRunner;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;

/**
 * Volání operace miniaplikace s izolací (#184 U4): operace a její metoda,
 * chyba vstupu, a selhání třídy — výjimka, chybějící třída, výčet operací
 * i výsledek mimo kontrakt — končí zalogováním a stavem `failed`.
 */
final class MiniAppRunnerTest extends TestCase
{
    private const NS = 'Shipard\\Module\\Test\\MiniApps\\';

    private string $logPath;
    private MiniAppRegistry $registry;

    private static function mainModulesPath(): string
    {
        return dirname(__DIR__, 4) . '/modules';
    }

    protected function setUp(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([
            self::mainModulesPath(),
            dirname(__DIR__, 3) . '/Fixtures/modules',
        ]));
        $this->logPath = sys_get_temp_dir() . '/shpd-miniapp-' . uniqid('', true) . '.log';
        ErrorLogger::resetForTesting();
        ErrorLogger::setLogPath($this->logPath);

        $this->registry = MiniAppRegistry::fromConfig(ConfigRuntimeFactory::fromItems([MiniAppRegistry::CFG_ITEM => [
            'demo' => ['name' => 'Demo', 'component' => 'x', 'api' => self::NS . 'DemoApi'],
            'plain' => ['name' => 'Plain', 'component' => 'x'],
            'missing' => ['name' => 'Missing', 'component' => 'x', 'api' => self::NS . 'MissingApi'],
            'foreign' => ['name' => 'Foreign', 'component' => 'x', 'api' => self::NS . 'NotAnApi'],
            'badOperations' => ['name' => 'Bad', 'component' => 'x', 'api' => self::NS . 'BadOperationsApi'],
        ]]));
    }

    protected function tearDown(): void
    {
        ErrorLogger::resetForTesting();
        @unlink($this->logPath);
        ModuleClassLoader::register(new ModulePathResolver([self::mainModulesPath()]));
    }

    /** @param array<string, mixed> $input */
    private function call(string $appId, string $operation, string $method, array $input = []): MiniAppOutcome
    {
        $ctx = new MiniAppContext(
            $appId,
            $this->createStub(DataSourceConnection::class),
            new \DateTimeImmutable('2026-12-20 14:05:09'),
            language: 'cs',
            userId: 7,
            bodyLength: 12,
        );

        return (new MiniAppRunner($this->registry))->run($this->registry->get($appId), $operation, $method, $input, $ctx);
    }

    /** @return list<string> zprávy záznamů logu chyb */
    private function logged(): array
    {
        if (!is_file($this->logPath)) {
            return [];
        }
        return array_map(
            static fn (string $line): string => (string) (json_decode($line, true)['msg'] ?? ''),
            file($this->logPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [],
        );
    }

    public function testReadOperationGetsInputAndContext(): void
    {
        $outcome = $this->call('demo', 'info', 'GET', ['q' => 'x']);

        $this->assertSame(MiniAppOutcome::OK, $outcome->status);
        $this->assertSame(
            ['app' => 'demo', 'input' => ['q' => 'x'], 'userId' => 7, 'isAdmin' => false, 'language' => 'cs', 'now' => '2026-12-20 14:05:09'],
            $outcome->data,
        );
        $this->assertSame([], $this->logged());
    }

    public function testWriteOperationGetsBody(): void
    {
        $outcome = $this->call('demo', 'save', 'POST', ['text' => 'ahoj']);

        $this->assertSame(MiniAppOutcome::OK, $outcome->status);
        $this->assertSame(['saved' => ['text' => 'ahoj'], 'bodyLength' => 12], $outcome->data);
    }

    public function testUnknownOperationAndMiniAppWithoutApi(): void
    {
        $this->assertSame(MiniAppOutcome::OPERATION_NOT_FOUND, $this->call('demo', 'nope', 'GET')->status);
        $this->assertSame(MiniAppOutcome::OPERATION_NOT_FOUND, $this->call('plain', 'info', 'GET')->status);
        $this->assertSame([], $this->logged());
    }

    public function testOperationCalledByTheOtherMethodIsNotAllowed(): void
    {
        $get = $this->call('demo', 'save', 'GET');
        $this->assertSame(MiniAppOutcome::METHOD_NOT_ALLOWED, $get->status);
        $this->assertSame('POST', $get->allowedMethod);

        $post = $this->call('demo', 'info', 'POST');
        $this->assertSame(MiniAppOutcome::METHOD_NOT_ALLOWED, $post->status);
        $this->assertSame('GET', $post->allowedMethod);
    }

    public function testInputErrorIsNotAFailure(): void
    {
        $outcome = $this->call('demo', 'check', 'POST');

        $this->assertSame(MiniAppOutcome::INVALID, $outcome->status);
        $this->assertSame([['field' => 'amount', 'code' => 'required', 'message' => 'Amount is required']], $outcome->details);
        $this->assertSame([], $this->logged());
    }

    public function testFailuresAreLoggedAndIsolated(): void
    {
        foreach ([
            ['demo', 'fail'],
            ['demo', 'badResult'],
            ['demo', 'notAnArray'],
            ['missing', 'info'],
            ['foreign', 'info'],
            ['badOperations', 'remove'],
        ] as [$appId, $operation]) {
            $outcome = $this->call($appId, $operation, 'GET');
            $this->assertSame(MiniAppOutcome::FAILED, $outcome->status, "{$appId} / {$operation}");
            $this->assertSame([], $outcome->data);
        }

        $logged = $this->logged();
        $this->assertCount(6, $logged);
        $this->assertStringContainsString('Mini app operation failed: demo / fail', $logged[0]);
        $this->assertStringContainsString('Mini app operation failed: missing / info', $logged[3]);
    }
}
