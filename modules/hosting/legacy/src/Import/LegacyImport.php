<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Legacy\Import;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\NestedTransaction;
use Shipard\Core\Document\TableGateway;
use Shipard\Module\Hosting\Core\AddressKeys\AddressKeyRegistry;
use Shipard\Module\Hosting\Core\AddressKeys\AddressKeyShape;
use Shipard\Module\Hosting\Core\AddressKeys\KeyCollision;
use Shipard\Module\Hosting\Legacy\LegacyDataSourceDocument;
use Shipard\Module\Hosting\Legacy\LegacyKeys;
use Shipard\Module\Hosting\Legacy\LegacySystems;

/**
 * Import starých zdrojů dat (#191 D22; kontrakt `docs/hosting.md` §5.3c →
 * Import). Dvě fáze: `plan()` přečte a ověří celý soubor a nic nezapíše;
 * `apply()` zapíše plán bez chyb v jedné transakci cestou dokumentu tabulky
 * (validace dokumentu je druhá pojistka). Páruje se podle (`system`,
 * `sourceId`) bez ohledu na velikost písmen jako unikátní index.
 *
 * - Nový řádek vznikne v Konceptu. Existující se aktualizuje (název, adresa,
 *   server, `web_id`, aliasy, správce); chybějící nepovinné pole = prázdná
 *   hodnota. Stav zůstává. Řádek v koši se přeskočí, řádky systému mimo
 *   soubor se jen vypíší.
 * - `webId`, který nesplní pravidla `web_id`, jde mezi aliasy s varováním —
 *   kromě hodnoty, kterou už párovaný řádek má (historické `web_id`
 *   projdou jako ve validaci dokumentu).
 * - Kolize klíčů: v souboru vždy, proti registru adresních klíčů u klíčů,
 *   které řádek ještě nedrží (registr vlastní řádek vynechává).
 */
final class LegacyImport
{
    public const string FORMAT = 'shpd.hosting.dataSourcesImport.v1';

    private const array TOP_KEYS = ['format', 'system', 'exportedAt', 'dataSources'];

    private const array ITEM_KEYS = ['sourceId', 'name', 'webId', 'aliases', 'url', 'server', 'admin'];

    private const array ADMIN_KEYS = ['email', 'name'];

    /** Délky sloupců (`hosting_legacy_data_sources.jsonc`). */
    private const array LENGTHS = [
        'name' => 200,
        'url_app' => 200,
        'source_server' => 100,
        'aliases' => 250,
        'admin_email' => 200,
        'admin_name' => 200,
    ];

    /** Sloupec → pole položky souboru (cesta nálezu). */
    private const array COLUMN_FIELDS = [
        'source_id' => 'sourceId',
        'name' => 'name',
        'web_id' => 'webId',
        'aliases' => 'aliases',
        'url_app' => 'url',
        'source_server' => 'server',
        'admin_email' => 'admin.email',
        'admin_name' => 'admin.name',
    ];

    /** Sloupce, které import vlastní a porovnává. */
    public const array COLUMNS = [
        'source_id', 'name', 'url_app', 'source_server', 'web_id', 'aliases', 'admin_email', 'admin_name',
    ];

    /**
     * @param \Closure(string): iterable<array<string, mixed>> $loadSystemRows
     *        řádky evidence daného systému se sloupci id, docState a COLUMNS
     */
    public function __construct(
        private readonly LegacySystems $systems,
        private readonly AddressKeyRegistry $registry,
        private readonly \Closure $loadSystemRows,
    ) {
    }

    public static function fromDb(DataSourceConnection $db, LegacySystems $systems): self
    {
        return new self(
            $systems,
            new AddressKeyRegistry($db),
            static fn (string $system): iterable => $db->fetchAll(
                'SELECT `id`, `docState`, `' . implode('`, `', self::COLUMNS) . '`'
                . ' FROM `' . LegacyKeys::TABLE . '` WHERE `system` = %s ORDER BY `id`',
                $system,
            ),
        );
    }

    /**
     * Přečte a ověří soubor. Nic nezapisuje.
     *
     * @param mixed $payload dekódovaný JSON
     */
    public function plan(mixed $payload): ImportPlan
    {
        $errors = [];
        $warnings = [];

        if (!is_array($payload) || array_is_list($payload)) {
            return new ImportPlan('', [], [], [new ImportFinding('', 'format', 'The file is not a JSON object.')], []);
        }
        foreach (array_diff(array_keys($payload), self::TOP_KEYS) as $key) {
            $errors[] = new ImportFinding((string) $key, 'unknownKey', "Unknown key \"{$key}\".");
        }
        if (($payload['format'] ?? null) !== self::FORMAT) {
            $errors[] = new ImportFinding('format', 'format', 'Expected format "' . self::FORMAT . '".');
        }

        $system = $payload['system'] ?? null;
        if (!is_string($system) || !$this->systems->has($system)) {
            $errors[] = new ImportFinding('system', 'system', 'Unknown system (cfgItem ' . LegacySystems::CFG_ITEM . ').');
            $system = is_string($system) ? $system : '';
        }
        if (array_key_exists('exportedAt', $payload) && !is_string($payload['exportedAt'])) {
            $errors[] = new ImportFinding('exportedAt', 'invalid', 'Expected a string.');
        }

        $list = $payload['dataSources'] ?? null;
        if (!is_array($list) || !array_is_list($list)) {
            $errors[] = new ImportFinding('dataSources', 'format', 'Expected a list of data sources.');
            return new ImportPlan($system, [], [], $errors, $warnings);
        }
        if ($errors !== []) {
            return new ImportPlan($system, [], [], $errors, $warnings);
        }

        // Řádky systému podle source_id (malými písmeny, jako unikátní index).
        $existing = [];
        foreach (($this->loadSystemRows)($system) as $row) {
            $row = self::rowToArray($row);
            $existing[AddressKeyShape::normalize((string) ($row['source_id'] ?? ''))] = $row;
        }

        /** @var array<int, array<string, mixed>> $candidates index → hodnoty sloupců */
        $candidates = [];
        $seenSourceIds = [];
        foreach ($list as $index => $item) {
            $values = $this->readItem($item, (int) $index, $existing, $errors, $warnings);
            if ($values === null) {
                continue;
            }
            $sourceKey = AddressKeyShape::normalize($values['source_id']);
            if (isset($seenSourceIds[$sourceKey])) {
                $errors[] = new ImportFinding(
                    "dataSources.{$index}.sourceId",
                    'duplicate',
                    "sourceId {$values['source_id']} is already at dataSources.{$seenSourceIds[$sourceKey]}.",
                );
                continue;
            }
            $seenSourceIds[$sourceKey] = $index;
            $candidates[$index] = $values;
        }

        $items = [];
        foreach ($candidates as $index => $values) {
            $row = $existing[AddressKeyShape::normalize($values['source_id'])] ?? null;
            $items[$index] = $this->itemFor($index, $values, $row);
        }

        $this->checkFileCollisions($items, $errors);
        $this->checkRegistryCollisions($items, $errors);

        $missing = [];
        foreach ($existing as $sourceKey => $row) {
            if (!isset($seenSourceIds[$sourceKey]) && (int) $row['docState'] !== 90) {
                $missing[] = (string) $row['source_id'];
            }
        }

        return new ImportPlan($system, array_values($items), $missing, $errors, $warnings);
    }

    /**
     * Zapíše plán bez chyb v jedné transakci. Chyba validace dokumentu =
     * rollback celého importu a plán s nálezem na cestě položky.
     */
    public function apply(ImportPlan $plan, TableGateway $gateway, \Dibi\Connection $db): ImportPlan
    {
        if ($plan->hasErrors()) {
            return $plan;
        }
        $failed = [];
        try {
            NestedTransaction::run($db, function () use ($plan, $gateway, &$failed): void {
                foreach ($plan->items as $item) {
                    if ($item->action !== ImportItem::CREATE && $item->action !== ImportItem::UPDATE) {
                        continue;
                    }
                    $result = $gateway->saveDocument($item->saveData($plan->system));
                    if ($result->isSuccess()) {
                        continue;
                    }
                    $failed = $this->saveFindings($item, $result->getValidation()?->toArray() ?? [], $result->getErrorMessage());
                    throw new \RuntimeException('import rollback');
                }
            });
        } catch (\Throwable $e) {
            // Rollback už proběhl v NestedTransaction; jiná chyba než
            // validace dokumentu jde dál.
            if ($failed === []) {
                throw $e;
            }
            return $plan->withErrors($failed);
        }
        return $plan;
    }

    /**
     * @param array<string, array<string, mixed>> $existing
     * @param list<ImportFinding> $errors
     * @param list<ImportFinding> $warnings
     * @return array<string, mixed>|null hodnoty sloupců, null = chyba položky
     */
    private function readItem(mixed $item, int $index, array $existing, array &$errors, array &$warnings): ?array
    {
        $path = "dataSources.{$index}";
        if (!is_array($item) || array_is_list($item) && $item !== []) {
            $errors[] = new ImportFinding($path, 'format', 'Expected an object.');
            return null;
        }
        $before = count($errors);
        foreach (array_diff(array_keys($item), self::ITEM_KEYS) as $key) {
            $errors[] = new ImportFinding("{$path}.{$key}", 'unknownKey', "Unknown key \"{$key}\".");
        }

        $sourceId = $item['sourceId'] ?? null;
        if (!is_string($sourceId) || trim($sourceId) === '') {
            $errors[] = new ImportFinding("{$path}.sourceId", 'required', 'sourceId is required (string).');
            return null;
        }
        $sourceId = trim($sourceId);
        if (AddressKeyShape::check(AddressKeyShape::KIND_SOURCE_ID, AddressKeyShape::normalize($sourceId)) !== null) {
            $errors[] = new ImportFinding("{$path}.sourceId", 'invalid', 'sourceId: letters, digits and hyphen, at most 40 characters.');
            return null;
        }
        $row = $existing[AddressKeyShape::normalize($sourceId)] ?? null;

        $name = self::text($item, 'name', "{$path}.name", true, $errors);
        $url = self::text($item, 'url', "{$path}.url", true, $errors);
        if ($url !== null && !LegacyDataSourceDocument::isHttpsUrl($url)) {
            $errors[] = new ImportFinding("{$path}.url", 'invalid', 'url must be an https:// address.');
        }
        $server = self::text($item, 'server', "{$path}.server", false, $errors);

        $adminEmail = null;
        $adminName = null;
        if (array_key_exists('admin', $item) && $item['admin'] !== null) {
            $admin = $item['admin'];
            if (!is_array($admin) || array_is_list($admin) && $admin !== []) {
                $errors[] = new ImportFinding("{$path}.admin", 'format', 'Expected an object.');
            } else {
                foreach (array_diff(array_keys($admin), self::ADMIN_KEYS) as $key) {
                    $errors[] = new ImportFinding("{$path}.admin.{$key}", 'unknownKey', "Unknown key \"{$key}\".");
                }
                $adminEmail = self::text($admin, 'email', "{$path}.admin.email", false, $errors);
                if ($adminEmail !== null && filter_var($adminEmail, FILTER_VALIDATE_EMAIL) === false) {
                    $errors[] = new ImportFinding("{$path}.admin.email", 'invalid', 'admin.email is not a valid e-mail address.');
                }
                $adminName = self::text($admin, 'name', "{$path}.admin.name", false, $errors);
            }
        }

        // Aliasy a webId.
        $aliases = [];
        if (array_key_exists('aliases', $item) && $item['aliases'] !== null) {
            if (!is_array($item['aliases']) || !array_is_list($item['aliases'])) {
                $errors[] = new ImportFinding("{$path}.aliases", 'format', 'Expected a list of strings.');
            } else {
                foreach ($item['aliases'] as $i => $alias) {
                    if (!is_string($alias)) {
                        $errors[] = new ImportFinding("{$path}.aliases.{$i}", 'format', 'Expected a string.');
                        continue;
                    }
                    $normalized = AddressKeyShape::normalize($alias);
                    if ($normalized !== '' && LegacyKeys::invalidAliases([$normalized]) !== []) {
                        $errors[] = new ImportFinding("{$path}.aliases.{$i}", 'invalid', "Alias \"{$normalized}\": lowercase letters, digits and hyphen, at most 40 characters.");
                        continue;
                    }
                    $aliases[] = $normalized;
                }
            }
        }

        $webId = null;
        if (array_key_exists('webId', $item) && $item['webId'] !== null) {
            if (!is_string($item['webId'])) {
                $errors[] = new ImportFinding("{$path}.webId", 'format', 'Expected a string or null.');
            } else {
                $webId = AddressKeyShape::normalize($item['webId']);
                $webId = $webId === '' ? null : $webId;
            }
        }
        $currentWebId = $row !== null ? AddressKeyShape::normalize((string) ($row['web_id'] ?? '')) : '';
        // Pravidla pro každého — předpony `new-` / `old-` hlídá jen samoobsluha
        // portálu, evidenci starých zdrojů dat spravuje správce hostingu.
        if ($webId !== null && $webId !== $currentWebId && AddressKeyShape::checkWebId($webId) !== null) {
            if (LegacyKeys::invalidAliases([$webId]) !== []) {
                $errors[] = new ImportFinding("{$path}.webId", 'invalid', "webId \"{$webId}\" is neither a valid web id nor a valid alias.");
            } else {
                $warnings[] = new ImportFinding("{$path}.webId", ImportFinding::WEB_ID_TO_ALIAS, "webId \"{$webId}\" does not meet the web id rules — stored as an alias.");
                array_unshift($aliases, $webId);
                $webId = null;
            }
        }

        $ownKeys = array_filter([AddressKeyShape::normalize($sourceId), $webId]);
        $aliases = array_values(array_diff(LegacyKeys::parseAliases($aliases), $ownKeys));
        $aliasesText = LegacyKeys::formatAliases($aliases);

        $values = [
            'source_id' => $sourceId,
            'name' => $name,
            'url_app' => $url,
            'source_server' => $server,
            'web_id' => $webId,
            'aliases' => $aliasesText,
            'admin_email' => $adminEmail,
            'admin_name' => $adminName,
        ];
        foreach (self::LENGTHS as $column => $length) {
            if ($values[$column] !== null && mb_strlen((string) $values[$column]) > $length) {
                $errors[] = new ImportFinding("{$path}." . self::COLUMN_FIELDS[$column], 'tooLong', "At most {$length} characters.");
            }
        }

        return count($errors) === $before ? $values : null;
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed>|null $row párovaný řádek evidence
     */
    private function itemFor(int $index, array $values, ?array $row): ImportItem
    {
        if ($row === null) {
            return new ImportItem($index, $values['source_id'], ImportItem::CREATE, null, $values);
        }
        $rowId = (int) $row['id'];
        if ((int) $row['docState'] === 90) {
            return new ImportItem($index, $values['source_id'], ImportItem::TRASH_SKIPPED, $rowId, $values);
        }
        // source_id zůstává, jak je v evidenci (páruje se bez ohledu na velikost písmen).
        $values['source_id'] = (string) $row['source_id'];
        $changed = [];
        foreach (self::COLUMNS as $column) {
            $old = $row[$column] ?? null;
            $old = $old === '' ? null : $old;
            if ($values[$column] !== ($old === null ? null : (string) $old)) {
                $changed[] = $column;
            }
        }
        return new ImportItem(
            $index,
            $values['source_id'],
            $changed === [] ? ImportItem::UNCHANGED : ImportItem::UPDATE,
            $rowId,
            $values,
            $changed,
        );
    }

    /**
     * Žádný adresní klíč nesmí v souboru patřit dvěma položkám.
     *
     * @param array<int, ImportItem> $items
     * @param list<ImportFinding> $errors
     */
    private function checkFileCollisions(array $items, array &$errors): void
    {
        $owners = [];
        foreach ($items as $index => $item) {
            if ($item->action === ImportItem::TRASH_SKIPPED) {
                continue;
            }
            foreach (LegacyKeys::keysOf($item->values) as $key) {
                $owner = $owners[$key['key']] ?? null;
                if ($owner !== null && $owner !== $index) {
                    $errors[] = new ImportFinding(
                        "dataSources.{$index}." . self::COLUMN_FIELDS[LegacyKeys::columnOf($key['kind'])],
                        'duplicate',
                        "Key \"{$key['key']}\" is already used at dataSources.{$owner}.",
                    );
                    continue;
                }
                $owners[$key['key']] = $index;
            }
        }
    }

    /**
     * Klíče, které řádek ještě nedrží, nesmí v registru patřit nikomu jinému.
     *
     * @param array<int, ImportItem> $items
     * @param list<ImportFinding> $errors
     */
    private function checkRegistryCollisions(array $items, array &$errors): void
    {
        foreach ($items as $index => $item) {
            if ($item->action === ImportItem::TRASH_SKIPPED || $item->action === ImportItem::UNCHANGED) {
                continue;
            }
            $keys = LegacyKeys::keysOf($item->values);
            if ($keys === []) {
                continue;
            }
            $kindOf = array_column($keys, 'kind', 'key');
            $reported = [];
            foreach ($this->registry->collisions(LegacyKeys::OWNER, $item->rowId ?? 0, array_column($keys, 'key')) as $collision) {
                $field = self::COLUMN_FIELDS[LegacyKeys::columnOf((string) ($kindOf[$collision->key] ?? ''))];
                if (isset($reported[$field . ':' . $collision->key])) {
                    continue;
                }
                $reported[$field . ':' . $collision->key] = true;
                $errors[] = new ImportFinding("dataSources.{$index}.{$field}", 'duplicate', self::collisionMessage($collision));
            }
        }
    }

    private static function collisionMessage(KeyCollision $collision): string
    {
        if ($collision->isReserved()) {
            return sprintf('Key "%s" is a reserved name.', $collision->key);
        }
        return sprintf('Key "%s" is already taken by %s, row %d.', $collision->key, $collision->owner, $collision->ownerId);
    }

    /**
     * Chyby validace dokumentu při zápisu → nálezy s cestou položky.
     *
     * @param list<array<string, mixed>> $validation
     * @return list<ImportFinding>
     */
    private function saveFindings(ImportItem $item, array $validation, ?string $message): array
    {
        $path = "dataSources.{$item->index}";
        $findings = [];
        foreach ($validation as $error) {
            $column = (string) ($error['column'] ?? '');
            $field = self::COLUMN_FIELDS[$column] ?? $column;
            $findings[] = new ImportFinding(
                $field === '' || $field === '_form' ? $path : "{$path}.{$field}",
                strtolower((string) ($error['code'] ?? 'invalid')),
                (string) ($error['message'] ?? 'Invalid value.'),
            );
        }
        if ($findings === []) {
            $findings[] = new ImportFinding($path, 'saveFailed', $message ?? 'Saving the data source failed.');
        }
        return $findings;
    }

    /**
     * @param array<string, mixed> $data
     * @param list<ImportFinding> $errors
     */
    private static function text(array $data, string $key, string $path, bool $required, array &$errors): ?string
    {
        $value = $data[$key] ?? null;
        if ($value === null) {
            if ($required) {
                $errors[] = new ImportFinding($path, 'required', "{$key} is required.");
            }
            return null;
        }
        if (!is_string($value)) {
            $errors[] = new ImportFinding($path, 'format', 'Expected a string.');
            return null;
        }
        $value = trim($value);
        if ($value === '') {
            if ($required) {
                $errors[] = new ImportFinding($path, 'required', "{$key} is required.");
            }
            return null;
        }
        return $value;
    }

    /**
     * @param array<string, mixed>|\ArrayAccess<string, mixed>|object $row
     * @return array<string, mixed>
     */
    private static function rowToArray(mixed $row): array
    {
        if (is_array($row)) {
            return $row;
        }
        if ($row instanceof \Dibi\Row) {
            return $row->toArray();
        }
        return (array) $row;
    }
}
