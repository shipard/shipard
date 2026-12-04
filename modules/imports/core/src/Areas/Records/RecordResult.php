<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Records;

/**
 * Výsledek jednoho záznamu z běhu Převést nebo Zkontrolovat (#185 D117) —
 * to, co {@see RecordStore} zapíše do `imports_core_records`.
 *
 * Nález i poznámka mají tvar `{code, path, message}`: nález drží oblast
 * mimo hotovo, poznámka ne (číslo mimo vzorec řady, varování aplikátoru).
 */
final readonly class RecordResult
{
    /** Nejvýš tolik nálezů a poznámek se u záznamu ukládá. */
    public const ENTRIES_MAX = 20;

    public const KEY_MAX_LENGTH = 60;
    public const GROUP_MAX_LENGTH = 40;
    public const LABEL_MAX_LENGTH = 100;

    /** @var list<array{code: string, path: string, message: string}> */
    public array $findings;

    /** @var list<array{code: string, path: string, message: string}> */
    public array $notes;

    /**
     * @param string $key klíč záznamu ve zdroji
     * @param string $group skupina záznamů konektoru
     * @param string $label popis pro člověka (u dokladu číslo)
     * @param string|null $date datum záznamu `YYYY-MM-DD`
     * @param int|null $targetId id záznamu v cíli — jen u stavu s protějškem
     * @param string|null $fingerprint otisk vyhodnoceného pokynu
     * @param list<array<string, mixed>> $findings nálezy `{code, path?, message?}`
     * @param list<array<string, mixed>> $notes poznámky `{code, path?, message?}`
     */
    public function __construct(
        public string $key,
        public string $group,
        public string $label,
        public ?string $date,
        public RecordState $state,
        public ?int $targetId = null,
        public ?string $fingerprint = null,
        array $findings = [],
        array $notes = [],
    ) {
        if ($key === '' || strlen($key) > self::KEY_MAX_LENGTH) {
            throw new \InvalidArgumentException('Record result: the key must have 1–' . self::KEY_MAX_LENGTH . ' characters');
        }
        if ($targetId !== null && !$state->hasTarget()) {
            throw new \InvalidArgumentException("Record result {$key}: state {$state->value} has no record in the data source");
        }
        if ($targetId === null && $state->hasTarget()) {
            throw new \InvalidArgumentException("Record result {$key}: state {$state->value} needs the record in the data source");
        }
        $this->findings = self::entries($findings);
        $this->notes = self::entries($notes);
    }

    /** Jeden nález nebo poznámka v ukládaném tvaru. */
    public static function entry(string $code, string $message, string $path = ''): array
    {
        return ['code' => $code, 'path' => $path, 'message' => $message];
    }

    public function withState(RecordState $state, ?int $targetId = null): self
    {
        return new self($this->key, $this->group, $this->label, $this->date, $state, $targetId, $this->fingerprint, $this->findings, $this->notes);
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @return list<array{code: string, path: string, message: string}>
     */
    private static function entries(array $entries): array
    {
        $clean = [];
        foreach (array_slice(array_values($entries), 0, self::ENTRIES_MAX) as $entry) {
            if (!is_array($entry) || !is_string($entry['code'] ?? null) || $entry['code'] === '') {
                continue;
            }
            $clean[] = [
                'code' => $entry['code'],
                'path' => is_string($entry['path'] ?? null) ? $entry['path'] : '',
                'message' => is_string($entry['message'] ?? null) ? $entry['message'] : '',
            ];
        }
        return $clean;
    }
}
