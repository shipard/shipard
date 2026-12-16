<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Core\DsUsers;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Module\Hosting\Core\DsUsers\DsUserMirror;
use Shipard\Tests\Fixtures\Module\Hosting\InMemoryHostingServerDb;

/**
 * Vazby portálu jako zrcadlo identit zdrojů dat (#44 D5, D12, D13).
 */
class DsUserMirrorTest extends TestCase
{
    private const ISSUER = 'https://portal.example.com/api/v1/_hosting/oidc';
    private const DS = 'aaaa-aaaa-aaaa-aaaa';

    private InMemoryHostingServerDb $db;
    private DsUserMirror $mirror;
    private int $serverId;
    private int $dsRow;
    private int $adam;
    private int $eva;
    private string $log;
    private string $errorLog;

    protected function setUp(): void
    {
        $this->log = sys_get_temp_dir() . '/shpd_ds_user_mirror_' . uniqid() . '.log';
        ErrorLogger::setLogPath($this->log);
        $this->errorLog = (string) ini_set('error_log', $this->log);

        $this->db = InMemoryHostingServerDb::create();
        $this->db->setSetting('hosting.oidc.issuer', self::ISSUER . '/');
        $this->db->setSetting(DsUserMirror::SETTING_ENABLED, true);
        $this->serverId = $this->db->addServer(['name' => 'Server', 'fqdn' => 's.example.com']);
        $this->dsRow = $this->db->addDataSource(['ds_id' => self::DS, 'name' => 'Firma', 'server' => $this->serverId]);
        $this->adam = $this->db->addUser(['login' => 'adam']);
        $this->eva = $this->db->addUser(['login' => 'eva']);
        $this->mirror = new DsUserMirror($this->db);
    }

    protected function tearDown(): void
    {
        ErrorLogger::resetForTesting();
        ini_set('error_log', $this->errorLog);
        @unlink($this->log);
    }

    /** @param list<array{sub: mixed, role: mixed}> $users */
    private function snapshot(array $users, ?string $issuer = self::ISSUER, string $dsId = self::DS): array
    {
        return ['ds_id' => $dsId, 'issuer' => $issuer, 'users' => $users];
    }

    /** @return array<int, string> id uživatele → role */
    private function links(?int $dsRow = null): array
    {
        $out = [];
        foreach ($this->db->dsUsers as $row) {
            if ((int) $row['data_source'] === ($dsRow ?? $this->dsRow)) {
                $out[(int) $row['user']] = (string) $row['role'];
            }
        }
        ksort($out);

        return $out;
    }

    private function logged(): string
    {
        return is_file($this->log) ? (string) file_get_contents($this->log) : '';
    }

    public function testSnapshotReplacesTheLinksOfTheDataSource(): void
    {
        $ivan = $this->db->addUser(['login' => 'ivan']);
        $this->db->addDsUser(['user' => $this->adam, 'data_source' => $this->dsRow, 'role' => 'member', 'last_entered' => '2026-12-01 08:00:00']);
        $this->db->addDsUser(['user' => $ivan, 'data_source' => $this->dsRow, 'role' => 'admin']);

        $result = $this->mirror->apply($this->serverId, [$this->snapshot([
            ['sub' => (string) $this->adam, 'role' => 'admin'],
            ['sub' => (string) $this->eva, 'role' => 'member'],
        ])], false);

        $this->assertSame([$this->adam => 'admin', $this->eva => 'member'], $this->links());
        $this->assertFalse($result->dryRun);
        $this->assertSame(1, $result->accepted);
        $this->assertSame([1, 1, 1], [$result->added(), $result->updated(), $result->removed()]);
        $this->assertNotNull($this->db->dataSources[$this->dsRow]['users_synced_at']);

        // Změna role poslední vstup nemaže.
        foreach ($this->db->dsUsers as $row) {
            if ((int) $row['user'] === $this->adam) {
                $this->assertSame('2026-12-01 08:00:00', $row['last_entered']);
            }
        }
    }

    public function testUnchangedSnapshotWritesNoLinkButStampsTheDataSource(): void
    {
        $linkId = $this->db->addDsUser(['user' => $this->adam, 'data_source' => $this->dsRow, 'role' => 'admin', 'modified' => '2026-01-01 00:00:00']);

        $result = $this->mirror->apply($this->serverId, [$this->snapshot([['sub' => (string) $this->adam, 'role' => 'admin']])], false);

        $this->assertSame([], $result->plan);
        $this->assertSame(1, $result->accepted);
        $this->assertSame('2026-01-01 00:00:00', $this->db->dsUsers[$linkId]['modified']);
        $this->assertNotNull($this->db->dataSources[$this->dsRow]['users_synced_at']);
    }

    public function testDryRunReturnsThePlanAndWritesNothing(): void
    {
        $this->db->addDsUser(['user' => $this->adam, 'data_source' => $this->dsRow, 'role' => 'admin']);

        $result = $this->mirror->apply($this->serverId, [$this->snapshot([['sub' => (string) $this->eva, 'role' => 'member']])], true);

        $this->assertTrue($result->dryRun);
        $this->assertSame([
            ['ds_id' => self::DS, 'user' => $this->eva, 'change' => 'add'],
            ['ds_id' => self::DS, 'user' => $this->adam, 'change' => 'remove'],
        ], $result->plan);
        $this->assertSame([$this->adam => 'admin'], $this->links());
        $this->assertNull($this->db->dataSources[$this->dsRow]['users_synced_at']);
    }

    public function testNullIssuerRemovesAllLinks(): void
    {
        $this->db->addDsUser(['user' => $this->adam, 'data_source' => $this->dsRow, 'role' => 'admin']);
        $this->db->addDsUser(['user' => $this->eva, 'data_source' => $this->dsRow]);

        $result = $this->mirror->apply($this->serverId, [$this->snapshot([], issuer: null)], false);

        $this->assertSame([], $this->links());
        $this->assertSame(2, $result->removed());
    }

    public function testForeignIssuerLeavesLinksAlone(): void
    {
        $this->db->addDsUser(['user' => $this->adam, 'data_source' => $this->dsRow, 'role' => 'admin']);

        $result = $this->mirror->apply($this->serverId, [
            $this->snapshot([['sub' => (string) $this->eva, 'role' => 'admin']], issuer: 'https://jiny.example.com/api/v1/_hosting/oidc'),
        ], false);

        $this->assertSame([$this->adam => 'admin'], $this->links());
        $this->assertSame(0, $result->accepted);
        $this->assertSame([], $result->plan);
        // Snímek dorazil — kadence se kvůli cizímu issueru netočí naprázdno.
        $this->assertNotNull($this->db->dataSources[$this->dsRow]['users_synced_at']);
        $this->assertStringContainsString('jiný issuer', $this->logged());
    }

    public function testIssuerIsComparedExactly(): void
    {
        $this->db->addDsUser(['user' => $this->adam, 'data_source' => $this->dsRow, 'role' => 'admin']);

        $this->mirror->apply($this->serverId, [$this->snapshot([], issuer: strtoupper(self::ISSUER))], false);
        $this->mirror->apply($this->serverId, [$this->snapshot([], issuer: self::ISSUER . '/')], false);

        $this->assertSame([$this->adam => 'admin'], $this->links());
    }

    public function testHostingWithoutIssuerAcceptsNoSnapshotWithUsers(): void
    {
        $this->db->setSetting('hosting.oidc.issuer', '');
        $this->db->addDsUser(['user' => $this->adam, 'data_source' => $this->dsRow, 'role' => 'admin']);

        $result = (new DsUserMirror($this->db))->apply($this->serverId, [$this->snapshot([], issuer: '')], false);

        $this->assertSame(0, $result->accepted);
        $this->assertSame([$this->adam => 'admin'], $this->links());
    }

    public function testDataSourceOfAnotherServerIsSkipped(): void
    {
        $other = $this->db->addServer(['name' => 'Jiný', 'fqdn' => 'o.example.com']);
        $this->db->addDsUser(['user' => $this->adam, 'data_source' => $this->dsRow, 'role' => 'admin']);

        $result = $this->mirror->apply($other, [$this->snapshot([])], false);

        $this->assertSame(0, $result->accepted);
        $this->assertSame([$this->adam => 'admin'], $this->links());
        $this->assertNull($this->db->dataSources[$this->dsRow]['users_synced_at']);
        $this->assertStringContainsString('cizí ds_id', $this->logged());
    }

    public function testInactiveDataSourceIsSkipped(): void
    {
        $this->db->dataSources[$this->dsRow]['lifecycle'] = 'suspended';
        $this->db->addDsUser(['user' => $this->adam, 'data_source' => $this->dsRow, 'role' => 'admin']);

        $result = $this->mirror->apply($this->serverId, [$this->snapshot([])], false);

        $this->assertSame(0, $result->accepted);
        $this->assertSame([$this->adam => 'admin'], $this->links());
    }

    public function testMalformedSnapshotNeverEmptiesTheLinks(): void
    {
        $this->db->addDsUser(['user' => $this->adam, 'data_source' => $this->dsRow, 'role' => 'admin']);

        $result = $this->mirror->apply($this->serverId, [
            ['ds_id' => self::DS, 'users' => []],                         // bez issueru
            ['ds_id' => self::DS, 'issuer' => self::ISSUER],              // bez users
            ['ds_id' => self::DS, 'issuer' => null, 'users' => 'nikdo'],  // users není seznam
            'nesmysl',
            ['issuer' => null, 'users' => []],                            // bez ds_id
        ], false);

        $this->assertSame(0, $result->accepted);
        $this->assertSame([$this->adam => 'admin'], $this->links());
    }

    public function testUnknownSystemAndMalformedSubjectsAreSkipped(): void
    {
        $robot = $this->db->addUser(['login' => 'robot', 'is_system' => 1]);

        $result = $this->mirror->apply($this->serverId, [$this->snapshot([
            ['sub' => (string) $this->adam, 'role' => 'admin'],
            ['sub' => '99999', 'role' => 'member'],             // na hostingu není
            ['sub' => (string) $robot, 'role' => 'admin'],      // systémový
            ['sub' => $this->eva, 'role' => 'member'],          // číslo, ne řetězec
            ['sub' => '0' . $this->eva, 'role' => 'member'],    // není tvar z id_tokenu
            ['sub' => (string) $this->eva, 'role' => 'owner'],  // neznámá role
            'nesmysl',
        ])], false);

        $this->assertSame([$this->adam => 'admin'], $this->links());
        $this->assertSame(1, $result->accepted);
        $this->assertStringContainsString('není uživatel hostingu', $this->logged());
    }

    public function testInactiveHostingUserKeepsTheLink(): void
    {
        // Vazba zrcadlí identitu ve zdroji dat; že účet na hostingu spí,
        // snímek nemění (na portál se stejně nepřihlásí).
        $spici = $this->db->addUser(['login' => 'spici', 'is_active' => 0]);

        $this->mirror->apply($this->serverId, [$this->snapshot([['sub' => (string) $spici, 'role' => 'member']])], false);

        $this->assertSame([$spici => 'member'], $this->links());
    }

    public function testTwoAccountsOfOneUserGiveOneLinkWithTheHigherRole(): void
    {
        $this->mirror->apply($this->serverId, [$this->snapshot([
            ['sub' => (string) $this->adam, 'role' => 'admin'],
            ['sub' => (string) $this->adam, 'role' => 'member'],
        ])], false);

        $this->assertSame([$this->adam => 'admin'], $this->links());
    }

    public function testArchivedLinkInTheSnapshotComesBackToLife(): void
    {
        $linkId = $this->db->addDsUser(['user' => $this->adam, 'data_source' => $this->dsRow, 'role' => 'admin', 'docState' => 80, 'docStateMain' => 5]);

        $result = $this->mirror->apply($this->serverId, [$this->snapshot([['sub' => (string) $this->adam, 'role' => 'admin']])], false);

        $this->assertSame(1, $result->updated());
        $this->assertSame(40, $this->db->dsUsers[$linkId]['docState']);
        $this->assertSame(3, $this->db->dsUsers[$linkId]['docStateMain']);
    }

    public function testLeaveRequestSurvivesASnapshotThatStillCarriesTheUser(): void
    {
        $linkId = $this->db->addDsUser([
            'user' => $this->adam, 'data_source' => $this->dsRow, 'role' => 'member',
            'leave_requested_at' => '2026-12-14 09:00:00',
        ]);

        $this->mirror->apply($this->serverId, [$this->snapshot([['sub' => (string) $this->adam, 'role' => 'admin']])], false);

        $this->assertSame('admin', $this->db->dsUsers[$linkId]['role']);
        $this->assertSame('2026-12-14 09:00:00', $this->db->dsUsers[$linkId]['leave_requested_at']);
    }

    public function testSnapshotTouchesOnlyItsOwnDataSource(): void
    {
        $otherDs = $this->db->addDataSource(['ds_id' => 'bbbb-bbbb-bbbb-bbbb', 'name' => 'Druhá', 'server' => $this->serverId]);
        $this->db->addDsUser(['user' => $this->adam, 'data_source' => $otherDs, 'role' => 'admin']);

        $this->mirror->apply($this->serverId, [$this->snapshot([], issuer: null)], false);

        $this->assertSame([$this->adam => 'admin'], $this->links($otherDs));
        $this->assertNull($this->db->dataSources[$otherDs]['users_synced_at']);
    }

    public function testEnsureOwnerLinkIsIdempotentAndKeepsTheRole(): void
    {
        $this->mirror->ensureOwnerLink($this->dsRow, $this->adam);
        $this->assertSame([$this->adam => 'admin'], $this->links());

        $this->db->dsUsers[array_key_first($this->db->dsUsers)]['role'] = 'member';
        $this->mirror->ensureOwnerLink($this->dsRow, $this->adam);

        $this->assertCount(1, $this->db->dsUsers);
        $this->assertSame([$this->adam => 'member'], $this->links());
    }

    public function testMirrorIsOffUntilTheAdminTurnsItOn(): void
    {
        $db = InMemoryHostingServerDb::create();
        $this->assertFalse((new DsUserMirror($db))->isEnabled());

        $db->setSetting(DsUserMirror::SETTING_ENABLED, false);
        $this->assertFalse((new DsUserMirror($db))->isEnabled());

        $db->setSetting(DsUserMirror::SETTING_ENABLED, true);
        $this->assertTrue((new DsUserMirror($db))->isEnabled());
    }

    public function testUsersWantedFollowsTheOldestSnapshotOfReportedDataSources(): void
    {
        // Bez snímku → chci.
        $this->assertTrue($this->mirror->usersWanted($this->serverId, [self::DS], 10));

        $this->db->dataSources[$this->dsRow]['users_synced_at'] = date('Y-m-d H:i:s', time() - 60);
        $this->assertFalse($this->mirror->usersWanted($this->serverId, [self::DS], 10));

        $this->db->dataSources[$this->dsRow]['users_synced_at'] = date('Y-m-d H:i:s', time() - 3600);
        $this->assertTrue($this->mirror->usersWanted($this->serverId, [self::DS], 10));
    }

    public function testDataSourceMissingOnTheServerDoesNotHoldTheCadence(): void
    {
        // V evidenci je, server ho nehlásí — snímek za něj nikdy nepřijde.
        $this->db->addDataSource(['ds_id' => 'cccc-cccc-cccc-cccc', 'name' => 'Zmizelý', 'server' => $this->serverId]);
        $this->db->dataSources[$this->dsRow]['users_synced_at'] = date('Y-m-d H:i:s');

        $this->assertFalse($this->mirror->usersWanted($this->serverId, [self::DS], 10));
        $this->assertFalse($this->mirror->usersWanted($this->serverId, [], 10));
    }

    public function testUsersWantedIsFalseWhileTheMirrorIsOff(): void
    {
        $this->db->setSetting(DsUserMirror::SETTING_ENABLED, false);

        $this->assertFalse((new DsUserMirror($this->db))->usersWanted($this->serverId, [self::DS], 10));
    }

    // --- Odpojení z portálu (D14) ---

    public function testRequestLeaveMarksTheLinkAndClearsTheRefusal(): void
    {
        $linkId = $this->db->addDsUser(['user' => $this->adam, 'data_source' => $this->dsRow, 'leave_error' => 'lastAdmin']);

        $this->assertTrue($this->mirror->requestLeave($this->adam, $this->dsRow));

        $this->assertNotNull($this->db->dsUsers[$linkId]['leave_requested_at']);
        $this->assertNull($this->db->dsUsers[$linkId]['leave_error']);
    }

    public function testRequestLeaveNeedsOwnLiveLinkOnActiveDataSource(): void
    {
        $this->db->addDsUser(['user' => $this->adam, 'data_source' => $this->dsRow]);
        $this->assertFalse($this->mirror->requestLeave($this->eva, $this->dsRow), 'cizí vazba');

        $this->db->dataSources[$this->dsRow]['lifecycle'] = 'suspended';
        $this->assertFalse($this->mirror->requestLeave($this->adam, $this->dsRow), 'neaktivní zdroj dat');

        foreach ($this->db->dsUsers as $row) {
            $this->assertNull($row['leave_requested_at']);
        }
    }

    public function testLeaveRequestsNeedTheIssuerOfTheHosting(): void
    {
        $this->db->addDsUser(['user' => $this->adam, 'data_source' => $this->dsRow, 'leave_requested_at' => '2026-12-14 09:00:00']);
        $this->assertSame(
            [['ds_id' => self::DS, 'issuer' => self::ISSUER, 'sub' => (string) $this->adam]],
            $this->mirror->leaveRequests($this->serverId),
        );

        $this->db->setSetting('hosting.oidc.issuer', '');
        $this->assertSame([], (new DsUserMirror($this->db))->leaveRequests($this->serverId));
    }

    public function testUnknownRefusalReasonIsStoredAsRefused(): void
    {
        $linkId = $this->db->addDsUser(['user' => $this->adam, 'data_source' => $this->dsRow, 'leave_requested_at' => '2026-12-14 09:00:00']);

        $result = $this->mirror->applyLeaveResults($this->serverId, [
            ['ds_id' => self::DS, 'sub' => (string) $this->adam, 'status' => 'refused', 'reason' => '<b>cokoli</b>'],
        ]);

        $this->assertSame(['left' => 0, 'refused' => 1], $result);
        $this->assertSame('refused', $this->db->dsUsers[$linkId]['leave_error']);
        $this->assertNull($this->db->dsUsers[$linkId]['leave_requested_at']);
    }

    public function testRefusalOfANonHostingAccountIsStoredAsRefused(): void
    {
        // Zdroj dat odmítl odpojit účet, který není účtem hostingu (#44 D16)
        // — portál ukáže obecnou větu, vazba zůstává a požadavek mizí.
        $linkId = $this->db->addDsUser(['user' => $this->adam, 'data_source' => $this->dsRow, 'leave_requested_at' => '2026-12-14 09:00:00']);

        $result = $this->mirror->applyLeaveResults($this->serverId, [
            ['ds_id' => self::DS, 'sub' => (string) $this->adam, 'status' => 'refused', 'reason' => 'notHostingAccount'],
        ]);

        $this->assertSame(['left' => 0, 'refused' => 1], $result);
        $this->assertArrayHasKey($linkId, $this->db->dsUsers);
        $this->assertSame('refused', $this->db->dsUsers[$linkId]['leave_error']);
        $this->assertNull($this->db->dsUsers[$linkId]['leave_requested_at']);
    }

    public function testSchemaReadyNeedsBothColumns(): void
    {
        $table = static fn (array $columns): \Shipard\Core\Database\TableDefinition => \Shipard\Core\Database\TableDefinition::fromArray([
            'tableId' => 1, 'name' => 't', 'columns' => [
                ['id' => 'id', 'name' => 'ID', 'type' => 'int', 'autoIncrement' => true, 'primaryKey' => true],
                ...array_map(
                    static fn (string $id): array => ['id' => $id, 'name' => $id, 'type' => 'datetime', 'nullable' => true],
                    $columns,
                ),
            ],
        ]);

        $this->assertTrue(DsUserMirror::schemaReady([
            DsUserMirror::TABLE => $table(['leave_requested_at']),
            DsUserMirror::DATA_SOURCES => $table(['users_synced_at']),
        ]));
        $this->assertFalse(DsUserMirror::schemaReady([
            DsUserMirror::TABLE => $table(['role_x']),
            DsUserMirror::DATA_SOURCES => $table(['users_synced_at']),
        ]));
        $this->assertFalse(DsUserMirror::schemaReady([DsUserMirror::TABLE => $table(['leave_requested_at'])]));
        $this->assertFalse(DsUserMirror::schemaReady([]));
    }
}
