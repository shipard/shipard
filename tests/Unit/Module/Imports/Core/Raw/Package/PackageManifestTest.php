<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Raw\Package;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Raw\Package\ConfigFile;
use Shipard\Module\Imports\Core\Raw\Package\PackageException;
use Shipard\Module\Imports\Core\Raw\Package\PackageManifest;

class PackageManifestTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function valid(): array
    {
        return [
            'format' => 'shpd.raw.package.v1',
            'source' => ['kind' => 'testSystem', 'id' => '11111111111111', 'name' => 'Test', 'version' => '2.1'],
            'snapshotAt' => '2026-11-29T10:15:00+01:00',
            'synthetic' => true,
            'profile' => 'default',
            'database' => [
                'file' => 'database.sql.gz',
                'bytes' => 1234,
                'sha256' => str_repeat('ab', 32),
                'tables' => ['items', 'persons'],
                'excludedTables' => ['log'],
                'nonTransactionalTables' => ['persons'],
                'redactColumns' => ['persons' => ['api_token', 'cert_password']],
                'secretLikeColumns' => ['items' => ['web_secret']],
            ],
            'attachments' => ['list' => 'attachments.tsv', 'files' => 3, 'bytes' => 900],
        ];
    }

    public function testValidManifestIsRead(): void
    {
        $manifest = PackageManifest::fromArray(self::valid());

        $this->assertSame('testSystem-11111111111111', $manifest->source->code());
        $this->assertSame('Test', $manifest->sourceName);
        $this->assertSame('2.1', $manifest->sourceVersion);
        $this->assertSame('2026-11-29T09:15:00+00:00', $manifest->snapshotAt->setTimezone(new \DateTimeZone('UTC'))->format('c'));
        $this->assertTrue($manifest->synthetic);
        $this->assertSame('default', $manifest->profile);
        $this->assertSame('database.sql.gz', $manifest->databaseFile);
        $this->assertSame(1234, $manifest->databaseBytes);
        $this->assertSame(['items', 'persons'], $manifest->tables);
        $this->assertSame(['log'], $manifest->excludedTables);
        $this->assertSame(['persons'], $manifest->nonTransactionalTables);
        $this->assertSame(['persons' => ['api_token', 'cert_password']], $manifest->redactColumns);
        $this->assertSame(['items' => ['web_secret']], $manifest->secretLikeColumns);
        $this->assertTrue($manifest->hasAttachments());
        $this->assertSame(3, $manifest->attachmentsFiles);
        $this->assertSame(900, $manifest->attachmentsBytes);
        $this->assertSame(self::valid(), $manifest->raw);
    }

    public function testOptionalPartsMayBeMissing(): void
    {
        $data = self::valid();
        unset($data['attachments'], $data['synthetic'], $data['source']['name'], $data['source']['version'],
            $data['database']['excludedTables'], $data['database']['nonTransactionalTables'],
            $data['database']['redactColumns'], $data['database']['secretLikeColumns']);

        $manifest = PackageManifest::fromArray($data);

        $this->assertFalse($manifest->hasAttachments());
        $this->assertFalse($manifest->synthetic, 'bez příznaku jsou data reálná');
        $this->assertNull($manifest->sourceName);
        $this->assertNull($manifest->sourceVersion);
        $this->assertSame([], $manifest->excludedTables);
        $this->assertSame([], $manifest->nonTransactionalTables);
        // Balík ze staršího baliče pole o tajemstvích nemá.
        $this->assertSame([], $manifest->redactColumns);
        $this->assertSame([], $manifest->secretLikeColumns);
    }

    public function testEmptySecretMapsAreValid(): void
    {
        // Prázdný objekt `{}` přijde z JSON jako prázdné pole.
        $data = json_decode((string) json_encode(self::valid()), true);
        $data['database']['redactColumns'] = [];
        $data['database']['secretLikeColumns'] = [];

        $manifest = PackageManifest::fromArray($data);

        $this->assertSame([], $manifest->redactColumns);
        $this->assertSame([], $manifest->secretLikeColumns);
    }

    public function testConfigFilesAreRead(): void
    {
        $data = self::valid();
        $data['configFiles'] = [
            ['path' => 'config/app.json', 'size' => 12, 'sha256' => str_repeat('cd', 32)],
            ['path' => 'config/gone.json', 'missing' => true],
            ['path' => 'empty.txt', 'size' => 0, 'sha256' => str_repeat('00', 32), 'missing' => false],
            ['path' => 'config/absent.json', 'missing' => true, 'reason' => 'absent'],
            ['path' => 'config/config.json', 'missing' => true, 'reason' => 'notProvided'],
        ];

        $manifest = PackageManifest::fromArray($data);

        $this->assertCount(5, $manifest->configFiles);
        $this->assertSame('config/app.json', $manifest->configFiles[0]->path);
        $this->assertSame(12, $manifest->configFiles[0]->size);
        $this->assertSame(str_repeat('cd', 32), $manifest->configFiles[0]->sha256);
        $this->assertFalse($manifest->configFiles[0]->missing);
        $this->assertNull($manifest->configFiles[0]->reason);
        $this->assertTrue($manifest->configFiles[1]->missing);
        $this->assertNull($manifest->configFiles[1]->reason, 'balík z doby před důvody');
        $this->assertSame(ConfigFile::REASON_ABSENT, $manifest->configFiles[3]->reason);
        $this->assertSame(ConfigFile::REASON_NOT_PROVIDED, $manifest->configFiles[4]->reason);
        $this->assertSame(['config/app.json', 'empty.txt'], array_column($manifest->storedConfigFiles(), 'path'));
        $missing = [
            ['path' => 'config/gone.json', 'reason' => null],
            ['path' => 'config/absent.json', 'reason' => 'absent'],
            ['path' => 'config/config.json', 'reason' => 'notProvided'],
        ];
        $this->assertSame($missing, $manifest->missingConfigFiles());
        $this->assertSame(
            ['absent' => ['config/absent.json'], 'notProvided' => ['config/config.json'], 'unknown' => ['config/gone.json']],
            ConfigFile::missingByReason($missing),
        );
        $this->assertSame($data, $manifest->raw);

        // Stejný seznam z manifestu uloženého v evidenci snímku.
        $stored = ConfigFile::listFromStored(json_encode($data));
        $this->assertSame(
            ['config/app.json', 'config/gone.json', 'empty.txt', 'config/absent.json', 'config/config.json'],
            array_column($stored, 'path'),
        );
        $this->assertSame([null, null, null, 'absent', 'notProvided'], array_column($stored, 'reason'));
        $this->assertSame([], ConfigFile::listFromStored(json_encode(self::valid())), 'snímek z doby před D74');
        $this->assertSame([], ConfigFile::listFromStored('not json'));
        $this->assertSame([], ConfigFile::listFromStored(null));
    }

    public function testManifestWithoutConfigFiles(): void
    {
        $manifest = PackageManifest::fromArray(self::valid());
        $this->assertSame([], $manifest->configFiles);
        $this->assertSame([], $manifest->storedConfigFiles());
        $this->assertSame([], $manifest->missingConfigFiles());

        $data = self::valid();
        $data['configFiles'] = [];
        $this->assertSame([], PackageManifest::fromArray($data)->configFiles);
    }

    public function testSecretLikeColumnsNeedNotBeDumpedTables(): void
    {
        // Jen informace baliče — proti `tables` se nekontroluje.
        $data = self::valid();
        $data['database']['secretLikeColumns'] = ['elsewhere' => ['token']];

        $this->assertSame(['elsewhere' => ['token']], PackageManifest::fromArray($data)->secretLikeColumns);
    }

    /** @return array<string, array{callable(array<string, mixed>): array<string, mixed>, string}> */
    public static function invalid(): array
    {
        $set = static fn (string $path, mixed $value): callable => static function (array $data) use ($path, $value): array {
            $ref = &$data;
            $keys = explode('.', $path);
            $last = array_pop($keys);
            foreach ($keys as $key) {
                $ref = &$ref[$key];
            }
            if ($value === '__unset__') {
                unset($ref[$last]);
            } else {
                $ref[$last] = $value;
            }
            return $data;
        };

        return [
            'jiný formát' => [$set('format', 'shpd.raw.package.v2'), 'format'],
            'chybí formát' => [$set('format', '__unset__'), 'format'],
            'chybí source' => [$set('source', '__unset__'), 'source'],
            'kind mimo tvar' => [$set('source.kind', 'Old-Shipard'), 'source'],
            'id jako číslo' => [$set('source.id', 11111111111111), 'source'],
            'id s cestou' => [$set('source.id', '../x'), 'source'],
            'název není text' => [$set('source.name', ['x']), 'source.name'],
            'čas bez posunu' => [$set('snapshotAt', '2026-11-29T10:15:00'), 'snapshotAt'],
            'čas jen datum' => [$set('snapshotAt', '2026-11-29'), 'snapshotAt'],
            'neexistující čas' => [$set('snapshotAt', '2026-13-45T99:99:99+01:00'), 'snapshotAt'],
            'chybí čas' => [$set('snapshotAt', '__unset__'), 'snapshotAt'],
            'synthetic textem' => [$set('synthetic', 'true'), 'synthetic'],
            'synthetic číslem' => [$set('synthetic', 1), 'synthetic'],
            'prázdný profil' => [$set('profile', ''), 'profile'],
            'chybí database' => [$set('database', '__unset__'), 'database'],
            'soubor s cestou' => [$set('database.file', '../database.sql.gz'), 'database.file'],
            'soubor absolutně' => [$set('database.file', '/etc/passwd'), 'database.file'],
            'velikost textem' => [$set('database.bytes', '1234'), 'database.bytes'],
            'záporná velikost' => [$set('database.bytes', -1), 'database.bytes'],
            'krátký sha256' => [$set('database.sha256', 'abc'), 'database.sha256'],
            'sha256 velkými písmeny' => [$set('database.sha256', str_repeat('AB', 32)), 'database.sha256'],
            'chybí tabulky' => [$set('database.tables', '__unset__'), 'database.tables'],
            'prázdné tabulky' => [$set('database.tables', []), 'database.tables'],
            'tabulka dvakrát' => [$set('database.tables', ['items', 'items']), 'database.tables'],
            'tabulky jako mapa' => [$set('database.tables', ['a' => 'items']), 'database.tables'],
            'netransakční mimo dump' => [$set('database.nonTransactionalTables', ['other']), 'database.nonTransactionalTables'],
            'tajemství jako seznam' => [$set('database.redactColumns', ['persons']), 'database.redactColumns'],
            'tajemství textem' => [$set('database.redactColumns', 'persons.api_token'), 'database.redactColumns'],
            'tajemství bez sloupců' => [$set('database.redactColumns', ['persons' => []]), 'database.redactColumns.persons'],
            'sloupce tajemství textem' => [$set('database.redactColumns', ['persons' => 'api_token']), 'database.redactColumns.persons'],
            'sloupce tajemství jako mapa' => [$set('database.redactColumns', ['persons' => ['a' => 'api_token']]), 'database.redactColumns.persons'],
            'prázdný sloupec tajemství' => [$set('database.redactColumns', ['persons' => ['']]), 'database.redactColumns.persons'],
            'sloupec tajemství číslem' => [$set('database.redactColumns', ['persons' => [1]]), 'database.redactColumns.persons'],
            'sloupec tajemství dvakrát' => [$set('database.redactColumns', ['persons' => ['a', 'a']]), 'database.redactColumns.persons'],
            'tajemství mimo dump' => [$set('database.redactColumns', ['other' => ['api_token']]), 'database.redactColumns'],
            'podezřelé sloupce jako seznam' => [$set('database.secretLikeColumns', ['items']), 'database.secretLikeColumns'],
            'podezřelé sloupce bez sloupců' => [$set('database.secretLikeColumns', ['items' => []]), 'database.secretLikeColumns.items'],
            'konfigurace jako mapa' => [$set('configFiles', ['a' => ['path' => 'a.json', 'missing' => true]]), 'configFiles'],
            'konfigurace textem' => [$set('configFiles', 'config/app.json'), 'configFiles'],
            'konfigurace nad limit' => [$set('configFiles', array_map(static fn (int $i): array => ['path' => "f{$i}.json", 'missing' => true], range(1, 21))), 'configFiles: at most 20'],
            'konfigurace bez cesty' => [$set('configFiles', [['missing' => true]]), 'configFiles[0].path'],
            'konfigurace textem v seznamu' => [$set('configFiles', ['config/app.json']), 'configFiles[0].path'],
            'konfigurace absolutně' => [$set('configFiles', [['path' => '/etc/passwd', 'missing' => true]]), 'configFiles[0].path'],
            'konfigurace nahoru' => [$set('configFiles', [['path' => 'config/../../main.json', 'missing' => true]]), 'configFiles[0].path'],
            'konfigurace se zpětným lomítkem' => [$set('configFiles', [['path' => 'config\\app.json', 'missing' => true]]), 'configFiles[0].path'],
            'konfigurace s řídicím znakem' => [$set('configFiles', [['path' => "config/a\nb.json", 'missing' => true]]), 'configFiles[0].path'],
            'konfigurace dvakrát' => [$set('configFiles', [['path' => 'a.json', 'missing' => true], ['path' => 'a.json', 'missing' => true]]), "configFiles: 'a.json' is listed twice"],
            'konfigurace missing textem' => [$set('configFiles', [['path' => 'a.json', 'missing' => 'yes']]), 'configFiles[0].missing'],
            'konfigurace s neznámým důvodem' => [$set('configFiles', [['path' => 'a.json', 'missing' => true, 'reason' => 'secret']]), "configFiles[0].reason: expected 'absent' or 'notProvided'"],
            'konfigurace s důvodem číslem' => [$set('configFiles', [['path' => 'a.json', 'missing' => true, 'reason' => 1]]), 'configFiles[0].reason'],
            'konfigurace s prázdným důvodem' => [$set('configFiles', [['path' => 'a.json', 'missing' => true, 'reason' => null]]), 'configFiles[0].reason'],
            'důvod u přítomného souboru' => [$set('configFiles', [['path' => 'a.json', 'size' => 1, 'sha256' => str_repeat('ab', 32), 'reason' => 'absent']]), 'configFiles[0].reason: only a missing file may have a reason'],
            'důvod u souboru s missing false' => [$set('configFiles', [['path' => 'a.json', 'missing' => false, 'size' => 1, 'sha256' => str_repeat('ab', 32), 'reason' => 'notProvided']]), 'configFiles[0].reason'],
            'konfigurace bez velikosti' => [$set('configFiles', [['path' => 'a.json', 'sha256' => str_repeat('ab', 32)]]), 'configFiles[0].size'],
            'konfigurace nad 1 MB' => [$set('configFiles', [['path' => 'a.json', 'size' => (1 << 20) + 1, 'sha256' => str_repeat('ab', 32)]]), 'configFiles[0].size'],
            'konfigurace bez otisku' => [$set('configFiles', [['path' => 'a.json', 'size' => 1]]), 'configFiles[0].sha256'],
            'konfigurace otisk velkými' => [$set('configFiles', [['path' => 'a.json', 'size' => 1, 'sha256' => str_repeat('AB', 32)]]), 'configFiles[0].sha256'],
            'přílohy nejsou objekt' => [$set('attachments', 'attachments.tsv'), 'attachments'],
            'seznam příloh s cestou' => [$set('attachments.list', 'sub/attachments.tsv'), 'attachments.list'],
            'počet příloh textem' => [$set('attachments.files', '3'), 'attachments.files'],
            'chybí velikost příloh' => [$set('attachments.bytes', '__unset__'), 'attachments.bytes'],
        ];
    }

    #[DataProvider('invalid')]
    public function testInvalidManifestNamesTheField(callable $mutate, string $expectedPath): void
    {
        try {
            PackageManifest::fromArray($mutate(self::valid()));
            $this->fail('manifest měl být odmítnut');
        } catch (PackageException $e) {
            $this->assertNotEmpty(
                array_filter($e->problems, static fn (string $problem): bool => str_starts_with($problem, $expectedPath)),
                implode(' | ', $e->problems),
            );
        }
    }

    public function testAllProblemsAreReportedAtOnce(): void
    {
        try {
            PackageManifest::fromArray(['format' => 'x']);
            $this->fail('manifest měl být odmítnut');
        } catch (PackageException $e) {
            $this->assertGreaterThanOrEqual(5, count($e->problems));
        }
    }
}
