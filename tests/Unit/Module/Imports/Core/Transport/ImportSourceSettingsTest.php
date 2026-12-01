<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Transport;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Imports\Core\Transport\ImportSourceSettings;

/**
 * Sekce `importSources` v `main.json` (#185 D54, task U3): výklad položek,
 * neplatná položka jako problém té položky a čisté transformace pro zápis.
 */
class ImportSourceSettingsTest extends TestCase
{
    private static function code(string $code = 'oldShipard-11111111111111'): SourceCode
    {
        return SourceCode::parse($code);
    }

    public function testMissingAndEmptySectionMeanNoPairing(): void
    {
        foreach ([null, []] as $section) {
            $settings = ImportSourceSettings::fromSection($section);
            $this->assertSame([], $settings->all());
            $this->assertSame([], $settings->problems());
            $this->assertNull($settings->get(self::code()));
        }
    }

    public function testValidPairingsAreRead(): void
    {
        $settings = ImportSourceSettings::fromSection([
            'oldShipard-11111111111111' => ['transport' => 'sshGateway', 'remote' => 'old-1'],
            'testSystem-a-b' => ['transport' => 'upload'],
        ]);

        $this->assertSame([], $settings->problems());
        $this->assertSame(['oldShipard-11111111111111', 'testSystem-a-b'], array_keys($settings->all()));

        $pairing = $settings->get(self::code());
        $this->assertNotNull($pairing);
        $this->assertSame('oldShipard-11111111111111', $pairing->source->code());
        $this->assertSame('sshGateway', $pairing->transport);
        $this->assertSame(['remote' => 'old-1'], $pairing->settings);
        $this->assertSame([], $settings->get(self::code('testSystem-a-b'))?->settings);
    }

    public function testInvalidItemIsAProblemOfThatItemOnly(): void
    {
        $settings = ImportSourceSettings::fromSection([
            'oldShipard-11111111111111' => ['transport' => 'sshGateway', 'remote' => 'old-1'],
            'no dash' => ['transport' => 'sshGateway'],
            'testSystem-1' => 'sshGateway',
            'testSystem-2' => ['remote' => 'old-1'],
            'testSystem-3' => ['transport' => 'ssh-gateway'],
            'testSystem-4' => ['transport' => 'sshGateway', 'remote' => ['a']],
            'testSystem-5' => ['transport' => 'sshGateway', 'remote' => "old\n1", 'bad-name' => 'x'],
            'testSystem-6' => ['sshGateway'],
        ]);

        // Platná položka platí dál.
        $this->assertSame(['oldShipard-11111111111111'], array_keys($settings->all()));

        $problems = $settings->problems();
        $this->assertSame(
            ['no dash', 'testSystem-1', 'testSystem-2', 'testSystem-3', 'testSystem-4', 'testSystem-5', 'testSystem-6'],
            array_keys($problems),
        );
        $this->assertStringContainsString('expected <kind>-<id>', $problems['no dash'][0]);
        $this->assertSame(['the pairing must be an object {transport, …settings}'], $problems['testSystem-1']);
        $this->assertSame(["'transport' must name a transport type"], $problems['testSystem-2']);
        $this->assertSame(["'transport' must name a transport type"], $problems['testSystem-3']);
        $this->assertSame(["setting 'remote' must be a non-empty single-line text"], $problems['testSystem-4']);
        $this->assertSame(
            ["setting 'remote' must be a non-empty single-line text", "setting 'bad-name' is not a valid setting name"],
            $problems['testSystem-5'],
        );
        $this->assertSame(['the pairing must be an object {transport, …settings}'], $problems['testSystem-6']);

        $this->assertNull($settings->get(self::code('testSystem-4')));
        $this->assertSame($problems['testSystem-4'], $settings->problemsOf(self::code('testSystem-4')));
        $this->assertSame([], $settings->problemsOf(self::code()));
    }

    public function testSectionOfAnotherShapeIsOneProblem(): void
    {
        foreach (['text', ['a', 'b'], 5, true] as $section) {
            $settings = ImportSourceSettings::fromSection($section);
            $this->assertSame([], $settings->all());
            $this->assertSame(['' => ['importSources must be an object: source code → {transport, …settings}']], $settings->problems());
        }
    }

    public function testWithPairingAddsAndReplacesOnlyItsItem(): void
    {
        $config = ['id' => 'abcd', 'importSources' => ['testSystem-1' => ['transport' => 'upload']], 'modules' => ['x.y']];

        $config = ImportSourceSettings::withPairing($config, self::code(), 'sshGateway', ['remote' => 'old-1']);
        $this->assertSame(
            [
                'id' => 'abcd',
                'importSources' => [
                    'testSystem-1' => ['transport' => 'upload'],
                    'oldShipard-11111111111111' => ['transport' => 'sshGateway', 'remote' => 'old-1'],
                ],
                'modules' => ['x.y'],
            ],
            $config,
        );

        $config = ImportSourceSettings::withPairing($config, self::code(), 'sshGateway', ['remote' => 'old-2']);
        $this->assertSame(['transport' => 'sshGateway', 'remote' => 'old-2'], $config['importSources']['oldShipard-11111111111111']);
        $this->assertCount(2, $config['importSources']);

        // Zápis vyrobí sekci, kterou výklad přečte beze zbytku.
        $read = ImportSourceSettings::fromSection($config['importSources']);
        $this->assertSame([], $read->problems());
        $this->assertSame(['remote' => 'old-2'], $read->get(self::code())?->settings);
    }

    public function testWithPairingRefusesInvalidValues(): void
    {
        foreach ([
            ['ssh-gateway', ['remote' => 'x'], 'must be an identifier'],
            ['sshGateway', ['transport' => 'x'], 'is not a valid setting name'],
            ["sshGateway\n", ['remote' => 'x'], 'must be an identifier'],
            ['sshGateway', ["remote\n" => 'x'], 'is not a valid setting name'],
            ['sshGateway', ['remote' => ''], 'must be a non-empty single-line text'],
            ['sshGateway', ['remote' => "a\tb"], 'must be a non-empty single-line text'],
        ] as [$transport, $pairing, $message]) {
            try {
                ImportSourceSettings::withPairing([], self::code(), $transport, $pairing);
                $this->fail($message);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testWithoutPairingRemovesTheItemAndAnEmptySection(): void
    {
        $config = ['id' => 'abcd', 'importSources' => [
            'testSystem-1' => ['transport' => 'upload'],
            'oldShipard-11111111111111' => ['transport' => 'sshGateway', 'remote' => 'old-1'],
        ]];

        $config = ImportSourceSettings::withoutPairing($config, self::code());
        $this->assertSame(['id' => 'abcd', 'importSources' => ['testSystem-1' => ['transport' => 'upload']]], $config);

        $config = ImportSourceSettings::withoutPairing($config, self::code('testSystem-1'));
        $this->assertSame(['id' => 'abcd'], $config);
        // Odebrání položky, která není, nic nemění.
        $this->assertSame(['id' => 'abcd'], ImportSourceSettings::withoutPairing($config, self::code()));
    }

    public function testBrokenSectionIsNotOverwritten(): void
    {
        foreach (['withPairing', 'withoutPairing'] as $method) {
            try {
                $method === 'withPairing'
                    ? ImportSourceSettings::withPairing(['importSources' => 'text'], self::code(), 'sshGateway', [])
                    : ImportSourceSettings::withoutPairing(['importSources' => ['a']], self::code());
                $this->fail($method);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('importSources is not an object', $e->getMessage());
            }
        }
    }
}
