<?php

declare(strict_types=1);

namespace Shipard\Core\DataSource;

/**
 * Jak přechod do ostrého provozu dopadl ({@see GoLive::execute()}) — stav,
 * krok, u kterého skončil, a co po něm ve zdroji dat platí. Věty pro
 * uživatele skládá volající.
 */
final readonly class GoLiveResult
{
    /** Zdroj dat je v ostrém provozu, cron běží, údržba skončila. */
    public const string DONE = 'done';
    /** Nebylo co dělat. */
    public const string NOTHING = 'nothing';
    /** Zámek zdroje dat drží jiný proces — nic se nezměnilo. */
    public const string BUSY = 'busy';
    /** Zdroj dat se od potvrzeného plánu změnil — nic se nezměnilo. */
    public const string CHANGED = 'changed';
    /** Blokující nález: z kontrol pod zámkem, nebo co zbylo starému režimu. */
    public const string BLOCKED = 'blocked';
    /** Krok selhal — viz `step`, `modeChanged` a `maintenanceOn`. */
    public const string FAILED = 'failed';

    /**
     * @param ?string $step krok, u kterého přechod skončil (`GoLive::STEP_*`)
     * @param list<GoLiveFinding> $findings nálezy, které přechod zastavily
     * @param bool $modeChanged `main.json` už říká ostrý režim
     * @param bool $maintenanceOn zdroj dat zůstal v údržbě
     * @param bool $dataDeleted proběhl (nebo začal) reset dat
     * @param ?GoLivePlan $plan plán spočítaný pod zámkem
     */
    public function __construct(
        public string $status,
        public ?string $step = null,
        public array $findings = [],
        public ?string $error = null,
        public bool $modeChanged = false,
        public bool $maintenanceOn = false,
        public bool $dataDeleted = false,
        public ?GoLivePlan $plan = null,
    ) {
    }

    public function isDone(): bool
    {
        return $this->status === self::DONE;
    }
}
