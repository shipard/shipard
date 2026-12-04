<?php

declare(strict_types=1);

namespace Shipard\Module\Test\ImportConnector;

use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Connector\AccountTurnover;
use Shipard\Module\Imports\Core\Connector\AccountTurnoverSource;
use Shipard\Module\Imports\Core\Connector\AreaModeProposal;
use Shipard\Module\Imports\Core\Connector\AreaModeSource;
use Shipard\Module\Imports\Core\Connector\ImportConnector;
use Shipard\Module\Imports\Core\Connector\ImportPeriod;
use Shipard\Module\Imports\Core\Connector\MapDefinition;
use Shipard\Module\Imports\Core\Connector\SettingProposal;
use Shipard\Module\Imports\Core\Connector\SettingsSource;
use Shipard\Module\Imports\Core\Connector\SourceFiscalYear;
use Shipard\Module\Imports\Core\Connector\SourceStats;
use Shipard\Module\Imports\Core\Connector\SourceValue;
use Shipard\Module\Imports\Core\Connector\TransportOffer;
use Shipard\Module\Imports\Core\Connector\TransportOffering;
use Shipard\Module\Imports\Core\Maps\MapPolicy;
use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;

/**
 * Konektor syntetického druhu zdroje `testSystem` (#185 task U11) — jen pro
 * testy. Čte databázi z `tests/Fixtures/raw/converter.sql`: fiskální roky,
 * vlastní firmu a osoby s adresami a bankovními účty, registrace DPH,
 * střediska, bankovní účty a doklady, které je používají, účty a deník,
 * typy položek a položky s jejich použitím na dokladech a číselné řady.
 *
 * Mapy:
 * - `fiscalYears` — fiskální roky s měsíci jako závislými záznamy
 *   (`createChildren`, #185 etapa 3b); klíč je kód roku, stejný jako ve
 *   {@see fiscalYears()}. Rok, jehož běžné měsíce na sebe nenavazují nebo
 *   nepokrývají celý rok, je blokovaný (`createBlocked`),
 * - `ownPerson` — vlastní firma (#185 D78): jediná osoba s příznakem
 *   `is_owner`, adresy a bankovní účty jako závislé záznamy. Návrh
 *   „nepoužito“ mapa nedělá (`proposeUnused: false`) — vlastní firma je
 *   použitá vždy; s kódem delším než 10 znaků je blokovaná jako ostatní
 *   osoby (`createBlocked`),
 * - `persons` — osoby bez vlastní firmy (#185 D94), týmž převodem osoby:
 *   adresy a bankovní účty jako závislé záznamy. „Použitá“ je osoba, která
 *   je v převáděném období partnerem dokladu; kandidáta „stejný kód“ mapa
 *   nedává (shoda kódu nedokazuje tutéž osobu) a osobu s kódem delším než
 *   10 znaků založit neumí (`createBlocked`),
 * - `vatRegistrations` — registrace DPH (D80, D112); „použitá“ je
 *   registrace, jejíž platnost zasahuje do převáděného období. Registraci
 *   bez začátku platnosti konektor založit neumí (bez hodnot, tedy bez
 *   návrhu). Správce daně posílá odkazem na položku mapy osob — jen
 *   u registrace, která ho ve zdroji má (`vat_registrations.tax_office`),
 * - `costCenters` — smí zakládat a „založit“ i navrhuje; je volitelná
 *   (dimenze, kterou jde v úvodním nastavení vypnout),
 * - `bankAccounts` — smí zakládat, ale nenavrhuje to (hodnota bez shody
 *   zůstane nezmapovaná). Účet v účetnictví posílá odkazem na položku mapy
 *   účtů (#185 D102, D107) — jen u bankovního účtu, který ho ve zdroji má;
 *   měnu a IBAN, bez kterých cíl účet nezaloží, má ve zdroji jen jeden,
 * - `accounts` — účty deníku; smí zakládat a „založit“ navrhuje. Je to mapa
 *   převodního můstku účtů ({@see AccountTurnoverSource}).
 * - `itemKinds` — typy položek zdroje jako druhy položek (#185 D105);
 *   kandidát „stejný kód“ je kód typu, „použitý“ je typ s položkou na
 *   dokladu převáděného období,
 * - `items` — položky (D106): použitá v převáděném období = „založit“,
 *   ostatní „nepoužito“, bez kandidáta „stejný kód“. Druh posílá odkazem na
 *   položku mapy druhů, jednotku odkazem `@system_code:…` a účet účetní
 *   položky odkazem na položku mapy účtů; typ položky neposílá — určuje ho
 *   druh. Klíč je `ident` zdroje, kód může mít dvě položky stejný,
 * - `numberSeries` — číselné řady dokladů (#185 D110): klíč je `ident` řady
 *   ve zdroji, kód řady v cíli jde z hodnot. „Použitá“ je řada s dokladem
 *   v převáděném období; kandidát „stejný kód“ je kód řady. Řadu druhu
 *   dokladu, který Nový Shipard nemá, konektor založit neumí
 *   (`createBlocked`).
 *
 * Nabízí i přenosy snímku ({@see TransportOffering}, #185 D51).
 *
 * Způsob volitelné oblasti středisek navrhuje podle použití
 * ({@see AreaModeSource}, #185 D82): „ze zdroje“, když v převáděném období
 * nese středisko aspoň jeden doklad, jinak „nepřevádí se“.
 *
 * Parametry zdroje dat ({@see SettingsSource}, #185 D73) navrhuje
 * z konfiguračního souboru snímku `config/options.json`
 * (`firstFiscalYearMonth`, `currency`, `vatPayer`) — hodnoty předává, jak
 * jsou, a co v souboru není, nenavrhuje. Snímek bez souboru nedává nic.
 * Volba `monthOfFirstYear` zastupuje hodnotu, která stojí na prvním
 * převáděném roce: začátek fiskálního roku se pak navrhne z měsíce začátku
 * převáděného období, a bez zvoleného roku vůbec.
 */
final class TestSystemConnector implements ImportConnector, AccountTurnoverSource, TransportOffering, SettingsSource, AreaModeSource
{
    /** Konfigurační soubor zdroje s parametry (`RawPackageBuilder::configFiles()`). */
    public const OPTIONS_FILE = 'config/options.json';
    /** Klíč v souboru → parametr vrstvy C. */
    public const OPTIONS = [
        'firstFiscalYearMonth' => 'economy.fiscalYearStartMonth',
        'currency' => 'economy.homeCurrency',
        'vatPayer' => 'economy.vatAgenda',
        // Parametr oblasti Parametry osnovy (krok Účetní rozvrh, #185 D88).
        'chartKind' => 'economy.accountChart',
    ];

    /** Volba souboru: začátek fiskálního roku navrhnout z prvního převáděného roku. */
    public const OPTION_MONTH_OF_FIRST_YEAR = 'monthOfFirstYear';

    public function settingProposals(RawSnapshotReader $raw, ImportPeriod $period): array
    {
        $options = $raw->configJson(self::OPTIONS_FILE) ?? [];
        $proposals = [];
        foreach (self::OPTIONS as $option => $key) {
            $value = $options[$option] ?? null;
            if (is_scalar($value)) {
                $proposals[] = new SettingProposal($key, $value, 'options.json: ' . $option . ' = ' . json_encode($value));
            }
        }
        if (($options[self::OPTION_MONTH_OF_FIRST_YEAR] ?? false) === true
            && !is_scalar($options['firstFiscalYearMonth'] ?? null)
            && $period->from !== null) {
            $proposals[] = new SettingProposal(
                'economy.fiscalYearStartMonth',
                (int) substr($period->from, 5, 2),
                'first converted year starts ' . $period->from,
            );
        }
        return $proposals;
    }

    public const COST_CENTERS_USED = 'Doklady se střediskem v převáděném období: %d.';
    public const COST_CENTERS_UNUSED = 'V převáděném období nemá středisko žádný doklad.';

    /**
     * Návrh způsobu volitelné oblasti středisek (D82): podle toho, jestli
     * je v převáděném období nese aspoň jeden doklad.
     */
    public function areaModeProposals(RawSnapshotReader $raw, ImportPeriod $period): array
    {
        $used = (int) $raw->connection()->query(
            'SELECT COUNT(*) FROM [docs] WHERE [cost_center] IS NOT NULL AND [doc_date] BETWEEN %s AND %s',
            $period->fromOrMin(),
            $period->to,
        )->fetchSingle();

        return [new AreaModeProposal(
            self::MAP_COST_CENTERS,
            $used > 0 ? AreaMode::Source : AreaMode::Skip,
            $used > 0 ? sprintf(self::COST_CENTERS_USED, $used) : self::COST_CENTERS_UNUSED,
        )];
    }

    /** Profil baliče syntetické zdrojové databáze (`tests/Fixtures/raw/source.sql`). */
    public const PACKER_PROFILE = __DIR__ . '/../../../../raw/profile.json';

    /**
     * Zdroj umí snímek dodat bránou (profil baliče z fixtur) i testovacím
     * přenosem.
     */
    public function transports(): array
    {
        return [
            new TransportOffer('sshGateway', ['profile' => self::PACKER_PROFILE]),
            new TransportOffer(TestTransport::TYPE, ['label' => 'test']),
        ];
    }

    public const KIND = 'testSystem';
    public const MAP_FISCAL_YEARS = 'fiscalYears';
    public const MONTHS_TABLE = 'economy_codebooks_fiscal_months';
    public const MONTHS_INCOMPLETE = 'Měsíce roku jsou ve zdroji neúplné.';
    public const MAP_OWN_PERSON = 'ownPerson';
    public const MAP_PERSONS = 'persons';
    public const ADDRESSES_TABLE = 'base_persons_addresses';
    public const PERSON_BANK_ACCOUNTS_TABLE = 'base_persons_bank_accounts';
    public const PERSON_CODE_TOO_LONG = 'Kód osoby je delší než 10 znaků.';
    public const MAP_VAT_REGISTRATIONS = 'vatRegistrations';
    public const MAP_COST_CENTERS = 'costCenters';
    public const MAP_BANK_ACCOUNTS = 'bankAccounts';
    public const MAP_ACCOUNTS = 'accounts';
    public const MAP_ITEM_KINDS = 'itemKinds';
    public const MAP_ITEMS = 'items';
    public const MAP_NUMBER_SERIES = 'numberSeries';
    /** Druh dokladu zdroje → typ dokladu Nového Shipardu. */
    public const SERIES_DOC_TYPES = ['FV' => 'invno', 'FP' => 'invni'];
    public const SERIES_TYPE_UNKNOWN = 'Typ dokladu řady Nový Shipard nemá.';

    public function fiscalYears(RawSnapshotReader $raw): array
    {
        $rows = $raw->connection()->query(
            'SELECT y.[code], y.[name], y.[date_begin], y.[date_end],'
            . ' (SELECT COUNT(*) FROM [docs] d WHERE d.[doc_date] BETWEEN y.[date_begin] AND y.[date_end]) AS [docs_count]'
            . ' FROM [fiscal_years] y ORDER BY y.[date_begin]',
        )->fetchAll();

        $years = [];
        foreach ($rows as $row) {
            $years[] = new SourceFiscalYear(
                key: (string) $row['code'],
                name: (string) $row['name'],
                dateBegin: (string) self::date($row['date_begin']),
                dateEnd: (string) self::date($row['date_end']),
                docsCount: (int) $row['docs_count'],
            );
        }
        return $years;
    }

    public function maps(): array
    {
        return [
            new MapDefinition(
                id: self::MAP_FISCAL_YEARS,
                name: 'Fiscal years',
                targetTable: 'economy_codebooks_fiscal_years',
                names: ['cs' => 'Fiskální roky', 'en' => 'Fiscal years'],
                order: 5,
                defaultPolicy: MapPolicy::Block,
                canCreate: true,
                proposeCreate: true,
            ),
            new MapDefinition(
                id: self::MAP_OWN_PERSON,
                name: 'Own company',
                targetTable: 'base_persons_persons',
                names: ['cs' => 'Vlastní firma', 'en' => 'Own company'],
                order: 6,
                defaultPolicy: MapPolicy::Block,
                canCreate: true,
                proposeCreate: true,
                proposeUnused: false,
            ),
            new MapDefinition(
                id: self::MAP_VAT_REGISTRATIONS,
                name: 'VAT registrations',
                targetTable: 'economy_codebooks_vat_registrations',
                names: ['cs' => 'Registrace DPH', 'en' => 'VAT registrations'],
                order: 85,
                defaultPolicy: MapPolicy::Block,
                canCreate: true,
                proposeCreate: true,
            ),
            new MapDefinition(
                id: self::MAP_COST_CENTERS,
                name: 'Cost centers',
                targetTable: 'economy_codebooks_cost_centers',
                names: ['cs' => 'Střediska', 'en' => 'Cost centers'],
                order: 10,
                defaultPolicy: MapPolicy::Block,
                canCreate: true,
                proposeCreate: true,
            ),
            new MapDefinition(
                id: self::MAP_BANK_ACCOUNTS,
                name: 'Bank accounts',
                targetTable: 'economy_codebooks_bank_accounts',
                names: ['cs' => 'Bankovní účty', 'en' => 'Bank accounts'],
                order: 20,
                defaultPolicy: MapPolicy::Block,
                canCreate: true,
                proposeCreate: false,
            ),
            new MapDefinition(
                id: self::MAP_ACCOUNTS,
                name: 'Accounts',
                targetTable: 'economy_accounting_accounts',
                names: ['cs' => 'Účty', 'en' => 'Accounts'],
                order: 30,
                defaultPolicy: MapPolicy::Block,
                canCreate: true,
                proposeCreate: true,
            ),
            new MapDefinition(
                id: self::MAP_PERSONS,
                name: 'Persons',
                targetTable: 'base_persons_persons',
                names: ['cs' => 'Osoby', 'en' => 'Persons'],
                order: 40,
                defaultPolicy: MapPolicy::Block,
                canCreate: true,
                proposeCreate: true,
            ),
            new MapDefinition(
                id: self::MAP_ITEM_KINDS,
                name: 'Item kinds',
                targetTable: 'economy_items_kinds',
                names: ['cs' => 'Druhy položek', 'en' => 'Item kinds'],
                order: 50,
                defaultPolicy: MapPolicy::Block,
                canCreate: true,
                proposeCreate: true,
            ),
            new MapDefinition(
                id: self::MAP_ITEMS,
                name: 'Items',
                targetTable: 'economy_items',
                names: ['cs' => 'Položky', 'en' => 'Items'],
                order: 60,
                defaultPolicy: MapPolicy::Block,
                canCreate: true,
                proposeCreate: true,
            ),
            new MapDefinition(
                id: self::MAP_NUMBER_SERIES,
                name: 'Number series',
                targetTable: 'docs_core_number_series',
                names: ['cs' => 'Číselné řady', 'en' => 'Number series'],
                order: 80,
                defaultPolicy: MapPolicy::Block,
                canCreate: true,
                proposeCreate: true,
            ),
        ];
    }

    public function accountsMapId(): string
    {
        return self::MAP_ACCOUNTS;
    }

    public function accountTurnovers(RawSnapshotReader $raw, string $dateFrom, string $dateTo): iterable
    {
        $rows = $raw->connection()->query(
            'SELECT a.[number], SUM(j.[debit]) AS [debit], SUM(j.[credit]) AS [credit], COUNT(*) AS [cnt]'
            . ' FROM [journal] j JOIN [accounts] a ON a.[id] = j.[account]'
            . ' WHERE j.[doc_date] BETWEEN %s AND %s'
            . ' GROUP BY a.[id], a.[number] ORDER BY a.[number]',
            $dateFrom,
            $dateTo,
        )->fetchAll();

        foreach ($rows as $row) {
            yield new AccountTurnover(
                key: (string) $row['number'],
                debit: (float) $row['debit'],
                credit: (float) $row['credit'],
                count: (int) $row['cnt'],
            );
        }
    }

    public function sourceValues(string $mapId, RawSnapshotReader $raw, ImportPeriod $period): iterable
    {
        if ($mapId === self::MAP_ACCOUNTS) {
            yield from $this->accountValues($raw, $period);
            return;
        }
        if ($mapId === self::MAP_FISCAL_YEARS) {
            yield from $this->fiscalYearValues($raw, $period);
            return;
        }
        if ($mapId === self::MAP_OWN_PERSON) {
            yield from $this->ownPersonValues($raw);
            return;
        }
        if ($mapId === self::MAP_PERSONS) {
            yield from $this->personValues($raw, $period);
            return;
        }
        if ($mapId === self::MAP_VAT_REGISTRATIONS) {
            yield from $this->vatRegistrationValues($raw, $period);
            return;
        }
        if ($mapId === self::MAP_ITEM_KINDS) {
            yield from $this->itemKindValues($raw, $period);
            return;
        }
        if ($mapId === self::MAP_ITEMS) {
            yield from $this->itemValues($raw, $period);
            return;
        }
        if ($mapId === self::MAP_NUMBER_SERIES) {
            yield from $this->numberSeriesValues($raw, $period);
            return;
        }
        // Bankovní účet nese navíc měnu, IBAN a číslo účtu v účetnictví; střediska ty sloupce nemají.
        [$table, $docColumn, $extra] = match ($mapId) {
            self::MAP_COST_CENTERS => ['cost_centers', 'cost_center', 'NULL AS `currency`, NULL AS `iban`, NULL AS `account`'],
            self::MAP_BANK_ACCOUNTS => ['bank_accounts', 'bank_account', 'MAX(c.`currency`) AS `currency`, MAX(c.`iban`) AS `iban`, MAX(c.`account`) AS `account`'],
            default => throw new \InvalidArgumentException("Unknown map '{$mapId}'"),
        };
        $from = $period->fromOrMin();
        $to = $period->to;

        $rows = $raw->connection()->query(
            'SELECT c.[code], c.[name], %sql,'
            . ' COUNT(d.[id]) AS [count_total],'
            . ' COALESCE(SUM(d.[doc_date] BETWEEN %s AND %s), 0) AS [count_period],'
            . ' SUM(IF(d.[doc_date] BETWEEN %s AND %s, d.[amount], NULL)) AS [amount_period],'
            . ' MIN(IF(d.[doc_date] BETWEEN %s AND %s, d.[doc_date], NULL)) AS [first_use],'
            . ' MAX(IF(d.[doc_date] BETWEEN %s AND %s, d.[doc_date], NULL)) AS [last_use],'
            . ' MAX(d.[doc_date]) AS [last_use_total]'
            . ' FROM %n c LEFT JOIN [docs] d ON d.%n = c.[id]'
            . ' GROUP BY c.[id], c.[code], c.[name] ORDER BY c.[code]',
            $extra, $from, $to, $from, $to, $from, $to, $from, $to,
            $table, $docColumn,
        )->fetchAll();

        foreach ($rows as $row) {
            $code = (string) $row['code'];
            $name = (string) $row['name'];
            $createValues = ['code' => $code, 'name' => $name];
            foreach (['currency', 'iban'] as $column) {
                if ($row[$column] !== null) {
                    $createValues[$column] = (string) $row[$column];
                }
            }
            if ($row['account'] !== null) {
                // Id účtu v cíli zná až převodník — konektor posílá odkaz na položku mapy účtů.
                $createValues['accounting_account'] = ['map' => self::MAP_ACCOUNTS, 'key' => (string) $row['account']];
            }
            yield new SourceValue(
                key: $code,
                label: $code . ' — ' . $name,
                stats: new SourceStats(
                    count: (int) $row['count_period'],
                    countTotal: (int) $row['count_total'],
                    amount: $row['amount_period'] === null ? null : (float) $row['amount_period'],
                    firstUse: self::date($row['first_use']),
                    lastUse: self::date($row['last_use']),
                    lastUseTotal: self::date($row['last_use_total']),
                ),
                sameCodeCandidate: $code,
                createValues: $createValues,
            );
        }
    }

    /**
     * Vlastní firma: osoba s příznakem `is_owner`, její adresy a bankovní
     * účty jako závislé záznamy (klíč `code` řádku). Hodnoty jsou
     * v kanonickém tvaru, v jakém je cíl ukládá (IČO, DIČ, PSČ bez mezery,
     * země malými).
     *
     * @return iterable<SourceValue>
     */
    private function ownPersonValues(RawSnapshotReader $raw): iterable
    {
        $children = $this->personChildren($raw);
        $persons = $raw->connection()->query(
            'SELECT [id], [code], [name], [company_id], [vat_id] FROM [persons] WHERE [is_owner] = 1 ORDER BY [id]',
        )->fetchAll();
        foreach ($persons as $person) {
            $code = (string) $person['code'];
            // Týž převod osoby jako u ostatních: kód delší než 10 znaků založit neumí.
            $blocked = mb_strlen($code) > 10;
            yield new SourceValue(
                key: $code,
                label: $code . ' — ' . (string) $person['name'],
                stats: new SourceStats(count: 0, countTotal: 0),
                sameCodeCandidate: $code,
                createValues: $blocked ? null : self::personCreateValues($person) + ['is_own' => 1],
                createChildren: $blocked ? null : ($children[(int) $person['id']] ?? self::noPersonChildren()),
                createBlocked: $blocked ? self::PERSON_CODE_TOO_LONG : null,
            );
        }
    }

    /**
     * Osoby bez vlastní firmy (#185 D94) — týž převod osoby. V převáděném
     * období je použitá osoba, která je partnerem dokladu. Bez kandidáta
     * „stejný kód“; osoba s kódem delším než 10 znaků je blokovaná.
     *
     * @return iterable<SourceValue>
     */
    private function personValues(RawSnapshotReader $raw, ImportPeriod $period): iterable
    {
        $children = $this->personChildren($raw);
        $from = $period->fromOrMin();
        $to = $period->to;
        $persons = $raw->connection()->query(
            'SELECT p.[id], p.[code], p.[name], p.[company_id], p.[vat_id],'
            . ' COUNT(d.[id]) AS [count_total],'
            . ' COALESCE(SUM(d.[doc_date] BETWEEN %s AND %s), 0) AS [count_period],'
            . ' MIN(IF(d.[doc_date] BETWEEN %s AND %s, d.[doc_date], NULL)) AS [first_use],'
            . ' MAX(IF(d.[doc_date] BETWEEN %s AND %s, d.[doc_date], NULL)) AS [last_use],'
            . ' MAX(d.[doc_date]) AS [last_use_total]'
            . ' FROM [persons] p LEFT JOIN [docs] d ON d.[partner] = p.[id]'
            . ' WHERE p.[is_owner] = 0'
            . ' GROUP BY p.[id], p.[code], p.[name], p.[company_id], p.[vat_id] ORDER BY p.[code]',
            $from, $to, $from, $to, $from, $to,
        )->fetchAll();
        foreach ($persons as $person) {
            $code = (string) $person['code'];
            // Blokovaná hodnota nenese hodnoty ani závislé záznamy.
            $blocked = mb_strlen($code) > 10;
            yield new SourceValue(
                key: $code,
                label: $code . ' — ' . (string) $person['name'],
                stats: new SourceStats(
                    count: (int) $person['count_period'],
                    countTotal: (int) $person['count_total'],
                    firstUse: self::date($person['first_use']),
                    lastUse: self::date($person['last_use']),
                    lastUseTotal: self::date($person['last_use_total']),
                ),
                createValues: $blocked ? null : self::personCreateValues($person),
                createChildren: $blocked ? null : ($children[(int) $person['id']] ?? self::noPersonChildren()),
                createBlocked: $blocked ? self::PERSON_CODE_TOO_LONG : null,
            );
        }
    }

    /**
     * Hodnoty osoby cíle — společné vlastní firmě i ostatním osobám.
     *
     * @param \Dibi\Row|array<string, mixed> $person řádek tabulky `persons` zdroje
     * @return array<string, mixed>
     */
    private static function personCreateValues(\Dibi\Row|array $person): array
    {
        return [
            'person_id' => (string) $person['code'],
            'person_type' => 2,
            'full_name' => (string) $person['name'],
            'company_id' => $person['company_id'] === null ? null : (string) $person['company_id'],
            'vat_id' => $person['vat_id'] === null ? null : (string) $person['vat_id'],
        ];
    }

    /** @return array<string, list<array{key: string, values: array<string, mixed>}>> */
    private static function noPersonChildren(): array
    {
        return [self::ADDRESSES_TABLE => [], self::PERSON_BANK_ACCOUNTS_TABLE => []];
    }

    /**
     * Adresy a bankovní účty všech osob zdroje jako závislé záznamy —
     * dva dotazy pro celou mapu. Klíč řádku je jeho `code`.
     *
     * @return array<int, array<string, list<array{key: string, values: array<string, mixed>}>>> id osoby zdroje → tabulka → řádky
     */
    private function personChildren(RawSnapshotReader $raw): array
    {
        $children = [];
        foreach ($raw->connection()->query(
            'SELECT [person], [code], [address_type], [street], [city], [zip], [country]'
            . ' FROM [person_addresses] ORDER BY [person], [id]',
        )->fetchAll() as $row) {
            $children[(int) $row['person']] ??= self::noPersonChildren();
            $children[(int) $row['person']][self::ADDRESSES_TABLE][] = [
                'key' => (string) $row['code'],
                'values' => [
                    'address_type' => (int) $row['address_type'],
                    'street' => (string) $row['street'],
                    'city' => (string) $row['city'],
                    'zip' => (string) $row['zip'],
                    'country' => (string) $row['country'],
                ],
            ];
        }
        foreach ($raw->connection()->query(
            'SELECT [person], [code], [account_number], [iban], [order_pos]'
            . ' FROM [person_bank_accounts] ORDER BY [person], [id]',
        )->fetchAll() as $row) {
            $children[(int) $row['person']] ??= self::noPersonChildren();
            $children[(int) $row['person']][self::PERSON_BANK_ACCOUNTS_TABLE][] = [
                'key' => (string) $row['code'],
                'values' => [
                    'account_number' => (string) $row['account_number'],
                    'iban' => $row['iban'] === null ? null : (string) $row['iban'],
                    'order_pos' => (int) $row['order_pos'],
                ],
            ];
        }
        return $children;
    }

    /**
     * Registrace DPH. V převáděném období je použitá ta, jejíž platnost do
     * něj zasahuje; registrace bez začátku platnosti nemá hodnoty k založení.
     * Správce daně je osoba zdroje — jde odkazem na položku mapy osob
     * (#185 D112), id v cíli konektor nezná.
     *
     * @return iterable<SourceValue>
     */
    private function vatRegistrationValues(RawSnapshotReader $raw, ImportPeriod $period): iterable
    {
        $from = $period->fromOrMin();
        $rows = $raw->connection()->query(
            'SELECT r.[code], r.[name], r.[country], r.[vat_id], r.[period_kind], r.[valid_from], r.[valid_to],'
            . ' p.[code] AS [tax_office_code]'
            . ' FROM [vat_registrations] r LEFT JOIN [persons] p ON p.[id] = r.[tax_office]'
            . ' ORDER BY r.[id]',
        )->fetchAll();
        foreach ($rows as $row) {
            $code = (string) $row['code'];
            $validFrom = self::date($row['valid_from']);
            $validTo = self::date($row['valid_to']);
            $used = $validTo === null || $validTo >= $from;
            $createValues = $validFrom === null ? null : [
                'code' => $code,
                'name' => (string) $row['name'],
                'region' => 'eu',
                'country' => (string) $row['country'],
                'taxpayer_kind' => 0,
                'vat_id' => $row['vat_id'] === null ? null : (string) $row['vat_id'],
                'tax_period_kind' => (int) $row['period_kind'],
                'cs_period_kind' => 1,
                'rs_period_kind' => 1,
                'valid_from' => $validFrom,
                'valid_to' => $validTo,
            ];
            if ($createValues !== null && $row['tax_office_code'] !== null) {
                $createValues['tax_office_person'] = ['map' => self::MAP_PERSONS, 'key' => (string) $row['tax_office_code']];
            }
            yield new SourceValue(
                key: $code,
                label: $code . ' — ' . (string) $row['name'],
                stats: new SourceStats(count: $used ? 1 : 0, countTotal: 1),
                sameCodeCandidate: $code,
                createValues: $createValues,
            );
        }
    }

    /**
     * Fiskální roky s měsíci. Název roku v cíli je `short_name` (unikátní
     * přirozený klíč), měsíce jdou jako závislé záznamy s klíčem `code`.
     *
     * @return iterable<SourceValue>
     */
    private function fiscalYearValues(RawSnapshotReader $raw, ImportPeriod $period): iterable
    {
        $months = [];
        $rows = $raw->connection()->query(
            'SELECT [code], [year], [period_type], [date_begin], [date_end]'
            . ' FROM [fiscal_months] ORDER BY [year], [date_begin], [period_type], [id]',
        )->fetchAll();
        foreach ($rows as $row) {
            $months[(int) $row['year']][] = [
                'key' => (string) $row['code'],
                'values' => [
                    'period_type' => (int) $row['period_type'],
                    'date_begin' => (string) self::date($row['date_begin']),
                    'date_end' => (string) self::date($row['date_end']),
                ],
            ];
        }

        $from = $period->fromOrMin();
        $to = $period->to;
        $years = $raw->connection()->query(
            'SELECT y.[id], y.[code], y.[name], y.[short_name], y.[date_begin], y.[date_end],'
            . ' (SELECT COUNT(*) FROM [docs] d WHERE d.[doc_date] BETWEEN y.[date_begin] AND y.[date_end]) AS [count_total],'
            . ' (SELECT COUNT(*) FROM [docs] d WHERE d.[doc_date] BETWEEN y.[date_begin] AND y.[date_end]'
            . '   AND d.[doc_date] BETWEEN %s AND %s) AS [count_period]'
            . ' FROM [fiscal_years] y ORDER BY y.[date_begin]',
            $from,
            $to,
        )->fetchAll();

        foreach ($years as $year) {
            $code = (string) $year['code'];
            $begin = (string) self::date($year['date_begin']);
            $end = (string) self::date($year['date_end']);
            $rows = $months[(int) $year['id']] ?? [];
            $complete = self::monthsCover($rows, $begin, $end);
            yield new SourceValue(
                key: $code,
                label: $code . ' — ' . (string) $year['name'],
                stats: new SourceStats(count: (int) $year['count_period'], countTotal: (int) $year['count_total']),
                sameCodeCandidate: (string) $year['short_name'],
                createValues: $complete ? [
                    'name' => (string) $year['short_name'],
                    'doc_number_prefix' => substr($code, -2),
                    'date_begin' => $begin,
                    'date_end' => $end,
                    'currency' => 'czk',
                ] : null,
                createChildren: $complete ? [self::MONTHS_TABLE => $rows] : null,
                createBlocked: $complete ? null : self::MONTHS_INCOMPLETE,
            );
        }
    }

    /**
     * Pokrývají běžné měsíce (typ 1) celý rok bez mezer a překryvů?
     *
     * @param list<array{key: string, values: array<string, mixed>}> $rows v pořadí začátků
     */
    private static function monthsCover(array $rows, string $begin, string $end): bool
    {
        $next = $begin;
        $last = null;
        foreach ($rows as $row) {
            if ($row['values']['period_type'] !== 1) {
                continue;
            }
            if ($row['values']['date_begin'] !== $next) {
                return false;
            }
            $last = (string) $row['values']['date_end'];
            $next = (new \DateTimeImmutable($last))->modify('+1 day')->format('Y-m-d');
        }
        return $last === $end;
    }

    /**
     * Typy položek zdroje jako druhy položek. „Použitý“ je typ, jehož
     * položka je na dokladu převáděného období.
     *
     * @return iterable<SourceValue>
     */
    private function itemKindValues(RawSnapshotReader $raw, ImportPeriod $period): iterable
    {
        $rows = $raw->connection()->query(
            'SELECT t.[code], t.[name], t.[item_type],'
            . ' COUNT(DISTINCT i.[id]) AS [count_total],'
            . ' COUNT(DISTINCT IF(d.[doc_date] BETWEEN %s AND %s, i.[id], NULL)) AS [count_period]'
            . ' FROM [item_types] t LEFT JOIN [items] i ON i.[type] = t.[id]'
            . ' LEFT JOIN [doc_items] di ON di.[item] = i.[id] LEFT JOIN [docs] d ON d.[id] = di.[doc]'
            . ' GROUP BY t.[id], t.[code], t.[name], t.[item_type] ORDER BY t.[code]',
            $period->fromOrMin(),
            $period->to,
        )->fetchAll();
        foreach ($rows as $row) {
            $code = (string) $row['code'];
            yield new SourceValue(
                key: $code,
                label: $code . ' — ' . (string) $row['name'],
                stats: new SourceStats(count: (int) $row['count_period'], countTotal: (int) $row['count_total']),
                sameCodeCandidate: $code,
                createValues: ['code' => $code, 'name' => (string) $row['name'], 'item_type' => (int) $row['item_type']],
            );
        }
    }

    /**
     * Položky (#185 D106). Id druhu, jednotky a účtu v cíli zná až
     * převodník — konektor posílá odkazy.
     *
     * @return iterable<SourceValue>
     */
    private function itemValues(RawSnapshotReader $raw, ImportPeriod $period): iterable
    {
        $from = $period->fromOrMin();
        $to = $period->to;
        $rows = $raw->connection()->query(
            'SELECT i.[ident], i.[code], i.[name], i.[unit], t.[code] AS [type_code], a.[number] AS [account_number],'
            . ' COUNT(d.[id]) AS [count_total],'
            . ' COALESCE(SUM(d.[doc_date] BETWEEN %s AND %s), 0) AS [count_period],'
            . ' MIN(IF(d.[doc_date] BETWEEN %s AND %s, d.[doc_date], NULL)) AS [first_use],'
            . ' MAX(IF(d.[doc_date] BETWEEN %s AND %s, d.[doc_date], NULL)) AS [last_use],'
            . ' MAX(d.[doc_date]) AS [last_use_total]'
            . ' FROM [items] i JOIN [item_types] t ON t.[id] = i.[type]'
            . ' LEFT JOIN [accounts] a ON a.[id] = i.[account]'
            . ' LEFT JOIN [doc_items] di ON di.[item] = i.[id] LEFT JOIN [docs] d ON d.[id] = di.[doc]'
            . ' GROUP BY i.[id], i.[ident], i.[code], i.[name], i.[unit], t.[code], a.[number] ORDER BY i.[ident]',
            $from, $to, $from, $to, $from, $to,
        )->fetchAll();
        foreach ($rows as $row) {
            $ident = (string) $row['ident'];
            $createValues = [
                'code' => (string) $row['code'],
                'name' => (string) $row['name'],
                'item_kind' => ['map' => self::MAP_ITEM_KINDS, 'key' => (string) $row['type_code']],
                'unit' => ['ref' => '@system_code:' . (string) $row['unit']],
            ];
            if ($row['account_number'] !== null) {
                $createValues['accounting_account'] = ['map' => self::MAP_ACCOUNTS, 'key' => (string) $row['account_number']];
            }
            yield new SourceValue(
                key: $ident,
                label: $ident . ' — ' . (string) $row['name'],
                stats: new SourceStats(
                    count: (int) $row['count_period'],
                    countTotal: (int) $row['count_total'],
                    firstUse: self::date($row['first_use']),
                    lastUse: self::date($row['last_use']),
                    lastUseTotal: self::date($row['last_use_total']),
                ),
                createValues: $createValues,
            );
        }
    }

    /**
     * Číselné řady dokladů (#185 D110). Klíč je `ident` řady ve zdroji, kód
     * řady v cíli nese `code`; vzorec čísla má `%C` jen u řady s kódem
     * v čísle. Řada druhu dokladu, který Nový Shipard nemá, je blokovaná.
     *
     * @return iterable<SourceValue>
     */
    private function numberSeriesValues(RawSnapshotReader $raw, ImportPeriod $period): iterable
    {
        $from = $period->fromOrMin();
        $to = $period->to;
        $rows = $raw->connection()->query(
            'SELECT s.[ident], s.[code], s.[name], s.[doc_kind], s.[number_code],'
            . ' COUNT(d.[id]) AS [count_total],'
            . ' COALESCE(SUM(d.[doc_date] BETWEEN %s AND %s), 0) AS [count_period],'
            . ' MIN(IF(d.[doc_date] BETWEEN %s AND %s, d.[doc_date], NULL)) AS [first_use],'
            . ' MAX(IF(d.[doc_date] BETWEEN %s AND %s, d.[doc_date], NULL)) AS [last_use],'
            . ' MAX(d.[doc_date]) AS [last_use_total]'
            . ' FROM [number_series] s LEFT JOIN [docs] d ON d.[series] = s.[id]'
            . ' GROUP BY s.[id], s.[ident], s.[code], s.[name], s.[doc_kind], s.[number_code] ORDER BY s.[ident]',
            $from, $to, $from, $to, $from, $to,
        )->fetchAll();
        foreach ($rows as $row) {
            $ident = (string) $row['ident'];
            $code = (string) $row['code'];
            $docType = self::SERIES_DOC_TYPES[(string) $row['doc_kind']] ?? null;
            $numberCode = $row['number_code'] === null ? null : (string) $row['number_code'];
            yield new SourceValue(
                key: $ident,
                label: $code . ' — ' . (string) $row['name'],
                stats: new SourceStats(
                    count: (int) $row['count_period'],
                    countTotal: (int) $row['count_total'],
                    firstUse: self::date($row['first_use']),
                    lastUse: self::date($row['last_use']),
                    lastUseTotal: self::date($row['last_use_total']),
                ),
                sameCodeCandidate: $code,
                createValues: $docType === null ? null : [
                    'code' => $code,
                    'doc_type' => $docType,
                    'name' => (string) $row['name'],
                    'doc_number_code' => $numberCode,
                    'doc_number_pattern' => $numberCode === null ? '%D%y%4' : '%D%y%C%4',
                    'reset_scope' => 'fiscal_year',
                ],
                createBlocked: $docType === null ? self::SERIES_TYPE_UNKNOWN : null,
            );
        }
    }

    /** @return iterable<SourceValue> účty se statistikou řádků deníku */
    private function accountValues(RawSnapshotReader $raw, ImportPeriod $period): iterable
    {
        $from = $period->fromOrMin();
        $to = $period->to;

        $rows = $raw->connection()->query(
            'SELECT a.[number], a.[name],'
            . ' COUNT(j.[id]) AS [count_total],'
            . ' COALESCE(SUM(j.[doc_date] BETWEEN %s AND %s), 0) AS [count_period],'
            . ' SUM(IF(j.[doc_date] BETWEEN %s AND %s, j.[debit] + j.[credit], NULL)) AS [amount_period],'
            . ' MIN(IF(j.[doc_date] BETWEEN %s AND %s, j.[doc_date], NULL)) AS [first_use],'
            . ' MAX(IF(j.[doc_date] BETWEEN %s AND %s, j.[doc_date], NULL)) AS [last_use],'
            . ' MAX(j.[doc_date]) AS [last_use_total]'
            . ' FROM [accounts] a LEFT JOIN [journal] j ON j.[account] = a.[id]'
            . ' GROUP BY a.[id], a.[number], a.[name] ORDER BY a.[number]',
            $from, $to, $from, $to, $from, $to, $from, $to,
        )->fetchAll();

        foreach ($rows as $row) {
            $number = (string) $row['number'];
            $name = (string) $row['name'];
            yield new SourceValue(
                key: $number,
                label: $number . ' — ' . $name,
                stats: new SourceStats(
                    count: (int) $row['count_period'],
                    countTotal: (int) $row['count_total'],
                    amount: $row['amount_period'] === null ? null : (float) $row['amount_period'],
                    firstUse: self::date($row['first_use']),
                    lastUse: self::date($row['last_use']),
                    lastUseTotal: self::date($row['last_use_total']),
                ),
                sameCodeCandidate: $number,
                createValues: ['number' => $number, 'name' => $name],
            );
        }
    }

    private static function date(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : substr((string) $value, 0, 10);
    }
}
