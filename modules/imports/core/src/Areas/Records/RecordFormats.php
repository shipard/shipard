<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Records;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Module\Core\Exchange\Records\RecordFormat;
use Shipard\Module\Core\Exchange\Records\RecordFormatContext;

/**
 * Registr formátů pokynů, které oblast záznamů umí uložit (#185 D113,
 * D126): id výměnného formátu → třída. Staví se z cfgItem
 * `core.imports.recordFormats`, který `ConfigCompiler` skládá z pole
 * `importRecordFormats` aktivních modulů — formát neaktivního modulu tu
 * není. Plán formát jen jmenuje (`format` oblasti druhu `records`)
 * a konektor ho potvrzuje v `Connector\RecordDefinition`.
 *
 * Třída formátu implementuje {@see RecordFormat} a má konstruktor s jediným
 * argumentem {@see RecordFormatContext}; ověřuje se, až když se formát
 * staví — registr sám třídy nenačítá.
 */
final class RecordFormats
{
    /** Shodné s `ConfigCompiler::IMPORT_RECORD_FORMATS_ITEM`. */
    public const CFG_ITEM = 'core.imports.recordFormats';

    /** @var array<string, string> id formátu → třída */
    private array $classes = [];

    /** @param iterable<string, string> $classes id formátu → třída */
    public function __construct(iterable $classes = [])
    {
        foreach ($classes as $format => $class) {
            if (is_string($class) && $class !== '') {
                $this->classes[(string) $format] = $class;
            }
        }
    }

    public static function empty(): self
    {
        return new self();
    }

    /**
     * Registr zdroje dat; `null`, když konfigurace cfgItem nemá (zdroj dat
     * před `ds-upgrade`, test bez konfigurace) — formáty pak nejde ověřit
     * a pravidla plánu je nekontrolují.
     */
    public static function fromConfig(?ConfigRuntime $config): ?self
    {
        $declared = $config?->cfgItem(self::CFG_ITEM);
        if (!is_array($declared)) {
            return null;
        }
        $classes = [];
        foreach ($declared as $format => $entry) {
            $class = is_array($entry) ? ($entry['class'] ?? null) : null;
            if (is_string($class) && $class !== '') {
                $classes[(string) $format] = $class;
            }
        }
        return new self($classes);
    }

    public function has(string $format): bool
    {
        return isset($this->classes[$format]);
    }

    /** @return list<string> */
    public function ids(): array
    {
        return array_keys($this->classes);
    }

    /**
     * Formát pro jeden běh převodu.
     *
     * @throws \InvalidArgumentException formát zdroj dat nezná (modul, který
     *         ho registruje, není zapnutý, nebo chybí `ds-upgrade`)
     * @throws \LogicException třída formátu chybí nebo nemá rozhraní
     */
    public function create(string $format, RecordFormatContext $context): RecordFormat
    {
        $class = $this->classes[$format] ?? null;
        if ($class === null) {
            throw new \InvalidArgumentException("Unknown record format '{$format}'.");
        }
        if (!class_exists($class)) {
            throw new \LogicException("importRecordFormats '{$format}': class {$class} not found");
        }
        if (!is_subclass_of($class, RecordFormat::class)) {
            throw new \LogicException("importRecordFormats '{$format}': class {$class} does not implement RecordFormat");
        }
        return new $class($context);
    }
}
