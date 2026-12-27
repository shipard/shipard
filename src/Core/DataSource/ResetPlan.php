<?php

declare(strict_types=1);

namespace Shipard\Core\DataSource;

/**
 * Co reset zdroje dat udělá — spočítané nad živou databází, ještě nic
 * nezměněno ({@see DataSourceReset::plan()}).
 */
final readonly class ResetPlan
{
    /**
     * @param list<string> $keep existující tabulky, které reset zachová (`keepOnReset` + `--keep`)
     * @param list<string> $drop existující tabulky, které reset smaže
     * @param array<string, string> $clearSettings klíč nastavení → tabulka, na jejíž řádek ukazuje (`clearSettingsOnReset`)
     * @param bool $cleansAttachments maže se tabulka příloh — vyčistí se i `att/` a `cache/thumbnails/`
     * @param list<string> $companySettings klíče nastavení firmy, které reset smaže — jen na výslovnou volbu
     *        ({@see DataSourceReset::plan()}), jinak prázdné
     */
    public function __construct(
        public array $keep,
        public array $drop,
        public array $clearSettings,
        public bool $cleansAttachments,
        public array $companySettings = [],
    ) {
    }

    /** Není co mazat — schéma i tak dorovná `ds-upgrade`. */
    public function isEmpty(): bool
    {
        return $this->drop === [] && $this->companySettings === [];
    }
}
