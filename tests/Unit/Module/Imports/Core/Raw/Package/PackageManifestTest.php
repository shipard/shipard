<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Raw\Package;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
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
