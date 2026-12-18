<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Legacy\Conversion;

use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Document\DocumentResult;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\Form\EnumOptionsHelper;
use Shipard\Core\Module\InstallModuleRegistry;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\RecordAction\RecordAction;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionDialog;
use Shipard\Core\RecordAction\RecordActionField;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Hosting\Legacy\Import\ImportGateway;
use Shipard\Module\Hosting\Legacy\LegacyKeys;
use Shipard\Module\Hosting\Legacy\LegacySystems;

/**
 * Akce **Zahájit převod** na starém zdroji dat (#191 D35–D38,
 * docs/hosting.md §5.3d): založí v evidenci hostingu požadavek na nový
 * zdroj dat se sekcí `conversion` (zdroj dat vznikne v režimu převodu, se
 * zapnutým konektorem a spárovaným zdrojem převodu) a na starém zdroji dat
 * zapíše vazbu na něj. Nic jiného nedělá — zdroj dat založí agent
 * `hosting-sync` serveru při dalším běhu, ruční kroky na zdrojovém serveru
 * zůstávají správci.
 *
 * Dostupná je u řádku V pořádku, jehož systém má v číselníku sekci převodu
 * a který nemá otevřený převod ({@see OpenConversion}). Oba zápisy jdou
 * cestou dokumentů v jedné transakci; chyby dokumentu nového zdroje dat se
 * vracejí jako chyby polí dialogu.
 */
class StartConversionAction implements RecordAction
{
    public const string FIELD_NAME = 'name';
    public const string FIELD_WEB_ID = 'web_id';
    public const string FIELD_SERVER = 'server';
    public const string FIELD_OWNER = 'owner';
    public const string FIELD_INSTALL_MODULE = 'install_module';
    public const string FIELD_LANGUAGE = 'language';
    public const string FIELD_COUNTRY = 'country';
    public const string FIELD_SOURCE_SERVER = 'source_server';

    /**
     * Jméno zdrojového serveru — alias `ssh config`, který přenos snímku
     * použije. Tvar je shodný s tvarem aliasu přenosu (hlídá test); jde do
     * argv agenta, proto pevný konec.
     */
    public const string SOURCE_SERVER_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,62}\z/';

    /** Předpona web id nového zdroje dat převodu (#191 D9). */
    private const string WEB_ID_PREFIX = 'new-';

    private const int STATE_OK = 40;

    /** Ne-archivní stavy serveru (model core.system.docStatesArchive). */
    private const array LIVE_STATES = [10, 40, 80];

    /** Jazyky, které umí `ds-create --language`. */
    private const array LANGUAGES = ['cs', 'en'];

    private const string DEFAULT_LANGUAGE = 'cs';
    private const string DEFAULT_COUNTRY = 'cz';

    /** Pole dialogu, na která se mapují chyby sloupců dokumentu nového zdroje dat. */
    private const array DOCUMENT_FIELDS = [
        self::FIELD_NAME, self::FIELD_WEB_ID, self::FIELD_SERVER, self::FIELD_OWNER,
        self::FIELD_INSTALL_MODULE, self::FIELD_LANGUAGE, self::FIELD_COUNTRY,
    ];

    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        if ((int) ($record['docState'] ?? 0) !== self::STATE_OK) {
            return false;
        }
        if (LegacySystems::fromConfig($context->config)->conversionOf((string) ($record['system'] ?? '')) === null) {
            return false;
        }
        return OpenConversion::of($context->db, $record) === null;
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        $label = self::text($context, 'start.label', 'Start conversion');
        $fields = [RecordActionField::notice('about', self::text(
            $context,
            'start.about',
            'Creates a request for a new data source in conversion mode and links it to this one. The server creates'
            . ' the data source on the next hosting-sync run. Steps on the source server (the server key, registering'
            . ' the data source, allowing the export) and the module policy of the new server stay manual — the'
            . ' commands for both servers are then on the Connection tab of this detail (docs/hosting.md §5.3d).',
        ))];

        $servers = $this->serverOptions($context);
        $owners = $this->ownerOptions($context);
        $modules = $this->installModuleOptions($context);
        $languages = $this->languageOptions($context);
        $countries = $this->countryOptions($context);

        // Select bez nabídky nejde složit — dialog řekne, co chybí, a pole
        // nenabídne; provedení pak skončí toutéž hláškou.
        $missing = $this->missingText($context, $servers, $owners, $modules, $languages, $countries);
        if ($missing !== null) {
            $fields[] = RecordActionField::notice('missing', $missing);
        } else {
            $fields = array_merge($fields, [
                RecordActionField::text(
                    self::FIELD_NAME,
                    self::text($context, 'start.name', 'Name'),
                    required: true,
                    default: self::nullIfEmpty((string) ($record['name'] ?? '')),
                ),
                RecordActionField::text(
                    self::FIELD_WEB_ID,
                    self::text($context, 'start.webId', 'Web ID'),
                    required: true,
                    default: self::defaultWebId($record),
                    hint: self::text($context, 'start.webIdHint', 'Address of the new data source; the prefix new- marks a data source under conversion.'),
                ),
                RecordActionField::select(
                    self::FIELD_SERVER,
                    self::text($context, 'start.server', 'Server'),
                    array_map(static fn (array $o): array => ['value' => $o['value'], 'label' => $o['label']], $servers),
                    required: true,
                    default: self::defaultServer($servers),
                ),
                RecordActionField::select(
                    self::FIELD_OWNER,
                    self::text($context, 'start.owner', 'Owner'),
                    array_map(static fn (array $o): array => ['value' => $o['value'], 'label' => $o['label']], $owners),
                    required: true,
                    default: self::defaultOwner($owners, (string) ($record['admin_email'] ?? '')),
                    hint: self::text($context, 'start.ownerHint', 'Hosting user who becomes the administrator of the new data source.'),
                ),
                RecordActionField::select(
                    self::FIELD_INSTALL_MODULE,
                    self::text($context, 'start.installModule', 'Install module'),
                    $modules,
                    required: true,
                    default: count($modules) === 1 ? $modules[0]['value'] : null,
                ),
                RecordActionField::select(
                    self::FIELD_LANGUAGE,
                    self::text($context, 'start.language', 'Language'),
                    $languages,
                    required: true,
                    default: self::defaultOption($languages, self::DEFAULT_LANGUAGE),
                ),
                RecordActionField::select(
                    self::FIELD_COUNTRY,
                    self::text($context, 'start.country', 'Country'),
                    $countries,
                    required: true,
                    default: self::defaultOption($countries, self::DEFAULT_COUNTRY),
                ),
                RecordActionField::text(
                    self::FIELD_SOURCE_SERVER,
                    self::text($context, 'start.sourceServer', 'Source server'),
                    required: true,
                    default: self::nullIfEmpty(trim((string) ($record['source_server'] ?? ''))),
                    hint: self::text($context, 'start.sourceServerHint', 'Name of the source server as the ssh config of the new server knows it (letters, digits, dot, dash, underscore).'),
                ),
            ]);
        }

        return new RecordActionDescriptor(
            $label,
            icon: 'play',
            dialog: new RecordActionDialog(
                self::text($context, 'start.title', 'Start conversion of the data source'),
                $fields,
                submitLabel: $label,
            ),
        );
    }

    public function execute(
        string $table,
        array $record,
        RecordActionInput $input,
        RecordActionContext $context,
    ): RecordActionResult {
        $system = (string) ($record['system'] ?? '');
        $conversion = LegacySystems::fromConfig($context->config)->conversionOf($system);
        if ($conversion === null) {
            throw RecordActionValidationException::form(self::text($context, 'start.unavailable', 'The conversion cannot be started for this data source.'));
        }
        $missing = $this->missingText(
            $context,
            $this->serverOptions($context),
            $this->ownerOptions($context),
            $this->installModuleOptions($context),
            $this->languageOptions($context),
            $this->countryOptions($context),
        );
        if ($missing !== null) {
            throw RecordActionValidationException::form($missing);
        }

        $sourceServer = trim((string) $input->string(self::FIELD_SOURCE_SERVER));
        if (preg_match(self::SOURCE_SERVER_PATTERN, $sourceServer) !== 1) {
            throw RecordActionValidationException::field(self::FIELD_SOURCE_SERVER, self::text(
                $context,
                'start.sourceServerInvalid',
                'The source server name may contain letters, digits, dot, dash and underscore, at most 63 characters.',
            ));
        }

        $legacyId = (int) ($record['id'] ?? 0);
        $request = [
            'name'           => trim((string) $input->string(self::FIELD_NAME)),
            'web_id'         => trim((string) $input->string(self::FIELD_WEB_ID)),
            'server'         => (int) $input->value(self::FIELD_SERVER),
            'owner'          => (int) $input->value(self::FIELD_OWNER),
            'install_module' => (string) $input->value(self::FIELD_INSTALL_MODULE),
            'language'       => (string) $input->value(self::FIELD_LANGUAGE),
            'country'        => (string) $input->value(self::FIELD_COUNTRY),
            'lifecycle'      => 'request',
            'conversion'     => $conversion->requestFor($system, (string) ($record['source_id'] ?? ''), $sourceServer),
        ];

        // Oba zápisy v jedné transakci: chyba kteréhokoli vrátí i druhý.
        $context->db->transactional(function () use ($context, $table, $legacyId, $request, $sourceServer): void {
            // Souběh: řádek se zamkne a dostupnost se čte znovu uvnitř transakce.
            $current = $context->db->fetchRow(
                'SELECT `conversion_ds`, `docState` FROM `' . LegacyKeys::TABLE . '` WHERE `id` = %i FOR UPDATE',
                $legacyId,
            );
            if ($current === null
                || (int) ($current['docState'] ?? 0) !== self::STATE_OK
                || OpenConversion::of($context->db, $current) !== null
            ) {
                throw RecordActionValidationException::form(self::text($context, 'start.unavailable', 'The conversion cannot be started for this data source.'));
            }

            $created = $this->gateway(OpenConversion::TARGET_TABLE, $context)->saveDocument($request);
            if (!$created->isSuccess()) {
                throw $this->requestErrors($created, $context);
            }

            $linked = $this->gateway($table, $context)->saveDocument([
                'id'                    => $legacyId,
                'conversion_ds'         => (int) ($created->getData()['id'] ?? 0),
                'conversion_started_at' => date('Y-m-d H:i:s'),
                'source_server'         => $sourceServer,
            ]);
            if (!$linked->isSuccess()) {
                $errors = $linked->getValidation()?->getErrors() ?? [];
                throw RecordActionValidationException::form(
                    $errors !== []
                        ? $errors[0]->message
                        : ($linked->getErrorMessage() ?? self::text($context, 'start.failed', 'The conversion could not be started.')),
                );
            }
        });

        return RecordActionResult::success(self::text(
            $context,
            'start.done',
            'The request for the new data source has been created; the server picks it up on the next hosting-sync run.',
        ));
    }

    /**
     * Chyby dokumentu nového zdroje dat jako chyby polí dialogu: sloupec,
     * který dialog má, na své pole, ostatní na formulář.
     */
    private function requestErrors(DocumentResult $result, RecordActionContext $context): RecordActionValidationException
    {
        $errors = [];
        foreach ($result->getValidation()?->getErrors() ?? [] as $error) {
            $field = in_array($error->column, self::DOCUMENT_FIELDS, true)
                ? $error->column
                : RecordActionValidationException::FORM;
            // První chyba pole vyhrává; chyby formuláře se spojí.
            if ($field === RecordActionValidationException::FORM && isset($errors[$field])) {
                $errors[$field] .= ' ' . $error->message;
            } elseif (!isset($errors[$field])) {
                $errors[$field] = $error->message;
            }
        }
        if ($errors === []) {
            $errors[RecordActionValidationException::FORM] = $result->getErrorMessage()
                ?? self::text($context, 'start.failed', 'The conversion could not be started.');
        }
        return new RecordActionValidationException($errors);
    }

    /**
     * Co k založení požadavku chybí — hláška místo polí dialogu; null = nic.
     *
     * @param list<array<string, mixed>> $servers
     * @param list<array<string, mixed>> $owners
     * @param list<array<string, mixed>> $modules
     * @param list<array<string, mixed>> $languages
     * @param list<array<string, mixed>> $countries
     */
    private function missingText(
        RecordActionContext $context,
        array $servers,
        array $owners,
        array $modules,
        array $languages,
        array $countries,
    ): ?string {
        return match (true) {
            $servers === [] => self::text($context, 'start.noServer', 'There is no server that provisions data sources — register one in Servers first.'),
            $owners === [] => self::text($context, 'start.noOwner', 'There is no active hosting user who could own the new data source.'),
            $modules === [] => self::text($context, 'start.noInstallModule', 'No install module is available on this server.'),
            $languages === [] || $countries === [] => self::text($context, 'start.noCodebooks', 'The language and country codebooks are not available — run ds-upgrade.'),
            default => null,
        };
    }

    /**
     * Web id nového zdroje dat: `new-<web_id>`, bez web id `new-<source_id>`
     * malými písmeny.
     *
     * @param array<string, mixed> $record
     */
    public static function defaultWebId(array $record): string
    {
        $webId = trim((string) ($record['web_id'] ?? ''));
        return self::WEB_ID_PREFIX . mb_strtolower($webId !== '' ? $webId : trim((string) ($record['source_id'] ?? '')));
    }

    /**
     * Živé servery, které zakládají zdroje dat.
     *
     * @return list<array{value: int, label: string, default: bool}>
     */
    protected function serverOptions(RecordActionContext $context): array
    {
        $rows = $context->db->fetchAll(
            'SELECT `id`, `name`, `fqdn`, `provision_default` FROM `hosting_core_servers`'
            . ' WHERE `can_provision` = 1 AND `docState` IN %in ORDER BY `name` ASC, `id` ASC',
            self::LIVE_STATES,
        );
        $options = [];
        foreach ($rows as $row) {
            $fqdn = trim((string) ($row['fqdn'] ?? ''));
            $options[] = [
                'value'   => (int) $row['id'],
                'label'   => (string) $row['name'] . ($fqdn !== '' ? ' (' . $fqdn . ')' : ''),
                'default' => (int) ($row['provision_default'] ?? 0) === 1,
            ];
        }
        return $options;
    }

    /**
     * Aktivní uživatelé hostingu (bez systémových) s e-mailem pro výchozí
     * hodnotu Vlastníka.
     *
     * @return list<array{value: int, label: string, email: string}>
     */
    protected function ownerOptions(RecordActionContext $context): array
    {
        $rows = $context->db->fetchAll(
            'SELECT `id`, `full_name`, `login`, `email` FROM `core_system_users`'
            . ' WHERE `is_active` = 1 AND `is_system` = 0 ORDER BY `full_name` ASC, `login` ASC',
        );
        $options = [];
        foreach ($rows as $row) {
            $name = trim((string) ($row['full_name'] ?? ''));
            $login = (string) ($row['login'] ?? '');
            $options[] = [
                'value' => (int) $row['id'],
                'label' => $name !== '' ? $name . ' (' . $login . ')' : $login,
                'email' => (string) ($row['email'] ?? ''),
            ];
        }
        return $options;
    }

    /**
     * Install moduly serveru — šev pro testy.
     *
     * @return list<array{value: string, label: string}>
     */
    protected function installModuleOptions(RecordActionContext $context): array
    {
        if ($context->serverConfig === null) {
            return [];
        }
        $registry = new InstallModuleRegistry(
            ModulePathResolver::fromServerConfig($context->serverConfig, dirname(__DIR__, 4)),
        );
        return array_map(
            static fn (array $module): array => ['value' => $module['id'], 'label' => $module['name'] . ' (' . $module['id'] . ')'],
            $registry->list($context->language),
        );
    }

    /** @return list<array{value: string, label: string}> */
    private function languageOptions(RecordActionContext $context): array
    {
        return array_values(array_filter(
            $this->codebookOptions($context, 'world.base.languages'),
            static fn (array $option): bool => in_array($option['value'], self::LANGUAGES, true),
        ));
    }

    /** @return list<array{value: string, label: string}> */
    private function countryOptions(RecordActionContext $context): array
    {
        $options = $this->codebookOptions($context, 'world.base.countries');
        usort($options, static fn (array $a, array $b): int => strcmp($a['label'], $b['label']));
        return $options;
    }

    /** @return list<array{value: string, label: string}> */
    private function codebookOptions(RecordActionContext $context, string $cfgItemId): array
    {
        $cfgData = $context->config?->cfgItem($cfgItemId);
        if (!is_array($cfgData)) {
            return [];
        }
        $options = [];
        foreach (EnumOptionsHelper::fromCfgData($cfgData, 'enumString', $cfgItemId) as $option) {
            $options[] = ['value' => (string) $option['value'], 'label' => (string) $option['label']];
        }
        return $options;
    }

    /** @param list<array{value: int, label: string, default: bool}> $servers */
    private static function defaultServer(array $servers): ?int
    {
        foreach ($servers as $server) {
            if ($server['default']) {
                return $server['value'];
            }
        }
        return count($servers) === 1 ? $servers[0]['value'] : null;
    }

    /**
     * Uživatel hostingu se stejným e-mailem jako správce starého zdroje dat
     * (bez ohledu na velikost písmen); víc shod nebo žádná = bez výchozí
     * hodnoty.
     *
     * @param list<array{value: int, label: string, email: string}> $owners
     */
    private static function defaultOwner(array $owners, string $adminEmail): ?int
    {
        $wanted = mb_strtolower(trim($adminEmail));
        if ($wanted === '') {
            return null;
        }
        $matches = array_values(array_filter(
            $owners,
            static fn (array $owner): bool => mb_strtolower(trim($owner['email'])) === $wanted,
        ));
        return count($matches) === 1 ? $matches[0]['value'] : null;
    }

    /** @param list<array{value: string, label: string}> $options */
    private static function defaultOption(array $options, string $wanted): ?string
    {
        return in_array($wanted, array_column($options, 'value'), true) ? $wanted : null;
    }

    private static function nullIfEmpty(string $value): ?string
    {
        return $value === '' ? null : $value;
    }

    /**
     * Gateway tabulky bez vlastní transakce (transakci drží akce) — šev pro
     * testy.
     */
    protected function gateway(string $table, RecordActionContext $context): TableGateway
    {
        $definition = $context->tables[$table] ?? ($table === $context->table ? $context->tableDef : null);
        if ($definition === null) {
            throw new \RuntimeException("Start conversion: table '{$table}' is not defined in this data source");
        }
        return new ImportGateway(
            $table,
            $context->db->getDibiConnection(),
            $context->documents ?? new DocumentRegistry(),
            $definition->childTables,
            $context->config,
            $context->dsConfig,
            $context->dispatcher,
            $definition->docStates,
            $definition,
        );
    }

    /** @param array<string, scalar> $params */
    private static function text(RecordActionContext $context, string $key, string $fallback, array $params = []): string
    {
        return ConversionTexts::text($context->config, $key, $fallback, $params);
    }
}
