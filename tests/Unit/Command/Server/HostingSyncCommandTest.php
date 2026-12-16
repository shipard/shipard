<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Command\Server;

use PHPUnit\Framework\TestCase;
use Shipard\Command\Server\HostingSyncCommand;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Server\HostingSyncRunner;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class HostingSyncCommandTest extends TestCase
{
    public function testMissingHostingSectionIsInformativeSuccess(): void
    {
        $config = $this->createMock(ServerConfig::class);
        $config->method('load');
        $config->method('getHosting')->willReturn(null);

        $tester = new CommandTester(new HostingSyncCommand($config));
        $exit = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertStringContainsString('No hosting section', $tester->getDisplay());
    }

    public function testInvalidHostingSectionFails(): void
    {
        $config = $this->createMock(ServerConfig::class);
        $config->method('load');
        $config->method('getHosting')->willThrowException(new \RuntimeException("Hosting config: 'apiKey' must start with shpd_hk_"));

        $tester = new CommandTester(new HostingSyncCommand($config));
        $exit = $tester->execute([]);

        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString('Invalid hosting config', $tester->getDisplay());
    }

    public function testUnloadableServerConfigFails(): void
    {
        $config = $this->createMock(ServerConfig::class);
        $config->method('load')->willThrowException(new \RuntimeException('Config file not found'));

        $tester = new CommandTester(new HostingSyncCommand($config));
        $exit = $tester->execute([]);

        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString('Failed to load server config', $tester->getDisplay());
    }

    public function testOptionsReachTheRunner(): void
    {
        $config = $this->createMock(ServerConfig::class);
        $config->method('load');
        $config->method('getHosting')->willReturn(null);

        $runner = $this->createMock(HostingSyncRunner::class);
        $runner->expects($this->exactly(2))->method('run')->willReturnCallback(
            function (bool $dryRun, bool $forceStats, bool $forceUsers): bool {
                static $calls = [];
                $calls[] = [$dryRun, $forceStats, $forceUsers];
                $this->assertSame(
                    count($calls) === 1 ? [false, false, true] : [true, true, false],
                    $calls[count($calls) - 1],
                );
                return true;
            },
        );

        $tester = new CommandTester(new HostingSyncCommand($config, $runner));

        $this->assertSame(Command::SUCCESS, $tester->execute(['--users' => true]));
        $this->assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true, '--stats' => true]));
    }
}
