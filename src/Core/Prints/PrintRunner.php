<?php

declare(strict_types=1);

namespace Shipard\Core\Prints;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Prints\EscPos\EscPosConfigException;
use Shipard\Core\Prints\EscPos\EscPosDrivers;
use Shipard\Core\Prints\EscPos\EscPosRenderer;
use Shipard\Core\Prints\EscPos\PrinterProfile;
use Shipard\Core\Prints\EscPos\PrinterProfiles;
use Shipard\Core\Prints\EscPos\ReceiptMarkupException;
use Shipard\Core\Prints\EscPos\ReceiptMarkupParser;
use Shipard\Core\Prints\Texts\PrintTextProvider;
use Shipard\Core\Prints\Texts\PrintTextRenderer;
use Shipard\Core\Render\RenderErrorKind;
use Shipard\Core\Settings\BrandingStorage;
use Shipard\Core\Settings\KeyValueStore;
use Shipard\Core\Utils\HexColor;

/**
 * Jediný vstupní bod pro běh tisku — REST controller i CLI volají výhradně
 * `run()`, nikdy builder přímo.
 *
 * registr → záznam → dostupnost (filtr, stav) → strana a jazyk → builder →
 * obálka `PrintData` → uživatelské texty do slotů → (PDF / HTML) renderer.
 *
 * `renderData()` vstupuje až do posledního kroku s hotovým `PrintData`
 * — vývoj šablon bez záznamu v databázi (#90 D28).
 */
final class PrintRunner
{
    /** Nastavení vzhledu tisků (#90 D46) — stránka Tisky modulu `core.prints`. */
    public const SETTING_ACCENT_COLOR   = 'prints.accentColor';
    public const SETTING_LOGO_PLACEMENT = 'prints.logoPlacement';

    /**
     * Přepínače kontaktů v zápatí (#162 D132): kontakt z
     * `PrintData::FOOTER_CONTACTS` → klíč nastavení. Zaškrtávátka stránky
     * Tisky mají `default: true` — nenastavený klíč proto znamená zapnuto.
     */
    public const SETTING_FOOTER_CONTACTS = [
        'email'   => 'prints.footer.email',
        'phone'   => 'prints.footer.phone',
        'web'     => 'prints.footer.web',
        'dataBox' => 'prints.footer.dataBox',
    ];

    /** @var \Closure(string): ?ConfigRuntime */
    private readonly \Closure $configFactory;

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /**
     * @param \Closure(string): ?ConfigRuntime $configFactory Konfigurace
     *        v daném jazyce — jazyk tisku se může lišit od jazyka requestu,
     *        proto runner nedostává hotový `ConfigRuntime`.
     * @param ?\Closure(): \DateTimeImmutable $clock Čas vzniku (testy).
     * @param ?DataSourceConnection $db Null = runner umí jen `renderData()`.
     * @param ?KeyValueStore $settings Nastavení zdroje dat se vzhledem tisků;
     *        null = výchozí vzhled.
     * @param ?PrintTextProvider $texts Zdroj uživatelských textů (modul
     *        `core.prints`); null = tisk bez nich.
     */
    public function __construct(
        private readonly PrintRegistry $registry,
        private readonly ?DataSourceConnection $db,
        \Closure $configFactory,
        private readonly PrintLanguageResolver $languages,
        private readonly ?BrandingStorage $branding = null,
        private readonly ?PrintCatalogLoader $catalogs = null,
        private readonly ?PrintRenderer $renderer = null,
        ?\Closure $clock = null,
        private readonly ?KeyValueStore $settings = null,
        private readonly ?PrintTextProvider $texts = null,
    ) {
        $this->configFactory = $configFactory;
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable();
    }

    /**
     * @throws PrintNotFoundException Neznámé id tisku (→ 404).
     * @throws PrintRecordNotFoundException Záznam neexistuje (→ 404).
     * @throws PrintNotAvailableException Záznam nesplní filtr / stav (→ 409).
     * @throws \InvalidArgumentException Nepodporovaný jazyk (→ 400).
     * @throws PrintLanguageNotCompiledException Zdroj dat nemá konfiguraci
     *         v jazyce tisku (→ 409).
     * @throws PrintBuildException Záznamu chybí data pro tisk (→ 409).
     * @throws PrintFormatNotSupportedException Formát nepatří k `output`
     *         tisku (→ 409).
     * @throws PrintRenderException PDF nebo účtenka nevznikly (→ 503 / 500).
     *
     * @param ?PrinterProfile $profile Profil tiskárny pro formát `escpos`;
     *        bez něj se použije záložní profil katalogu a výstup nese varování.
     */
    public function run(
        string $printId,
        int $recordId,
        PrintFormat $format,
        ?string $language = null,
        ?PrinterProfile $profile = null,
    ): PrintOutput {
        $definition = $this->registry->get($printId);
        if ($definition === null) {
            throw new PrintNotFoundException("Unknown print '{$printId}'");
        }
        if (!$format->fits($definition)) {
            throw new PrintFormatNotSupportedException($definition, $format);
        }
        if ($this->db === null) {
            throw new \LogicException('PrintRunner without a database connection can only render ready print data');
        }

        $record = $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', $definition->table, $recordId);
        if ($record === null) {
            throw new PrintRecordNotFoundException(
                "Record {$recordId} not found in '{$definition->table}'",
            );
        }
        if (!$definition->matchesFilter($record)) {
            throw new PrintNotAvailableException(
                "Print '{$printId}' is not declared for this kind of record",
            );
        }
        if (!$definition->matchesDocState($record)) {
            throw new PrintNotAvailableException(
                "Print '{$printId}' is not available in the current state of the record",
            );
        }

        $builder = $this->createBuilder($definition);

        // Jazyk podle partnera (#94 D2): strana se hledá před buildem —
        // překladač i konfigurace builderu jsou per jazyk. Konfigurace pro
        // tento krok stačí v libovolném jazyce, vezme se záložní.
        $party       = null;
        $partyConfig = null;
        $partyLookup = $builder instanceof PrintPartyProvider
            && $this->languages->needsParty($language, $definition);
        if ($partyLookup) {
            $partyConfig = ($this->configFactory)(PrintLanguageResolver::FALLBACK);
            $party       = $builder->printParty($record, $this->db, $partyConfig);
        }

        $choice   = $this->languages->resolve($language, $definition, $party);
        $language = $choice->language;

        $translator = $this->catalogs?->translator($definition, $language)
            ?? new PrintTranslator([], $language);

        $result = $builder->build(new PrintRequest(
            definition: $definition,
            recordId: $recordId,
            record: $record,
            language: $language,
            db: $this->db,
            config: $partyLookup && $language === PrintLanguageResolver::FALLBACK
                ? $partyConfig
                : ($this->configFactory)($language),
            translator: $translator,
        ));

        $docState     = (int) $record['docState'];
        $watermarkKey = $definition->watermarks[$docState] ?? null;

        $now = ($this->clock)();

        $printData = new PrintData(
            printId: $definition->id,
            version: $builder->version(),
            language: $language,
            table: $definition->table,
            recordId: $recordId,
            docState: $docState,
            generatedAt: $now,
            title: $result->title,
            fileName: $result->fileName,
            logo: $this->logoAssetName(),
            messages: [...$result->messages, ...$choice->messages()],
            data: $result->data,
            watermark: $watermarkKey === null ? null : $translator->t($watermarkKey),
            logoPlacement: $this->logoPlacement(),
            accentColor: $this->accentColor(),
            footerContacts: $this->footerContacts(),
        );

        // Uživatelské texty (#90 D50): vybírají se ke dni tisku (D52)
        // a vykreslují nad hotovou obálkou — vidí `data` a `meta`.
        if ($this->texts !== null && $definition->textSlots !== []) {
            $rendered = (new PrintTextRenderer())->render(
                $this->texts->resolve($definition, $record, $language, $now),
                $printData,
                $translator,
            );
            $printData = $printData->withTexts($rendered->texts, $rendered->messages);
        }

        return $this->output($definition, $printData, $translator, $format, $profile);
    }

    /**
     * Render z hotového `PrintData` (výstup `format=json` nebo fixture) —
     * bez záznamu, kontroly dostupnosti i builderu. Uživatelské texty se
     * berou z obálky (`texts`), znovu se nevybírají.
     *
     * @param array<string, mixed> $envelope `PrintData` jako pole.
     * @param ?string $language Přebije jazyk z obálky (překlady šablony;
     *        popisky v `data` zůstávají, jak jsou).
     * @throws PrintNotFoundException Neznámé id tisku.
     * @throws \InvalidArgumentException Obálka nemá očekávaný tvar, patří
     *         jinému tisku, je novější než builder, jazyk není podporovaný,
     *         nebo je vyžádaný formát `json`.
     * @throws PrintFormatNotSupportedException Formát nepatří k `output` tisku.
     * @throws PrintRenderException PDF nebo účtenka nevznikly.
     *
     * @param ?PrinterProfile $profile Profil tiskárny pro formát `escpos`
     *        (viz `run()`).
     */
    public function renderData(
        string $printId,
        array $envelope,
        PrintFormat $format,
        ?string $language = null,
        ?PrinterProfile $profile = null,
    ): PrintOutput {
        if ($format === PrintFormat::Json) {
            throw new \InvalidArgumentException('Ready print data cannot be rendered to json');
        }
        $definition = $this->registry->get($printId);
        if ($definition === null) {
            throw new PrintNotFoundException("Unknown print '{$printId}'");
        }
        if (!$format->fits($definition)) {
            throw new PrintFormatNotSupportedException($definition, $format);
        }
        // Data jiného tisku by cizí šablona vykreslila špatně, nebo vůbec.
        $dataPrintId = $envelope['printId'] ?? null;
        if ($dataPrintId !== $printId) {
            throw new \InvalidArgumentException(sprintf(
                "Print data belong to print '%s', not to '%s'",
                is_string($dataPrintId) ? $dataPrintId : '?',
                $printId,
            ));
        }

        $printData = PrintData::fromArray($envelope, $this->createBuilder($definition)->version());
        $language  = $this->languages->resolve($language ?? $printData->language, $definition)->language;
        if ($language !== $printData->language) {
            $printData = $printData->withLanguage($language);
        }

        $translator = $this->catalogs?->translator($definition, $language)
            ?? new PrintTranslator([], $language);

        return $this->output($definition, $printData, $translator, $format, $profile);
    }

    private function output(
        PrintDefinition $definition,
        PrintData $printData,
        PrintTranslator $translator,
        PrintFormat $format,
        ?PrinterProfile $profile = null,
    ): PrintOutput {
        if ($format === PrintFormat::Json) {
            return new PrintOutput($format, $printData);
        }

        if ($this->renderer === null) {
            throw new PrintRenderException(RenderErrorKind::Unconfigured, 'Print renderer is not available');
        }
        if ($format->isEscPos()) {
            return $this->receipt($definition, $printData, $translator, $format, $profile);
        }
        if ($format === PrintFormat::Html) {
            return new PrintOutput(
                $format,
                $printData,
                document: $this->renderer->renderDocument($definition, $printData, $translator),
            );
        }
        return new PrintOutput(
            $format,
            $printData,
            $this->renderer->renderPdf($definition, $printData, $translator),
        );
    }

    /**
     * Tisk na účtenkovou tiskárnu (#177 D26): šablona `page.escpos.twig`
     * → značky účtenky → bajty ESC/POS podle profilu tiskárny. Ovladač
     * a katalog profilů jsou v konfiguraci zdroje dat.
     *
     * Formát `receipt` (#222 U45) končí u přečtených značek: sazbu, kódovou
     * stránku ani profil nepotřebuje, takže ani konfiguraci tiskáren.
     */
    private function receipt(
        PrintDefinition $definition,
        PrintData $printData,
        PrintTranslator $translator,
        PrintFormat $format,
        ?PrinterProfile $profile,
    ): PrintOutput {
        $markup = $this->renderer->renderMarkup($definition, $printData, $translator);
        if ($format === PrintFormat::Markup) {
            return new PrintOutput($format, $printData, markup: $markup);
        }
        if ($format === PrintFormat::Receipt) {
            try {
                $elements = (new ReceiptMarkupParser())->parse($markup);
            } catch (ReceiptMarkupException $e) {
                throw new PrintRenderException(RenderErrorKind::InvalidInput, "Print '{$definition->id}': " . $e->getMessage());
            }
            return new PrintOutput($format, $printData, markup: $markup, elements: $elements);
        }

        $config   = ($this->configFactory)($printData->language);
        $warnings = [];
        try {
            if ($profile === null) {
                $fallback = PrinterProfiles::fromConfig($config)->get(null);
                $profile  = $fallback['profile'];
                if ($fallback['warning'] !== null) {
                    $warnings[] = $fallback['warning'];
                }
            }
            $receipt = (new EscPosRenderer(EscPosDrivers::fromConfig($config)))->render($markup, $profile);
        } catch (ReceiptMarkupException $e) {
            // Chyba šablony, ne tiskárny — vstup renderu je neplatný.
            throw new PrintRenderException(RenderErrorKind::InvalidInput, "Print '{$definition->id}': " . $e->getMessage());
        } catch (EscPosConfigException $e) {
            throw new PrintRenderException(RenderErrorKind::Unconfigured, $e->getMessage());
        }

        return new PrintOutput(
            $format,
            $printData,
            bytes: $receipt->bytes,
            markup: $markup,
            warnings: [...$warnings, ...$receipt->warnings],
        );
    }

    private function createBuilder(PrintDefinition $definition): PrintBuilder
    {
        $builderClass = $definition->builderClass;
        if (!class_exists($builderClass)) {
            throw new \RuntimeException(
                "Print '{$definition->id}': builder class '{$builderClass}' not found",
            );
        }
        $builder = new $builderClass();
        if (!$builder instanceof PrintBuilder) {
            throw new \RuntimeException(
                "Print '{$definition->id}': '{$builderClass}' does not implement PrintBuilder",
            );
        }
        return $builder;
    }

    /**
     * Logo z brandingu jako název assetu (`logo.<přípona>`), pod kterým ho
     * šablona referencuje. Bez nahraného loga null.
     */
    private function logoAssetName(): ?string
    {
        $stored = $this->branding?->findSlotFile('companyLogo');
        if ($stored === null) {
            return null;
        }
        return 'logo.' . pathinfo($stored, PATHINFO_EXTENSION);
    }

    /**
     * Hodnoty se ověřují i při čtení: do nastavení se dá zapsat mimo stránku
     * Tisky (`ds-setting set`), kde je nikdo nekontroluje.
     */
    private function logoPlacement(): string
    {
        $placement = $this->settings?->get(self::SETTING_LOGO_PLACEMENT);
        return in_array($placement, PrintData::LOGO_PLACEMENTS, true)
            ? $placement
            : PrintData::LOGO_PLACEMENTS[0];
    }

    private function accentColor(): string
    {
        return HexColor::normalize($this->settings?->get(self::SETTING_ACCENT_COLOR))
            ?? PrintData::DEFAULT_ACCENT_COLOR;
    }

    /**
     * Zapnuté kontakty v zápatí. Kontakt vypíná jen uložené `false`;
     * nenastavený klíč i hodnota jiného typu (zápis mimo stránku Tisky)
     * znamenají výchozí stav — zapnuto.
     *
     * @return list<string>
     */
    private function footerContacts(): array
    {
        if ($this->settings === null) {
            return PrintData::FOOTER_CONTACTS;
        }
        $values  = $this->settings->getMany(array_values(self::SETTING_FOOTER_CONTACTS));
        $enabled = [];
        foreach (self::SETTING_FOOTER_CONTACTS as $contact => $key) {
            if (($values[$key] ?? null) !== false) {
                $enabled[] = $contact;
            }
        }
        return $enabled;
    }
}
