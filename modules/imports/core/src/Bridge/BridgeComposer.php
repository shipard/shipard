<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Bridge;

use Shipard\Core\Reports\ReportMessageSeverity;
use Shipard\Core\Reports\ReportRow;
use Shipard\Core\Reports\ReportRowKind;
use Shipard\Module\Imports\Core\Connector\AccountTurnover;
use Shipard\Module\Imports\Core\Maps\EntryAction;
use Shipard\Module\Imports\Core\Maps\EntryState;

/**
 * Převodní můstek účtů jednoho zdroje převodu (#185 D8, D23, D43): obraty
 * starých účtů seskupené podle **nového** účtu, na který je mapa posílá,
 * a kontroly, že nic nezmizelo. Čistá funkce — nečte databázi ani snímek,
 * dostává obraty z konektoru, položky mapy účtů a názvy cílů.
 *
 * Kam obrat patří, říká položka mapy:
 * - `map` → účet z `target_ref`,
 * - `create` → přirozený klíč z `create_values` (pod ním se účet založí),
 * - `skip` → skupina „Nepřevádí se“,
 * - bez položky, bez akce nebo bez cíle → skupina „Nezmapováno“.
 *
 * Řádky: mezisoučet nového účtu (úroveň 1) a pod ním staré účty (úroveň 2),
 * na konci skupiny „Nepřevádí se“ a „Nezmapováno“ a celkem. Kontroly se
 * počítají vždy z úplných obratů; zobrazení `issues` jen skrývá schválené
 * řádky a celkem pak sčítá, co je vidět.
 */
final class BridgeComposer
{
    public const string SHOW_ALL = 'all';
    public const string SHOW_ISSUES = 'issues';

    /** Viewer položek map — cíl odkazu z řádku starého účtu. */
    public const string ENTRIES_VIEWER = 'imports.core.mapEntries';

    public const string CODE_UNMAPPED = 'imports.bridge.unmapped';
    public const string CODE_SKIPPED = 'imports.bridge.skippedWithTurnover';
    public const string CODE_UNBALANCED = 'imports.bridge.unbalanced';
    public const string CODE_TARGET_MISSING = 'imports.bridge.targetMissing';

    private const string GROUP_SKIP = 'skip';
    private const string GROUP_UNMAPPED = 'unmapped';

    /** Tolerance porovnání součtů — haléřové zaokrouhlení součtů v databázi. */
    private const float EPSILON = 0.005;

    public function __construct(private readonly BridgeTexts $texts = new BridgeTexts())
    {
    }

    /**
     * @param string $source kód zdroje převodu — část identity řádků
     * @param iterable<AccountTurnover> $turnovers obraty účtů zdroje v období
     * @param array<string, array<string, mixed>> $entries položky mapy účtů podle klíče ve zdroji
     * @param ?string $keyColumn sloupec přirozeného klíče cílové tabulky (pro `create`)
     * @param array<string, string> $targetNames klíč cíle → název záznamu, který ve zdroji dat existuje
     * @param ?string $totalLabel popisek řádku celkem; null = výchozí „Celkem“
     */
    public function compose(
        string $source,
        iterable $turnovers,
        array $entries,
        ?string $keyColumn,
        array $targetNames,
        string $show = self::SHOW_ALL,
        ?string $totalLabel = null,
    ): BridgeSection {
        /** @var array<string, array{label: string, account: ?string, lines: list<array<string, mixed>>}> $targets */
        $targets = [];
        $special = [self::GROUP_SKIP => [], self::GROUP_UNMAPPED => []];
        $all = ['md' => 0.0, 'd' => 0.0];
        $missing = [];

        foreach ($turnovers as $turnover) {
            $all['md'] += $turnover->debit;
            $all['d'] += $turnover->credit;

            $entry = $entries[$turnover->key] ?? null;
            $state = EntryState::tryFrom((string) ($entry['state'] ?? '')) ?? EntryState::Unmapped;
            $action = $entry === null || $state === EntryState::Unmapped
                ? null
                : EntryAction::tryFrom((string) ($entry['action'] ?? ''));

            $line = [
                'key' => $turnover->key,
                'label' => $this->sourceLabel($turnover->key, $entry),
                'md' => $turnover->debit,
                'd' => $turnover->credit,
                'state' => $this->texts->state($state->value),
                'proposedBy' => $this->texts->proposer(isset($entry['proposed_by']) ? (string) $entry['proposed_by'] : null),
                'entryId' => $entry !== null && isset($entry['id']) ? (int) $entry['id'] : null,
                // Schválený převod na cíl je hotový; všechno ostatní je k řešení.
                'issue' => true,
            ];

            $target = match ($action) {
                EntryAction::Map => $this->refKey($entry['target_ref'] ?? null),
                EntryAction::Create => $this->createKey($entry['create_values'] ?? null, $keyColumn),
                default => null,
            };
            if ($action === EntryAction::Skip) {
                $special[self::GROUP_SKIP][] = $line;
                continue;
            }
            if ($target === null) {
                $special[self::GROUP_UNMAPPED][] = $line;
                continue;
            }

            $line['issue'] = $state !== EntryState::Approved;
            if (!isset($targets[$target])) {
                $targets[$target] = ['label' => '', 'account' => $target, 'lines' => []];
            }

            if (isset($targetNames[$target])) {
                $targets[$target]['label'] = $targetNames[$target];
            } elseif ($action === EntryAction::Create) {
                // Název účtu, který se teprve založí; převod na neexistující cíl ho nepřepíše.
                $targets[$target]['label'] = $this->texts->t('bridge.target.create', '{name} (will be created)', [
                    'name' => $this->createName($entry['create_values'] ?? null, $line['label']),
                ]);
            } else {
                // Schválený převod na cíl, který ve zdroji dat není, hotový není.
                $missing[$turnover->key] = true;
                $line['issue'] = true;
                if ($targets[$target]['label'] === '') {
                    $targets[$target]['label'] = $this->texts->t('bridge.target.missing', 'Target not found in the data source');
                }
            }
            $targets[$target]['lines'][] = $line;
        }

        ksort($targets, SORT_STRING);
        $groups = [];
        foreach ($targets as $key => $group) {
            $groups[] = ['id' => 'target:' . $key] + $group;
        }
        $groups[] = [
            'id' => self::GROUP_SKIP,
            'label' => $this->texts->t('bridge.group.skip', 'Not converted'),
            'account' => null,
            'lines' => $special[self::GROUP_SKIP],
        ];
        $groups[] = [
            'id' => self::GROUP_UNMAPPED,
            'label' => $this->texts->t('bridge.group.unmapped', 'Unmapped'),
            'account' => null,
            'lines' => $special[self::GROUP_UNMAPPED],
        ];

        $rows = [];
        $notes = [];
        $shown = ['md' => 0.0, 'd' => 0.0];
        $groupRow = [];
        foreach ($groups as $group) {
            $lines = $show === self::SHOW_ISSUES
                ? array_values(array_filter($group['lines'], static fn (array $line): bool => $line['issue']))
                : $group['lines'];
            if ($lines === []) {
                continue;
            }
            usort($lines, static fn (array $a, array $b): int => strcmp((string) $a['key'], (string) $b['key']));

            $sum = ['md' => 0.0, 'd' => 0.0];
            foreach ($lines as $line) {
                $sum['md'] += $line['md'];
                $sum['d'] += $line['d'];
            }
            $shown['md'] += $sum['md'];
            $shown['d'] += $sum['d'];

            $groupRow[$group['id']] = count($rows);
            $rows[] = new ReportRow(
                ReportRowKind::Subtotal,
                1,
                $group['account'],
                $group['label'],
                ['turnover' => self::cell($sum['md'], $sum['d'])],
                'group:' . $source . ':' . $group['id'],
            );
            foreach ($lines as $line) {
                $rows[] = new ReportRow(
                    ReportRowKind::Detail,
                    2,
                    (string) $line['key'],
                    (string) $line['label'],
                    [
                        'turnover' => self::cell($line['md'], $line['d']),
                        'state' => (string) $line['state'],
                        'proposedBy' => (string) $line['proposedBy'],
                    ],
                    'entry:' . $source . ':' . $line['key'],
                    $line['entryId'] === null ? null : [
                        'kind' => 'open_viewer',
                        'target' => ['viewerId' => self::ENTRIES_VIEWER, 'recordId' => $line['entryId']],
                    ],
                );
            }
        }

        $totalRow = null;
        if ($rows !== []) {
            $totalRow = count($rows);
            $rows[] = new ReportRow(
                ReportRowKind::Total,
                0,
                null,
                $totalLabel ?? $this->texts->t('bridge.total', 'Total'),
                ['turnover' => self::cell($shown['md'], $shown['d'])],
                'total:' . $source,
            );
        }

        foreach ([
            self::GROUP_UNMAPPED => [self::CODE_UNMAPPED, 'bridge.msg.unmapped', 'Unmapped accounts with a turnover: {count} (debit {debit}, credit {credit}).'],
            self::GROUP_SKIP => [self::CODE_SKIPPED, 'bridge.msg.skipped', 'Accounts marked as not converted have a turnover in the period: {count} (debit {debit}, credit {credit}). An account with a turnover should be converted — check the map.'],
        ] as $groupId => [$code, $key, $fallback]) {
            $lines = array_values(array_filter($special[$groupId], static fn (array $line): bool => self::hasTurnover($line['md'], $line['d'])));
            if ($lines === []) {
                continue;
            }
            $notes[] = [
                'severity' => ReportMessageSeverity::Warning,
                'code' => $code,
                'text' => $this->texts->t($key, $fallback, [
                    'count' => count($lines),
                    'debit' => $this->texts->money(array_sum(array_column($lines, 'md'))),
                    'credit' => $this->texts->money(array_sum(array_column($lines, 'd'))),
                ]),
                'row' => $groupRow[$groupId] ?? null,
            ];
        }
        if ($missing !== []) {
            $notes[] = [
                'severity' => ReportMessageSeverity::Warning,
                'code' => self::CODE_TARGET_MISSING,
                'text' => $this->texts->t(
                    'bridge.msg.targetMissing',
                    'Accounts mapped to a target that is not in the data source: {count}.',
                    ['count' => count($missing)],
                ),
                'row' => null,
            ];
        }
        if (abs($all['md'] - $all['d']) >= self::EPSILON) {
            $notes[] = [
                'severity' => ReportMessageSeverity::Warning,
                'code' => self::CODE_UNBALANCED,
                'text' => $this->texts->t(
                    'bridge.msg.unbalanced',
                    'Debit and credit turnovers of the source differ in the period: debit {debit}, credit {credit}, difference {difference}.',
                    [
                        'debit' => $this->texts->money($all['md']),
                        'credit' => $this->texts->money($all['d']),
                        'difference' => $this->texts->money($all['md'] - $all['d']),
                    ],
                ),
                // V zobrazení `issues` řádek celkem úplné obraty nenese.
                'row' => $show === self::SHOW_ALL ? $totalRow : null,
            ];
        }

        return new BridgeSection($rows, $notes);
    }

    /** @return array{md: float, d: float, balance: float} */
    private static function cell(float $debit, float $credit): array
    {
        return ['md' => round($debit, 2), 'd' => round($credit, 2), 'balance' => round($debit - $credit, 2)];
    }

    private static function hasTurnover(float $debit, float $credit): bool
    {
        return abs($debit) >= self::EPSILON || abs($credit) >= self::EPSILON;
    }

    /** Klíč cíle z reference `@klíč`; cokoli jiného cíl není. */
    private function refKey(mixed $ref): ?string
    {
        return is_string($ref) && strlen($ref) > 1 && $ref[0] === '@' ? substr($ref, 1) : null;
    }

    private function createKey(mixed $values, ?string $keyColumn): ?string
    {
        if (!is_array($values) || $keyColumn === null) {
            return null;
        }
        $key = trim((string) ($values[$keyColumn] ?? ''));
        return $key === '' ? null : $key;
    }

    private function createName(mixed $values, string $fallback): string
    {
        $name = is_array($values) ? trim((string) ($values['name'] ?? '')) : '';
        return $name !== '' ? $name : $fallback;
    }

    /**
     * Název starého účtu. Popis ze zdroje bývá `číslo — název`; číslo má
     * řádek ve vlastním sloupci, takže se z názvu vypouští.
     *
     * @param array<string, mixed>|null $entry
     */
    private function sourceLabel(string $key, ?array $entry): string
    {
        if ($entry === null) {
            return $this->texts->t('bridge.entry.missing', 'Not in the account map');
        }
        $label = trim((string) ($entry['source_label'] ?? ''));
        foreach ([' — ', ' - ', ' '] as $separator) {
            if (str_starts_with($label, $key . $separator)) {
                $label = trim(substr($label, strlen($key . $separator)));
                break;
            }
        }
        return $label !== '' && $label !== $key ? $label : '';
    }
}
