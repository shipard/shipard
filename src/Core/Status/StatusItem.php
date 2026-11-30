<?php

declare(strict_types=1);

namespace Shipard\Core\Status;

/**
 * Jedna položka stavového řádku (#128 D1, D5, D6): štítek s ikonou a krátkým
 * textem, plné vysvětlení a akce v bublině.
 *
 * `label` a `text` jsou už v jazyce uživatele (U1) — klient je kreslí, jak
 * přišly. `group` říká, kam v řádku položka patří; skupina `device` je
 * vyhrazená položkám z klienta (most, připojení) a server ji odmítne.
 * `actions` jsou navigační akce karet feedu (U3, docs/alerts.md §9); jejich
 * tvar hlídá {@see StatusItemCollector}, který neplatnou akci vynechá.
 */
final readonly class StatusItem
{
    public const GROUP_ENVIRONMENT = 'environment';
    public const GROUP_DATA_SOURCE = 'dataSource';
    public const GROUP_MODULE      = 'module';
    public const GROUP_JOBS        = 'jobs';

    /** Skupiny, které smí poslat server; `device` skládá klient (D7). */
    public const GROUPS = [
        self::GROUP_ENVIRONMENT, self::GROUP_DATA_SOURCE, self::GROUP_MODULE, self::GROUP_JOBS,
    ];

    public const TONE_INFO    = 'info';
    public const TONE_WARNING = 'warning';
    public const TONE_DANGER  = 'danger';

    public const TONES = [self::TONE_INFO, self::TONE_WARNING, self::TONE_DANGER];

    public const ORDER_DEFAULT = 1000;

    /**
     * @param string $id unikátní id s prefixem modulu (`core.readOnly`)
     * @param string $icon jméno ikony z `iconMap` frontendu
     * @param list<mixed> $actions akce `{id, label, kind, target}` (U3)
     * @param ?array{done: int, total: int} $progress průběh úlohy na pozadí
     */
    public function __construct(
        public string $id,
        public string $group,
        public string $tone,
        public string $icon,
        public string $label,
        public string $text,
        public int $order = self::ORDER_DEFAULT,
        public array $actions = [],
        public ?array $progress = null,
    ) {
        if (preg_match('/^[a-z][a-zA-Z0-9_]*(\.[a-zA-Z0-9_]+)+$/', $id) !== 1) {
            throw new \InvalidArgumentException(
                "Status item id '{$id}' must be an identifier with a module prefix",
            );
        }
        if (!in_array($group, self::GROUPS, true)) {
            throw new \InvalidArgumentException(
                "Status item '{$id}': group '{$group}' is not one of " . implode(', ', self::GROUPS)
                . ' (device items come from the client)',
            );
        }
        if (!in_array($tone, self::TONES, true)) {
            throw new \InvalidArgumentException(
                "Status item '{$id}': tone '{$tone}' is not one of " . implode(', ', self::TONES),
            );
        }
        if (preg_match('/^[a-z][a-z0-9-]*$/', $icon) !== 1) {
            throw new \InvalidArgumentException("Status item '{$id}': icon must be an icon name");
        }
        if (trim($label) === '' || trim($text) === '') {
            throw new \InvalidArgumentException("Status item '{$id}': label and text are required");
        }
        if (!array_is_list($actions)) {
            throw new \InvalidArgumentException("Status item '{$id}': actions must be a list");
        }
        if ($progress !== null) {
            $done  = $progress['done'] ?? null;
            $total = $progress['total'] ?? null;
            if (!is_int($done) || !is_int($total) || $done < 0 || $total < $done) {
                throw new \InvalidArgumentException(
                    "Status item '{$id}': progress must be {done, total} with 0 <= done <= total",
                );
            }
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id'       => $this->id,
            'group'    => $this->group,
            'tone'     => $this->tone,
            'icon'     => $this->icon,
            'label'    => $this->label,
            'text'     => $this->text,
            'order'    => $this->order,
            'actions'  => $this->actions,
            'progress' => $this->progress === null
                ? null
                : ['done' => $this->progress['done'], 'total' => $this->progress['total']],
        ];
    }
}
