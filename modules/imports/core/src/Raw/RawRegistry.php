<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Imports\Core\Areas\Scope\SourceScope;
use Shipard\Module\Imports\Core\Raw\Package\PackageManifest;

/**
 * Evidence surové vrstvy (#185 task U6) — **jediný zápis** tabulek
 * `imports_core_sources` a `imports_core_snapshots`. Přechody stavů snímku
 * hlídá {@see SnapshotState::canBecome()}; změna se zapisuje podmíněně na
 * původní stav, takže souběh nic nepřepíše potichu.
 */
final class RawRegistry
{
    public const SOURCES = 'imports_core_sources';
    public const SNAPSHOTS = 'imports_core_snapshots';

    public function __construct(private readonly DataSourceConnection $db)
    {
    }

    // ── Zdroje převodu ─────────────────────────────────────────────────────

    /** @return array<string, mixed>|null */
    public function findSource(SourceCode $code): ?array
    {
        return $this->db->fetchRow('SELECT * FROM [' . self::SOURCES . '] WHERE [code] = %s', $code->code());
    }

    /**
     * Jiný otevřený zdroj převodu než `$code` — brání založení dalšího
     * (#185 D75). Zamčený zdroj nebrání.
     *
     * @return array<string, mixed>|null
     */
    public function otherOpenSource(SourceCode $code): ?array
    {
        return $this->db->fetchRow(
            'SELECT * FROM [' . self::SOURCES . '] WHERE [state] = %s AND [code] != %s ORDER BY [code] LIMIT 1',
            SourceState::Open->value,
            $code->code(),
        );
    }

    /**
     * Totéž jako výjimka — pro kontrolu dřív, než volající cokoli zapíše.
     *
     * @throws SourceLimitReached
     */
    public function refuseSecondOpenSource(SourceCode $code): void
    {
        $open = $this->otherOpenSource($code);
        if ($open !== null) {
            throw new SourceLimitReached((string) $open['code'], $code->code());
        }
    }

    /**
     * Založí otevřený zdroj převodu. Zdroj dat smí mít nejvýš jeden
     * otevřený zdroj převodu (#185 D75).
     *
     * @return array<string, mixed>
     * @throws SourceLimitReached ve zdroji dat je jiný otevřený zdroj převodu
     */
    public function createSource(SourceCode $code, ?string $name): array
    {
        $this->refuseSecondOpenSource($code);
        $now = new \DateTimeImmutable();
        $this->db->insertRow(self::SOURCES, [
            'code' => $code->code(),
            'source_kind' => $code->kind,
            'source_ext_id' => $code->id,
            'name' => self::clip($name, 200),
            'state' => SourceState::Open->value,
            'created' => $now,
            'updated' => $now,
        ]);
        $source = $this->findSource($code);
        if ($source === null) {
            throw new \RuntimeException("Source {$code} could not be registered");
        }
        return $source;
    }

    public function renameSource(int $sourceId, ?string $name): void
    {
        if ($name === null || $name === '') {
            return;
        }
        $this->db->updateWhere(self::SOURCES, ['name' => self::clip($name, 200), 'updated' => new \DateTimeImmutable()], '[id] = %i', $sourceId);
    }

    /**
     * První převáděný rok z úvodního nastavení (#185 D41): klíč roku ve
     * zdroji a začátek převáděného období. Formulář zdroje ukládá totéž
     * přes `Maps\SourceDocument`.
     */
    public function setFirstYear(int $sourceId, string $yearKey, string $convertFrom): void
    {
        $this->db->updateWhere(
            self::SOURCES,
            ['first_fiscal_year' => $yearKey, 'convert_from' => $convertFrom, 'updated' => new \DateTimeImmutable()],
            '[id] = %i',
            $sourceId,
        );
    }

    /**
     * Zruší první převáděný rok (#196 D148, Začít od začátku) — úvodní
     * nastavení se dělá znovu.
     */
    public function clearFirstYear(int $sourceId): void
    {
        $this->db->updateWhere(
            self::SOURCES,
            ['first_fiscal_year' => null, 'convert_from' => null, 'updated' => new \DateTimeImmutable()],
            '[id] = %i',
            $sourceId,
        );
    }

    /**
     * Rozsah převodu (#225 D2, D8): vybrané volby a doplňky plánu. Prázdný
     * seznam je vybraný rozsah bez voleb, ne „nikdo nevybral“ — to vrací
     * jen {@see clearScope()}.
     *
     * @param list<string> $choices
     */
    public function setScope(int $sourceId, array $choices): void
    {
        $this->db->updateWhere(
            self::SOURCES,
            ['scope' => SourceScope::encode($choices), 'updated' => new \DateTimeImmutable()],
            '[id] = %i',
            $sourceId,
        );
    }

    /**
     * Začátek roku, od kterého se osoby a položky berou jako používané
     * (#225 D6); `null` = celá historie. Čte se jen s vybraným rozsahem.
     */
    public function setUsageFrom(int $sourceId, ?string $usageFrom): void
    {
        $this->db->updateWhere(
            self::SOURCES,
            ['usage_from' => $usageFrom, 'updated' => new \DateTimeImmutable()],
            '[id] = %i',
            $sourceId,
        );
    }

    /**
     * Oblasti, které přibyly změnou rozsahu a ještě nejsou hotové (#225
     * D14); prázdný seznam sloupec vynuluje.
     *
     * @param list<string> $areas
     */
    public function setScopeAdded(int $sourceId, array $areas): void
    {
        $this->db->updateWhere(
            self::SOURCES,
            ['scope_added' => $areas === [] ? null : SourceScope::encode($areas), 'updated' => new \DateTimeImmutable()],
            '[id] = %i',
            $sourceId,
        );
    }

    /**
     * Oblast je hotová — z přibylých změnou rozsahu vypadne. Zdroj dat má
     * nejvýš jeden otevřený zdroj převodu (D75), seznam se proto hledá
     * u všech, které ho mají.
     */
    public function dropScopeAdded(string $areaId): void
    {
        foreach ($this->db->fetchAll('SELECT [id], [scope_added] FROM [' . self::SOURCES . '] WHERE [scope_added] IS NOT NULL') as $source) {
            $added = SourceScope::ofSource($source)->added;
            if (in_array($areaId, $added, true)) {
                $this->setScopeAdded((int) $source['id'], array_values(array_diff($added, [$areaId])));
            }
        }
    }

    /**
     * Zruší rozsah převodu i používané období (Začít od začátku) — zdroj je
     * zase ve stavu „rozsah nikdo nevybral“.
     */
    public function clearScope(int $sourceId): void
    {
        $this->db->updateWhere(
            self::SOURCES,
            ['scope' => null, 'usage_from' => null, 'scope_added' => null, 'updated' => new \DateTimeImmutable()],
            '[id] = %i',
            $sourceId,
        );
    }

    /** Zamkne otevřený zdroj; false = už zamčený byl. */
    public function lockSource(int $sourceId, string $lockedBy): bool
    {
        $now = new \DateTimeImmutable();
        $this->db->updateWhere(
            self::SOURCES,
            ['state' => SourceState::Locked->value, 'locked_at' => $now, 'locked_by' => self::clip($lockedBy, 64), 'updated' => $now],
            '[id] = %i AND [state] = %s',
            $sourceId,
            SourceState::Open->value,
        );
        return $this->db->getAffectedRows() === 1;
    }

    /** @return array<string, mixed>|null řádek zdroje převodu podle id */
    public function source(int $sourceId): ?array
    {
        return $this->db->fetchRow('SELECT * FROM [' . self::SOURCES . '] WHERE [id] = %i', $sourceId);
    }

    /** @return list<array<string, mixed>> */
    public function sources(): array
    {
        return $this->db->fetchAll('SELECT * FROM [' . self::SOURCES . '] ORDER BY [code]');
    }

    /**
     * Otevřený zdroj převodu zdroje dat — plán kroků a oblasti převodu se
     * týkají jeho (#185 D75). `null`, když otevřený není žádný, nebo jich
     * je z dřívějška víc: pak není jasné, ze kterého se převádí.
     *
     * @return array<string, mixed>|null
     */
    public function singleOpenSource(): ?array
    {
        $open = $this->db->fetchAll(
            'SELECT * FROM [' . self::SOURCES . '] WHERE [state] = %s ORDER BY [code] LIMIT 2',
            SourceState::Open->value,
        );
        return count($open) === 1 ? $open[0] : null;
    }

    /**
     * Zdroje, u kterých převod probíhá (#185 D36): otevřené a s aktivním
     * snímkem. Zamčený zdroj převod ukončil; otevřený zdroj bez snímku (po
     * `raw-drop`, po nepovedeném prvním načtení) nemá co převádět. Jeden
     * dotaz — volá se s každým pollingem stavového řádku.
     *
     * @return list<array<string, mixed>> řádky `{id, code}` podle kódu
     */
    public function convertingSources(): array
    {
        return $this->db->fetchAll(
            'SELECT [s.id], [s.code] FROM [' . self::SOURCES . '] AS [s]'
            . ' WHERE [s.state] = %s AND EXISTS ('
            . 'SELECT 1 FROM [' . self::SNAPSHOTS . '] AS [n] WHERE [n.source] = [s.id] AND [n.state] = %s'
            . ') ORDER BY [s.code]',
            SourceState::Open->value,
            SnapshotState::Active->value,
        );
    }

    /**
     * Převod skončil: zdroj dat má zdroje převodu a žádný není otevřený
     * (všechny jsou zamčené). Zdroj dat bez zdroje převodu převod teprve
     * čeká — položka stavového řádku se na to ptá jen v režimu převodu
     * bez zdroje s aktivním snímkem (#185 D42).
     */
    public function conversionEnded(): bool
    {
        $states = array_column(
            $this->db->fetchAll('SELECT DISTINCT [state] FROM [' . self::SOURCES . ']'),
            'state',
        );
        return $states !== [] && !in_array(SourceState::Open->value, $states, true);
    }

    // ── Snímky ─────────────────────────────────────────────────────────────

    /** Založí snímek ve stavu `loading` a vrátí jeho id. */
    public function createSnapshot(int $sourceId, PackageManifest $manifest): int
    {
        return $this->db->insertRow(self::SNAPSHOTS, [
            'source' => $sourceId,
            'state' => SnapshotState::Loading->value,
            'snapshot_at' => $manifest->snapshotAt->setTimezone(new \DateTimeZone(date_default_timezone_get())),
            'manifest' => json_encode($manifest->raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'att_files' => $manifest->hasAttachments() ? $manifest->attachmentsFiles : null,
            'att_bytes' => $manifest->hasAttachments() ? $manifest->attachmentsBytes : null,
            'att_state' => ($manifest->hasAttachments() ? AttState::Unchecked : AttState::None)->value,
            'created' => new \DateTimeImmutable(),
        ]);
    }

    public function setDatabaseName(int $snapshotId, string $dbName): void
    {
        $this->db->updateWhere(self::SNAPSHOTS, ['db_name' => $dbName], '[id] = %i', $snapshotId);
    }

    /** @param array<string, int> $tableRows tabulka → počet řádků */
    public function setMeasured(int $snapshotId, array $tableRows, int $dbBytes): void
    {
        $this->db->updateWhere(self::SNAPSHOTS, [
            'tables_count' => count($tableRows),
            'rows_total' => array_sum($tableRows),
            'table_rows' => json_encode((object) $tableRows, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'db_bytes' => $dbBytes,
        ], '[id] = %i', $snapshotId);
    }

    /**
     * Vymazání tajemství (D39). Zapisuje se vždy, i když nebylo co mazat —
     * `NULL` ve sloupci `redacted` tak znamená snímek načtený dřív, než
     * vymazání existovalo.
     *
     * @param array<string, array<string, int>> $redacted tabulka → sloupec → počet vymazaných řádků
     * @param array<string, list<string>> $secretLike tabulka → podezřelé sloupce, které vymazané nejsou
     */
    public function setRedaction(int $snapshotId, array $redacted, array $secretLike): void
    {
        $this->db->updateWhere(self::SNAPSHOTS, [
            'redacted' => json_encode($redacted, JSON_FORCE_OBJECT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'secret_like_columns' => json_encode((object) $secretLike, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ], '[id] = %i', $snapshotId);
    }

    /**
     * Přepnutí (D20): nový snímek `active`, dosavadní aktivní snímek zdroje
     * `dropped` — v jedné transakci, zdroj tak nikdy nemá dva aktivní snímky.
     *
     * @return array<string, mixed>|null nahrazený snímek (jeho databázi má volající smazat)
     */
    public function activate(int $snapshotId): ?array
    {
        $snapshot = $this->snapshot($snapshotId);
        if ($snapshot === null) {
            throw new \RuntimeException("Snapshot {$snapshotId} not found");
        }
        $this->db->begin();
        try {
            $previous = $this->activeSnapshot((int) $snapshot['source']);
            if ($previous !== null) {
                $this->transition((int) $previous['id'], SnapshotState::Dropped);
            }
            $this->transition($snapshotId, SnapshotState::Active, ['loaded_at' => new \DateTimeImmutable()]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
        return $previous;
    }

    public function fail(int $snapshotId, string $reason): void
    {
        $this->transition($snapshotId, SnapshotState::Failed, ['error_text' => $reason]);
    }

    public function markDropped(int $snapshotId): void
    {
        $this->transition($snapshotId, SnapshotState::Dropped);
    }

    /** Poznámka k chybě, která stav snímku nemění (nepovedený úklid databáze). */
    public function setError(int $snapshotId, string $text): void
    {
        $this->db->updateWhere(self::SNAPSHOTS, ['error_text' => $text], '[id] = %i', $snapshotId);
    }

    public function setAttachmentCheck(int $snapshotId, AttState $state, int $missing, int $sizeMismatch): void
    {
        $this->db->updateWhere(self::SNAPSHOTS, [
            'att_state' => $state->value,
            'att_checked_at' => new \DateTimeImmutable(),
            'att_missing' => $missing,
            'att_size_mismatch' => $sizeMismatch,
        ], '[id] = %i', $snapshotId);
    }

    /** @return array<string, mixed>|null */
    public function snapshot(int $snapshotId): ?array
    {
        return $this->db->fetchRow('SELECT * FROM [' . self::SNAPSHOTS . '] WHERE [id] = %i', $snapshotId);
    }

    /** @return array<string, mixed>|null */
    public function activeSnapshot(int $sourceId): ?array
    {
        return $this->db->fetchRow(
            'SELECT * FROM [' . self::SNAPSHOTS . '] WHERE [source] = %i AND [state] = %s ORDER BY [id] DESC LIMIT 1',
            $sourceId,
            SnapshotState::Active->value,
        );
    }

    /** @return list<array<string, mixed>> od nejnovějšího */
    public function snapshotsOf(int $sourceId, ?SnapshotState $state = null): array
    {
        if ($state === null) {
            return $this->db->fetchAll('SELECT * FROM [' . self::SNAPSHOTS . '] WHERE [source] = %i ORDER BY [id] DESC', $sourceId);
        }
        return $this->db->fetchAll(
            'SELECT * FROM [' . self::SNAPSHOTS . '] WHERE [source] = %i AND [state] = %s ORDER BY [id] DESC',
            $sourceId,
            $state->value,
        );
    }

    /** Počet aktivních snímků všech zdrojů — kontrola před vypnutím doplňku. */
    public function countActiveSnapshots(): int
    {
        return (int) $this->db->fetchSingle(
            'SELECT COUNT(*) FROM [' . self::SNAPSHOTS . '] WHERE [state] = %s',
            SnapshotState::Active->value,
        );
    }

    /** @param array<string, mixed> $extra */
    private function transition(int $snapshotId, SnapshotState $to, array $extra = []): void
    {
        $row = $this->snapshot($snapshotId);
        if ($row === null) {
            throw new \RuntimeException("Snapshot {$snapshotId} not found");
        }
        $from = SnapshotState::from((string) $row['state']);
        if (!$from->canBecome($to)) {
            throw new \RuntimeException("Snapshot {$snapshotId} cannot go from {$from->value} to {$to->value}");
        }
        $this->db->updateWhere(
            self::SNAPSHOTS,
            ['state' => $to->value] + $extra,
            '[id] = %i AND [state] = %s',
            $snapshotId,
            $from->value,
        );
        if ($this->db->getAffectedRows() !== 1) {
            throw new \RuntimeException("Snapshot {$snapshotId} changed its state concurrently");
        }
    }

    private static function clip(?string $value, int $length): ?string
    {
        return $value === null ? null : mb_substr($value, 0, $length);
    }
}
