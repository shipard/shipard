<?php

declare(strict_types=1);

namespace Shipard\Core\DataSource;

use Shipard\Core\Config\DataSourceState;
use Shipard\Core\Config\OperatingMode;
use Shipard\Core\Config\ProvisioningMode;
use Shipard\Core\Mail\MailSafetyConfig;

/**
 * Plán přechodu zdroje dat do ostrého provozu (#56 D13, U11) — spočítaný
 * nad živým zdrojem dat, nic nezměněno ({@see GoLive::plan()}). Volající ho
 * vypíše, nechá potvrdit a vrátí službě; ta pod zámkem spočítá nový
 * a porovná je ({@see fingerprint()}).
 */
final readonly class GoLivePlan
{
    /** Zkušební nebo převodní zdroj dat přejde do ostrého provozu. */
    public const string TRANSITION = 'transition';
    /** Ostrý zdroj dat s údržbou od přerušeného přechodu — zbývá `ds-upgrade`, cron a konec údržby (U17). */
    public const string RESUME = 'resume';
    /** Ostrý zdroj dat, není co dělat. */
    public const string NOTHING = 'nothing';

    /**
     * @param ?GoLiveData $data co bude s daty; `null` u přechodu = volba chybí ({@see $needsDataChoice})
     * @param ?string $heldDataset ukázková sada, kterou zdroj dat drží
     * @param ?ResetPlan $reset plán resetu, když data zmizí
     * @param ?int $resetRows přibližný počet řádků, které reset smaže
     * @param ProvisioningMode $provisioningAfter jak s výchozími daty naloží `ds-upgrade` po přechodu
     * @param bool $ownMaintenance údržba zdroje dat je od přerušeného přechodu
     * @param MailSafetyConfig $mailSafetyAfter pojistka pošty, která bude platit po přechodu
     * @param list<GoLiveFinding> $findings stav zdroje dat a nálezy handlerů modulů
     */
    public function __construct(
        public string $action,
        public OperatingMode $from,
        public bool $production,
        public ?GoLiveData $data,
        public bool $needsDataChoice,
        public ?string $heldDataset,
        public ?ResetPlan $reset,
        public ?int $resetRows,
        public ProvisioningMode $provisioningAfter,
        public DataSourceState $state,
        public bool $ownMaintenance,
        public MailSafetyConfig $mailSafetyAfter,
        public array $findings = [],
    ) {
    }

    public function hasBlock(): bool
    {
        return GoLiveHandlers::hasBlock($this->findings);
    }

    /** Plán jde provést: je co dělat, data jsou rozhodnutá a nic neblokuje. */
    public function isExecutable(): bool
    {
        return $this->action !== self::NOTHING && !$this->needsDataChoice && !$this->hasBlock();
    }

    /**
     * Po přechodu bude poštu dál zadržovat nebo přesměrovávat **vlastní
     * sekce zdroje dat** — ostrý zdroj dat by neposílal skutečným příjemcům,
     * dokud ji správce neodebere (`shpd-ds ds-mail-safety unset`).
     */
    public function dataSourceHoldsMailAfter(): bool
    {
        return $this->mailSafetyAfter->isActive()
            && $this->mailSafetyAfter->scope === MailSafetyConfig::SCOPE_DATA_SOURCE;
    }

    /** Přechod zapne periodické úlohy, které jsou teď vypnuté. */
    public function turnsCronOn(): bool
    {
        return $this->action !== self::NOTHING && !$this->state->isCronEnabled();
    }

    /**
     * Otisk toho, co uživatel potvrdil: co se stane, odkud, s jakými daty
     * a v jakém stavu zdroj dat je. Počty v nálezech do něj nepatří — fronta
     * se mezi plánem a zámkem smí pohnout; nové bloky hlídá služba zvlášť.
     */
    public function fingerprint(): string
    {
        return hash('sha256', (string) json_encode([
            $this->action,
            $this->from->value,
            $this->production,
            $this->data?->value,
            $this->heldDataset,
            $this->state->getState(),
            $this->state->getMaintenanceReason(),
            $this->ownMaintenance,
            $this->state->isCorrupted(),
        ]));
    }
}
