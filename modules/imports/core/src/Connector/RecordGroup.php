<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

/**
 * Skupina záznamů zdroje v převáděném období (#185 D114, task
 * import-records U2) — u dokladů typicky typ dokladu. Nepřevoditelná
 * skupina („Nepřevádí se“: typ bez protějšku, smazané doklady) nese důvod
 * a není nález.
 */
final readonly class RecordGroup
{
    public const ID_MAX_LENGTH = 40;
    public const REASON_MAX_LENGTH = 250;

    /**
     * @param string $id stabilní id skupiny — nese ho i {@see SourceRecord::$group}
     * @param string $name název anglicky (záložní)
     * @param array<string, string> $names název podle jazyka (`cs`, `en`)
     * @param int $count počet záznamů skupiny v období
     * @param bool $convertible záznamy skupiny se převádějí
     * @param string|null $reason věta pro člověka, proč se skupina nepřevádí;
     *        u převoditelné skupiny `null`
     */
    public function __construct(
        public string $id,
        public string $name,
        public int $count,
        public array $names = [],
        public bool $convertible = true,
        public ?string $reason = null,
    ) {
        if ($id === '' || strlen($id) > self::ID_MAX_LENGTH) {
            throw new \InvalidArgumentException('Record group: id must have 1–' . self::ID_MAX_LENGTH . ' characters');
        }
        if ($name === '') {
            throw new \InvalidArgumentException("Record group '{$id}': name must not be empty");
        }
        if ($count < 0) {
            throw new \InvalidArgumentException("Record group '{$id}': count must not be negative");
        }
        if ($convertible && $reason !== null) {
            throw new \InvalidArgumentException("Record group '{$id}': only a group that is not converted has a reason");
        }
        if (!$convertible && ($reason === null || trim($reason) === '' || mb_strlen($reason) > self::REASON_MAX_LENGTH)) {
            throw new \InvalidArgumentException("Record group '{$id}': a group that is not converted needs a reason of at most " . self::REASON_MAX_LENGTH . ' characters');
        }
    }

    /** Název v jazyce uživatele: požadovaný → `en` → záložní. */
    public function nameIn(string $language): string
    {
        return $this->names[$language] ?? $this->names['en'] ?? $this->name;
    }
}
