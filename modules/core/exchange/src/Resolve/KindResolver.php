<?php

declare(strict_types=1);

namespace Shipard\Module\Core\Exchange\Resolve;

use Dibi\Connection;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\RecordCode;
use Shipard\Module\Economy\Items\ItemKindCodeGenerator;
use Shipard\Module\Economy\Items\ItemKinds;

/**
 * Resolves a canonical `kind` sub-object to an `economy_items_kinds.id`.
 *
 * Per docs/exchange-format-items.md §5.1, the strategy priority is:
 *
 *   1. `kind.code` exact match — first in `economy_items_kinds.code` (the
 *      natural key of the kind, #185 D105; unique) → matched, matchedBy =
 *      "code"; then in `system_code` (backward compatibility — a system
 *      kind carries both with the same value) → matchedBy = "system_code".
 *
 *   2. `kind.name` exact match in `economy_items_kinds.name`
 *      → matched (1 hit) / ambiguous (n hits), matchedBy = "name".
 *
 *   3. `kind.name` filled + no match → canCreate with a payload ready
 *      for `ItemKindDocument::saveDocument`. The new kind gets `name`
 *      from the payload and `item_type` from `kind.itemType ?? 3`
 *      (Other) as a safe default, and `code` from `kind.code` when no kind
 *      holds that code in any state — a round trip keeps the code of a
 *      custom kind; a taken or malformed code is left to the generator
 *      of `ItemKindDocument`. **Note:** canCreate fires before
 *      itemTypeFallback because explicit `kind.name` is a stronger
 *      signal — the caller named a specific kind; we'd rather create
 *      it than silently fall through to a generic seeded kind.
 *
 *   4. Fallback per `kind.itemType` — the default kind of the item type
 *      ({@see ItemKinds::defaultFor()}, #185 D108: the live system kind of
 *      the type, otherwise the live kind of the type with the lowest id)
 *      → matched, matchedBy = "itemTypeFallback". ItemFlowResolver wraps
 *      this result with a `kind_inferred_from_itemType` warning so the
 *      user sees that the kind was guessed. Only reachable when
 *      `kind.name` is empty (otherwise step 3 wins).
 *
 *   5. No hints at all → notFound. ItemApplier rejects with a
 *      `kind_unresolved` validation issue.
 *
 * Kind-table probes take live kinds only ({@see ItemKinds::LIVE_STATES}) —
 * archived (70) and deleted (90) kinds are not matched.
 */
class KindResolver
{
    private const ACTIVE_STATES = ItemKinds::LIVE_STATES;
    private const AMBIGUOUS_LIMIT = 5;

    public function __construct(
        private readonly Connection $db,
    ) {}

    /**
     * @param array<string, mixed> $kind  `kind` sub-object from canonical.
     */
    public function resolve(array $kind): ResolveResult
    {
        $code = $this->normalize($kind['code'] ?? null);
        $name = $this->normalize($kind['name'] ?? null);
        $itemType = $this->intOrNull($kind['itemType'] ?? null);

        // Strategy 1 — code exact match: `code` first, then `system_code`.
        $holders = $code !== null ? $this->fetchCodeHolders($code) : [];
        foreach ([true, false] as $byCode) {
            foreach ($holders as $holder) {
                if ($holder['live'] && $holder['byCode'] === $byCode) {
                    return ResolveResult::matched($holder['id'], $byCode ? 'code' : 'system_code');
                }
            }
        }

        // Strategy 2 — name exact match (may be ambiguous).
        if ($name !== null) {
            $rows = $this->fetchByName($name);
            if (count($rows) === 1) {
                return ResolveResult::matched((int) $rows[0]['id'], 'name');
            }
            if (count($rows) > 1) {
                return ResolveResult::ambiguous($rows);
            }
            // Strategy 3 — name filled + miss → canCreate. Wins over
            // itemTypeFallback so explicit `kind.name` is respected.
            return ResolveResult::canCreate($this->buildCreatePayload(
                $name,
                $itemType,
                $holders === [] ? $code : null,
            ));
        }

        // Strategy 4 — itemType fallback to the default kind of the type.
        // Only reachable when `kind.name` is empty.
        if ($itemType !== null) {
            $kindId = (new ItemKinds(new DataSourceConnection($this->db)))->defaultFor($itemType);
            if ($kindId !== null) {
                return ResolveResult::matched($kindId, 'itemTypeFallback');
            }
        }

        // No usable hint, no fallback hit.
        return ResolveResult::notFound();
    }

    /**
     * Kinds holding the code — as their `code` or `system_code`, **in any
     * state**: a live one is the match of strategy 1, any one (archived,
     * deleted) means a new kind can't take the code (the unique index
     * covers all rows). One query for both questions. The database
     * compares (column collation is case-insensitive).
     *
     * @return list<array{id: int, live: bool, byCode: bool}>
     */
    private function fetchCodeHolders(string $code): array
    {
        $rows = $this->db->fetchAll(
            'SELECT [id], [code], [docState] FROM [economy_items_kinds]
             WHERE [code] = %s OR [system_code] = %s
             ORDER BY [id]',
            $code,
            $code,
        );
        $key = mb_strtolower($code);
        $out = [];
        foreach ($rows as $row) {
            $arr = $row instanceof \Dibi\Row ? $row->toArray() : (array) $row;
            $out[] = [
                'id'     => (int) $arr['id'],
                'live'   => in_array((int) ($arr['docState'] ?? 0), self::ACTIVE_STATES, true),
                'byCode' => mb_strtolower(trim((string) ($arr['code'] ?? ''))) === $key,
            ];
        }
        return $out;
    }

    /**
     * @return array<int, array{id: int, name: string, item_type: int, system_code: ?string}>
     */
    private function fetchByName(string $name): array
    {
        $rows = $this->db->fetchAll(
            'SELECT [id], [name], [item_type], [system_code] FROM [economy_items_kinds]
             WHERE [name] = %s AND [docState] IN (%i, %i, %i)
             LIMIT %i',
            $name,
            self::ACTIVE_STATES[0], self::ACTIVE_STATES[1], self::ACTIVE_STATES[2],
            self::AMBIGUOUS_LIMIT,
        );
        $out = [];
        foreach ($rows as $row) {
            $arr = $row instanceof \Dibi\Row ? $row->toArray() : (array) $row;
            $out[] = [
                'id'          => (int) $arr['id'],
                'name'        => (string) ($arr['name'] ?? ''),
                'item_type'   => (int) ($arr['item_type'] ?? 3),
                'system_code' => $arr['system_code'] !== null ? (string) $arr['system_code'] : null,
            ];
        }
        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildCreatePayload(string $name, ?int $itemType, ?string $freeCode = null): array
    {
        $payload = [
            'name'         => $name,
            'item_type'    => $itemType ?? 3,
            'docState'     => 40,
            'docStateMain' => 2,
        ];
        // Kód, který by dokument druhu odmítl, se neposílá — druh pak dostane
        // kód z názvu jako dřív.
        if (
            $freeCode !== null
            && RecordCode::isValid($freeCode)
            && strlen($freeCode) <= ItemKindCodeGenerator::MAX_LENGTH
        ) {
            $payload['code'] = $freeCode;
        }
        return $payload;
    }

    private function normalize(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim($value);
        return $trimmed === '' ? null : $trimmed;
    }

    private function intOrNull(mixed $value): ?int
    {
        if (is_int($value)) return $value;
        if (is_string($value) && ctype_digit($value)) return (int) $value;
        return null;
    }
}
