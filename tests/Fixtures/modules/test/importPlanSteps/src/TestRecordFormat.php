<?php

declare(strict_types=1);

namespace Shipard\Module\Test\ImportPlanSteps;

use Shipard\Module\Core\Exchange\Records\RecordFormat;
use Shipard\Module\Core\Exchange\Records\RecordFormatContext;
use Shipard\Module\Core\Exchange\Records\RecordOutcome;

/**
 * Formát záznamů fixturního modulu (`shpd.test.record.v1`, #185 D126) —
 * „ukládá“ do paměti procesu, aby test viděl, že převod záznamů sáhl po
 * formátu z registru modulů a co mu předal. Zná jen rozhraní z
 * `core.exchange`; převodník nejmenuje.
 *
 * Pokyn: `{name, source: {kind, ref}}`; `name` = `!` formát odmítne.
 */
final class TestRecordFormat implements RecordFormat
{
    public const FORMAT = 'shpd.test.record.v1';

    /** @var array<string, array{id: int, payload: array<string, mixed>}> klíč záznamu ve zdroji → uložený pokyn */
    public static array $saved = [];
    /** @var list<RecordFormatContext> zapojení, se kterým formát vznikl */
    public static array $contexts = [];
    public static int $released = 0;

    public function __construct(RecordFormatContext $context)
    {
        self::$contexts[] = $context;
    }

    public static function reset(): void
    {
        self::$saved = [];
        self::$contexts = [];
        self::$released = 0;
    }

    public function existing(string $lineageKind): array
    {
        $existing = [];
        foreach (self::$saved as $key => $record) {
            if (($record['payload']['source']['kind'] ?? null) === $lineageKind) {
                $existing[$key] = ['id' => $record['id'], 'label' => (string) ($record['payload']['name'] ?? ''), 'date' => null];
            }
        }
        return $existing;
    }

    public function finish(array $payload): array
    {
        $payload['finished'] = true;
        return [$payload, []];
    }

    public function apply(array $payload): RecordOutcome
    {
        $refused = $this->check($payload);
        if (!$refused->passed()) {
            return $refused;
        }
        $key = (string) $payload['source']['ref'];
        $id = self::$saved[$key]['id'] ?? count(self::$saved) + 1;
        self::$saved[$key] = ['id' => $id, 'payload' => $payload];
        return new RecordOutcome($id);
    }

    public function check(array $payload): RecordOutcome
    {
        return ($payload['name'] ?? '') === '!'
            ? new RecordOutcome(null, [['code' => 'test.refused', 'path' => 'name', 'message' => 'The test format refuses this record.']])
            : new RecordOutcome();
    }

    public function release(): void
    {
        self::$released++;
    }
}
