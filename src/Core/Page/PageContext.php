<?php

declare(strict_types=1);

namespace Shipard\Core\Page;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Feed\FeedTexts;
use Shipard\Core\Module\ModuleUiExtensions;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActions;
use Shipard\Core\Viewer\ChoiceCell;

/**
 * Kontext jednoho sestavení stránky modulu (#194 D1) — co třída stránky
 * dostane k dispozici: připojení, konfigurace v jazyce požadavku, definice
 * tabulek zdroje dat a přihlášený uživatel.
 */
final readonly class PageContext
{
    /**
     * @param string $pageId globální id stránky `<id modulu>.<id>`
     * @param array<string, TableDefinition> $tables definice tabulek zdroje dat
     *        (jediný zdroj pravdy o tom, které tabulky na něm existují)
     * @param ?ModuleUiExtensions $extensions rozšíření UI aktivních modulů — zdroj akcí záznamu
     */
    public function __construct(
        public string $pageId,
        public DataSourceConnection $db,
        public ?ConfigRuntime $config = null,
        public string $language = 'en',
        public array $tables = [],
        public ?DataSourceConfig $dsConfig = null,
        public ?int $userId = null,
        public bool $isAdmin = false,
        public ?ServerConfig $serverConfig = null,
        private ?ModuleUiExtensions $extensions = null,
        public bool $readOnly = false,
    ) {
    }

    public function hasTable(string $table): bool
    {
        return isset($this->tables[$table]);
    }

    /**
     * Akce záznamu z modulů (`recordActions`) dostupné uživateli stránky pro
     * daný záznam — tytéž položky, které dostává detail záznamu
     * (`RecordActions::forDetail()`: `{id, kind: "record_action", label,
     * variant, confirm, dialog, target}`). Stránka si z nich vybere podle
     * `id` a rozdá je kartám a položkám; nedostupná akce v seznamu není.
     *
     * @param array<string, mixed> $record holý řádek tabulky (stejný dostane `execute()`)
     * @return list<array<string, mixed>>
     */
    public function recordActions(string $table, array $record, int $recordId): array
    {
        if ($this->extensions === null) {
            return [];
        }

        return RecordActions::forDetail(
            $this->extensions,
            new RecordActionContext(
                $table,
                $this->db,
                $this->config,
                $this->dsConfig,
                $this->language,
                $this->tables[$table] ?? null,
                $this->userId,
                $this->isAdmin,
                $this->serverConfig,
            ),
            $record,
            $recordId,
        );
    }

    /**
     * Buňka bloku `table` s výběrem záznamu (#225 D9, {@see ChoiceCell}):
     * výběr zavolá akci záznamu `$actionId` nad řádkem `$table` s hodnotou
     * `{<$field>: <id>}`. Vrací `null`, když uživatel stránky výběr dostat
     * nesmí (zdroj dat jen ke čtení, akce není mezi akcemi aktivních modulů
     * nebo je jen pro správce) — stránka pak do buňky dá prostý text.
     *
     * @param array{table: string, filter?: array<string, scalar>, prefer?: array<string, scalar>} $lookup
     * @param array{primary: string, secondary?: ?string}|null $resolved popis vybraného záznamu
     * @return array{choice: array<string, mixed>}|null
     */
    public function choiceCell(
        string $table,
        int $recordId,
        string $actionId,
        string $field,
        array $lookup,
        ?int $value = null,
        ?array $resolved = null,
        ?string $placeholder = null,
    ): ?array {
        if (!ChoiceCell::offered($this->extensions, $table, $actionId, $this->isAdmin, $this->readOnly)) {
            return null;
        }

        return ChoiceCell::cell($actionId, $table, $recordId, $field, $lookup, $value, $resolved, $placeholder);
    }

    /**
     * Texty stránky z katalogu modulu — stejný mechanismus jako texty karet
     * feedu a bloků Přehledu firmy (ICU vzory, anglický fallback v PHP,
     * degradace bez compiled configu).
     */
    public function texts(string $cfgItemId): FeedTexts
    {
        return new FeedTexts($this->config, $cfgItemId, $this->language);
    }
}
