<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\Database\DatabaseManager;
use Shipard\Module\Imports\Core\Raw\SnapshotState;
use Shipard\Tests\Fixtures\Module\Imports\Core\RawPackageBuilder;
use Shipard\Tests\Fixtures\Module\Imports\Core\RawTestSourceDatabase;

/**
 * Vymazání sloupců s tajemstvím při `raw-load` (#185 D39, task
 * `raw-redact-columns.md`): sloupce z manifestu jsou po načtení prázdné,
 * ostatní data beze změny, evidence nese počty a podezřelé sloupce, chyba
 * vymazání nechá předchozí snímek a práva přijdou až po vymazání.
 * „Tajemství“ ve fixtuře jsou vymyšlená.
 */
class RawRedactColumnsTest extends RawLayerTestCase
{
    private const TABLE = 'bank_accounts';

    /** @return list<array<string, mixed>> řádky `bank_accounts`, jak je čte uživatel zdroje dat */
    private function accounts(string $rawDb): array
    {
        $rows = $this->db->fetchAll(
            'SELECT [id], [name], [api_token], [cert_password], HEX([key_blob]) AS [key_hex], HEX([pin_code]) AS [pin_hex],'
            . ' [login_attempts], [web_secret] FROM %n.%n ORDER BY [id]',
            $rawDb,
            self::TABLE,
        );
        return array_map(static fn ($row): array => [
            'id' => (int) $row['id'],
            'name' => $row['name'],
            'api_token' => $row['api_token'],
            'cert_password' => $row['cert_password'],
            'key_hex' => $row['key_hex'],
            'pin_hex' => $row['pin_hex'],
            'login_attempts' => (int) $row['login_attempts'],
            'web_secret' => $row['web_secret'],
        ], $rows);
    }

    public function testSecretColumnsAreEmptyAfterTheLoad(): void
    {
        $code = $this->newSource();
        [$exit, $display] = $this->runLoad($this->packReal($code, RawTestSourceDatabase::REDACT_PROFILE_FILE));
        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString('Secrets:     4 columns in 1 tables to redact', $display);
        $this->assertStringContainsString('Redacting 4 secret columns', $display);
        $this->assertStringContainsString('redacted 4 columns in 1 tables (6 rows held a value)', $display);

        $snapshot = $this->activeSnapshot($code);
        $rawDb = $this->rawDatabase((int) $snapshot['id']);

        // NULL, kde ho sloupec připouští, jinak prázdná hodnota (binary(4) =
        // nulové bajty). Řádky, které tajemství nenesly, a ostatní sloupce
        // jsou beze změny.
        $this->assertSame([
            [
                'id' => 1, 'name' => 'Běžný účet', 'api_token' => null, 'cert_password' => '',
                'key_hex' => null, 'pin_hex' => '00000000', 'login_attempts' => 3, 'web_secret' => 'web-FAKE-secret',
            ],
            [
                'id' => 2, 'name' => 'Spořicí účet', 'api_token' => null, 'cert_password' => '',
                'key_hex' => null, 'pin_hex' => '00000000', 'login_attempts' => 0, 'web_secret' => null,
            ],
            [
                'id' => 3, 'name' => 'Účet s prázdnými hodnotami', 'api_token' => '', 'cert_password' => '',
                'key_hex' => '', 'pin_hex' => '00000000', 'login_attempts' => 1, 'web_secret' => '',
            ],
        ], $this->accounts($rawDb));

        // Evidence: kolik řádků v každém sloupci něco neslo.
        $this->assertSame(
            [self::TABLE => ['api_token' => 1, 'cert_password' => 2, 'key_blob' => 1, 'pin_code' => 2]],
            json_decode((string) $snapshot['redacted'], true),
        );

        // Podezřelý sloupec, který profil nejmenuje: varování a evidence, data zůstávají.
        $this->assertSame([self::TABLE => ['web_secret']], json_decode((string) $snapshot['secret_like_columns'], true));
        $this->assertStringContainsString('1 columns look like secrets and are not redacted: bank_accounts.web_secret', $display);

        // Ostatní tabulky snímku jsou celé.
        $this->assertSame(
            [self::TABLE => 3, 'items' => 3, 'legacy_notes' => 2],
            json_decode((string) $snapshot['table_rows'], true),
        );
    }

    public function testProfileWithoutRedactColumnsKeepsTheDataAndWarns(): void
    {
        $code = $this->newSource();
        [$exit, $display] = $this->runLoad($this->packReal($code));
        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString('Secrets:     no columns to redact', $display);
        $this->assertStringContainsString(
            '3 columns look like secrets and are not redacted: bank_accounts.api_token, bank_accounts.cert_password, bank_accounts.web_secret',
            $display,
        );

        $snapshot = $this->activeSnapshot($code);
        // Prázdný objekt, ne NULL — NULL znamená snímek z doby před vymazáním.
        $this->assertSame('{}', $snapshot['redacted']);
        $this->assertSame(
            [self::TABLE => ['api_token', 'cert_password', 'web_secret']],
            json_decode((string) $snapshot['secret_like_columns'], true),
        );
        $first = $this->accounts($this->rawDatabase((int) $snapshot['id']))[0];
        $this->assertSame('tok-FAKE-1111', $first['api_token']);
        $this->assertSame('DEADBEEF', $first['key_hex']);
        $this->assertSame('31323334', $first['pin_hex']);
    }

    public function testSnapshotWithNothingSuspiciousRecordsEmptyObjects(): void
    {
        $code = $this->newSource();
        [$exit, $display] = $this->runLoad($this->writePackage($this->simplePackage($code)));
        $this->assertSame(0, $exit, $display);
        $this->assertStringNotContainsString('look like secrets', $display);

        $snapshot = $this->activeSnapshot($code);
        $this->assertSame('{}', $snapshot['redacted']);
        $this->assertSame('{}', $snapshot['secret_like_columns']);
    }

    public function testColumnThatCannotBeRedactedFailsTheLoadAndKeepsThePreviousSnapshot(): void
    {
        $code = $this->newSource();
        [$exit] = $this->runLoad($this->writePackage($this->simplePackage($code)));
        $this->assertSame(0, $exit);
        $first = $this->activeSnapshot($code);

        foreach ([
            'sloupec v databázi není' => [['items' => ['no_such_column']], 'items.no_such_column is not in the loaded database'],
            'sloupec není textový' => [['items' => ['name', 'id']], 'items.id is of type int'],
        ] as $label => [$redact, $expected]) {
            [$exit, $display] = $this->runLoad($this->writePackage(
                $this->simplePackage($code)->manifest(['database' => ['redactColumns' => $redact]]),
            ));

            $this->assertSame(1, $exit, "{$label}: {$display}");
            $this->assertStringContainsString($expected, $display, $label);
            $this->assertStringContainsString('the previous active snapshot is unchanged', $display, $label);

            $failed = $this->registry->snapshotsOf((int) $this->sourceRow($code)['id'])[0];
            $this->assertSame(SnapshotState::Failed->value, $failed['state'], $label);
            $this->assertStringContainsString($expected, (string) $failed['error_text'], $label);
            $this->assertNull($failed['redacted'], $label);
            $this->assertFalse($this->admin->databaseExists($this->rawDatabase((int) $failed['id'])), $label);
            $this->assertSame([], $this->admin->listDatabaseGrants($this->rawDatabase((int) $failed['id'])), $label);

            $this->assertSame((int) $first['id'], (int) $this->activeSnapshot($code)['id'], $label);
        }

        // Předchozí snímek je celý — vadné načtení se ho nedotklo.
        $this->assertSame(
            'first',
            $this->db->fetchSingle('SELECT [name] FROM %n.%n WHERE [id] = 1', $this->rawDatabase((int) $first['id']), 'items'),
        );
    }

    public function testReadAccessIsGrantedOnlyAfterTheRedaction(): void
    {
        // Admin spojení, které si při každém GRANT zapíše, kolik tajemství
        // v tu chvíli surová databáze ještě nese.
        $spy = new class ($this->serverConfig) extends DatabaseManager {
            /** @var list<array{privileges: list<string>, grantee: string, secrets: ?int}> */
            public array $grants = [];

            public function grantDatabasePrivileges(string $dbName, string $user, string $host, array $privileges): void
            {
                $secrets = null;
                if ($privileges === ['SELECT']) {
                    $secrets = $this->countFilled($dbName, 'bank_accounts', 'api_token')
                        + $this->countFilled($dbName, 'bank_accounts', 'cert_password')
                        + $this->countFilled($dbName, 'bank_accounts', 'key_blob')
                        + $this->countFilled($dbName, 'bank_accounts', 'pin_code', "\0\0\0\0");
                }
                $this->grants[] = ['privileges' => $privileges, 'grantee' => $user . '@' . $host, 'secrets' => $secrets];
                parent::grantDatabasePrivileges($dbName, $user, $host, $privileges);
            }
        };
        $this->admin = $spy;

        $code = $this->newSource();
        [$exit, $display] = $this->runLoad($this->packReal($code, RawTestSourceDatabase::REDACT_PROFILE_FILE));
        $this->assertSame(0, $exit, $display);

        // Jediný účet s právy před vymazáním je dočasný účet načtení — a ten
        // zmizí dřív, než vymazání začne.
        $this->assertSame(['ALL PRIVILEGES'], $spy->grants[0]['privileges']);
        $snapshotId = (int) $this->activeSnapshot($code)['id'];
        $this->assertSame($this->loaderUser($snapshotId) . '@localhost', $spy->grants[0]['grantee']);
        $this->assertFalse($this->admin->userExists($this->loaderUser($snapshotId)));

        $reads = array_slice($spy->grants, 1);
        $this->assertNotEmpty($reads);
        $grantees = [];
        foreach ($reads as $grant) {
            $this->assertSame(['SELECT'], $grant['privileges']);
            $this->assertSame(0, $grant['secrets'], "{$grant['grantee']} dostal čtení dřív, než byla tajemství vymazaná");
            $grantees[] = $grant['grantee'];
        }
        // Uživatel zdroje dat i ostatní čtecí účty — všichni až po vymazání.
        $this->assertContains($this->dsConfig->getDatabaseUser() . '@localhost', $grantees);
        $rawGrantees = array_map(
            static fn (array $g): string => $g['user'] . '@' . $g['host'],
            $this->admin->listDatabaseGrants($this->rawDatabase($snapshotId)),
        );
        sort($grantees);
        sort($rawGrantees);
        $this->assertSame($rawGrantees, $grantees);
    }

    public function testDryRunShowsWhatThePackerSays(): void
    {
        $code = $this->newSource();
        [$exit, $display] = $this->runLoad(
            $this->writePackage($this->simplePackage($code)->manifest(['database' => [
                'redactColumns' => ['items' => ['name']],
                'secretLikeColumns' => ['items' => ['web_token']],
            ]])),
            ['--dry-run' => true],
        );

        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString('Secrets:     1 columns in 1 tables to redact', $display);
        $this->assertStringContainsString('according to the packer): items.web_token', $display);
        $this->assertNull($this->registry->findSource($code));
    }

    public function testRedactColumnsOfATableOutsideTheDumpAreRefused(): void
    {
        $code = $this->newSource();
        [$exit, $display] = $this->runLoad($this->writePackage(
            $this->simplePackage($code)->manifest(['database' => ['redactColumns' => ['ghost' => ['password']]]]),
        ));

        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString("database.redactColumns: 'ghost' is not in database.tables", $display);
        $this->assertNull($this->registry->findSource($code));
    }
}
