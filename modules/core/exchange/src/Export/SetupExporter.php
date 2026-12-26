<?php

declare(strict_types=1);

namespace Shipard\Module\Core\Exchange\Export;

use Dibi\Connection;
use Shipard\Core\Database\ColumnDefinition;
use Shipard\Core\Database\TableDefinition;
use Shipard\Module\Core\Exchange\Dataset\ExportedRecord;
use Shipard\Module\Core\Exchange\Dataset\SetupReferences;
use Shipard\Module\Core\Exchange\Dataset\ValueNormalizer as V;

/**
 * Sekce `setup/` sady — číselníky, které `ds-reset` + provisionery
 * neobnoví, ale sada na nich stojí (R1 v tasks/dataset-phase1.md):
 * nesystémové účty osnovy, vlastní bankovní účty, střediska (dimenze
 * dokladů, #110), registrace DPH, šanony spisovny, mailboxy, druhy
 * a číselné řady zakázek (#131 fáze 2b, D29), účetní skupiny, skupiny typů
 * a typy majetku (#131 fáze 2c, D39), vlastní daňové skupiny položek
 * a jejich řádky (#223 U32, U33), platební terminály a brány (#224 U5).
 *
 * Jeden soubor per tabulka (`shpd.dataset.setup.v1`), řádky s přirozeným
 * klíčem, bez interních id a auditních sloupců. Hodnoty se typují podle
 * `TableDefinition`, aby JSON nesl int/float/bool místo řetězců z MySQL.
 * FK sloupce nesou přirozený klíč cílové tabulky (`exchangeKey` v její
 * definici), pokud ho sada umí přeložit zpět (`SetupReferences`: účet
 * číslem, druh názvem, účet kódem, řada dokladů kódem — #166 D17);
 * ostatní se s varováním vynechají. Tabulky modulů, které na DS nejsou aktivní, se přeskočí.
 *
 * Tabulka s příznakem `afterRecords` se nahrává **druhým průchodem** — až
 * za osobami a položkami sady — a smí proto odkazovat i na osobu (číslem
 * osoby); ostatním tabulkám sekce zůstává osoba nepřenosná.
 */
final class SetupExporter
{
    public const FORMAT = 'shpd.dataset.setup.v1';

    /**
     * Pseudo-tabulka `settings`: rozhodovací parametry DS z `core_system_settings`
     * (`economy.accountChart`, `economy.fiscalYearStartMonth`, …). Bez nich
     * provisionery po resetu neseedují účtový rozvrh ani fiskální roky a
     * doklady ze sady by se nezaúčtovaly. Aplikují se **před** `ds-reset`.
     */
    public const SETTINGS_TABLE = 'settings';

    /** Prefixy / klíče nastavení, které sada nese (branding soubory ne). */
    public const SETTINGS_PREFIXES = ['economy.'];
    // app.icon / app.companyLogo odkazují na soubory v branding/ — nepřenosné.
    public const SETTINGS_KEYS = ['app.name', 'app.shortName', 'app.theme', 'app.shell'];
    /**
     * Nastavení s id číselné řady dokladů (#131 fáze 2c, D42): id na jiném
     * zdroji dat neplatí a hodnota přežije reset (`keepOnReset`), takže by
     * `AssetPostingSeriesProvisioner` řadu „Majetek“ nezaložil a nastavení by
     * mířilo na řadu vzniklou při seedu (pokladna). Sada je nenese; po resetu
     * je nastaví provisionery `ds-upgrade` (řada Majetek, zafixování řady pro
     * zaúčtování přiznání DPH). Seed je v sadě ignoruje.
     */
    public const SETTINGS_EXCLUDED = ['economy.assets.accountingSeries', 'economy.vat.filingAccountingSeries'];

    /**
     * Tabulky sekce setup. Klíč upsertu řádku souboru je přirozený klíč
     * z definice tabulky (`exchangeKey`, #166 D8); výslovný `key` má jen
     * tabulka, která `exchangeKey` nemá (nastavení) — čte se přes
     * {@see self::upsertKey()}.
     *
     * `where` = pevný filtr řádků (sloupec → int, nebo `null` = sloupec je
     * prázdný), jen pro tabulky, z nichž sada nese podmnožinu.
     *
     * `within` = podřízená tabulka (sloupec s odkazem → klíč sekce): sada
     * nese jen řádky těch nadřazených záznamů, které nese sekce nadřazené
     * tabulky — její filtr se nepíše podruhé ({@see self::rowConditions()}).
     *
     * `nullableKey` = sloupce klíče upsertu, u kterých je prázdná hodnota
     * platnou hodnotou klíče (řádek skupiny bez platnosti od, U33). Jinak
     * je řádek bez hodnoty klíče bez identity a nepřenáší se.
     *
     * `afterRecords` = soubor se nahrává druhým průchodem sekce, za osobami
     * a položkami ({@see self::isAfterRecords()}); jen taková tabulka smí
     * odkazovat na záznam sady (`SetupReferences::RECORD_TABLES`).
     *
     * `draftWithout` = odkazy, bez kterých záznam nesmí být potvrzený:
     * když odkazovaný záznam nemá přirozený klíč (osoba bez čísla), řádek
     * se přenese bez odkazu jako Koncept a export varuje.
     *
     * @var array<string, array{
     *     table: string, key?: list<string>, where?: array<string, int|null>,
     *     within?: array<string, string>, nullableKey?: list<string>,
     *     afterRecords?: bool, draftWithout?: list<string>
     * }>
     */
    public const TABLES = [
        'settings'          => ['table' => 'core_system_settings', 'key' => ['key']],
        // Nesystémové účty osnovy (#131 fáze 2a): analytiky založené nad seedem
        // (bankovní účet v cizí měně potřebuje vlastní 221xxx). Systémové účty
        // obnoví AccountChartProvisioner. Seed jde abecedně, takže
        // `accounts.jsonc` předchází `bank_accounts.jsonc` a účet číslem se dohledá.
        'accounts'          => ['table' => 'economy_accounting_accounts', 'where' => ['is_system' => 0]],
        'bank_accounts'     => ['table' => 'economy_codebooks_bank_accounts'],
        // Pokladny (#103 F3 nález E) — výchozí pokladna pro hotově hrazené
        // přijaté doklady; účet se přenáší číslem jako u ostatních FK na rozvrh.
        'cash_desks'        => ['table' => 'economy_codebooks_cash_desks'],
        // Dimenze Středisko na dokladech (#110 D20) — doklady v sadě nesou kód.
        'cost_centers'      => ['table' => 'economy_codebooks_cost_centers'],
        // Druhy dokladů (#197 D7, U6) — doklady v sadě odkazují druh kódem.
        // Nastavení druhu na řadě se nepřenáší (řady sada nenese), proto
        // export píše `kind` u každého dokladu výslovně.
        'doc_kinds'         => ['table' => 'docs_core_kinds'],
        // Registrace DPH kódem (`cz`, #166 D16, D17).
        'vat_registrations' => ['table' => 'economy_codebooks_vat_registrations'],
        'binders'           => ['table' => 'base_registry_binders'],
        'mailboxes'         => ['table' => 'core_mail_mailboxes'],
        // Druhy a číselné řady zakázek (#131 fáze 2b, D29): sekce workOrders/
        // odkazuje řadu kódem (`number_code`), řada druh názvem, druh řadu
        // dokladů a bankovní účet kódem. Seed jde abecedně — druhy
        // před řadami, obě za bank_accounts. Řada bez kódu se nepřenese
        // (warning).
        'work_order_kinds'  => ['table' => 'economy_work_orders_kinds'],
        'work_order_series' => ['table' => 'economy_work_orders_number_series'],
        // Číselníky majetku (#131 fáze 2c, D39): sekce assets/ odkazuje typ
        // názvem a účetní skupinu kódem, typ nese skupinu typů názvem a výchozí
        // účetní skupinu kódem, účetní skupina účty osnovy číslem. Seed jde
        // abecedně — za `accounts`, před `bank_accounts`; účetní skupiny
        // zakládá i provisioner, upsert podle kódu je jen srovná.
        'asset_accounting_groups' => ['table' => 'economy_assets_accounting_groups'],
        'asset_type_groups'       => ['table' => 'economy_assets_type_groups'],
        'asset_types'             => ['table' => 'economy_assets_types'],
        // Vlastní daňové skupiny položek a jejich řádky (#223 U32, U33):
        // položky v sadě odkazují skupinu kódem. Základní skupiny
        // (`system_code`) zakládá `ds-upgrade` a sada je nenese — ani
        // jejich přejmenování. Řádek se páruje skupinou, zemí a platností
        // od; prázdná platnost od je platná hodnota klíče. Seed jde
        // abecedně, `vat_groups.jsonc` před `vat_groups_rows.jsonc`.
        'vat_groups'      => ['table' => 'economy_items_vat_groups', 'where' => ['system_code' => null]],
        'vat_groups_rows' => [
            'table'       => 'economy_items_vat_group_rows',
            'key'         => ['vat_group', 'country', 'valid_from'],
            'nullableKey' => ['valid_from'],
            'within'      => ['vat_group' => 'vat_groups'],
        ],
        // Platební terminály a brány (#224 U5): pokladna kódem, osoba pro
        // saldokonto číslem osoby. Osoby sekce setup nenese, proto druhý
        // průchod za osobami. Terminál bez osoby smí být jen Koncept.
        'payment_terminals' => [
            'table'        => 'economy_codebooks_payment_terminals',
            'afterRecords' => true,
            'draftWithout' => ['partner'],
        ],
    ];

    /** Stavy, ve kterých záznam musí mít odkazy z `draftWithout` (V pořádku, V opravě). */
    private const CONFIRMED_STATES = [40, 80];

    private const SKIP_COLUMNS = ['id', 'docStateMain', 'created', 'modified', 'created_by'];

    /**
     * FK sloupce, jejichž vynechání se nehlásí: nesou vazbu na záznam, který
     * sada z principu nepřenáší (osoba FÚ na registraci DPH, uživatel jako
     * autor automaticky vystavených dokladů řady), takže warning by jen
     * šuměl v každém dumpu.
     */
    private const SILENT_FK_COLUMNS = ['tax_office_person', 'auto_author'];

    /** @var list<string> */
    private array $warnings = [];

    private readonly SetupReferences $references;

    /** Reference tabulek druhého průchodu — umí i záznamy sady (osoby). */
    private readonly SetupReferences $recordReferences;

    /**
     * @param array<string, TableDefinition> $tables aktivní tabulky DS (TableLoader::load)
     */
    public function __construct(
        private readonly Connection $db,
        private readonly array $tables,
    ) {
        $this->references = new SetupReferences($db, $tables);
        $this->recordReferences = new SetupReferences($db, $tables, withRecords: true);
    }

    /**
     * @return list<ExportedRecord> jeden záznam per tabulka (id = 0, slug = klíč sekce)
     */
    public function exportAll(): array
    {
        $out = [];
        foreach (self::TABLES as $key => $spec) {
            $def = $this->tables[$spec['table']] ?? null;
            if ($def === null) {
                continue;
            }
            $out[] = new ExportedRecord(0, $key, [
                'format' => self::FORMAT,
                'table'  => $key,
                'rows'   => $key === self::SETTINGS_TABLE
                    ? $this->exportSettings()
                    : $this->exportTable($key, $def, self::upsertKey($spec, $def)),
            ]);
        }
        return $out;
    }

    /**
     * Sloupce, podle kterých se řádek souboru sady páruje se záznamem
     * (upsert při seedu, řazení a identita řádku v dumpu): výslovný `key`
     * z mapy, jinak přirozený klíč tabulky.
     *
     * @param array{table: string, key?: list<string>} $spec položka `TABLES`
     * @return list<string>
     */
    public static function upsertKey(array $spec, TableDefinition $def): array
    {
        if (isset($spec['key'])) {
            return $spec['key'];
        }
        if ($def->exchangeKey === null) {
            throw new \LogicException("setup {$spec['table']}: tabulka nemá exchangeKey ani výslovný klíč upsertu");
        }
        return [$def->exchangeKey];
    }

    /**
     * Nahrává se soubor tabulky druhým průchodem sekce — za osobami
     * a položkami sady (`afterRecords` položky `TABLES`)?
     *
     * @param array{afterRecords?: bool} $spec položka `TABLES`
     */
    public static function isAfterRecords(array $spec): bool
    {
        return ($spec['afterRecords'] ?? false) === true;
    }

    /**
     * Sloupce klíče upsertu, u kterých je prázdná hodnota platná hodnota
     * klíče (`nullableKey` položky `TABLES`).
     *
     * @param array{nullableKey?: list<string>} $spec položka `TABLES`
     * @return list<string>
     */
    public static function nullableKeyColumns(array $spec): array
    {
        return $spec['nullableKey'] ?? [];
    }

    /** @return list<string> */
    public function getWarnings(): array
    {
        return $this->warnings;
    }

    /**
     * Podmínky řádků, které sada ze sekce nese: záznam mimo koš, pevný filtr
     * `where` a u podřízené tabulky (`within`) nadřazený záznam, který nese
     * jeho sekce — podmínky nadřazené sekce se berou odsud, takže filtr
     * „jen vlastní skupiny“ je napsaný jednou. Nadřazená tabulka, která na
     * zdroji dat není, nedá podřízené žádný řádek.
     *
     * @return list<string> podmínky SQL spojované `AND`
     */
    private function rowConditions(string $section): array
    {
        $spec = self::TABLES[$section];
        $def = $this->tables[$spec['table']] ?? null;
        if ($def === null) {
            return ['1 = 0'];
        }
        $conditions = [];
        foreach ($def->columns as $col) {
            if ($col->id === 'docState') {
                $conditions[] = '[docState] <> 90';
            }
        }
        foreach ($spec['where'] ?? [] as $colId => $value) {
            $conditions[] = $value === null ? "[{$colId}] IS NULL" : "[{$colId}] = " . (int) $value;
        }
        foreach ($spec['within'] ?? [] as $colId => $parentSection) {
            $parentTable = self::TABLES[$parentSection]['table'];
            $parent = $this->rowConditions($parentSection);
            $conditions[] = "[{$colId}] IN (SELECT [id] FROM [{$parentTable}]"
                . ($parent !== [] ? ' WHERE ' . implode(' AND ', $parent) : '') . ')';
        }
        return $conditions;
    }

    /**
     * @param string $section klíč sekce v `TABLES`
     * @param list<string> $keyColumns
     * @return list<array<string, mixed>>
     */
    private function exportTable(string $section, TableDefinition $def, array $keyColumns): array
    {
        $spec = self::TABLES[$section];
        $tableName = $spec['table'];
        $nullableKey = self::nullableKeyColumns($spec);
        $references = self::isAfterRecords($spec) ? $this->recordReferences : $this->references;
        $draftWithout = $spec['draftWithout'] ?? [];
        /** @var array<string, ColumnDefinition> $columns */
        $columns = [];
        foreach ($def->columns as $col) {
            $columns[$col->id] = $col;
        }

        // FK sloupce: interní id na jiném DS neplatí. Přenosné reference nesou
        // přirozený klíč cílového řádku (seed ho resolvuje zpět, SetupReferences),
        // ostatní se vynechají.
        foreach ($columns as $colId => $col) {
            if ($col->reference !== null && !in_array($colId, self::SKIP_COLUMNS, true)
                && !$references->isPortable($col->reference)) {
                if (!in_array($colId, self::SILENT_FK_COLUMNS, true)) {
                    $this->warnings[] = "setup {$tableName}: sloupec '{$colId}' (FK na {$col->reference}) se nepřenáší";
                }
                unset($columns[$colId]);
            }
        }

        $order = implode(', ', array_map(static fn(string $c): string => "[{$c}]", [...$keyColumns, 'id']));
        $conditions = $this->rowConditions($section);
        $where = $conditions !== [] ? ' WHERE ' . implode(' AND ', $conditions) : '';
        $rows = $this->db->fetchAll("SELECT * FROM [{$tableName}]{$where} ORDER BY {$order}");

        $out = [];
        foreach ($rows as $row) {
            $row = is_array($row) ? $row : $row->toArray();
            $record = [];
            foreach ($columns as $colId => $col) {
                if (in_array($colId, self::SKIP_COLUMNS, true) || !array_key_exists($colId, $row)) {
                    continue;
                }
                $record[$colId] = $col->reference !== null
                    ? $references->export($col->reference, $row[$colId])
                    : self::typedValue($col, $row[$colId]);
            }
            // Odkaz, bez kterého záznam nesmí být potvrzený, míří na záznam
            // bez přirozeného klíče → řádek jde bez odkazu a jako Koncept.
            foreach ($draftWithout as $colId) {
                if (!array_key_exists($colId, $record) || $record[$colId] !== null || empty($row[$colId])) {
                    continue;
                }
                $label = implode('/', array_map(static fn(string $k): string => (string) ($record[$k] ?? '?'), $keyColumns));
                $reference = $columns[$colId]->reference;
                $draft = in_array((int) ($record['docState'] ?? 0), self::CONFIRMED_STATES, true);
                if ($draft) {
                    $record['docState'] = 10;
                }
                $this->warnings[] = "setup {$tableName} [{$label}]: '{$colId}' míří na záznam {$reference} #"
                    . (int) $row[$colId] . ' bez přirozeného klíče — přenáší se bez něj'
                    . ($draft ? ' jako Koncept' : '');
            }
            // Řádek bez přirozeného klíče (řada zakázek bez kódu) nemá v sadě
            // identitu — nepřenáší se.
            $missingKey = null;
            foreach ($keyColumns as $keyColumn) {
                if (in_array($keyColumn, $nullableKey, true)) {
                    continue;
                }
                if (($record[$keyColumn] ?? null) === null || $record[$keyColumn] === '') {
                    $missingKey = $keyColumn;
                    break;
                }
            }
            if ($missingKey !== null) {
                $this->warnings[] = "setup {$tableName}: záznam #" . (int) ($row['id'] ?? 0)
                    . " nemá klíč '{$missingKey}' — nepřenáší se";
                continue;
            }
            $out[] = $record;
        }
        return $out;
    }

    /**
     * @return list<array{key: string, value: mixed}>
     */
    private function exportSettings(): array
    {
        $rows = $this->db->fetchAll('SELECT [key], [value] FROM [core_system_settings] ORDER BY [key]');
        $out = [];
        foreach ($rows as $r) {
            $r = is_array($r) ? $r : $r->toArray();
            $key = (string) ($r['key'] ?? '');
            if (!self::isPortableSetting($key)) {
                continue;
            }
            $value = is_string($r['value'] ?? null) ? json_decode($r['value'], true) : null;
            if ($value === null) {
                continue;
            }
            $out[] = ['key' => $key, 'value' => $value];
        }
        return $out;
    }

    public static function isPortableSetting(string $key): bool
    {
        if (in_array($key, self::SETTINGS_EXCLUDED, true)) {
            return false;
        }
        if (in_array($key, self::SETTINGS_KEYS, true)) {
            return true;
        }
        foreach (self::SETTINGS_PREFIXES as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return true;
            }
        }
        return false;
    }

    public static function typedValue(ColumnDefinition $col, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        return match ($col->type) {
            'tinyint', 'smallint', 'int', 'bigint', 'enumInt' => V::int($value),
            'numeric', 'float' => V::float($value),
            'boolean' => V::bool($value),
            'date' => V::date($value),
            'datetime' => V::dateTime($value),
            'json' => V::json($value),
            default => is_scalar($value) || $value instanceof \DateTimeInterface ? V::str($value) : null,
        };
    }
}
