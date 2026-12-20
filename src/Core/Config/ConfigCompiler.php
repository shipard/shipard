<?php

declare(strict_types=1);

namespace Shipard\Core\Config;

use Shipard\Core\I18n\ConfigLocalizer;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Server\PermissionSpec;
use Shipard\Core\StructuredFields\StructuredSchemaValidator;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Core\Version;

class ConfigCompiler
{
    /** cfgItem složený z `journalDimensions` aktivních modulů (JournalDimensionSet). */
    public const JOURNAL_DIMENSIONS_ITEM = 'core.accounting.journalDimensions';

    /** Jazyky rozhraní — kompilují se vždy. */
    public const UI_LANGUAGES = ['cs', 'en'];

    /** cfgItem složený ze `sendPurposes` aktivních modulů — účely odesílání (#90 D34). */
    public const SEND_PURPOSES_ITEM = 'base.persons.sendPurposes';

    /**
     * cfgItem složený z `periodicInvoicingContributors` aktivních modulů —
     * přispěvatelé obsahu faktury periodické fakturace (#110 D10, #175 D5):
     * klíč = id, hodnota název (lokalizovaný) a třída.
     */
    public const INVOICE_CONTRIBUTORS_ITEM = 'economy.periodicInvoicing.contributors';

    /**
     * cfgItem složený z `periodicInvoicingSources` aktivních modulů — zdroje
     * periodické fakturace (#175 D3): klíč = id, hodnota třída.
     */
    public const INVOICING_SOURCES_ITEM = 'economy.periodicInvoicing.sources';

    /**
     * cfgItem složený z `accountingRuleConditions` aktivních modulů —
     * podmínky pravidel účtování (#197 U10): klíč = id podmínky, hodnota
     * sloupec pravidla, zdroj hodnoty, priorita, nabídka hodnot (`table`
     * nebo `cfgItem`), název a modul; seřazené podle priority sestupně.
     * Čte ho engine účtování, formulář i věta pravidla.
     */
    public const ACCOUNTING_RULE_CONDITIONS_ITEM = 'economy.accounting.ruleConditions';

    /** Tabulka pravidel účtování — sloupec každé podmínky v ní musí existovat. */
    public const ACCOUNTING_RULES_TABLE = 'economy_accounting_rules';

    /**
     * cfgItem složený z `importConnectors` aktivních modulů — konektory
     * cizích systémů pro převod dat (#185 U1): klíč = druh zdroje, hodnota
     * třída. Čte ho doplněk importu; jádro třídy nezná.
     */
    public const IMPORT_CONNECTORS_ITEM = 'core.imports.connectors';

    /**
     * cfgItem složený z `importTransports` aktivních modulů — druhy přenosu
     * snímku do surové vrstvy (#185 D50): klíč = druh přenosu, hodnota
     * třída. Čte ho doplněk importu; jádro třídy nezná.
     */
    public const IMPORT_TRANSPORTS_ITEM = 'core.imports.transports';

    /**
     * cfgItem složený z `hostingAddressKeyOwners` aktivních modulů —
     * vlastníci adresních klíčů hostingu (#191 D29): klíč = id vlastníka,
     * hodnota třída. Čte ho modul `hosting.core`; jádro třídy nezná.
     */
    public const HOSTING_ADDRESS_KEY_OWNERS_ITEM = 'hosting.core.addressKeyOwners';

    /**
     * cfgItem složený z `hostingMailLookupSources` aktivních modulů — zdroje
     * záznamů lookupu mail-routeru (#191 D30): klíč = id zdroje, hodnota
     * třída. Čte ho modul `hosting.core`; jádro třídy nezná.
     */
    public const HOSTING_MAIL_LOOKUP_SOURCES_ITEM = 'hosting.core.mailLookupSources';

    /**
     * cfgItem složený z `importPlanSteps` aktivních modulů — kroky, které
     * moduly přidávají do plánu převodu dat (#185 D125): seznam kroků
     * v pořadí modulů, každý s `module` = id modulu, ze kterého přišel.
     * Čte ho doplněk importu; význam kroků a oblastí jádro nezná.
     */
    public const IMPORT_PLAN_STEPS_ITEM = 'core.imports.planSteps';

    /**
     * cfgItem složený z `importRecordFormats` aktivních modulů — formáty
     * záznamů, které jde při převodu dat uložit (#185 D126): klíč = id
     * výměnného formátu, hodnota třída. Čte ho doplněk importu; jádro třídy
     * nezná.
     */
    public const IMPORT_RECORD_FORMATS_ITEM = 'core.imports.recordFormats';

    /**
     * cfgItem složený z deklarací tisků (`prints`) aktivních modulů — klíč
     * = id tisku, hodnota název, tabulka, filtr a sloty textů (#90 D47).
     */
    public const PRINTS_ITEM = 'core.prints.declarations';

    /** Klíče deklarace tisku, které jdou do `PRINTS_ITEM` (+ `name:<jazyk>`). */
    private const PRINT_ITEM_KEYS = ['name', 'table', 'filter', 'textSlots', 'order', 'output'];

    /**
     * cfgItem složený z `aiFunctions` aktivních modulů — AI funkce (#85 D36):
     * klíč = id funkce, hodnota úroveň modelu, výchozí ladění, požadavky
     * a lokalizovaný název. Čte ho AiFunctionRegistry.
     */
    public const AI_FUNCTIONS_ITEM = 'core.ai.functions';

    /**
     * cfgItem složený z `overviewBlocks` aktivních modulů — bloky Přehledu
     * firmy (#120 D2): klíč = id bloku, hodnota sekce, pořadí a třída,
     * seřazeno [order, id]. Čte ho OverviewBlockRegistry.
     */
    public const OVERVIEW_BLOCKS_ITEM = 'core.overview.blocks';

    /**
     * cfgItem složený ze `statusItems` aktivních modulů — poskytovatelé
     * položek stavového řádku (#128 D6): klíč = id poskytovatele, hodnota
     * pořadí a třída, seřazeno [order, id]. Čte ho StatusItemRegistry.
     */
    public const STATUS_PROVIDERS_ITEM = 'core.status.providers';

    /**
     * cfgItem složený z `pages` aktivních modulů — stránky skládané serverem
     * (#194 D1) pod globálním id `<id modulu>.<id>`. Čte ho `PageRegistry`;
     * stránku tak vidí jen zdroj dat se zapnutým modulem.
     */
    public const PAGES_ITEM = 'core.pages';

    /**
     * cfgItem složený z `miniApps` aktivních modulů — miniaplikace (#184 U3)
     * pod svým id, které je jedinečné napříč moduly (je v adrese
     * `/app/<id>/`). Čte ho `MiniAppRegistry`; miniaplikaci tak vidí jen
     * zdroj dat se zapnutým modulem.
     */
    public const MINI_APPS_ITEM = 'core.miniApps';

    /**
     * cfgItem se sekcemi hlavního sidebaru — dodává ho instalační modul
     * (`config/navSections.jsonc`), kompilace k němu připojí `navSections`
     * aktivních modulů (#170 D13). Čte ho NavigationController.
     */
    public const NAV_SECTIONS_ITEM = 'global.navSections';

    /**
     * cfgItem se sekcemi Nastavení — instalační modul + `settingsSections`
     * aktivních modulů (#170 D13). Čte ho SettingsController.
     */
    public const SETTINGS_SECTIONS_ITEM = 'global.settingsSections';

    /** cfgItem s jazyky dokumentů (#94 D3); klíč = jazyk. */
    public const DOCUMENT_LANGUAGES_ITEM = 'world.base.documentLanguages';

    /**
     * Jazyky kompilace (#90 D29): jazyky rozhraní a jazyky dokumentů — tisk
     * čte konfiguraci v jazyce dokumentu. Jazyky dokumentů se berou ze
     * surových dat cfgItemu, kompilát ještě neexistuje; bez něj (modul není
     * aktivní) zůstanou jen jazyky rozhraní.
     *
     * @param ModuleDefinition[] $modules
     * @return list<string>
     */
    public static function languages(array $modules, ModulePathResolver $resolver): array
    {
        $languages = self::UI_LANGUAGES;

        foreach ($modules as $module) {
            $modulePath = $resolver->getPath($module->id);
            if ($modulePath === null) continue;

            foreach ($module->config as $entry) {
                if ($entry['id'] !== self::DOCUMENT_LANGUAGES_ITEM) continue;

                $raw = JsoncParser::parseFile($modulePath . '/' . $entry['file']);
                foreach (array_keys(is_array($raw) ? $raw : []) as $language) {
                    $languages[] = (string) $language;
                }
            }
        }

        return array_values(array_unique($languages));
    }

    /**
     * @param ModuleDefinition[]     $modules  Resolved modules in dependency order
     * @param array<string, string>  $structuredSchemas cfgItem => původ
     *        (`tabulka.sloupec`) pro každý cfgItem, na který ukazuje atribut
     *        `schema` sloupce typu `json` (#74). Kompilátor u nich vynutí
     *        existenci i formát — obojí je chyba `ds-upgrade`, ne warning:
     *        sloupec bez validovatelného schématu by se ukládal bez validace.
     * @param array<string, ?string>|null $tableDisplayPatterns tabulka =>
     *        `displayPattern` všech tabulek DS. Dimenze deníku si z něj
     *        převezme vzor popisku cílové tabulky; dimenze mířící na
     *        neznámou tabulku je chyba. Null = volající tabulky nezná
     *        (testy) — dimenze zůstanou bez vzoru a bez kontroly.
     * @param array<string, list<string>>|null $tableColumns tabulka → sloupce
     *        (včetně sloupců z extensions) všech tabulek DS. Podmínka pravidla
     *        účtování se sloupcem, který tabulka pravidel nemá, je chyba.
     *        Null = volající tabulky nezná (testy) — bez kontroly.
     * @throws \RuntimeException když schéma chybí nebo neprojde validací,
     *         dimenze deníku míří na neznámou tabulku, sekce modulu koliduje
     *         s jinou sekcí nebo nemá cfgItem instalačního modulu, nebo
     *         nejde založit výstupní adresář
     */
    public static function compile(
        array $modules,
        ModulePathResolver $resolver,
        array $languages,
        string $outputPath,
        array $structuredSchemas = [],
        ?array $tableDisplayPatterns = null,
        ?array $tableColumns = null,
    ): void {
        $rawItems = [];
        $itemOrigins = [];
        $moduleIds = [];

        foreach ($modules as $module) {
            $moduleIds[] = $module->id;
            $modulePath = $resolver->getPath($module->id);
            if ($modulePath === null) continue;

            foreach ($module->config as $entry) {
                $cfgId = $entry['id'];
                $filePath = $modulePath . '/' . $entry['file'];
                $rawItems[$cfgId] = JsoncParser::parseFile($filePath);
                $itemOrigins[$cfgId] = $module->id;
            }
        }

        // Vlastní sekce modulů (`navSections`, `settingsSections`
        // v module.jsonc, #170 D13) → připojit k sekcím instalačního modulu.
        // Před lokalizací: sekce nesou `name:cs` jako položky v souboru.
        // Pořadí v poli se neřeší — oba controllery řadí podle `order`.
        self::appendModuleSections($rawItems, $itemOrigins, $modules, self::NAV_SECTIONS_ITEM, 'navSections', 'Navigation section');
        self::appendModuleSections($rawItems, $itemOrigins, $modules, self::SETTINGS_SECTIONS_ITEM, 'settingsSections', 'Settings section');

        // Dimenze deníku (`journalDimensions` v module.jsonc) aktivních
        // modulů → jeden cfgItem. Čte ho JournalDimensionSet::fromConfig —
        // engine, viewery i formuláře mají konfiguraci, žádná injektáž.
        $dimensions = [];
        foreach ($modules as $module) {
            foreach ($module->journalDimensions as $dimension) {
                $dimensionId = (string) $dimension['id'];
                if (isset($dimensions[$dimensionId])) {
                    throw new \RuntimeException(
                        "Journal dimension '{$dimensionId}' is declared by more than one module"
                        . " (again in '{$module->id}')",
                    );
                }
                if ($tableDisplayPatterns !== null) {
                    $table = (string) $dimension['table'];
                    if (!array_key_exists($table, $tableDisplayPatterns)) {
                        throw new \RuntimeException(
                            "Journal dimension '{$dimensionId}' (module '{$module->id}') references unknown table"
                            . " '{$table}' — is the module that declares it active?",
                        );
                    }
                    $dimension['displayPattern'] = $tableDisplayPatterns[$table];
                }
                $dimensions[$dimensionId] = $dimension;
            }
        }
        if (isset($rawItems[self::JOURNAL_DIMENSIONS_ITEM])) {
            throw new \RuntimeException(
                "cfgItem '" . self::JOURNAL_DIMENSIONS_ITEM . "' is reserved for journalDimensions",
            );
        }
        $rawItems[self::JOURNAL_DIMENSIONS_ITEM] = $dimensions;

        // Účely odesílání (`sendPurposes` v module.jsonc) aktivních modulů
        // → jeden cfgItem, klíč = id účelu, pořadí podle `order`. Čte ho
        // kontakt osoby, resolver příjemců i deklarace tisků.
        $purposes = [];
        foreach ($modules as $module) {
            foreach ($module->sendPurposes as $purpose) {
                $purposeId = (string) $purpose['id'];
                if (isset($purposes[$purposeId])) {
                    throw new \RuntimeException(
                        "Send purpose '{$purposeId}' is declared by more than one module"
                        . " (again in '{$module->id}')",
                    );
                }
                unset($purpose['id']);
                $purposes[$purposeId] = $purpose;
            }
        }
        uksort($purposes, static fn (string $a, string $b): int
            => [$purposes[$a]['order'], $a] <=> [$purposes[$b]['order'], $b]);
        if (isset($rawItems[self::SEND_PURPOSES_ITEM])) {
            throw new \RuntimeException(
                "cfgItem '" . self::SEND_PURPOSES_ITEM . "' is reserved for sendPurposes",
            );
        }
        $rawItems[self::SEND_PURPOSES_ITEM] = $purposes;

        // Zdroje periodické fakturace (`periodicInvoicingSources`
        // v module.jsonc) aktivních modulů → jeden cfgItem pro
        // InvoicingSources::fromConfig (#175 D3).
        $invoicingSources = [];
        foreach ($modules as $module) {
            foreach ($module->periodicInvoicingSources as $source) {
                $sourceId = (string) $source['id'];
                if (isset($invoicingSources[$sourceId])) {
                    throw new \RuntimeException(
                        "Periodic invoicing source '{$sourceId}' is declared by more than one module"
                        . " (again in '{$module->id}')",
                    );
                }
                $invoicingSources[$sourceId] = ['class' => $source['class']];
            }
        }
        if (isset($rawItems[self::INVOICING_SOURCES_ITEM])) {
            throw new \RuntimeException(
                "cfgItem '" . self::INVOICING_SOURCES_ITEM . "' is reserved for periodicInvoicingSources",
            );
        }
        $rawItems[self::INVOICING_SOURCES_ITEM] = $invoicingSources;

        // Konektory importu (`importConnectors` v module.jsonc) aktivních
        // modulů → jeden cfgItem (#185 U1). Druh zdroje smí mít jen jeden
        // konektor — dvě registrace jsou chyba kompilace.
        $importConnectors = [];
        foreach ($modules as $module) {
            foreach ($module->importConnectors as $connector) {
                $connectorId = (string) $connector['id'];
                if (isset($importConnectors[$connectorId])) {
                    throw new \RuntimeException(
                        "Import connector '{$connectorId}' is declared by more than one module"
                        . " (again in '{$module->id}')",
                    );
                }
                $importConnectors[$connectorId] = ['class' => $connector['class']];
            }
        }
        if (isset($rawItems[self::IMPORT_CONNECTORS_ITEM])) {
            throw new \RuntimeException(
                "cfgItem '" . self::IMPORT_CONNECTORS_ITEM . "' is reserved for importConnectors",
            );
        }
        $rawItems[self::IMPORT_CONNECTORS_ITEM] = $importConnectors;

        // Druhy přenosu snímku (`importTransports` v module.jsonc) aktivních
        // modulů → jeden cfgItem (#185 D50). Druh přenosu smí deklarovat
        // jen jeden modul.
        $importTransports = [];
        foreach ($modules as $module) {
            foreach ($module->importTransports as $transport) {
                $transportId = (string) $transport['id'];
                if (isset($importTransports[$transportId])) {
                    throw new \RuntimeException(
                        "Import transport '{$transportId}' is declared by more than one module"
                        . " (again in '{$module->id}')",
                    );
                }
                $importTransports[$transportId] = ['class' => $transport['class']];
            }
        }
        if (isset($rawItems[self::IMPORT_TRANSPORTS_ITEM])) {
            throw new \RuntimeException(
                "cfgItem '" . self::IMPORT_TRANSPORTS_ITEM . "' is reserved for importTransports",
            );
        }
        $rawItems[self::IMPORT_TRANSPORTS_ITEM] = $importTransports;

        // Vlastníci adresních klíčů a zdroje záznamů lookupu hostingu
        // (#191 D29, D30) → jeden cfgItem každý; id smí deklarovat jen jeden
        // modul.
        self::composeIdClassItem($modules, 'hostingAddressKeyOwners', self::HOSTING_ADDRESS_KEY_OWNERS_ITEM, 'Hosting address key owner', $rawItems);
        self::composeIdClassItem($modules, 'hostingMailLookupSources', self::HOSTING_MAIL_LOOKUP_SOURCES_ITEM, 'Hosting mail lookup source', $rawItems);

        // Kroky plánu převodu (`importPlanSteps` v module.jsonc) aktivních
        // modulů → jeden cfgItem (#185 D125): seznam v pořadí modulů, krok
        // nese `module` kvůli hláškám. Jazykové varianty názvů zůstávají —
        // lokalizuje je kompilace níž jako každý cfgItem. Stejné id kroku
        // smí deklarovat jen jeden modul.
        $importPlanSteps = [];
        $planStepModules = [];
        foreach ($modules as $module) {
            foreach ($module->importPlanSteps as $step) {
                $stepId = (string) $step['id'];
                if (isset($planStepModules[$stepId])) {
                    throw new \RuntimeException(
                        "Import plan step '{$stepId}' is declared by more than one module"
                        . " ('{$planStepModules[$stepId]}' and '{$module->id}')",
                    );
                }
                $planStepModules[$stepId] = $module->id;
                $importPlanSteps[] = ['module' => $module->id] + $step;
            }
        }
        if (isset($rawItems[self::IMPORT_PLAN_STEPS_ITEM])) {
            throw new \RuntimeException(
                "cfgItem '" . self::IMPORT_PLAN_STEPS_ITEM . "' is reserved for importPlanSteps",
            );
        }
        $rawItems[self::IMPORT_PLAN_STEPS_ITEM] = $importPlanSteps;

        // Formáty záznamů převodu (`importRecordFormats` v module.jsonc)
        // aktivních modulů → jeden cfgItem (#185 D126). Formát smí
        // deklarovat jen jeden modul.
        $importRecordFormats = [];
        $recordFormatModules = [];
        foreach ($modules as $module) {
            foreach ($module->importRecordFormats as $format) {
                $formatId = (string) $format['id'];
                if (isset($recordFormatModules[$formatId])) {
                    throw new \RuntimeException(
                        "Import record format '{$formatId}' is declared by more than one module"
                        . " ('{$recordFormatModules[$formatId]}' and '{$module->id}')",
                    );
                }
                $recordFormatModules[$formatId] = $module->id;
                $importRecordFormats[$formatId] = ['class' => $format['class']];
            }
        }
        if (isset($rawItems[self::IMPORT_RECORD_FORMATS_ITEM])) {
            throw new \RuntimeException(
                "cfgItem '" . self::IMPORT_RECORD_FORMATS_ITEM . "' is reserved for importRecordFormats",
            );
        }
        $rawItems[self::IMPORT_RECORD_FORMATS_ITEM] = $importRecordFormats;

        // Podmínky pravidel účtování (`accountingRuleConditions`
        // v module.jsonc) aktivních modulů → jeden cfgItem (#197 U10).
        // Id i priorita musí být jedinečné napříč moduly — priorita určuje
        // přednost pravidel a shoda by výběr nechala na náhodě.
        $rawItems[self::ACCOUNTING_RULE_CONDITIONS_ITEM] = self::composeAccountingRuleConditions(
            $modules,
            $tableColumns,
            $tableDisplayPatterns,
            isset($rawItems[self::ACCOUNTING_RULE_CONDITIONS_ITEM]),
        );

        // Přispěvatelé obsahu faktury (`periodicInvoicingContributors`
        // v module.jsonc) aktivních modulů → jeden cfgItem: nabídka řádku
        // předpisu, validace id a třídy pro InvoiceContributorRegistry.
        $contributors = [];
        foreach ($modules as $module) {
            foreach ($module->periodicInvoicingContributors as $contributor) {
                $contributorId = (string) $contributor['id'];
                if (isset($contributors[$contributorId])) {
                    throw new \RuntimeException(
                        "Invoice contributor '{$contributorId}' is declared by more than one module"
                        . " (again in '{$module->id}')",
                    );
                }
                unset($contributor['id']);
                $contributors[$contributorId] = $contributor;
            }
        }
        if (isset($rawItems[self::INVOICE_CONTRIBUTORS_ITEM])) {
            throw new \RuntimeException(
                "cfgItem '" . self::INVOICE_CONTRIBUTORS_ITEM . "' is reserved for periodicInvoicingContributors",
            );
        }
        $rawItems[self::INVOICE_CONTRIBUTORS_ITEM] = $contributors;

        // Bloky Přehledu firmy (`overviewBlocks` v module.jsonc) aktivních
        // modulů → jeden cfgItem seřazený [order, id]; jádro tak nezávisí na
        // modulech, které bloky dodávají (banka, účetnictví, saldokonto, DPH).
        $overviewBlocks = [];
        foreach ($modules as $module) {
            foreach ($module->overviewBlocks as $block) {
                $blockId = (string) $block['id'];
                if (isset($overviewBlocks[$blockId])) {
                    throw new \RuntimeException(
                        "Overview block '{$blockId}' is declared by more than one module"
                        . " (again in '{$module->id}')",
                    );
                }
                unset($block['id']);
                $overviewBlocks[$blockId] = $block;
            }
        }
        uksort($overviewBlocks, static fn (string $a, string $b): int
            => [$overviewBlocks[$a]['order'], $a] <=> [$overviewBlocks[$b]['order'], $b]);
        if (isset($rawItems[self::OVERVIEW_BLOCKS_ITEM])) {
            throw new \RuntimeException(
                "cfgItem '" . self::OVERVIEW_BLOCKS_ITEM . "' is reserved for overviewBlocks",
            );
        }
        $rawItems[self::OVERVIEW_BLOCKS_ITEM] = $overviewBlocks;

        // Poskytovatelé položek stavového řádku (`statusItems` v module.jsonc)
        // aktivních modulů → jeden cfgItem seřazený [order, id]; jádro tak
        // nezávisí na modulech, které stavy dodávají (#128 D6).
        $statusProviders = [];
        foreach ($modules as $module) {
            foreach ($module->statusItems as $provider) {
                $providerId = (string) $provider['id'];
                if (isset($statusProviders[$providerId])) {
                    throw new \RuntimeException(
                        "Status item provider '{$providerId}' is declared by more than one module"
                        . " (again in '{$module->id}')",
                    );
                }
                unset($provider['id']);
                $statusProviders[$providerId] = $provider;
            }
        }
        uksort($statusProviders, static fn (string $a, string $b): int
            => [$statusProviders[$a]['order'], $a] <=> [$statusProviders[$b]['order'], $b]);
        if (isset($rawItems[self::STATUS_PROVIDERS_ITEM])) {
            throw new \RuntimeException(
                "cfgItem '" . self::STATUS_PROVIDERS_ITEM . "' is reserved for statusItems",
            );
        }
        $rawItems[self::STATUS_PROVIDERS_ITEM] = $statusProviders;

        // Stránky modulů (`pages` v module.jsonc) aktivních modulů → jeden
        // cfgItem pod globálním id `<id modulu>.<id>` (#194 D1). Varianty
        // názvu `name:<jazyk>` zůstávají — lokalizuje je kompilace níž jako
        // každý cfgItem. Id modulu je jedinečné, globální id se tak srazit
        // nemůže; kontrola hlídá moduly načtené dvakrát.
        $pages = [];
        foreach ($modules as $module) {
            foreach ($module->pages as $page) {
                $pageId = $module->id . '.' . $page['id'];
                if (isset($pages[$pageId])) {
                    throw new \RuntimeException(
                        "Page '{$pageId}' is declared by more than one module",
                    );
                }
                unset($page['id']);
                $pages[$pageId] = $page + ['module' => $module->id];
            }
        }
        ksort($pages);
        if (isset($rawItems[self::PAGES_ITEM])) {
            throw new \RuntimeException(
                "cfgItem '" . self::PAGES_ITEM . "' is reserved for pages",
            );
        }
        $rawItems[self::PAGES_ITEM] = $pages;

        // Miniaplikace (`miniApps` v module.jsonc) aktivních modulů → jeden
        // cfgItem pod id miniaplikace (#184 U2, U3). Id není prefixované
        // modulem — je v adrese `/app/<id>/` — takže dva moduly zapnuté
        // spolu se srazit mohou: shoda je chyba kompilace se jmény obou.
        // Varianty názvu `name:<jazyk>` lokalizuje kompilace níž.
        $miniApps = [];
        foreach ($modules as $module) {
            foreach ($module->miniApps as $app) {
                $appId = (string) $app['id'];
                if (isset($miniApps[$appId])) {
                    throw new \RuntimeException(
                        "Mini app '{$appId}' is declared by both '{$miniApps[$appId]['module']}'"
                        . " and '{$module->id}'",
                    );
                }
                unset($app['id']);
                $miniApps[$appId] = $app + ['module' => $module->id];
            }
        }
        ksort($miniApps);
        if (isset($rawItems[self::MINI_APPS_ITEM])) {
            throw new \RuntimeException(
                "cfgItem '" . self::MINI_APPS_ITEM . "' is reserved for miniApps",
            );
        }
        $rawItems[self::MINI_APPS_ITEM] = $miniApps;

        // AI funkce (`aiFunctions` v module.jsonc) aktivních modulů → jeden
        // cfgItem v pořadí deklarací. Resolver volání i tabulka nastavení
        // funkcí z něj berou úroveň, výchozí ladění a požadavky; core.ai
        // tak nezávisí na modulech, které funkce deklarují.
        $aiFunctions = [];
        foreach ($modules as $module) {
            foreach ($module->aiFunctions as $function) {
                $functionId = (string) $function['id'];
                if (isset($aiFunctions[$functionId])) {
                    throw new \RuntimeException(
                        "AI function '{$functionId}' is declared by more than one module"
                        . " (again in '{$module->id}')",
                    );
                }
                unset($function['id']);
                $aiFunctions[$functionId] = $function;
            }
        }
        if (isset($rawItems[self::AI_FUNCTIONS_ITEM])) {
            throw new \RuntimeException(
                "cfgItem '" . self::AI_FUNCTIONS_ITEM . "' is reserved for aiFunctions",
            );
        }
        $rawItems[self::AI_FUNCTIONS_ITEM] = $aiFunctions;

        // Deklarace tisků (`prints` v module.jsonc) aktivních modulů → jeden
        // cfgItem. Formulář, Document a viewer textů na tiscích (core.prints)
        // z něj berou nabídku tisků a jejich sloty — mají konfiguraci, ale ne
        // cesty modulů, takže si registr tisků sami nepostaví. Tvar deklarací
        // tady nikdo neověřuje; to dělá PrintDefinitionLoader při běhu.
        $prints = [];
        foreach ($modules as $module) {
            $modulePath = $resolver->getPath($module->id);
            if ($modulePath === null) continue;

            foreach ($module->prints as $entry) {
                $declarations = JsoncParser::parseFile($modulePath . '/' . $entry['file']);
                foreach (is_array($declarations) ? $declarations : [] as $declaration) {
                    if (!is_array($declaration) || !is_string($declaration['id'] ?? null)) continue;

                    $item = [];
                    foreach ($declaration as $key => $value) {
                        $isName = is_string($key) && str_starts_with($key, 'name:');
                        if ($isName || in_array($key, self::PRINT_ITEM_KEYS, true)) {
                            $item[$key] = $value;
                        }
                    }
                    $prints[$declaration['id']] = $item;
                }
            }
        }
        if (isset($rawItems[self::PRINTS_ITEM])) {
            throw new \RuntimeException(
                "cfgItem '" . self::PRINTS_ITEM . "' is reserved for print declarations",
            );
        }
        $rawItems[self::PRINTS_ITEM] = $prints;

        // Strukturovaná schémata — validace nad SUROVÝMI daty, tedy před
        // lokalizací: `name:cs` je vícejazyčná varianta, ne neznámý klíč.
        foreach ($structuredSchemas as $cfgId => $origin) {
            if (!isset($rawItems[$cfgId])) {
                throw new \RuntimeException(
                    "Column '{$origin}' references unknown schema cfgItem '{$cfgId}'"
                    . ' — is the module that declares it active?',
                );
            }
            StructuredSchemaValidator::validate((string) $cfgId, $rawItems[$cfgId]);
        }

        if (!PermissionSpec::ensureDsDir($outputPath)) {
            throw new \RuntimeException("Cannot create configuration directory '{$outputPath}'");
        }

        foreach ($languages as $language) {
            $localizedItems = [];
            foreach ($rawItems as $cfgId => $rawData) {
                $localizedItems[$cfgId] = ConfigLocalizer::localize($rawData, $language);
            }

            $output = [
                '_meta' => [
                    'compiled' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
                    'version' => Version::VERSION,
                    'language' => $language,
                    'modules' => $moduleIds,
                ],
                'items' => $localizedItems,
            ];

            file_put_contents(
                $outputPath . '/compiled.' . $language . '.json',
                json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
            );
        }
    }

    /**
     * Složí registrace `{id, class}` z vlastnosti modulů do jednoho cfgItem
     * (klíč = id, hodnota `['class' => …]`). Id deklarované dvěma moduly
     * i cfgItem téhož id z `config[]` je chyba kompilace.
     *
     * @param ModuleDefinition[]   $modules
     * @param array<string, mixed> $rawItems
     */
    private static function composeIdClassItem(array $modules, string $property, string $itemId, string $label, array &$rawItems): void
    {
        $entries = [];
        foreach ($modules as $module) {
            foreach ($module->{$property} as $entry) {
                $entryId = (string) $entry['id'];
                if (isset($entries[$entryId])) {
                    throw new \RuntimeException(
                        "{$label} '{$entryId}' is declared by more than one module (again in '{$module->id}')",
                    );
                }
                $entries[$entryId] = ['class' => $entry['class']];
            }
        }
        if (isset($rawItems[$itemId])) {
            throw new \RuntimeException("cfgItem '{$itemId}' is reserved for {$property}");
        }
        $rawItems[$itemId] = $entries;
    }

    /**
     * Podmínky pravidel účtování aktivních modulů jako cfgItem — klíč id,
     * pořadí podle priority sestupně (U11: nejkonkrétnější podmínka první).
     *
     * Podmínka s nabídkou z tabulky si převezme `displayPattern` té tabulky
     * (popisek hodnoty ve větě pravidla), jako dimenze deníku.
     *
     * @param ModuleDefinition[] $modules
     * @param array<string, list<string>>|null $tableColumns
     * @param array<string, ?string>|null $tableDisplayPatterns
     * @return array<string, array<string, mixed>>
     */
    private static function composeAccountingRuleConditions(
        array $modules,
        ?array $tableColumns,
        ?array $tableDisplayPatterns,
        bool $reserved,
    ): array
    {
        if ($reserved) {
            throw new \RuntimeException(
                "cfgItem '" . self::ACCOUNTING_RULE_CONDITIONS_ITEM . "' is reserved for accountingRuleConditions",
            );
        }
        $conditions = [];
        $priorities = [];
        foreach ($modules as $module) {
            foreach ($module->accountingRuleConditions as $condition) {
                $id = (string) $condition['id'];
                if (isset($conditions[$id])) {
                    throw new \RuntimeException(
                        "Accounting rule condition '{$id}' is declared by more than one module"
                        . " ('{$conditions[$id]['module']}' and '{$module->id}')",
                    );
                }
                $priority = (int) $condition['priority'];
                if (isset($priorities[$priority])) {
                    throw new \RuntimeException(
                        "Accounting rule conditions '{$priorities[$priority]}' and '{$id}' (module '{$module->id}')"
                        . " have the same priority {$priority}",
                    );
                }
                if ($tableColumns !== null) {
                    $columns = $tableColumns[self::ACCOUNTING_RULES_TABLE] ?? null;
                    if ($columns === null) {
                        throw new \RuntimeException(
                            "Accounting rule condition '{$id}' (module '{$module->id}') needs table '"
                            . self::ACCOUNTING_RULES_TABLE . "' — is economy.accounting active?",
                        );
                    }
                    if (!in_array($condition['ruleColumn'], $columns, true)) {
                        throw new \RuntimeException(
                            "Accounting rule condition '{$id}' (module '{$module->id}') references column '"
                            . $condition['ruleColumn'] . "' that table '" . self::ACCOUNTING_RULES_TABLE
                            . "' does not have — add it by a table extension",
                        );
                    }
                }
                if ($tableDisplayPatterns !== null && isset($condition['table'])) {
                    if (!array_key_exists($condition['table'], $tableDisplayPatterns)) {
                        throw new \RuntimeException(
                            "Accounting rule condition '{$id}' (module '{$module->id}') references unknown table '"
                            . $condition['table'] . "'",
                        );
                    }
                    $condition['displayPattern'] = $tableDisplayPatterns[$condition['table']];
                }
                $priorities[$priority] = $id;
                unset($condition['id']);
                $conditions[$id] = $condition + ['module' => $module->id];
            }
        }
        uasort($conditions, static fn (array $a, array $b): int => $b['priority'] <=> $a['priority']);
        return $conditions;
    }

    /**
     * Připojí sekce deklarované moduly do `sections` cfgItemu instalačního
     * modulu. Bez deklarací v modulech zůstává cfgItem beze změny.
     *
     * @param array<string, mixed>  $rawItems
     * @param array<string, string> $itemOrigins cfgItem => modul, který ho dodal
     * @param ModuleDefinition[]    $modules
     * @param 'navSections'|'settingsSections' $field
     * @throws \RuntimeException shodné `id` sekce ve dvou modulech (nebo se
     *         sekcí instalačního modulu); sekce bez cfgItemu instalačního modulu
     */
    private static function appendModuleSections(
        array &$rawItems,
        array $itemOrigins,
        array $modules,
        string $cfgId,
        string $field,
        string $label,
    ): void {
        $declaring = array_values(array_filter(
            $modules,
            static fn (ModuleDefinition $module): bool => $module->{$field} !== [],
        ));
        if ($declaring === []) {
            return;
        }

        $item = $rawItems[$cfgId] ?? null;
        if (!is_array($item) || !is_array($item['sections'] ?? null)) {
            throw new \RuntimeException(
                "Module '{$declaring[0]->id}' declares {$field}, but no active install module provides"
                . " cfgItem '{$cfgId}' — a data source without an install module is not supported",
            );
        }

        $owners = [];
        foreach ($item['sections'] as $section) {
            if (is_array($section) && isset($section['id'])) {
                $owners[(string) $section['id']] = $itemOrigins[$cfgId] ?? '?';
            }
        }

        foreach ($declaring as $module) {
            foreach ($module->{$field} as $section) {
                $sectionId = (string) $section['id'];
                if (isset($owners[$sectionId])) {
                    throw new \RuntimeException(
                        "{$label} '{$sectionId}' is declared by both '{$owners[$sectionId]}' and '{$module->id}'",
                    );
                }
                $owners[$sectionId] = $module->id;
                $item['sections'][] = $section;
            }
        }

        $rawItems[$cfgId] = $item;
    }
}
