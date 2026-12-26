<?php

declare(strict_types=1);

namespace Shipard\Module\Core\Exchange\Dataset\Round;

use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Core\Exchange\Dataset\DatasetReader;
use Shipard\Module\Core\Exchange\Dataset\DatasetSections;
use Shipard\Module\Core\Exchange\Dataset\E2e\WalkthroughSelector;

/**
 * Která sada má **vlastní průchod sekce modulu** (#224 U25) — pro plán
 * testovacího kola. Pravidlo samo je {@see WalkthroughSelector}; tady se jen
 * otevře sada a registr sekcí celého stromu modulů (jednou, až je potřeba —
 * kolo bez vrstvy sad moduly nenačítá).
 */
final class RoundWalkthroughs
{
    private ?DatasetSections $sections = null;

    /** @param \Closure(): DatasetSections $loadSections */
    public function __construct(private readonly \Closure $loadSections) {}

    /** Sekce modulů z kořenů serveru; bez čitelné konfigurace serveru jen z checkoutu. */
    public static function forRepo(string $repoRoot, ?ServerConfig $config = null): self
    {
        return new self(static function () use ($repoRoot, $config): DatasetSections {
            $main = rtrim($repoRoot, '/') . '/modules';
            try {
                if ($config === null) {
                    $config = new ServerConfig();
                    $config->load();
                }
                $resolver = ModulePathResolver::fromServerConfig($config, $main);
            } catch (\Throwable) {
                $resolver = new ModulePathResolver([$main]);
            }
            return DatasetSections::forTree($resolver);
        });
    }

    /**
     * Id sekce, jejímž průchodem `dataset-e2e` sadu projde; `null` = sada
     * jde průchodem karet, nemá průchod žádný, nebo ji nejde přečíst (to
     * ohlásí až krok kola, který ji otevře).
     */
    public function sectionOf(string $datasetDir): ?string
    {
        try {
            $reader = DatasetReader::open($datasetDir);
        } catch (\Throwable) {
            return null;
        }
        try {
            $this->sections ??= ($this->loadSections)();
            return WalkthroughSelector::sectionOnly($reader, $this->sections, WalkthroughSelector::mailMessageIds($reader) !== [])?->id;
        } catch (\Throwable) {
            return null;
        } finally {
            $reader->close();
        }
    }
}
