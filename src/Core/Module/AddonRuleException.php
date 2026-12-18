<?php

declare(strict_types=1);

namespace Shipard\Core\Module;

/**
 * Pravidlo, které zapnutí nebo vypnutí modulu ve zdroji dat nepustí
 * ({@see DataSourceAddons}, #178 D3). Nese strojový kód pravidla a údaje,
 * ze kterých si volající složí vlastní text — CLI anglickou větu, API
 * odpověď 422 `ADDON_RULES`. Zpráva výjimky je obecná anglická věta do logu.
 */
final class AddonRuleException extends \RuntimeException
{
    /** Modul v žádném kořeni není. */
    public const string NOT_FOUND = 'notFound';
    /**
     * Modul s `offer: none` ({@see AddonOffer}) spravuje správce serveru
     * z konzole — z aplikace ho zapnout, vypnout ani dokončit nejde (#216 D5).
     */
    public const string NOT_OFFERED = 'notOffered';
    /** Instalační modul — určuje zdroj dat, nezapíná se ani nevypíná. */
    public const string INSTALL_MODULE = 'installModule';
    /** Modul jádra z hlavního kořene — přichází s instalačním modulem. */
    public const string CORE_MODULE = 'coreModule';
    /** Modul podléhá politice modulů serveru a tento zdroj dat ho povolený nemá (#201 D4). */
    public const string NOT_ALLOWED = 'notAllowed';
    /** Modul už aktivní je (přímo, nebo jako závislost — {@see $direct}). */
    public const string ALREADY_ACTIVE = 'alreadyActive';
    /** Seznam s modulem neprojde resolverem — hlášky v {@see $messages}. */
    public const string WOULD_NOT_RESOLVE = 'wouldNotResolve';
    /**
     * Zapnutím by přibyly moduly jádra, které zdroj dat nemá — doplněk je
     * přinést nesmí (#216 D1, D2). Chybějící moduly v {@see $prerequisites}.
     */
    public const string MISSING_PREREQUISITE = 'missingPrerequisite';
    /** Modul ve zdroji dat zapnutý není. */
    public const string NOT_ENABLED = 'notEnabled';
    /** Modul je aktivní jen jako závislost modulů v {@see $requiredBy}. */
    public const string NOT_DIRECT = 'notDirect';
    /** Modul by po odebrání zůstal aktivní — potřebují ho {@see $requiredBy}. */
    public const string REQUIRED_BY = 'requiredBy';

    /**
     * @param list<string> $messages   hlášky resolveru, které přidáním modulu přibyly
     * @param list<string> $requiredBy ID aktivních modulů, které modul přímo potřebují
     * @param list<string> $prerequisites ID modulů jádra, které zdroj dat nemá a na kterých
     *     přímo závisí zapínaný modul nebo modul, který by s ním přibyl
     */
    public function __construct(
        public readonly string $rule,
        public readonly string $moduleId,
        public readonly array $messages = [],
        public readonly array $requiredBy = [],
        public readonly bool $direct = false,
        public readonly array $prerequisites = [],
    ) {
        parent::__construct("Module '{$moduleId}': rule '{$rule}'");
    }
}
