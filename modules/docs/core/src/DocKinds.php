<?php

declare(strict_types=1);

namespace Shipard\Module\Docs\Core;

use Shipard\Core\Database\DataSourceConnection;

/**
 * Čtení druhů dokladů (#197 D7) — jedno místo pro nabídky formulářů, výchozí
 * druh nového dokladu a kontroly dokumentů. Zapisuje jen `DocKindDocument`.
 *
 * Pravidla, která tu žijí:
 *  - **živý druh** = Koncept, V pořádku, V opravě; nabídky ukazují jen živé
 *    druhy a k nim aktuální hodnotu záznamu, i archivovanou (U5),
 *  - **režim řady** (`doc_kind_mode`, cfgItem `docs.core.docKindModes`) řídí
 *    formulář a výchozí hodnotu, validace dokladu ho nevynucuje (U2),
 *  - **výchozí druh nového dokladu**: opravný doklad přebírá druh původního
 *    dokladu (U4), jinak platí řada — `fixed` a `choose` výchozí druh řady,
 *    `none` žádný.
 */
final class DocKinds
{
    public const TABLE = 'docs_core_kinds';

    public const MODE_NONE = 'none';
    public const MODE_FIXED = 'fixed';
    public const MODE_CHOOSE = 'choose';

    /** Režim řady bez uložené hodnoty (řádek z doby před sloupcem). */
    public const MODE_DEFAULT = self::MODE_CHOOSE;

    public const MODES = [self::MODE_NONE, self::MODE_FIXED, self::MODE_CHOOSE];

    /** Stavy živého druhu: Koncept, V pořádku, V opravě. */
    public const LIVE_STATES = [10, 40, 80];

    public const STATE_DELETED = 90;

    /**
     * Druh podle id; null = neexistuje.
     *
     * @return array{id: int, name: string, code: string, doc_type: string, docState: int}|null
     */
    public static function find(?DataSourceConnection $db, int $id): ?array
    {
        if ($db === null || $id <= 0) {
            return null;
        }
        $row = $db->fetchRow(
            'SELECT `id`, `name`, `code`, `doc_type`, `docState` FROM `' . self::TABLE . '` WHERE `id` = %i',
            $id,
        );
        return is_array($row) && !empty($row['id']) ? [
            'id'       => (int) $row['id'],
            'name'     => (string) ($row['name'] ?? ''),
            'code'     => (string) ($row['code'] ?? ''),
            'doc_type' => (string) ($row['doc_type'] ?? ''),
            'docState' => (int) ($row['docState'] ?? 0),
        ] : null;
    }

    /** Má typ dokladu aspoň jeden živý druh? Bez něj se pole Druh nenabízí (U1). */
    public static function hasLive(?DataSourceConnection $db, string $docType): bool
    {
        if ($db === null || $docType === '') {
            return false;
        }
        $row = $db->fetchRow(
            'SELECT `id` FROM `' . self::TABLE . '` WHERE `doc_type` = %s AND `docState` IN (%i, %i, %i) LIMIT 1',
            $docType,
            ...self::LIVE_STATES,
        );
        return is_array($row) && !empty($row['id']);
    }

    /**
     * Nabídka selectu: živé druhy typu dokladu podle názvu, na konci aktuální
     * hodnota záznamu, pokud mezi nimi není (archivovaný druh, druh jiného
     * typu u převzaté historie) — jinak by ji select tiše vyprázdnil.
     *
     * @return list<array{value: int, label: string}>
     */
    public static function options(?DataSourceConnection $db, string $docType, mixed $current): array
    {
        if ($db === null) {
            return [];
        }
        $options = [];
        $currentId = (int) ($current ?? 0);
        $found = $currentId <= 0;

        if ($docType !== '') {
            $rows = $db->fetchAll(
                'SELECT `id`, `name` FROM `' . self::TABLE . '`'
                . ' WHERE `doc_type` = %s AND `docState` IN (%i, %i, %i) ORDER BY `name` ASC, `id` ASC',
                $docType,
                ...self::LIVE_STATES,
            );
            foreach ($rows as $row) {
                $id = (int) $row['id'];
                $options[] = ['value' => $id, 'label' => (string) ($row['name'] ?? '')];
                $found = $found || $id === $currentId;
            }
        }
        if (!$found) {
            $kind = self::find($db, $currentId);
            if ($kind !== null) {
                $options[] = ['value' => $kind['id'], 'label' => $kind['name']];
            }
        }
        return $options;
    }

    /**
     * Režim a výchozí druh řady; null = řada neexistuje. Výchozí druh je
     * v režimu `none` vždy null — i kdyby ho řádek nesl.
     *
     * @return array{mode: string, kind: int|null}|null
     */
    public static function ofSeries(?DataSourceConnection $db, int $seriesId): ?array
    {
        if ($db === null || $seriesId <= 0) {
            return null;
        }
        $row = $db->fetchRow(
            'SELECT `id`, `doc_kind_mode`, `doc_kind` FROM `docs_core_number_series` WHERE `id` = %i',
            $seriesId,
        );
        if (!is_array($row) || empty($row['id'])) {
            return null;
        }
        $mode = self::mode($row['doc_kind_mode'] ?? null);
        $kind = (int) ($row['doc_kind'] ?? 0);
        return [
            'mode' => $mode,
            'kind' => $mode !== self::MODE_NONE && $kind > 0 ? $kind : null,
        ];
    }

    /** Režim z uložené hodnoty; prázdná nebo neznámá = výchozí. */
    public static function mode(mixed $value): string
    {
        $mode = trim((string) ($value ?? ''));
        return in_array($mode, self::MODES, true) ? $mode : self::MODE_DEFAULT;
    }

    /**
     * Druh původního dokladu opravného dokladu; null = hlavička opravným
     * dokladem s odkazem není, nebo původní doklad druh nemá.
     *
     * @param array<string, mixed> $head sloupce hlavičky
     */
    public static function ofCorrectedDoc(?DataSourceConnection $db, array $head): ?int
    {
        $correctedId = (int) ($head['corrected_doc'] ?? 0);
        if ($db === null || $correctedId <= 0 || empty($head['corrective'])) {
            return null;
        }
        $row = $db->fetchRow('SELECT `doc_kind` FROM `docs_core_heads` WHERE `id` = %i', $correctedId);
        $kind = is_array($row) ? (int) ($row['doc_kind'] ?? 0) : 0;
        return $kind > 0 ? $kind : null;
    }

    /**
     * Výchozí druh nového dokladu (U2, U4): druh původního dokladu, jinak
     * výchozí druh řady; null = bez druhu.
     *
     * @param array<string, mixed> $head sloupce hlavičky
     */
    public static function defaultFor(?DataSourceConnection $db, array $head): ?int
    {
        return self::ofCorrectedDoc($db, $head)
            ?? (self::ofSeries($db, (int) ($head['number_series'] ?? 0))['kind'] ?? null);
    }
}
