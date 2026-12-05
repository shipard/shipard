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
use Shipard\Module\Imports\Core\Connector\RecordDefinition;
use Shipard\Module\Imports\Core\Connector\RecordFilter;
use Shipard\Module\Imports\Core\Connector\RecordGroup;
use Shipard\Module\Imports\Core\Connector\RecordKey;
use Shipard\Module\Imports\Core\Connector\RecordSource;
use Shipard\Module\Imports\Core\Connector\SettingProposal;
use Shipard\Module\Imports\Core\Connector\SettingsSource;
use Shipard\Module\Imports\Core\Connector\SourceFiscalYear;
use Shipard\Module\Imports\Core\Connector\SourceRecord;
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
 *   (`createBlocked`),
 * - `places` — místa (#185 D121, D123), první mapa se stromem: druh místa
 *   posílá odkazem `@system_code:<typ>` a nadřazené místo odkazem na
 *   položku **téže** mapy. Klíč je `ident` zdroje, kód může mít dvě místa
 *   stejný. „Použité“ je místo, které zdroj nemá v archivu; kandidáta
 *   „stejný kód“ mapa nedává (kód je jedinečný jen mezi sourozenci).
 *
 * Doklady pro oblast záznamů `documents` ({@see RecordSource}, #185 D113)
 * čte z tabulek `rec_docs` a `rec_doc_rows` — zvlášť od tabulky `docs`,
 * která krmí statistiky použití map. Skupiny jsou druhy dokladu zdroje:
 * faktury vydané, faktury přijaté a účetní doklady se převádějí, druh,
 * který Nový Shipard nemá, a smazané doklady ne. Pokyn je doklad výměnného
 * formátu v importním módu a všechny odkazy nese jako položku mapy
 * (`{map, key}`): řadu, partnera, registraci DPH, vlastní účet, středisko,
 * položku a účet řádku. Potvrzený doklad konektor převést neumí
 * (`blocked`). Volba `recordsGenerate` konfiguračního souboru přidá
 * k dokladům fixtury generované účetní doklady — pro test paměti a času;
 * volba `recordsBroken` záznam mimo pravidla a hodnotu, která záznamem není.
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
final class TestSystemConnector implements ImportConnector, AccountTurnoverSource, TransportOffering, SettingsSource, AreaModeSource, RecordSource
{
    /** Oblast záznamů plánu převodu, kterou konektor plní. */
    public const AREA_DOCUMENTS = 'documents';
    public const DOCUMENT_FORMAT = 'shpd.docs.document.v1';
    /** Druh dokladu zdroje → typ dokladu výměnného formátu. */
    public const RECORD_DOC_TYPES = ['FV' => 'invoiceIssued', 'FP' => 'invoiceReceived', 'UD' => 'accountingDocument'];
    public const RECORD_GROUP_NAMES = [
        'FV' => ['Issued invoices', 'Faktury vydané'],
        'FP' => ['Received invoices', 'Faktury přijaté'],
        'UD' => ['Accounting documents', 'Účetní doklady'],
    ];
    /** Skupina smazaných dokladů — nepřevádí se. */
    public const RECORD_GROUP_DELETED = 'deleted';
    public const RECORD_KIND_UNKNOWN = 'Typ dokladu Nový Shipard nemá.';
    public const RECORD_DELETED = 'Smazané doklady se nepřevádějí.';
    public const RECORD_CONFIRMED = 'Doklad je ve zdroji jen potvrzený — nejdřív ho tam dokonči.';
    /** Volba souboru: počet generovaných účetních dokladů navíc (test paměti a času). */
    public const OPTION_RECORDS_GENERATE = 'recordsGenerate';
    /** Volba souboru: prefix klíčů generovaných dokladů. */
    public const OPTION_RECORDS_PREFIX = 'recordsPrefix';
    /**
     * Volba souboru: konektor s chybou — navíc dodá záznam `<prefix>BAD`
     * mimo pravidla záznamů (pokyn nese `source`) a jednu hodnotu, která
     * záznamem není.
     */
    public const OPTION_RECORDS_BROKEN = 'recordsBroken';
    /** Hlavičky dokladů se čtou po dávkách — řádky jedním dotazem na dávku. */
    private const RECORDS_BATCH = 200;

    public function recordDefinitions(): array
    {
        return [new RecordDefinition(self::AREA_DOCUMENTS, self::DOCUMENT_FORMAT)];
    }

    public function recordGroups(string $area, RawSnapshotReader $raw, ImportPeriod $period): array
    {
        $rows = $raw->connection()->query(
            "SELECT IF([state] = 'deleted', %s, [doc_kind]) AS [grp], COUNT(*) AS [cnt] FROM [rec_docs]"
            . ' WHERE [acc_date] BETWEEN %s AND %s GROUP BY [grp] ORDER BY [grp]',
            self::RECORD_GROUP_DELETED,
            $period->fromOrMin(),
            $period->to,
        )->fetchAll();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(string) $row['grp']] = (int) $row['cnt'];
        }
        $counts['UD'] = ($counts['UD'] ?? 0) + $this->generatedCount($raw);

        $groups = [];
        foreach ($counts as $id => $count) {
            if ($count === 0) {
                continue;
            }
            $groups[] = match (true) {
                $id === self::RECORD_GROUP_DELETED => new RecordGroup(
                    $id, 'Deleted documents', $count, ['cs' => 'Smazané doklady', 'en' => 'Deleted documents'], false, self::RECORD_DELETED,
                ),
                isset(self::RECORD_DOC_TYPES[$id]) => new RecordGroup(
                    $id, self::RECORD_GROUP_NAMES[$id][0], $count, ['cs' => self::RECORD_GROUP_NAMES[$id][1], 'en' => self::RECORD_GROUP_NAMES[$id][0]],
                ),
                default => new RecordGroup($id, 'Documents ' . $id, $count, ['cs' => 'Doklady ' . $id], false, self::RECORD_KIND_UNKNOWN),
            };
        }
        return $groups;
    }

    public function recordKeys(string $area, RawSnapshotReader $raw, ImportPeriod $period): iterable
    {
        $rows = $raw->connection()->query(
            "SELECT [ident], [doc_kind] FROM [rec_docs] WHERE [state] <> 'deleted' AND [doc_kind] IN %in"
            . ' AND [acc_date] BETWEEN %s AND %s ORDER BY [acc_date], [ident]',
            array_keys(self::RECORD_DOC_TYPES),
            $period->fromOrMin(),
            $period->to,
        );
        foreach ($rows as $row) {
            yield new RecordKey((string) $row['ident'], (string) $row['doc_kind']);
        }
        $prefix = $this->generatedPrefix($raw);
        for ($n = 1, $count = $this->generatedCount($raw); $n <= $count; $n++) {
            yield new RecordKey(self::generatedKey($prefix, $n), 'UD');
        }
        if ($this->broken($raw)) {
            yield new RecordKey($prefix . 'BAD', 'UD');
        }
    }

    public function records(string $area, RawSnapshotReader $raw, ImportPeriod $period, RecordFilter $filter): iterable
    {
        $db = $raw->connection();
        $lookup = static function (string $sql) use ($db): array {
            $map = [];
            foreach ($db->query($sql)->fetchAll() as $row) {
                $map[(int) $row['id']] = $row;
            }
            return $map;
        };
        $persons = $lookup('SELECT [id], [code], [name], [company_id], [vat_id] FROM [persons]');
        $series = $lookup('SELECT [id], [ident] FROM [number_series]');
        $costCenters = $lookup('SELECT [id], [code] FROM [cost_centers]');
        $bankAccounts = $lookup('SELECT [id], [code] FROM [bank_accounts]');
        $items = $lookup('SELECT [id], [ident], [unit] FROM [items]');
        $accounts = $lookup('SELECT [id], [number] FROM [accounts]');
        $registrations = $db->query('SELECT [code], [valid_from], [valid_to] FROM [vat_registrations] ORDER BY [id]')->fetchAll();

        $yielded = 0;
        $offset = 0;
        while (true) {
            $docs = $db->query(
                "SELECT * FROM [rec_docs] WHERE [state] <> 'deleted' AND [doc_kind] IN %in AND [acc_date] BETWEEN %s AND %s"
                . ' ORDER BY [acc_date], [ident] %lmt %ofs',
                array_keys(self::RECORD_DOC_TYPES),
                $period->fromOrMin(),
                $period->to,
                self::RECORDS_BATCH,
                $offset,
            )->fetchAll();
            if ($docs === []) {
                break;
            }
            $offset += count($docs);

            $rowsOf = [];
            foreach ($db->query('SELECT * FROM [rec_doc_rows] WHERE [doc] IN %in ORDER BY [doc], [id]', array_map(static fn ($doc): int => (int) $doc['id'], $docs)) as $row) {
                $rowsOf[(int) $row['doc']][] = $row;
            }

            foreach ($docs as $doc) {
                $key = (string) $doc['ident'];
                $kind = (string) $doc['doc_kind'];
                $date = (string) self::date($doc['acc_date']);
                if (!$filter->matches($key, $kind, $date)) {
                    continue;
                }
                if ($filter->limit !== null && $yielded >= $filter->limit) {
                    return;
                }
                $yielded++;
                if ((string) $doc['state'] === 'confirmed') {
                    yield new SourceRecord($key, $kind, (string) $doc['doc_number'], $date, blocked: self::RECORD_CONFIRMED);
                    continue;
                }
                yield new SourceRecord($key, $kind, (string) $doc['doc_number'], $date, payload: self::documentPayload(
                    $doc,
                    $rowsOf[(int) $doc['id']] ?? [],
                    $persons,
                    $series,
                    $costCenters,
                    $bankAccounts,
                    $items,
                    $accounts,
                    $registrations,
                ));
            }
        }

        if ($this->broken($raw) && $filter->matches($this->generatedPrefix($raw) . 'BAD', 'UD', $period->to)) {
            yield new SourceRecord($this->generatedPrefix($raw) . 'BAD', 'UD', 'BAD', $period->to, payload: [
                'format' => 'shpd.docs.document',
                'source' => ['kind' => 'api', 'ref' => 'x'],
            ]);
            yield 'not a record';
        }

        // Generované doklady účtují na první dva účty zdroje — odkazem na mapu účtů.
        $numbers = array_map(static fn ($account): string => (string) $account['number'], array_values($accounts));
        $prefix = $this->generatedPrefix($raw);
        for ($n = 1, $count = $this->generatedCount($raw); $n <= $count; $n++) {
            $key = self::generatedKey($prefix, $n);
            $date = self::generatedDate($period, $n);
            if (!$filter->matches($key, 'UD', $date)) {
                continue;
            }
            if ($filter->limit !== null && $yielded >= $filter->limit) {
                return;
            }
            $yielded++;
            yield new SourceRecord($key, 'UD', 'GEN-' . $n, $date, payload: [
                'format' => 'shpd.docs.document',
                'formatVersion' => '1.0',
                'docType' => 'accountingDocument',
                'docText' => 'Generovaný doklad ' . $n,
                'dates' => ['issueDate' => $date, 'accountingDate' => $date],
                'currency' => 'CZK',
                'vat' => ['mode' => 'none'],
                'rows' => [
                    self::accountingRow(1, 'Generovaný řádek MD', (string) ($numbers[0] ?? ''), 'debit', 100.0 + $n),
                    self::accountingRow(2, 'Generovaný řádek D', (string) ($numbers[1] ?? ''), 'credit', 100.0 + $n),
                ],
                'applyOptions' => [
                    'targetDocState' => 40,
                    'author' => null,
                    'importNumber' => ['docNumber' => 'GEN-' . $n, 'sequenceNumber' => null],
                ],
            ]);
        }
    }

    /**
     * Pokyn dokladu fixtury. Odkazy nese jako položky map — id v cíli zná
     * až převodník.
     *
     * @param \Dibi\Row|array<string, mixed> $doc
     * @param list<\Dibi\Row|array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    private static function documentPayload(
        \Dibi\Row|array $doc,
        array $rows,
        array $persons,
        array $series,
        array $costCenters,
        array $bankAccounts,
        array $items,
        array $accounts,
        array $registrations,
    ): array {
        $kind = (string) $doc['doc_kind'];
        $date = (string) self::date($doc['acc_date']);
        $number = (string) $doc['doc_number'];
        $withVat = (int) $doc['with_vat'] === 1;

        $payload = [
            'format' => 'shpd.docs.document',
            'formatVersion' => '1.0',
            'docType' => self::RECORD_DOC_TYPES[$kind],
            'docText' => (string) $doc['title'],
        ];
        if ($doc['series'] !== null && isset($series[(int) $doc['series']])) {
            $payload['numberSeries'] = ['map' => self::MAP_NUMBER_SERIES, 'key' => (string) $series[(int) $doc['series']]['ident']];
        }
        $person = $doc['partner'] === null ? null : ($persons[(int) $doc['partner']] ?? null);
        if ($person !== null && $kind !== 'UD') {
            $payload['selfParty'] = $kind === 'FV' ? 'supplier' : 'customer';
            $payload[$kind === 'FV' ? 'customer' : 'supplier'] = array_filter([
                'ref' => ['map' => self::MAP_PERSONS, 'key' => (string) $person['code']],
                'name' => (string) $person['name'],
                'country' => 'cz',
                'companyId' => $person['company_id'] === null ? null : (string) $person['company_id'],
                'vatId' => $person['vat_id'] === null ? null : (string) $person['vat_id'],
            ], static fn (mixed $value): bool => $value !== null);
        }
        if ($kind === 'FP') {
            $payload['docNumber'] = 'D' . $number;
        }
        $payload['dates'] = ['issueDate' => $date, 'dueDate' => $date, 'accountingDate' => $date];
        if ($withVat) {
            $payload['dates'] += ['taxPointDate' => $date, 'vatObligationDate' => $date];
        }
        $payload['currency'] = 'CZK';
        $payload['vat'] = ['mode' => 'none'];
        if ($withVat) {
            $payload['vat'] = ['mode' => 'fromBase', 'place' => 'domestic'];
            foreach ($registrations as $registration) {
                $from = self::date($registration['valid_from']);
                $to = self::date($registration['valid_to']);
                if (($from === null || $from <= $date) && ($to === null || $to >= $date)) {
                    $payload['vat']['registration'] = ['map' => self::MAP_VAT_REGISTRATIONS, 'key' => (string) $registration['code']];
                    break;
                }
            }
        }
        if ($kind !== 'UD') {
            $payload['payment'] = ['method' => 'bankTransfer'];
            if ($doc['bank_account'] !== null && isset($bankAccounts[(int) $doc['bank_account']])) {
                $payload['payment']['ownBankAccount'] = ['map' => self::MAP_BANK_ACCOUNTS, 'key' => (string) $bankAccounts[(int) $doc['bank_account']]['code']];
            }
        }
        if ($doc['cost_center'] !== null && isset($costCenters[(int) $doc['cost_center']])) {
            $payload['dimensions'] = ['costCenter' => ['map' => self::MAP_COST_CENTERS, 'key' => (string) $costCenters[(int) $doc['cost_center']]['code']]];
        }

        $payload['rows'] = [];
        foreach ($rows as $position => $row) {
            $amount = round((float) $row['quantity'] * (float) $row['unit_price'], 2);
            if ($row['account'] !== null) {
                $payload['rows'][] = self::accountingRow(
                    $position + 1,
                    (string) $row['text'],
                    (string) ($accounts[(int) $row['account']]['number'] ?? ''),
                    (string) $row['side'] === 'D' ? 'debit' : 'credit',
                    $amount,
                );
                continue;
            }
            $item = $items[(int) $row['item']] ?? null;
            $payload['rows'][] = array_filter([
                'rowKind' => 'item',
                'orderPos' => $position + 1,
                'item' => $item === null ? null : ['map' => self::MAP_ITEMS, 'key' => (string) $item['ident']],
                'description' => (string) $row['text'],
                'unit' => $item === null ? null : (string) $item['unit'],
                'quantity' => (float) $row['quantity'],
                'unitPrice' => (float) $row['unit_price'],
                'priceCalcMode' => 'fromUnitPrice',
                'vat' => $withVat ? ['code' => $row['vat_code'] === null ? null : (string) $row['vat_code']] : null,
            ], static fn (mixed $value): bool => $value !== null);
        }

        // Pořadí čísla: koncové číslice čísla dokladu — jestli sedí do vzorce řady, ověří převodník (D111).
        $sequence = preg_match('/(\d{1,4})$/', $number, $m) === 1 ? (int) $m[1] : null;
        $payload['applyOptions'] = [
            'targetDocState' => 40,
            'author' => null,
            'importNumber' => ['docNumber' => $number, 'sequenceNumber' => $sequence],
        ];
        return $payload;
    }

    /**
     * Řádek účetního dokladu; účet odkazem na položku mapy účtů.
     *
     * @param string $account číslo účtu ve zdroji
     * @return array<string, mixed>
     */
    private static function accountingRow(int $position, string $text, string $account, string $side, float $amount): array
    {
        return [
            'rowKind' => 'item',
            'operation' => 'acc.record',
            'orderPos' => $position,
            'description' => $text,
            'unitPrice' => 0.0,
            'totalPrice' => $amount,
            'priceCalcMode' => 'fromTotal',
            'account' => ['map' => self::MAP_ACCOUNTS, 'key' => $account],
            'accSide' => $side,
        ];
    }

    /** Počet generovaných dokladů navíc — jen s volbou v konfiguračním souboru snímku. */
    private function generatedCount(RawSnapshotReader $raw): int
    {
        $count = ($raw->configJson(self::OPTIONS_FILE) ?? [])[self::OPTION_RECORDS_GENERATE] ?? 0;
        return is_int($count) && $count > 0 ? $count : 0;
    }

    private function broken(RawSnapshotReader $raw): bool
    {
        return (($raw->configJson(self::OPTIONS_FILE) ?? [])[self::OPTION_RECORDS_BROKEN] ?? false) === true;
    }

    /** Prefix klíčů generovaných dokladů — test jím odliší svůj běh od ostatních. */
    private function generatedPrefix(RawSnapshotReader $raw): string
    {
        $prefix = ($raw->configJson(self::OPTIONS_FILE) ?? [])[self::OPTION_RECORDS_PREFIX] ?? '';
        return is_string($prefix) ? $prefix : '';
    }

    private static function generatedKey(string $prefix, int $n): string
    {
        return sprintf('%sGEN-%06d', $prefix, $n);
    }

    /** Datum generovaného dokladu: dny od začátku období, po roce znovu od začátku. */
    private static function generatedDate(ImportPeriod $period, int $n): string
    {
        $begin = new \DateTimeImmutable($period->from ?? '2023-01-01');
        $day = $begin->modify('+' . ($n % 365) . ' days')->format('Y-m-d');
        return $day > $period->to ? $period->to : $day;
    }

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
    public const MAP_PLACES = 'places';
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
            new MapDefinition(
                id: self::MAP_PLACES,
                name: 'Places',
                targetTable: 'base_places_places',
                names: ['cs' => 'Místa', 'en' => 'Places'],
                order: 70,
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
        if ($mapId === self::MAP_PLACES) {
            yield from $this->placeValues($raw);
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
     * Místa (#185 D121, D123). Id druhu a nadřazeného místa v cíli zná až
     * převodník — konektor posílá odkazy; nadřazené místo je položka téže
     * mapy. Místo v archivu zdroje je „nepoužité“.
     *
     * @return iterable<SourceValue>
     */
    private function placeValues(RawSnapshotReader $raw): iterable
    {
        $rows = $raw->connection()->query(
            'SELECT p.[ident], p.[code], p.[name], p.[type], p.[archived], u.[ident] AS [parent_ident]'
            . ' FROM [places] p LEFT JOIN [places] u ON u.[id] = p.[parent] ORDER BY p.[id]',
        )->fetchAll();
        foreach ($rows as $row) {
            $ident = (string) $row['ident'];
            $createValues = [
                'code' => (string) $row['code'],
                'name' => (string) $row['name'],
                'kind' => ['ref' => '@system_code:' . (string) $row['type']],
            ];
            if ($row['parent_ident'] !== null) {
                $createValues['parent'] = ['map' => self::MAP_PLACES, 'key' => (string) $row['parent_ident']];
            }
            yield new SourceValue(
                key: $ident,
                label: $ident . ' — ' . (string) $row['name'],
                stats: new SourceStats(count: (int) $row['archived'] === 1 ? 0 : 1, countTotal: 1),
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
