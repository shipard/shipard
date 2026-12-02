<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Command;

use Shipard\Module\Imports\Core\Raw\Package\ConfigFile;
use Shipard\Module\Imports\Core\Raw\SnapshotState;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Imports\Core\Raw\TableColumns;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `shpd-ds raw-list [--json]` — zdroje převodu a jejich snímky (#185
 * task U7): stav zdroje, aktivní snímek s časy a změřenými počty, přílohy
 * podle seznamu se stavem poslední kontroly a neúspěšné pokusy s důvodem.
 * U aktivního snímku ukazuje i stav vymazání tajemství (D39): kolik sloupců
 * načtení vymazalo, které sloupce vypadají jako tajemství a vymazané
 * nejsou, a že u snímku z doby před vymazáním neproběhlo vůbec.
 */
class RawListCommand extends RawCommand
{
    private const FAILED_SHOWN = 5;

    protected function configure(): void
    {
        $this->setName('raw-list')
             ->setDescription('List import sources of the raw layer with their snapshots, attachments state and failed loads')
             ->addOption('json', null, InputOption::VALUE_NONE, 'Output as JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $config = $this->dataSource($output);
        if ($config === null) {
            return Command::FAILURE;
        }
        $registry = $this->registry($config);
        $paths = $this->paths($config);

        $sources = [];
        foreach ($registry->sources() as $row) {
            $code = SourceCode::parse((string) $row['code']);
            $sourceId = (int) $row['id'];
            $active = $registry->activeSnapshot($sourceId);
            $failed = $registry->snapshotsOf($sourceId, SnapshotState::Failed);

            $sources[] = [
                'code' => $code->code(),
                'kind' => $code->kind,
                'id' => $code->id,
                'name' => $row['name'],
                'state' => $row['state'],
                'lockedAt' => self::dateTime($row['locked_at'] ?? null),
                'lockedBy' => $row['locked_by'],
                'attDir' => $paths->relativeAttDir($code),
                'active' => $active === null ? null : [
                    'snapshot' => (int) $active['id'],
                    'database' => $active['db_name'],
                    'snapshotAt' => self::dateTime($active['snapshot_at']),
                    'loadedAt' => self::dateTime($active['loaded_at']),
                    'tables' => self::intOrNull($active['tables_count']),
                    'rows' => self::intOrNull($active['rows_total']),
                    'databaseBytes' => self::intOrNull($active['db_bytes']),
                    'attachments' => [
                        'state' => $active['att_state'],
                        'files' => self::intOrNull($active['att_files']),
                        'bytes' => self::intOrNull($active['att_bytes']),
                        'checkedAt' => self::dateTime($active['att_checked_at'] ?? null),
                        'missing' => self::intOrNull($active['att_missing']),
                        'sizeMismatch' => self::intOrNull($active['att_size_mismatch']),
                    ],
                    'secrets' => self::secrets($active),
                    'config' => self::config($active),
                    'warning' => $active['error_text'],
                ],
                'snapshots' => count($registry->snapshotsOf($sourceId)),
                'failed' => array_map(static fn (array $snapshot): array => [
                    'snapshot' => (int) $snapshot['id'],
                    'created' => self::dateTime($snapshot['created']),
                    'reason' => $snapshot['error_text'],
                ], $failed),
            ];
        }

        if ((bool) $input->getOption('json')) {
            $output->writeln((string) json_encode(
                ['sources' => $sources],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE,
            ));
            return Command::SUCCESS;
        }

        if ($sources === []) {
            $output->writeln('No import sources yet — load a snapshot with shpd-ds raw-load <package>.');
            return Command::SUCCESS;
        }

        foreach ($sources as $index => $source) {
            if ($index > 0) {
                $output->writeln('');
            }
            $title = "<info>{$source['code']}</info>" . ($source['name'] !== null ? " — {$source['name']}" : '');
            $state = $source['state'] === 'locked'
                ? "locked {$source['lockedAt']} by {$source['lockedBy']}"
                : 'open';
            $output->writeln("{$title} [{$state}]");

            $active = $source['active'];
            if ($active === null) {
                $output->writeln('  Active snapshot: none');
            } else {
                $output->writeln("  Active snapshot: {$active['snapshot']} (taken {$active['snapshotAt']}, loaded {$active['loadedAt']})");
                $output->writeln("    Database:      {$active['database']}");
                $output->writeln("    Tables:        {$active['tables']}, rows: {$active['rows']}, size: " . self::bytes((int) $active['databaseBytes']));
                $att = $active['attachments'];
                if ($att['state'] === 'none') {
                    $output->writeln('    Attachments:   no list');
                } else {
                    $line = "    Attachments:   {$att['files']} files, " . self::bytes((int) $att['bytes']) . " — {$att['state']}";
                    if ($att['checkedAt'] !== null) {
                        $line .= " (checked {$att['checkedAt']}, missing {$att['missing']}, size mismatch {$att['sizeMismatch']})";
                    }
                    $output->writeln($line);
                    $output->writeln("    Directory:     {$source['attDir']}");
                }
                $configFiles = $active['config'];
                if ($configFiles['files'] > 0 || $configFiles['missing'] !== []) {
                    $output->writeln('    Config:        ' . self::configSummary($configFiles['files'], $configFiles['missing']), OutputInterface::OUTPUT_RAW);
                }
                $secrets = $active['secrets'];
                if ($secrets['redacted'] === null) {
                    $output->writeln('    <comment>Secrets:       not redacted — the snapshot was loaded before the redaction existed; load a new one</comment>');
                } else {
                    $output->writeln('    Secrets:       ' . ($secrets['redactedColumns'] === 0
                        ? 'no columns to redact'
                        : "redacted {$secrets['redactedColumns']} columns in {$secrets['redactedTables']} tables"));
                }
                $suspicious = TableColumns::qualified((array) $secrets['secretLikeColumns']);
                if ($suspicious !== []) {
                    $output->writeln('    <comment>Warning: ' . count($suspicious) . ' columns look like secrets and are not redacted: '
                        . implode(', ', $suspicious) . '</comment>');
                }
                if ($active['warning'] !== null) {
                    $output->writeln("    <comment>Warning: {$active['warning']}</comment>");
                }
            }

            foreach (array_slice($source['failed'], 0, self::FAILED_SHOWN) as $failed) {
                $output->writeln("  <comment>Failed load {$failed['snapshot']} ({$failed['created']}):</comment> {$failed['reason']}");
            }
            if (count($source['failed']) > self::FAILED_SHOWN) {
                $output->writeln('  … and ' . (count($source['failed']) - self::FAILED_SHOWN) . ' older failed loads (see --json)');
            }
        }
        return Command::SUCCESS;
    }

    /**
     * Stav vymazání tajemství aktivního snímku. `redacted` je `null`
     * u snímku načteného dřív, než vymazání existovalo (task U6).
     *
     * @param array<string, mixed> $snapshot
     * @return array{redacted: ?object, redactedColumns: ?int, redactedTables: ?int, secretLikeColumns: object}
     */
    private static function secrets(array $snapshot): array
    {
        $redacted = self::jsonMap($snapshot['redacted'] ?? null);
        return [
            'redacted' => $redacted === null ? null : (object) $redacted,
            'redactedColumns' => $redacted === null ? null : TableColumns::count($redacted),
            'redactedTables' => $redacted === null ? null : count($redacted),
            'secretLikeColumns' => (object) (self::jsonMap($snapshot['secret_like_columns'] ?? null) ?? []),
        ];
    }

    /**
     * Konfigurační soubory zdroje ve snímku (D74) — z manifestu v evidenci.
     *
     * @param array<string, mixed> $snapshot
     * @return array{files: int, missing: list<string>}
     */
    private static function config(array $snapshot): array
    {
        $files = ConfigFile::listFromStored($snapshot['manifest'] ?? null);
        $missing = array_values(array_filter($files, static fn (ConfigFile $file): bool => $file->missing));
        return [
            'files' => count($files) - count($missing),
            'missing' => array_map(static fn (ConfigFile $file): string => $file->path, $missing),
        ];
    }

    /** @return array<string, array<mixed>>|null */
    private static function jsonMap(mixed $value): ?array
    {
        return TableColumns::fromJson($value);
    }

    private static function intOrNull(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }
}
