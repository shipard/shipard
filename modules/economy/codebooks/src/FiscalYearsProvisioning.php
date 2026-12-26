<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Codebooks;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\ProvisioningMode;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Settings\SettingsStore;

/**
 * Smí se ve zdroji dat zakládat fiskální roky? Jediné místo podmínky —
 * čte ho `ds-upgrade`, průvodce nastavením i denní úloha
 * `fiscal-years-ensure`.
 *
 * Roky se nezakládají v režimu převodu (zakládá je převod), s vypnutým
 * zakládáním výchozích dat (dodá je import) a dokud není rozhodnutý první
 * měsíc fiskálního roku **a** domácí měna: měna je součástí zakládaného
 * záznamu, seedovat s odhadnutou by obcházelo pravidlo „absence klíče =
 * nerozhodnuto“ (docs/ds-setup.md D2, D6).
 */
final class FiscalYearsProvisioning
{
    public const string KEY_START_MONTH = 'economy.fiscalYearStartMonth';
    public const string KEY_HOME_CURRENCY = 'economy.homeCurrency';

    /** Důvody vynechání ({@see $skip}). */
    public const string SKIP_CONVERSION = 'conversion';
    public const string SKIP_PROVISIONING_DISABLED = 'provisioningDisabled';
    public const string SKIP_UNDECIDED = 'undecided';

    /**
     * @param self::SKIP_*|null $skip důvod vynechání; `null` = roky se zakládají
     * @param list<string> $missingKeys nerozhodnuté klíče nastavení (jen u `undecided`)
     */
    private function __construct(
        public readonly ?string $skip,
        public readonly array $missingKeys = [],
        public readonly ?int $startMonth = null,
        public readonly ?string $currency = null,
    ) {}

    public static function decide(ProvisioningMode $mode, SettingsStore $settings): self
    {
        if ($mode === ProvisioningMode::Conversion) {
            return new self(self::SKIP_CONVERSION);
        }
        if ($mode === ProvisioningMode::LegacyImport) {
            return new self(self::SKIP_PROVISIONING_DISABLED);
        }

        $startMonth = $settings->get(self::KEY_START_MONTH);
        $currency = $settings->get(self::KEY_HOME_CURRENCY);
        $missing = [];
        if ($startMonth === null) {
            $missing[] = self::KEY_START_MONTH;
        }
        if (!is_string($currency) || $currency === '') {
            $missing[] = self::KEY_HOME_CURRENCY;
        }
        if ($missing !== []) {
            return new self(self::SKIP_UNDECIDED, $missing);
        }

        return new self(null, [], (int) $startMonth, $currency);
    }

    public function allowed(): bool
    {
        return $this->skip === null;
    }

    /** Provisioner s rozhodnutými parametry — jen když se roky zakládat smí. */
    public function provisioner(DataSourceConnection $db, ConfigRuntime $config): FiscalYearsProvisioner
    {
        if ($this->skip !== null) {
            throw new \LogicException('Fiscal years are not provisioned here: ' . $this->skip);
        }
        return new FiscalYearsProvisioner($db, $config, $this->startMonth, $this->currency);
    }
}
