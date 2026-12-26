<?php

declare(strict_types=1);

namespace Shipard\Module\Test\DatasetSection;

use Shipard\Module\Core\Exchange\Dataset\DatasetSection;
use Shipard\Module\Core\Exchange\Dataset\E2e\DatasetWalkthrough;
use Shipard\Module\Core\Exchange\Dataset\E2e\WalkthroughVerifyContext;
use Shipard\Module\Core\Exchange\Dataset\RecordExporter;
use Shipard\Module\Core\Exchange\Dataset\SectionExportContext;
use Shipard\Module\Core\Exchange\Dataset\SectionSeeder;
use Shipard\Module\Core\Exchange\Dataset\SeedContext;
use Shipard\Module\Core\Exchange\Dataset\Verify\CheckResult;

/**
 * Fixture (#224 U18): sekce, která nabízí vlastní průchod v prohlížeči —
 * jméno scénáře a výsledek ověření skriptuje test. V `module.jsonc` fixtury
 * deklarovaná není; testy si deklaraci skládají samy.
 */
final class WalkedSection implements DatasetSection, DatasetWalkthrough
{
    public const string ID = 'testWalked';
    public const string SPEC = 'test-walked.spec.mjs';

    public static string $spec = self::SPEC;

    /** @var list<CheckResult>|null null = ověření hodí výjimku */
    public static ?array $checks = [];

    /** @var list<array<string, mixed>> co ověření dostalo jako `performed` */
    public static array $verified = [];

    public static function reset(): void
    {
        self::$spec = self::SPEC;
        self::$checks = [];
        self::$verified = [];
    }

    public function schemasDir(): string
    {
        return dirname(__DIR__) . '/schemas';
    }

    public function formatId(): string
    {
        return 'shpd.dataset.testThing';
    }

    public function exporter(SectionExportContext $context): RecordExporter
    {
        return (new ThingsSection())->exporter($context);
    }

    public function seeder(SeedContext $context): SectionSeeder
    {
        return (new ThingsSection())->seeder($context);
    }

    public function specFile(): string
    {
        return self::$spec;
    }

    public function verify(WalkthroughVerifyContext $context, array $performed): array
    {
        self::$verified[] = $performed;
        if (self::$checks === null) {
            throw new \RuntimeException('tabulka prodejů nejde přečíst');
        }
        return self::$checks;
    }
}
