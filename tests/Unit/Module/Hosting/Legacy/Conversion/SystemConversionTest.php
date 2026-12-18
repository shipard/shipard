<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Legacy\Conversion;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Module\Hosting\Legacy\Conversion\SystemConversion;
use Shipard\Module\Hosting\Legacy\Conversion\SystemGateway;
use Shipard\Module\Hosting\Legacy\LegacySystems;

/**
 * Sekce `gateway` převodu systému (#191 D41): údaje brány zdrojového
 * systému jdou do příkazů pro shell, proto je číselník čte jen ve tvaru,
 * který shell nevykládá — neplatná sekce je chyba čtení číselníku.
 */
class SystemConversionTest extends TestCase
{
    private const array CONVERSION = ['connectorModule' => 'imports.testSystem', 'transport' => 'testTransport', 'remoteSetting' => 'remote'];

    private const array GATEWAY = [
        'user' => 'export',
        'port' => 2222,
        'script' => '/opt/test-system/gateway.py',
        'register' => '/opt/test-system/register.py register {sourceId} --config-dir=/etc/test-system',
    ];

    public function testConversionWithoutGatewayHasNone(): void
    {
        $conversion = SystemConversion::fromArray('testSystem', self::CONVERSION);

        $this->assertNull($conversion->gateway);
        // Sekce požadavku se bránou nemění.
        $this->assertSame(['imports.testSystem'], $conversion->requestFor('testSystem', '77', 'old-1')['modules']);
    }

    public function testGatewayIsReadFromTheSection(): void
    {
        $conversion = SystemConversion::fromArray('testSystem', self::CONVERSION + ['gateway' => self::GATEWAY]);

        $gateway = $conversion->gateway;
        $this->assertInstanceOf(SystemGateway::class, $gateway);
        $this->assertSame('export', $gateway->user);
        $this->assertSame(2222, $gateway->port);
        $this->assertSame('/opt/test-system/gateway.py', $gateway->script);
        $this->assertSame(self::GATEWAY['register'], $gateway->register);
        $this->assertSame(
            '/opt/test-system/register.py register 77-a --config-dir=/etc/test-system',
            $gateway->registerFor('77-a'),
        );
        // Sekce `gateway` do požadavku na nový zdroj dat nepatří.
        $this->assertSame(
            ['source', 'transport', 'settings', 'modules'],
            array_keys($conversion->requestFor('testSystem', '77', 'old-1')),
        );
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function invalidGateways(): iterable
    {
        $with = static fn (array $change): array => $change + self::GATEWAY;
        $without = static fn (string $key): array => array_diff_key(self::GATEWAY, [$key => 1]);

        yield 'null' => [null, 'must be an object'];
        yield 'a string' => ['shpd@old', 'must be an object'];
        yield 'a list' => [['shpd', 22], 'must be an object'];
        yield 'unknown key' => [$with(['host' => 'old.example.test']), "has an unknown key 'host'"];

        yield 'user missing' => [$without('user'), 'user must be an account name'];
        yield 'user with a space' => [$with(['user' => 'sh pd']), 'user must be an account name'];
        yield 'user uppercase' => [$with(['user' => 'Shpd']), 'user must be an account name'];
        yield 'user with a shell character' => [$with(['user' => 'shpd;id']), 'user must be an account name'];
        yield 'user with a trailing newline' => [$with(['user' => "shpd\n"]), 'user must be an account name'];
        yield 'user too long' => [$with(['user' => str_repeat('a', 33)]), 'user must be an account name'];

        yield 'port missing' => [$without('port'), 'port must be an integer from 1 to 65535'];
        yield 'port as a string' => [$with(['port' => '22']), 'port must be an integer from 1 to 65535'];
        yield 'port zero' => [$with(['port' => 0]), 'port must be an integer from 1 to 65535'];
        yield 'port too high' => [$with(['port' => 65536]), 'port must be an integer from 1 to 65535'];
        yield 'port as a float' => [$with(['port' => 22.0]), 'port must be an integer from 1 to 65535'];

        yield 'script missing' => [$without('script'), 'script must be an absolute path'];
        yield 'script relative' => [$with(['script' => 'tools/gateway.py']), 'script must be an absolute path'];
        yield 'script with a space' => [$with(['script' => '/opt/test system/gateway.py']), 'script must be an absolute path'];
        yield 'script with a quote' => [$with(['script' => "/opt/test'system/gateway.py"]), 'script must be an absolute path'];
        yield 'script with a double quote' => [$with(['script' => '/opt/"x"/gateway.py']), 'script must be an absolute path'];
        yield 'script with a substitution' => [$with(['script' => '/opt/$(id)/gateway.py']), 'script must be an absolute path'];
        yield 'script that is only a slash' => [$with(['script' => '/']), 'script must be an absolute path'];

        yield 'register missing' => [$without('register'), 'register must be a command'];
        yield 'register without the placeholder' => [$with(['register' => '/opt/x/register.py register']), 'register must be a command'];
        yield 'register with two placeholders' => [$with(['register' => '/opt/x/register.py {sourceId} {sourceId}']), 'register must be a command'];
        yield 'register with another placeholder' => [$with(['register' => '/opt/x/register.py {sourceId} {client}']), 'register must be a command'];
        yield 'register with the placeholder inside a word' => [$with(['register' => '/opt/x/register.py --id={sourceId}']), 'register must be a command'];
        yield 'register with a relative command' => [$with(['register' => 'register.py register {sourceId}']), 'register must be a command'];
        yield 'register with the placeholder as the command' => [$with(['register' => '{sourceId} register']), 'register must be a command'];
        yield 'register with a quote' => [$with(['register' => "/opt/x/register.py register '{sourceId}'"]), 'register must be a command'];
        yield 'register with a chain' => [$with(['register' => '/opt/x/register.py register {sourceId} && id']), 'register must be a command'];
        yield 'register with a double space' => [$with(['register' => '/opt/x/register.py  register {sourceId}']), 'register must be a command'];
        yield 'register with a newline' => [$with(['register' => "/opt/x/register.py register {sourceId}\nid"]), 'register must be a command'];
    }

    #[DataProvider('invalidGateways')]
    public function testInvalidGatewayIsAnErrorOfTheCatalog(mixed $gateway, string $problem): void
    {
        $systems = LegacySystems::of(['testSystem' => ['name' => 'Test', 'conversion' => self::CONVERSION + ['gateway' => $gateway]]]);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage("Legacy system 'testSystem': conversion.gateway {$problem}");
        $systems->conversionOf('testSystem');
    }
}
