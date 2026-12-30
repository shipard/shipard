<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Module\Imports\Core\Areas\Preview\PlanPreview;
use Shipard\Module\Imports\Core\Areas\Scope\AreaScope;

/**
 * Oblast plánu převodu (#185 D67, task U1) — jednotka převodu. Čistá data
 * z cfgItemu `imports.core.conversionPlan`; pravidla hlídá
 * {@see ConversionPlanRules}.
 *
 * Tři druhy (`kind`):
 *
 * - `table` — jedna cílová tabulka se závislými tabulkami a nejvýš jedna
 *   mapa konektoru,
 * - `settings` (D73) — oblast **bez tabulky a mapy**: vyjmenované parametry
 *   vrstvy C (`parameters`), které konektor navrhuje přes
 *   `Connector\SettingsSource` a Převést je zapíše cestou Nastavení,
 * - `records` (D113) — oblast záznamů: tabulka hlavičky záznamu s původem,
 *   **bez mapy a bez rozhodování o jednotlivých záznamech**. Konektor dodá
 *   pokyn formátu `format` s odkazy (`Connector\RecordSource`), převodník
 *   odkazy vyhodnotí a záznam uloží aplikátorem formátu. Způsoby jen
 *   nerozhodnuto a „ze zdroje“.
 *
 * Výchozí data Shipardu (D84, D85): oblast `table` smí jmenovat plnič
 * ({@see Standard\StandardFills}) — vlastní (`standard`, oblast pak má
 * způsob „výchozí Shipardu“) a plniče, které Převést spustí po zápisu
 * oblasti (`ensure`). `fromSource: false` je oblast, kterou zdroj převodu
 * neplní vůbec — nemá mapu. `modeParameters` jsou parametry vrstvy C, které
 * Převést nastaví podle způsobu oblasti.
 *
 * Mapa bez způsobu „ze zdroje“ (D137): `sourceMode: false` je oblast, které
 * zdroj dodává **jen hodnoty navíc k výchozím datům** (vlastní jednotky).
 * Mapu má, způsob „ze zdroje“ ne — mapa žije ve způsobech „výchozí
 * Shipardu“ (zmapovat, nepřevádět a „založit“ podle D91) a „ručně“.
 *
 * Oblast se stromem (D123): `treeColumn` jmenuje sloupec nadřazeného
 * záznamu téže tabulky — jediný odkaz, který smí mířit do vlastní oblasti.
 *
 * Rozsah převodu (#225 D2): `scope` říká roli oblasti — volba uživatele,
 * doplněk volby, vždy v rozsahu, nebo (bez klíče) podklad, který se převádí,
 * jen když ho něco potřebuje ({@see Scope\ScopeResolver}). **`optional` tím
 * ztrácí význam „smí se nepřevádět“** — to nově říká potřeba
 * ({@see AreaModeRules}); zůstává mu jediný: odkaz do volitelné oblasti smí
 * být prázdný ({@see ValueReferences::emptiesValue()}).
 */
final readonly class PlanArea
{
    public const KIND_TABLE = 'table';
    public const KIND_SETTINGS = 'settings';
    public const KIND_RECORDS = 'records';

    /** Druhy oblastí, které plán zná. */
    public const KINDS = [self::KIND_TABLE, self::KIND_SETTINGS, self::KIND_RECORDS];

    /** Rozhodnutí položek se odvozují z prvního převáděného roku (etapa 3b). */
    public const DECISIONS_FIRST_YEAR = 'firstYear';

    /** Hodnoty `decisions`, které plán zná. */
    public const DECISIONS = [self::DECISIONS_FIRST_YEAR];

    /**
     * @param string $name název v jazyce konfigurace
     * @param string|null $table cílová tabulka oblasti; `null` u oblasti `settings`
     * @param string $step id kroku, do kterého oblast patří
     * @param bool $optional odkaz do oblasti smí zůstat prázdný (#185
     *        D115) — oblast proto nikdo nepotřebuje a jde nepřevádět vždy
     * @param list<string> $requiresModules bez těchto modulů se oblast nezobrazí
     * @param list<PlanChild> $children závislé tabulky — jejich řádky se
     *        zakládají a srovnávají s nadřazeným záznamem
     * @param string|null $decisions kdo o položkách mapy rozhoduje místo
     *        člověka (`DECISIONS_*`); `null` = člověk, položku po položce
     * @param string $kind druh oblasti (`KIND_*`)
     * @param list<string> $parameters klíče vrstvy C oblasti `settings`
     *        v pořadí plánu
     * @param string|null $standard `id` plniče výchozích dat oblasti; s ním
     *        smí mít oblast způsob „výchozí Shipardu“
     * @param list<string> $ensure `id` plničů, které Převést spustí po zápisu
     *        oblasti ve způsobu „ze zdroje“ i „výchozí Shipardu“
     * @param bool $fromSource `false` = oblast nemá způsob „ze zdroje“ ani mapu
     * @param array<string, array<string, string|int|bool>> $modeParameters
     *        způsob (`AreaMode`) → klíč vrstvy C → hodnota, kterou Převést
     *        v tom způsobu nastaví
     * @param PlanPreview|null $preview náhled oblasti na stránce Převod dat
     *        (D99); `null` = oblast náhled nemá
     * @param list<string> $references id oblastí, na jejichž řádky smějí
     *        hodnoty oblasti odkazovat (D104, `Connector\ValueReference`)
     * @param string|null $format formát pokynu oblasti `records`
     *        ({@see Records\RecordFormats}); jinde `null`
     * @param list<string> $skipWhenNotConverted oblast `records`: podmnožina
     *        `references` — odkaz do takové oblasti na položku „nepřevádět“
     *        (nebo oblast „nepřevádí se“) znamená, že se záznam nepřevádí,
     *        a není to nález (D114)
     * @param list<string> $requiredReferences oblast `records`: podmnožina
     *        `references` — odkaz do takové oblasti je **povinný**, i když je
     *        oblast volitelná: položka „nepřevádět“ (nebo oblast „nepřevádí
     *        se“) je nevyřešený odkaz, ne prázdná hodnota (pokladna faktury
     *        placené hotově, D144)
     * @param string|null $treeColumn oblast se stromem (D123): sloupec
     *        tabulky oblasti s referencí na tutéž tabulku (nadřazený
     *        záznam). Jen v něm smí hodnota konektoru odkazovat do mapy
     *        vlastní oblasti a Převést pak zapisuje nadřazené před
     *        podřízenými ({@see TreeOrder})
     * @param bool $sourceMode `false` = oblast má mapu, ale nemá způsob
     *        „ze zdroje“ (D137)
     * @param list<string> $hiddenChildren závislé tabulky, které plán zdroje
     *        dat vypustil, protože mu chybí jejich modul (D157,
     *        {@see ConversionPlan::visibleFor()}) — konfigurace je nenese,
     *        jejich řádky od konektoru obnova map zahodí
     *        ({@see \Shipard\Module\Imports\Core\Connector\PlanScope})
     * @param AreaScope $scope role oblasti v rozsahu převodu (#225 D2)
     * @param ColumnRule|null $proposeByColumn návrh „zmapovat“ na jediný
     *        živý záznam se stejnou hodnotou sloupce (`proposeByColumn`,
     *        #225 D18; {@see \Shipard\Module\Imports\Core\Maps\ColumnProposals})
     * @param TargetChoice|null $targetChoice cíl položky mapy jde vybrat
     *        v řádku seznamu Položky map (`targetChoice`, #225 D9) —
     *        cílová tabulka má lookup
     * @param PrefixRule|null $proposeByPrefix návrh „zmapovat“ podle
     *        předpony klíče (#225 D5) — jen oblast s tabulkou a mapou;
     *        platí ve způsobu, kde se „založit“ nenavrhuje
     *        ({@see \Shipard\Module\Imports\Core\Maps\PrefixProposals})
     * @param EmptyReferences|null $emptyReferences odkaz, který smí zůstat
     *        prázdný, dokud se nepřevádí jiná oblast (#225 D7); kdy platí,
     *        říká {@see softReferences()}
     * @param EntryColumns|null $entryColumns názvy sloupců hodnoty zdroje
     *        a cíle v seznamu Položky map (`entryColumns`, #225 D10)
     * @param bool $renameKey `false` = záznam oblasti nejde při řešení
     *        konfliktu klíče založit pod jiným klíčem (`renameKey`, #225
     *        D12) — klíč má vlastní tvar (číslo účtu, název roku); jediné
     *        čtení {@see allowsRenameKey()}
     * @param MergeWarning|null $warnMerge seznam Položky map upozorní na
     *        položky, které míří na jeden cíl (`warnMerge`, #225 D13)
     * @param string|null $modeHint věta, co pro oblast znamená volba způsobu
     *        (`modeHint`, #225 D16) — průvodce Co chci převést ji píše pod
     *        volbu podkladu („ze starého systému = druhy, jak je firma vedla“)
     * @param EntryNoun|null $entryNoun jak rady stránky Převod dat jmenují,
     *        co se v oblasti rozhoduje (`entryNoun`, #225 D21) — „14 účtů“
     * @param ChooseHint|null $chooseHint věta záložky K výběru seznamu
     *        Položky map (`chooseHint`, #225 D21)
     * @param LostChildrenWarning|null $warnLostChildren potvrzení Schválit
     *        návrhy řekne, kolika hodnotám se schválením „zmapovat“
     *        nepřevedou závislé záznamy (`warnLostChildren`, #225 D20)
     */
    public function __construct(
        public string $id,
        public string $name,
        public ?string $table,
        public string $step,
        public bool $optional = false,
        public array $requiresModules = [],
        public array $children = [],
        public ?string $decisions = null,
        public string $kind = self::KIND_TABLE,
        public array $parameters = [],
        public ?string $standard = null,
        public array $ensure = [],
        public bool $fromSource = true,
        public array $modeParameters = [],
        public ?PlanPreview $preview = null,
        public array $references = [],
        public ?string $format = null,
        public array $skipWhenNotConverted = [],
        public ?string $treeColumn = null,
        public bool $sourceMode = true,
        public array $requiredReferences = [],
        public array $hiddenChildren = [],
        public AreaScope $scope = new AreaScope(),
        public ?PrefixRule $proposeByPrefix = null,
        public ?ColumnRule $proposeByColumn = null,
        public ?EmptyReferences $emptyReferences = null,
        public ?TargetChoice $targetChoice = null,
        public bool $renameKey = true,
        public ?EntryColumns $entryColumns = null,
        public ?MergeWarning $warnMerge = null,
        public ?string $modeHint = null,
        public ?LostChildrenWarning $warnLostChildren = null,
        public ?EntryNoun $entryNoun = null,
        public ?ChooseHint $chooseHint = null,
    ) {
    }

    /**
     * Smí člověk při řešení konfliktu klíče dát zakládanému záznamu jiný
     * klíč (#225 D12)? Jen oblast s tabulkou a mapou, jejíž klíč je textový
     * kód — oblast s vlastním tvarem klíče to v plánu vypíná.
     */
    public function allowsRenameKey(): bool
    {
        return $this->renameKey && $this->kind === self::KIND_TABLE && $this->fromSource;
    }

    /**
     * Oblasti, do kterých smí odkaz hodnot této oblasti **teď** zůstat
     * prázdný (#225 D7): pravidlo `emptyReferences` platí, jen když se
     * oblast `unless` nepřevádí (způsob „nepřevádí se“, nebo ji plán zdroje
     * dat nemá). Jediné čtení pravidla — plán převodu oblasti
     * ({@see AreaDiffReader}) i potřeba položek map
     * ({@see \Shipard\Module\Imports\Core\Maps\NeededEntries}).
     *
     * @param \Closure(string): AreaMode $modeOf způsob oblasti podle id
     * @return list<string>
     */
    public function softReferences(\Closure $modeOf): array
    {
        $rule = $this->emptyReferences;
        if ($rule === null || ($rule->unless !== null && $modeOf($rule->unless) !== AreaMode::Skip)) {
            return [];
        }
        return array_values(array_intersect($rule->to, $this->references));
    }

    /**
     * Táž oblast, jejíž pravidlo `emptyReferences` platí vždy — plán zdroje
     * dat oblast `unless` nemá ({@see ConversionPlan::visibleFor()}).
     */
    public function withoutEmptyReferencesCondition(): self
    {
        return $this->emptyReferences === null
            ? $this
            : $this->with(['emptyReferences' => new EmptyReferences($this->emptyReferences->to, null)]);
    }

    /**
     * Táž oblast s jiným seznamem odkazovaných oblastí — plán zdroje dat
     * vypouští oblasti, kterým chybí modul ({@see ConversionPlan::visibleFor()}).
     * `skipWhenNotConverted` a `requiredReferences` jsou podmnožiny
     * odkazovaných oblastí, zužují se s nimi.
     *
     * @param list<string> $references
     */
    public function withReferences(array $references): self
    {
        return $this->with([
            'references' => $references,
            'skipWhenNotConverted' => array_values(array_intersect($this->skipWhenNotConverted, $references)),
            'requiredReferences' => array_values(array_intersect($this->requiredReferences, $references)),
            'emptyReferences' => $this->emptyReferences === null ? null : new EmptyReferences(
                array_values(array_intersect($this->emptyReferences->to, $references)),
                $this->emptyReferences->unless,
            ),
        ]);
    }

    /**
     * Táž oblast s jinou rolí v rozsahu — plán zdroje dat z `scope.with`
     * vypouští oblasti, které nemá ({@see ConversionPlan::visibleFor()}).
     */
    public function withScope(AreaScope $scope): self
    {
        return $this->with(['scope' => $scope]);
    }

    /**
     * Táž oblast bez závislých tabulek, kterým chybí modul (D157) — plán
     * zdroje dat je vypouští ({@see ConversionPlan::visibleFor()}). Tabulka
     * zmizí i ze sloupců náhledu a oblast si ji pamatuje mezi `hiddenChildren`.
     *
     * @param list<string> $tables
     */
    public function withoutChildren(array $tables): self
    {
        if ($tables === []) {
            return $this;
        }
        return $this->with([
            'children' => array_values(array_filter(
                $this->children,
                static fn (PlanChild $child): bool => !in_array($child->table, $tables, true),
            )),
            'preview' => $this->preview?->withoutTables($tables),
            'hiddenChildren' => array_values(array_unique([...$this->hiddenChildren, ...$tables])),
        ]);
    }

    /**
     * Kopie oblasti se změněnými vlastnostmi — vlastnosti jsou parametry
     * konstruktoru, takže kopie nese i ty, které přibydou.
     *
     * @param array<string, mixed> $changes vlastnost → nová hodnota
     */
    private function with(array $changes): self
    {
        return new self(...array_merge(get_object_vars($this), $changes));
    }

    /** Oblast bez tabulky — parametry zdroje dat. */
    public function isSettings(): bool
    {
        return $this->kind === self::KIND_SETTINGS;
    }

    /** Oblast záznamů — pokyny konektoru ukládané aplikátorem formátu (D113). */
    public function isRecords(): bool
    {
        return $this->kind === self::KIND_RECORDS;
    }

    /**
     * Smí oblast mít způsob „ze zdroje“? Ne oblast, kterou zdroj neplní
     * vůbec (`fromSource: false`, D85), ani oblast, které dodává jen
     * hodnoty navíc k výchozím datům (`sourceMode: false`, D137).
     */
    public function allowsSourceMode(): bool
    {
        return $this->fromSource && $this->sourceMode;
    }

    /** Závislá tabulka oblasti podle názvu. */
    public function child(string $table): ?PlanChild
    {
        foreach ($this->children as $child) {
            if ($child->table === $table) {
                return $child;
            }
        }
        return null;
    }

    /**
     * Plniče výchozích dat, které Převést ve způsobu oblasti spustí —
     * v pořadí: vlastní plnič (jen „výchozí Shipardu“), pak `ensure`
     * („ze zdroje“ i „výchozí Shipardu“). Jiný způsob nedoplňuje nic.
     *
     * @return list<string> `id` plničů
     */
    public function fills(AreaMode $mode): array
    {
        return [...$this->ownFills($mode), ...$this->ensureFills($mode)];
    }

    /**
     * Vlastní plnič oblasti — běží **před** plánem převodu z mapy (D91):
     * „založit“ na klíč výchozích dat je pak konflikt, ne druhý řádek.
     *
     * @return list<string> `id` plničů
     */
    public function ownFills(AreaMode $mode): array
    {
        return $mode === AreaMode::Standard && $this->standard !== null ? [$this->standard] : [];
    }

    /**
     * Plniče `ensure` — běží **po** plánu převodu z mapy: záznam, který
     * přišel ze zdroje, se nedoplňuje.
     *
     * @return list<string> `id` plničů
     */
    public function ensureFills(AreaMode $mode): array
    {
        return in_array($mode, [AreaMode::Standard, AreaMode::Source], true) ? $this->ensure : [];
    }

    /**
     * Parametry vrstvy C, které Převést nastaví ve způsobu oblasti.
     *
     * @return array<string, string|int|bool> klíč → hodnota
     */
    public function modeParametersOf(AreaMode $mode): array
    {
        return $this->modeParameters[$mode->value] ?? [];
    }

    /**
     * Smí položka mapy v daném způsobu dostat **schválené „založit“**
     * (#185 D86, D91)? Ve způsobu „ručně“ ne: mapa tam jen převádí hodnoty
     * zdroje na záznamy, které v cíli už jsou. Ve způsobu „výchozí
     * Shipardu“ ano — vlastní záznam navíc k výchozím datům (analytický
     * účet), který vznikne s původem a přežije přestavbu. Oblast
     * s odvozenými rozhodnutími je výjimka: o jejích položkách člověk
     * nerozhoduje.
     */
    public function allowsCreate(AreaMode $mode): bool
    {
        return $this->hasDerivedDecisions() || $mode !== AreaMode::Manual;
    }

    /**
     * **Navrhuje** obnova map v daném způsobu „založit“ (#185 D86, D91)?
     * Jen tam, kde cíl oblasti staví převod z položek mapy — ve způsobech
     * „ručně“ a „výchozí Shipardu“ ne: ve výchozích datech o vlastním
     * záznamu rozhoduje člověk. Oblast s odvozenými rozhodnutími je výjimka.
     */
    public function proposesCreate(AreaMode $mode): bool
    {
        return $this->hasDerivedDecisions() || !in_array($mode, [AreaMode::Manual, AreaMode::Standard], true);
    }

    /** Rozhodnutí položek neschvaluje člověk — jdou jen číst. */
    public function hasDerivedDecisions(): bool
    {
        return $this->decisions !== null;
    }
}
