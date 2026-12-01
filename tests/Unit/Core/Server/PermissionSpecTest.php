<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Server;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Server\PermissionSpec;

class PermissionSpecTest extends TestCase
{
    private string $tempRoot;
    private int $umask;

    protected function setUp(): void
    {
        $this->umask = umask();
        $this->tempRoot = sys_get_temp_dir() . '/shpd-permspec-test-' . uniqid();
        mkdir($this->tempRoot, 0755, true);
        chmod($this->tempRoot, 0755);
    }

    protected function tearDown(): void
    {
        umask($this->umask);
        $this->recursiveDelete($this->tempRoot);
    }

    private function recursiveDelete(string $path): void
    {
        if (is_file($path)) {
            @unlink($path);
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $this->recursiveDelete($path . '/' . $entry);
        }
        @rmdir($path);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function umasks(): array
    {
        return [
            'no umask'      => [0000],
            'default umask' => [0022],
            'strict umask'  => [0077],
        ];
    }

    #[DataProvider('umasks')]
    public function testEnsureDsDirCreatesEveryLevelWithSpecMode(int $umask): void
    {
        umask($umask);

        $this->assertTrue(PermissionSpec::ensureDsDir($this->tempRoot . '/att/2026/10/03'));

        clearstatcache();
        foreach (['/att', '/att/2026', '/att/2026/10', '/att/2026/10/03'] as $level) {
            $this->assertSame(0750, fileperms($this->tempRoot . $level) & 0777, "mode of '{$level}'");
        }
    }

    public function testEnsureDsDirLeavesExistingDirectoriesUntouched(): void
    {
        // DS created by an older version — repairing it is up to fix-permissions.
        mkdir($this->tempRoot . '/config');
        chmod($this->tempRoot . '/config', 0755);

        $this->assertTrue(PermissionSpec::ensureDsDir($this->tempRoot . '/config'));
        $this->assertTrue(PermissionSpec::ensureDsDir($this->tempRoot . '/config/configuration'));

        clearstatcache();
        $this->assertSame(0755, fileperms($this->tempRoot) & 0777);
        $this->assertSame(0755, fileperms($this->tempRoot . '/config') & 0777);
        $this->assertSame(0750, fileperms($this->tempRoot . '/config/configuration') & 0777);
    }

    public function testEnsureDsDirFailsWhenFileIsInTheWay(): void
    {
        file_put_contents($this->tempRoot . '/att', '');

        $this->assertFalse(PermissionSpec::ensureDsDir($this->tempRoot . '/att'));
        $this->assertFalse(PermissionSpec::ensureDsDir($this->tempRoot . '/att/2026'));
    }

    public function testDataSourceEntriesIncludeOptionalStateFile(): void
    {
        // state.json se zapisuje i pod rootem — doctor musí špatného vlastníka
        // hlásit a fix-permissions opravit (tasks/ds-state-file-ownership.md).
        $dsDir = '/opt/shipard/data-sources/aaaa-bbbb-cccc-dddd';
        $spec = new PermissionSpec('shipard');

        $byPath = array_column($spec->getDataSourceEntries($dsDir), null, 'path');
        $this->assertArrayHasKey($dsDir . '/config/state.json', $byPath);

        $entry = $byPath[$dsDir . '/config/state.json'];
        $this->assertSame('file', $entry['type']);
        $this->assertSame('user', $entry['owner']);
        $this->assertSame('user', $entry['group']);
        $this->assertSame(0640, $entry['mode']);
        $this->assertTrue($entry['optional'] ?? false, 'DS bez state.json je active — soubor nesmí být povinný');
        $this->assertArrayNotHasKey('recurse', $entry);
    }

    public function testDataSourceEntriesIncludePrivateTemporaryDirectory(): void
    {
        // Privátní dočasné soubory zdroje dat (dešifrovaný klíč předávaný
        // knihovně, která čte jen ze souboru — #171 U1): jen vlastník,
        // obsah nejvýš 0600, doctor i fix-permissions hlídají rekurzivně.
        $dsDir = '/opt/shipard/data-sources/aaaa-bbbb-cccc-dddd';
        $byPath = array_column((new PermissionSpec('shipard'))->getDataSourceEntries($dsDir), null, 'path');

        $entry = $byPath[$dsDir . '/tmp'] ?? null;
        $this->assertNotNull($entry);
        $this->assertSame('dir', $entry['type']);
        $this->assertSame('user', $entry['owner']);
        $this->assertSame('user', $entry['group']);
        $this->assertSame(0700, $entry['mode']);
        $this->assertSame(0600, $entry['contentsMaxMode'] ?? null);
        $this->assertTrue($entry['recurse'] ?? false);
        $this->assertTrue($entry['optional'] ?? false, 'adresář zakládá až první zapisovatel');
        $this->assertSame($byPath[$dsDir . '/secrets']['mode'], $entry['mode'], 'stejně striktní jako secrets/');
    }

    public function testGlobalEntriesCoverTheSshIdentityOfTheServer(): void
    {
        // SSH identita serveru (#185 D55): patří shipard-userovi, adresář
        // i soukromý klíč jsou jen pro něj a nic z toho není povinné.
        $byPath = array_column((new PermissionSpec('shipard'))->getGlobalEntries(), null, 'path');

        $expected = [
            '/etc/shipard/ssh' => ['dir', 0700],
            '/etc/shipard/ssh/id_ed25519' => ['file', 0600],
            '/etc/shipard/ssh/id_ed25519.pub' => ['file', 0644],
            '/etc/shipard/ssh/config' => ['file', 0600],
            '/etc/shipard/ssh/known_hosts' => ['file', 0600],
        ];
        foreach ($expected as $path => [$type, $mode]) {
            $entry = $byPath[$path] ?? null;
            $this->assertNotNull($entry, $path);
            $this->assertSame($type, $entry['type'], $path);
            $this->assertSame($mode, $entry['mode'], $path);
            $this->assertSame('user', $entry['owner'], $path);
            $this->assertSame('user', $entry['group'], $path);
            $this->assertTrue($entry['optional'] ?? false, $path);
            $this->assertArrayNotHasKey('recurse', $entry, $path);
        }
    }

    public function testDataSourceEntriesCoverTheRawLayerLikeAttachments(): void
    {
        // Surová vrstva importu (#185 D19): `raw/` leží vedle `att/` a plní
        // ji synchronizace příloh (rsync) — doctor i fix-permissions ji
        // hlídají stejně jako `att/`, rekurzivně.
        $dsDir = '/opt/shipard/data-sources/aaaa-bbbb-cccc-dddd';
        $byPath = array_column((new PermissionSpec('shipard'))->getDataSourceEntries($dsDir), null, 'path');

        $raw = $byPath[$dsDir . '/raw'] ?? null;
        $this->assertNotNull($raw);
        $att = $byPath[$dsDir . '/att'];
        unset($raw['path'], $att['path']);
        $this->assertSame($att, $raw);
        $this->assertTrue($raw['recurse']);
        $this->assertTrue($raw['optional'], 'zdroj dat bez surové vrstvy adresář nemá');
    }
}
