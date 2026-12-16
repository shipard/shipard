<?php

declare(strict_types=1);

namespace Shipard\Module\Docs\Core;

use Shipard\Core\Accounting\JournalDimensionSet;
use Shipard\Core\Form\EnumOptionsHelper;
use Shipard\Core\Form\FormDefinition;
use Shipard\Core\Form\FormHeaderInfo;
use Shipard\Core\Form\FormTab;
use Shipard\Core\Form\RecalculateResult;
use Shipard\Core\Form\SubtableCellFormatter;
use Shipard\Core\Form\TabBuilder;
use Shipard\Core\Form\TableForm;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Module\Docs\Core\Defaults\DocHeadDefaults;
use Shipard\Module\Economy\ExchangeRates\ExchangeRateListTypes;
use Shipard\Module\Economy\ExchangeRates\ExchangeRateResolver;
use Shipard\Module\Core\System\ActiveUsersOptions;

/**
 * Abstraktní base formulář nad `docs_core_heads`.
 *
 * Drží společnou logiku pro všechny typy dokladů: build tabů, recalculate
 * cascade (partner → adresa/banka, issue_date → splatnost), resolve options
 * z DB / cfgItem, render rekapitulace DPH a fakturačních snapshotů.
 *
 * Per-typ subclassy (`DocsHeadsForm`, `ReceivedInvoiceForm`) přepisují
 * titulky modalu přes `getFormTitle()` / `getNewFormTitle()` a vlastní
 * `buildHeaderTab()` / `buildExtraTabs()`. Rodiny typů se společným layoutem
 * mají mezistupeň: `IssuedInvoiceFormBase` (FVB `IssuedInvoiceForm` + FVZ
 * `ProformaOutForm`), `CashDeskFormBase` (pokladní doklad + prodejka).
 *
 * Tabbed layout:
 *   - basic       — header v 8 sekcích
 *   - rows        — subtable referencující DocRowsForm
 *   - recap       — pre-rendered VAT recap HTML (vždy)
 *   - snapshots   — supplier/customer snapshoty (jen když jsou vyplněné)
 *   - notes       — interní + on-document poznámky
 *   - attachments
 *   - + extra taby z `buildExtraTabs()` (např. FPB „Nastavení“)
 */
abstract class DocsHeadsFormBase extends TableForm
{
    /**
     * Hint u selectu `vat_calc_source` — sdílený hlavičkou i per-typ
     * formuláři (FPB má select v hlavičce, FVB v tabu Nastavení).
     * Vysvětluje volbu, kterou uživatel skoro nikdy nemění: default je
     * norma, druhá možnost je historický režim (docs/vat-calculation.md § 3).
     */
    protected const VAT_CALC_SOURCE_HINT =
        'Z hlavičky = daň ze součtu řádků v sazbě (norma). '
        . 'Z řádků = součet řádkových daní (historický režim).';

    /**
     * Ruční zařazení do kontrolního hlášení (`cs_mode`, extension
     * economy.vat, #77): automatika = limit 10 000 Kč vč. daně; ruční režim
     * je pro opakovaná či dílčí plnění a pro doklady mimo hlášení.
     */
    protected const CS_MODE_HINT =
        'Automaticky = podle limitu 10 000 Kč vč. daně. Ručně u opakovaných '
        . 'či dílčích plnění (vždy jednotlivě) nebo u dokladu mimo hlášení.';

    /**
     * Hint u selectu `vat_recap_source` — vysvětluje, co znamená převzít
     * rekapitulaci (docs/vat-calculation.md § 5).
     */
    protected const VAT_RECAP_SOURCE_HINT =
        'Přepočítaná = vzniká z řádků při každém uložení. '
        . 'Převzatá = rekapitulace z dokladu, uložení ji nepřepočítá; '
        . 'po uložení ji jde upravit v tabu Rekapitulace DPH.';

    /**
     * Hint u selectu `vat_rate_source` (#159 D2, D10) — k jakému datu se
     * berou sazby DPH řádků.
     */
    protected const VAT_RATE_SOURCE_HINT =
        'Automaticky = sazby k DPPD (u opravného dokladu k datu původního plnění). '
        . 'Vlastní datum jen tam, kde DPPD nestačí — třeba odpočet zálohy zdaněné starou sazbou.';

    /** Hint u pole `vat_rate_date` hlavičky (#159 D4). */
    protected const VAT_RATE_DATE_HINT = 'Sazby DPH všech řádků se berou k tomuto datu';

    /** Per-instance cache — viz vatAgendaDisabled(). */
    private ?bool $vatAgendaDisabled = null;

    /** Společná pravidla výchozích hodnot hlavičky — viz headDefaults(). */
    private ?DocHeadDefaults $headDefaults = null;

    /** Resolver kurzu per instance (memoizuje sám); null bez databáze nebo bez tabulky lístků. */
    private ?ExchangeRateResolver $exchangeRateResolver = null;

    /**
     * Přechodný klíč v datech formuláře (#121 U3): upozornění u pole Kurz,
     * když lístek kurz nemá. Čte ho exchangeRateHint() při stavbě definice;
     * do uložení se nedostane (FormController zapisuje jen sloupce tabulky),
     * applyExchangeRate ho při každém volání nejdřív smaže.
     */
    public const string EXCHANGE_RATE_HINT_KEY = '_exchange_rate_hint';

    /**
     * Výchozí hodnoty sloupců ze schématu `docs_core_heads`, které
     * FormController vkládá do dat nového dokladu **před** hookem — u nového
     * dokladu proto znamenají „nezadáno“ ({@see dropUnspecifiedDefaults()}).
     * Platí definice tabulky; konstanta je jen záloha pro formulář bez ní.
     */
    private const SCHEMA_DEFAULTS = ['vat_mode' => 1, 'payment_method' => 1, 'doc_currency' => 'czk'];

    /**
     * Výchozí hodnoty hlavičky nového dokladu — společné s pokynem výměnného
     * formátu (#166 D40). Formulář se podle typu dokladu nevětví sám; rozdíly
     * řídí atributy typu (`DocTypes`).
     */
    protected function headDefaults(): DocHeadDefaults
    {
        return $this->headDefaults ??= new DocHeadDefaults($this->db, $this->config);
    }

    /**
     * True, když je DS vědomě nastavený jako neplátce
     * (`economy.vatAgenda === false`). Řídí JEN skrytí sekce „DPH" u dokladů
     * bez DPH — renderování existujících dat řídí vat_mode dokladu
     * (ds-setup.md D10), proto se přes tenhle příznak NIKDY nepřepojuje
     * $hasVat. Nerozhodnutý klíč (null) se chová jako dnešek, ne jako false.
     * Výchozí režim DPH nového dokladu dává {@see DocHeadDefaults::vatMode()}.
     */
    protected function vatAgendaDisabled(): bool
    {
        if ($this->vatAgendaDisabled === null) {
            $this->vatAgendaDisabled = $this->db !== null
                && (new SettingsStore($this->db))->get('economy.vatAgenda') === false;
        }
        return $this->vatAgendaDisabled;
    }

    /**
     * Domácí měna DS ze settings `economy.homeCurrency` (ds-setup.md §5.2).
     * Nerozhodnutý klíč (null) → 'czk', tedy dnešní chování — nerozhodnuto
     * nesmí měnit sémantiku existujících dokladů. Řídí JEN default nového
     * dokladu; existující data nesou měnu ve sloupcích.
     */
    protected function homeCurrency(): string
    {
        return $this->headDefaults()->homeCurrency();
    }

    /**
     * Doklad v cizí měně = měna dokladu ≠ domácí měna. `home_currency` je
     * system sloupec — v datech nového dokladu ani v payloadu recalculate
     * není, proto fallback na nastavení zdroje dat.
     */
    protected function hasForeignCurrency(array $data): bool
    {
        $doc = strtolower((string) ($data['doc_currency'] ?? ''));
        $home = strtolower((string) ($data['home_currency'] ?? ''));
        if ($home === '') {
            $home = strtolower($this->homeCurrency());
        }
        return $doc !== '' && $doc !== $home;
    }

    /**
     * Kurz podle měny a účetního data (#121 D5, D6, U3): domácí měna → 1
     * (§6.3); cizí měna → kurz z lístku k účetnímu datu (bez něj k datu
     * vystavení), který přepíše i ručně zadaný; nenalezený kurz hodnotu
     * nechá a pole dostane upozornění přes EXCHANGE_RATE_HINT_KEY. Volá se
     * z applyNewRecordDefaults a z recalculate pro měnu, účetní datum, datum
     * vystavení (když posunulo účetní datum) a řadu pokladny.
     *
     * Opravný doklad (#92 D4, U7) kurz z lístku nedotahuje ani nepřepisuje:
     * kurz se převezme z původního dokladu (recalculate('corrected_doc')),
     * u souhrnného dokladu bez odkazu ho zadá uživatel. Domácí měna má
     * kurz 1 i tady.
     */
    protected function applyExchangeRate(array &$data): void
    {
        unset($data[self::EXCHANGE_RATE_HINT_KEY]);
        $home = strtolower((string) ($data['home_currency'] ?? ''));
        if ($home === '') {
            $home = strtolower($this->homeCurrency());
        }
        $currency = strtolower((string) ($data['doc_currency'] ?? ''));
        if ($currency === '' || $currency === $home) {
            $data['exchange_rate'] = 1;
            return;
        }
        if (!empty($data['corrective'])) {
            return;
        }
        $date = (string) ($data['accounting_date'] ?? '');
        if ($date === '') {
            $date = (string) ($data['issue_date'] ?? '');
        }
        $resolver = $this->exchangeRateResolver();
        if ($date === '' || $resolver === null) {
            return;
        }
        $rate = $resolver->rateFor($currency, $date);
        if ($rate !== null) {
            $data['exchange_rate'] = $rate->rate;
            return;
        }
        $data[self::EXCHANGE_RATE_HINT_KEY] = sprintf(
            'Kurz %s k %s není v kurzovním lístku — zadej ho ručně.',
            strtoupper($currency),
            $this->formatDate($date) ?? $date,
        );
    }

    /** Upozornění u pole Kurz z přechodného klíče (jen odpověď, ve které kurz nebyl nalezen). */
    protected function exchangeRateHint(array $data): ?string
    {
        $hint = $data[self::EXCHANGE_RATE_HINT_KEY] ?? null;
        return is_string($hint) && $hint !== '' ? $hint : null;
    }

    /** Resolver kurzu (přepsatelné v testech); bez databáze nebo bez tabulky lístků (DS před ds-upgrade) null. */
    protected function exchangeRateResolver(): ?ExchangeRateResolver
    {
        if ($this->db === null) {
            return null;
        }
        if ($this->tables !== [] && !isset($this->tables[ExchangeRateResolver::TABLE_LISTS])) {
            return null;
        }
        return $this->exchangeRateResolver ??= new ExchangeRateResolver(
            $this->db->getDibiConnection(),
            ExchangeRateListTypes::fromConfig($this->config, $this->dsConfig?->getCountry() ?? 'cz'),
            strtolower($this->homeCurrency()),
        );
    }

    /**
     * HTTP cesta nového dokladu (GET /meta bez id): FormController před tímhle
     * hookem předvyplní column defaults ze schématu a klientský prefill
     * (`defaults[...]`); mutace odsud se propíší do response `data`. Naproti
     * tomu applyClientDefaults běží nad kopií a řídí jen renderování
     * (issue #24 A, #60). Cokoli, co má uživatel vidět předvyplněné hned po
     * otevření modalu, patří sem.
     *
     * Výchozí hodnoty hlavičky (měna, způsob úhrady, režim DPH, datum
     * vystavení, registrace DPH, vlastní účet, automatické zaokrouhlení)
     * dává {@see DocHeadDefaults} — stejné pravidlo doplní i pokyn výměnného
     * formátu, když je payload neuvádí (#166 D40, D41). Explicitní hodnota
     * v datech (kopie dokladu, prefill) vždy vyhrává; co je u nového dokladu
     * „nezadáno“, říká {@see dropUnspecifiedDefaults()}.
     *
     * Jen formuláři patří to, co uživatel potřebuje vidět před uložením
     * a co `DocDocument` dopočítá až při něm: účetní datum a DUZP z data
     * vystavení, Vystavil, kurz a mód automatického zaokrouhlení.
     */
    public function applyNewRecordDefaults(array &$data): void
    {
        $this->dropUnspecifiedDefaults($data);
        $this->headDefaults()->apply($data);

        // Účetní datum + DUZP z data vystavení, stejně jako
        // recalculate('issue_date'). Recalculate běží jen při změně pole; kdo
        // předvyplněné datum nechá být, by bez tohohle narazil na povinné
        // Účetní datum ve validate() (#24 B, D6). DUZP jen u daňového typu —
        // nedaňový ho nemá (#79 D1).
        if (empty($data['accounting_date'])) {
            $data['accounting_date'] = $data['issue_date'];
        }
        if (empty($data['vat_duzp']) && $this->isTaxDocument($data)) {
            $data['vat_duzp'] = $data['issue_date'];
        }
        // Vystavil = přihlášený uživatel (#93 D1), ať pole v tabu Nastavení
        // ukáže výchozího autora. Kdo ho vymaže, uloží doklad bez autora —
        // přítomný klíč DocAuthorResolver při uložení nepřepisuje.
        if (empty($data['author']) && $this->db !== null) {
            $author = (new DocAuthorResolver($this->db->getDibiConnection()))->interactiveUser();
            if ($author !== null) {
                $data['author'] = $author;
            }
        }
        // Kurz (#121 D6): doklad v cizí měně od začátku (prefill, pokladna
        // v cizí měně) dostane kurz k účetnímu datu; domácí měna kurz 1.
        $this->applyExchangeRate($data);
        // Mód zaokrouhlení (#73 D3, U7): při zapnuté automatice podle způsobu
        // úhrady, měny a země — uživatel ho vidí před uložením; jinak Na
        // haléře. U pokladního dokladu bez směru zůstane jen příznak — mód
        // dopočítá recalculate('cash_dir').
        if (!isset($data['total_rounding_mode'])) {
            $data['total_rounding_mode'] = RoundingModes::ON_CENT;
        }
        $this->applyTotalRoundingAuto($data);
    }

    /**
     * Odstraní z dat nového dokladu hodnoty, které znamenají „nezadáno“, aby
     * je {@see DocHeadDefaults} doplnil (doplňuje jen chybějící klíč):
     *  - prázdné pole (datum vystavení, registrace DPH, vlastní účet, druh
     *    dokladu),
     *  - výchozí hodnotu sloupce ze schématu, kterou FormController vložil
     *    před hookem (`vat_mode` 1, `payment_method` 1, `doc_currency` czk,
     *    `total_rounding_auto` 0) — „když neprefillnuto“ na této cestě poznat
     *    nejde, explicitní prefill hodnotou rovnou schématu se proto bere
     *    jako nezadaný,
     *  - měnu dokladu vázaného na pokladnu: tu určuje pokladna z řady.
     *
     * @param array<string, mixed> $data
     */
    protected function dropUnspecifiedDefaults(array &$data): void
    {
        foreach (['issue_date', 'vat_registration', 'bank_account', 'total_rounding_auto', 'doc_kind'] as $column) {
            if (array_key_exists($column, $data) && empty($data[$column])) {
                unset($data[$column]);
            }
        }
        foreach (self::SCHEMA_DEFAULTS as $column => $fallback) {
            if (!array_key_exists($column, $data)) {
                continue;
            }
            $value = $data[$column];
            $default = $this->schemaDefault($column, $fallback);
            if ($value === null || $value === ''
                || strtolower((string) $value) === strtolower((string) $default)
            ) {
                unset($data[$column]);
            }
        }
        if ($this->headDefaults()->cashDeskCurrency($data) !== null) {
            unset($data['doc_currency']);
        }
    }

    /** Výchozí hodnota sloupce z definice tabulky; bez definice (unit testy) záloha. */
    private function schemaDefault(string $column, mixed $fallback): mixed
    {
        foreach ($this->tableDef?->columns ?? [] as $col) {
            if ($col->id === $column) {
                return $col->default ?? $fallback;
            }
        }
        return $fallback;
    }

    public function buildFormDefinition(array $data, bool $isNew): FormDefinition
    {
        $this->applyClientDefaults($data, $isNew);

        $tabs = [
            $this->buildHeaderTab($data, $isNew),
            $this->buildRowsTab(),
            $this->buildRecapTab($data),
        ];

        if (!empty($data['supplier_snapshot']) || !empty($data['customer_snapshot'])) {
            $tabs[] = $this->buildSnapshotsTab($data);
        }

        $tabs[] = $this->buildNotesTab();
        $tabs[] = $this->attachmentsTab(sendFlag: $this->attachmentsSendable());

        // Per-type extra taby na konci formuláře (např. FPB „Nastavení“).
        // Default v base třídě je prázdné pole — subclassy přepisují
        // `buildExtraTabs()`, pokud chtějí přidat per-typ taby.
        foreach ($this->buildExtraTabs($data, $isNew) as $extraTab) {
            $tabs[] = $extraTab;
        }

        return new FormDefinition(
            table: $this->table,
            title: $this->getFormTitle(),
            titleNew: $this->getNewFormTitle(),
            tabs: $tabs,
        );
    }

    /**
     * Titulek modalu pro existující záznam. Per-typ subclassy přepisují
     * (např. „Faktura vydaná").
     */
    protected function getFormTitle(): string
    {
        return 'Doklad';
    }

    /**
     * Titulek modalu pro nový záznam. Per-typ subclassy přepisují
     * (např. „Nová faktura vydaná").
     */
    protected function getNewFormTitle(): string
    {
        return 'Nový doklad';
    }

    /**
     * Posílá se doklad partnerovi i s přílohami? Pak tab Přílohy nabízí
     * u každé přílohy přepínač „Odeslat s dokladem“ (#94 D6). Default ne —
     * zapínají ho jen typy dokladů, které se odesílají.
     */
    protected function attachmentsSendable(): bool
    {
        return false;
    }

    /**
     * Hook pro per-typ subclassy — vrací pole tabů, které se přidají
     * na konec formuláře (za Přílohy). Default: tab „Nastavení“ jen s polem
     * Vystavil (výchozí formulář, účetní doklad).
     *
     * Vzor: `ReceivedInvoiceForm` přepisuje a vrací `[buildSettingsTab($data)]`
     * (FPB má vlastní tab „Nastavení“ s registrací DPH, naším bankovním účtem
     * a readOnly domácí měnou). Vlastní tab Nastavení pole Vystavil přidává
     * přes `addAuthorElement()` — má ho každý typ dokladu (#93 D3).
     *
     * @param array<string, mixed> $data
     * @return list<FormTab>
     */
    protected function buildExtraTabs(array $data, bool $isNew): array
    {
        return [$this->buildAuthorSettingsTab($data)];
    }

    /**
     * Tab „Nastavení“ jen s polem Vystavil — pro typy dokladů, které vlastní
     * tab Nastavení nemají.
     *
     * @param array<string, mixed> $data
     */
    protected function buildAuthorSettingsTab(array $data): FormTab
    {
        return $this->addAuthorElement(
            $this->tab('settings', 'Nastavení')->section()->col(),
            $data,
        )->build();
    }

    /**
     * Pole Vystavil (`author`, #93 D3/D12) do otevřeného sloupce tabu
     * Nastavení. Select, ne lookup: `core_system_users` hlídá
     * `TableAccessGuard` a účetní by autora nevybral — nabídku skládá server
     * (`ActiveUsersOptions`: aktivní uživatelé + aktuální hodnota, i když už
     * aktivní není). Prázdná volba = doklad bez autora.
     *
     * @param array<string, mixed> $data
     */
    protected function addAuthorElement(TabBuilder $tab, array $data): TabBuilder
    {
        return $tab->select(
            'author',
            options: $this->db !== null
                ? ActiveUsersOptions::forForm($this->db, $data['author'] ?? null)
                : [],
            placeholder: 'Bez autora',
        );
    }

    // ── Header info hooks ───────────────────────────────────────────────

    /**
     * Krátký popis typu dokladu pro subtitle hlavičky modalu (např.
     * „Přijatá faktura", „Vydaná faktura"). Liší se od `getFormTitle()`:
     * ten dává formální titulek modalu („Faktura přijatá"), tady je popisek
     * vedle čísla dokladu v subtitle („Přijatá faktura · 2024-0001").
     */
    protected function getDocTypeLabel(): string
    {
        return 'Doklad';
    }

    /**
     * Klíč ikony (z `icons.js::iconMap`) pro levý okraj hlavičky modalu.
     * Typicky shodný s `viewers[].icon` v `module.jsonc` daného modulu —
     * jeden klíč pro viewer i hlavičku formuláře. `null` = bez ikony.
     */
    protected function getHeaderIcon(): ?string
    {
        return null;
    }

    /**
     * Klíč ve `$data`, kde žije snapshot partnera. Přijaté doklady mají
     * partnera = dodavatele (`supplier_snapshot`), vydané = odběratele
     * (`customer_snapshot`). Default je `supplier_snapshot` — nejčastější
     * případ (přijaté doklady, výdaje, platby ven).
     */
    protected function getPartnerSnapshotKey(): string
    {
        return 'supplier_snapshot';
    }

    /**
     * Strukturovaná hlavička modalu pro všechny doklady nad `docs_core_heads`.
     *
     *   ┌──┐ Beta Software, a.s.                Bez DPH:    10 000,00  [×]
     *   │📄│ [Koncept] Přijatá faktura · Číslo  DPH:         2 100,00
     *   └──┘                     2024-0001    Celkem CZK: 12 100,00
     *
     *   - title    = jméno partnera. Není-li k dispozici (nový nezavedený
     *                záznam), vrátíme null → modal použije fallback
     *                `formDef.title`.
     *   - info     = typ dokladu (z `getDocTypeLabel()`, label prázdný —
     *                hodnota se zobrazí bez prefixu) + číslo dokladu
     *                (vynecháno, dokud ho server nepřidělil).
     *   - icon     = z `getHeaderIcon()`.
     *   - summary  = Bez DPH / DPH / Celkem v měně dokladu. Skryto, pokud
     *                doklad ještě nemá vypočítané totals.
     *
     * @param array<string, mixed> $data
     */
    public function buildHeaderInfo(array $data): ?FormHeaderInfo
    {
        $partnerName = $this->resolvePartnerName($data);
        if ($partnerName === '') {
            return null;
        }

        // Info řádka: typ dokladu (bez labelu) + volitelně číslo dokladu
        // + Plátce, liší-li se osoba pro saldokonto od partnera (#72).
        $info = [['label' => '', 'value' => $this->getDocTypeLabel()]];
        $docNumber = trim((string) ($data['doc_number'] ?? ''));
        if ($docNumber !== '') {
            $info[] = ['label' => 'Číslo', 'value' => $docNumber];
        }
        $payerName = $this->resolvePayerName($data);
        if ($payerName !== '') {
            $info[] = ['label' => 'Plátce', 'value' => $payerName];
        }
        $info = [...$info, ...$this->docKindHeaderInfo($data)];

        return new FormHeaderInfo(
            title: $partnerName,
            info: $info,
            icon: $this->getHeaderIcon(),
            summary: $this->buildHeaderSummary($data),
        );
    }

    /**
     * Najde jméno partnera z partner-snapshotu. Preferuje uložený snapshot
     * (`supplier_snapshot` / `customer_snapshot` podle `getPartnerSnapshotKey()`),
     * fallback je SELECT z `base_persons_persons` přes `partner` FK.
     *
     * @param array<string, mixed> $data
     */
    protected function resolvePartnerName(array $data): string
    {
        $snap = $this->decodeSnapshot($data[$this->getPartnerSnapshotKey()] ?? null);
        if ($snap !== null && !empty($snap['name'])) {
            return trim((string) $snap['name']);
        }

        $partnerId = (int) ($data['partner'] ?? 0);
        if ($partnerId === 0 || $this->db === null) {
            return '';
        }
        $row = $this->db->fetchRow(
            'SELECT `full_name` FROM `base_persons_persons` WHERE `id` = %i',
            $partnerId,
        );
        if (!is_array($row) || empty($row['full_name'])) {
            return '';
        }
        return trim((string) $row['full_name']);
    }

    /**
     * Jméno plátce (osoby pro saldokonto), jen pokud se liší od partnera
     * hlavičky — jinak prázdný řetězec (pruh ho neukazuje).
     *
     * @param array<string, mixed> $data
     */
    protected function resolvePayerName(array $data): string
    {
        $payerId = (int) ($data['partner_balance'] ?? 0);
        if ($payerId === 0 || $payerId === (int) ($data['partner'] ?? 0) || $this->db === null) {
            return '';
        }
        $row = $this->db->fetchRow(
            'SELECT `full_name` FROM `base_persons_persons` WHERE `id` = %i',
            $payerId,
        );
        return is_array($row) && !empty($row['full_name']) ? trim((string) $row['full_name']) : '';
    }

    /**
     * Pravý souhrn (Bez DPH / DPH / Celkem v měně dokladu). Měna jde do labelu
     * „Celkem", ne do hodnoty — všechny tři částky pak stojí v jednom sloupci
     * zarovnané vpravo (jinak by „CZK" za částkou posunulo číslo doleva
     * a Celkem by se rozjelo s Bez DPH / DPH).
     *
     * Vrací prázdné pole, pokud doklad ještě nemá vypočítané totals — typicky
     * nový záznam bez řádků.
     *
     * @param array<string, mixed> $data
     * @return list<array{label: string, value: string}>
     */
    protected function buildHeaderSummary(array $data): array
    {
        $totalAmount = (float) ($data['total_amount'] ?? 0);
        if ($totalAmount === 0.0) {
            return [];
        }

        $currency = strtoupper((string) ($data['doc_currency'] ?? ''));
        $totalBase = (float) ($data['total_base'] ?? 0);
        $totalVat  = (float) ($data['total_vat'] ?? 0);
        $celkemLabel = $currency !== '' ? 'Celkem ' . $currency : 'Celkem';

        return [
            ['label' => 'Bez DPH',    'value' => $this->formatMoney($totalBase)],
            ['label' => 'DPH',        'value' => $this->formatMoney($totalVat)],
            ['label' => $celkemLabel, 'value' => $this->formatMoney($totalAmount)],
        ];
    }

    /**
     * Defaulty JEN pro renderování. Běží v buildFormDefinition nad kopií dat
     * (GET meta i recalculate, kde applyNewRecordDefaults neběží), takže se
     * do response `data` nepropíší — řídí `hidden`/options ($hasVat,
     * $hasForeignCurrency, měnový filtr účtů). Co má uživatel vidět v inputu,
     * patří do applyNewRecordDefaults; hodnoty, které řídí obojí (vat_mode,
     * payment_method, měna pokladny), berou obě místa z {@see DocHeadDefaults}.
     * Server-side defaulty (fiscal_year, vat_period, snapshots, součty)
     * počítá DocDocument::beforeSave.
     *
     * @param array<string, mixed> $data
     */
    protected function applyClientDefaults(array &$data, bool $isNew): void
    {
        if (!$isNew) {
            return;
        }
        $docType = (string) ($data['doc_type'] ?? '');
        if (!isset($data['vat_mode']) || !DocTypes::hasVat($this->config, $docType)) {
            // Typ bez DPH (účetní doklad) a neplátce → „Bez DPH"; jinak ze
            // základu. Jen default — explicitní hodnota v datech vyhrává
            // (kopie dokladu); typ bez DPH jiný režim nemá.
            $data['vat_mode'] = $this->headDefaults()->vatMode($docType);
        }
        if (!isset($data['vat_calc_source'])) {
            $data['vat_calc_source'] = 0;
        }
        if (!isset($data['vat_place'])) {
            $data['vat_place'] = 0;
        }
        if (!isset($data['payment_method'])) {
            $data['payment_method'] = $this->headDefaults()->paymentMethod($docType);
        }
        if (!isset($data['total_rounding_auto'])) {
            $data['total_rounding_auto'] = $this->hasTotalRoundingAuto($data) ? 1 : 0;
        }
        if (!isset($data['total_rounding_mode'])) {
            // Na haléře (#73 D3); mód podle automatiky propisuje do dat
            // applyNewRecordDefaults a recalculate, tady jen renderování.
            $data['total_rounding_mode'] = RoundingModes::ON_CENT;
        }
        if (!isset($data['vat_rounding_mode'])) {
            $data['vat_rounding_mode'] = 0;
        }
        if (empty($data['home_currency'])) {
            $data['home_currency'] = $this->homeCurrency();
        }
        $cashDeskCurrency = $this->headDefaults()->cashDeskCurrency($data);
        if ($cashDeskCurrency !== null) {
            // Měnu dokladu vázaného na pokladnu určuje pokladna z řady.
            $data['doc_currency'] = $cashDeskCurrency;
        } elseif (empty($data['doc_currency'])) {
            // Domácí doklad je v domácí měně; explicitní hodnota vyhrává.
            $data['doc_currency'] = $data['home_currency'];
        }
    }

    /** @param array<string, mixed> $data */
    protected function buildHeaderTab(array $data, bool $isNew): FormTab
    {
        $vatMode = (int) ($data['vat_mode'] ?? 1);
        $hasVat = $vatMode !== 0;
        // Nedaňový typ (#79 D1): DUZP, DPPD a zařazení do tvrzení nemá.
        $taxDocument = $this->isTaxDocument($data);
        // Sekce „DPH" zmizí jen u neplátce (economy.vatAgenda === false)
        // A ZÁROVEŇ dokladu bez DPH — doklad z doby plátcovství musí svůj
        // režim dál ukazovat (ds-setup.md D10), proto podmínka na $hasVat
        // a proto se $hasVat samotné na příznak nikdy nepřepojuje.
        $vatSectionHidden = !$hasVat && $this->vatAgendaDisabled();
        $docCurrency = strtolower((string) ($data['doc_currency'] ?? 'czk'));
        $homeCurrency = strtolower((string) ($data['home_currency'] ?? 'czk'));
        $hasForeignCurrency = $this->hasForeignCurrency($data);
        $partnerId = (int) ($data['partner'] ?? 0);
        $reportPeriodOptions = $hasVat && $taxDocument && !$isNew
            ? $this->resolveReportPeriodOptions((int) ($data['vat_registration'] ?? 0))
            : ['return' => [], 'cs' => [], 'rs' => []];
        $isCashPayment = $this->isCashPayment($data);
        $cashDeskHint = $this->cashDeskHint($data, $docCurrency);

        $tab = $this->tab('basic', 'Hlavička')
            ->section()
                ->col()
                    ->separator('Identifikace')
                    ->select('number_series',
                        options: $this->resolveNumberSeriesOptions(
                            !empty($data['doc_type']) ? (string) $data['doc_type'] : null,
                        ),
                        triggers: 'reload',
                        required: true,
                        readOnly: !$isNew,
                    )
                    ->input('doc_number', readOnly: true);
        $this->addDocKindElement($tab, $data)
                    ->input('doc_text')

                    ->separator('Partner')
                    ->lookup('partner',
                        table: 'base_persons_persons',
                        placeholder: 'Hledat partnera…',
                        triggers: 'reload',
                        editForm: true,
                        createForm: true,
                    )
                    ->lookup('partner_address',
                        table: 'base_persons_addresses',
                        filter: $partnerId !== 0 ? ['person' => $partnerId] : null,
                        placeholder: $partnerId !== 0 ? 'Vyberte adresu…' : 'Nejdřív vyberte partnera',
                        readOnly: $partnerId === 0,
                    )
                    ->lookup('partner_bank',
                        table: 'base_persons_bank_accounts',
                        filter: $partnerId !== 0 ? ['person' => $partnerId] : null,
                        placeholder: $partnerId !== 0 ? 'Vyberte bankovní účet…' : 'Nejdřív vyberte partnera',
                        readOnly: $partnerId === 0,
                    )
                    ->input('partner_bank_account', label: 'Číslo účtu')
                    ->input('partner_bank_iban', label: 'IBAN')
                    ->input('partner_bank_bic', label: 'BIC/SWIFT')

                    ->separator('Datumy')
                    ->date('issue_date', required: true, triggers: 'reload')
                    ->date('due_date')
                    ->date('accounting_date', required: true, triggers: 'reload')
                    ->date('vat_duzp', hidden: !$hasVat || !$taxDocument)
                    ->date('vat_dppd', hidden: !$hasVat || !$taxDocument)
                    ->date(VatRateDates::COLUMN, hidden: !$this->showsVatRateDate($data), hint: self::VAT_RATE_DATE_HINT)
                    ->date('period_from', hint: 'Volitelné, např. pronájem za období')
                    ->date('period_to')

                    ->separator('DPH', hidden: $vatSectionHidden)
                    ->select('vat_mode',
                        options: $this->resolveCfgItemOptions('docs.core.vatModes'),
                        triggers: 'reload',
                        hidden: $vatSectionHidden,
                    )
                    ->select('vat_calc_source',
                        options: $this->resolveCfgItemOptions('docs.core.vatCalcSources'),
                        hidden: !$hasVat,
                        hint: self::VAT_CALC_SOURCE_HINT,
                    )
                    ->select('vat_recap_source',
                        options: $this->resolveCfgItemOptions('docs.core.vatRecapSources'),
                        hidden: !$hasVat,
                        hint: self::VAT_RECAP_SOURCE_HINT,
                    )
                    ->select('vat_rate_source',
                        options: $this->resolveCfgItemOptions('docs.core.vatRateSources'),
                        triggers: 'reload',
                        hidden: !$this->showsVatRateSource($data),
                        hint: self::VAT_RATE_SOURCE_HINT,
                    )
                    ->select('vat_place',
                        options: $this->resolveCfgItemOptions('docs.core.vatPlaces'),
                        triggers: 'reload',
                        hidden: !$hasVat,
                    )
                    ->select('vat_registration',
                        // U skryté sekce nemá smysl dotaz na registrace do DB.
                        options: $vatSectionHidden ? [] : $this->resolveVatRegistrationOptions(),
                        triggers: 'reload',
                        // Povinná u dokladu s DPH (DocDocument::validate) —
                        // bez prázdné možnosti, hodnotu dodá applyNewRecordDefaults.
                        required: $hasVat,
                        hidden: !$hasVat,
                    )
                    // Zařazení do instancí tvrzení (economy.vat extension) —
                    // server je při uložení přepočítá, ručně změněné pole
                    // respektuje (přesun dokladu mezi měsíci KH).
                    ->select('vat_period',
                        options: $reportPeriodOptions['return'],
                        hidden: !$hasVat || !$taxDocument || $isNew,
                    )
                    ->select('cs_period',
                        options: $reportPeriodOptions['cs'],
                        hidden: !$hasVat || !$taxDocument || $isNew,
                    )
                    ->select('rs_period',
                        options: $reportPeriodOptions['rs'],
                        hidden: !$hasVat || !$taxDocument || $isNew,
                    )

                    ->separator('Měna')
                    ->select('doc_currency',
                        options: $this->resolveCurrencyOptions(),
                        triggers: 'reload',
                    )
                    ->input('home_currency', readOnly: true)
                    ->number('exchange_rate', hidden: !$hasForeignCurrency, hint: $this->exchangeRateHint($data))

                    ->separator('Zaokrouhlení')
                    // Automatika podle způsobu úhrady (#73 D4): při zapnuté
                    // mód určuje doklad, select je jen ke čtení.
                    ->checkbox('total_rounding_auto', triggers: 'reload', hidden: !$this->appliesTotalRoundingAuto($data))
                    ->select('total_rounding_mode',
                        options: $this->resolveCfgItemOptions('docs.core.roundingModes'),
                        readOnly: $this->isTotalRoundingAuto($data),
                    )
                    ->select('vat_rounding_mode',
                        options: $this->resolveCfgItemOptions('docs.core.vatRoundingModes'),
                        hidden: !$hasVat,
                    )

                    ->separator('Platba')
                    ->select('payment_method',
                        options: $this->resolveCfgItemOptions('docs.core.paymentMethods'),
                        triggers: 'reload',
                    )
                    ->lookup('cash_desk',
                        table: 'economy_codebooks_cash_desks',
                        placeholder: 'Hledat pokladnu…',
                        hidden: !$isCashPayment,
                        hint: $cashDeskHint,
                    );
        $this->addPaymentIntermediaryElements($tab, $data);
        $tab
                    ->select('bank_account',
                        options: $this->resolveBankAccountOptions($docCurrency),
                    )
                    ->input('payment_reference')
                    ->input('specific_symbol')
                    ->input('constant_symbol');
        $this->addDimensionElements($tab, $data, 'Analytika');
        return $tab

                    ->separator('Součty')
                    ->number('total_base', readOnly: true, label: 'Základ DPH')
                    ->number('total_vat', readOnly: true, label: 'DPH')
                    ->number('total_amount', readOnly: true, label: 'Celkem')
                    ->number('total_rounding', readOnly: true, label: 'Zaokrouhlení')
            ->build();
    }

    protected function buildRowsTab(): FormTab
    {
        return $this->subtableTab(
            'rows',
            'Řádky',
            'docs_core_rows',
            'doc_head',
            formId: 'docs.core.rows',
            orderColumn: 'order_pos',
        );
    }

    // ── Sub-tabulka řádků (tab `rows`) ─────────────────────────────────────

    /**
     * Sloupce a buňky sub-tabulky řádků dokladu (issue #53, fáze 1).
     * Položková sada; doklad bez DPH (`vat_mode = 0` rodiče) DPH sloupce
     * nemá a Celkem bere z `total_price`. Kontační sadu (účetní doklad)
     * řeší `AccountingDocsForm::renderSubtable()` — všech osm operací
     * s vlajkou `rowSide` je v `docs.core.rowOperations` povoleno výhradně
     * pro `cmnbkp`, a ten má vlastní form třídu, takže sada je jednoznačná
     * z hlavičky; per-řádkové rozhodování není potřeba.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed> $parentData
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, order_column: ?string}
     */
    public function renderSubtable(FormTab $tab, array $rows, array $parentData): array
    {
        if ($tab->id === 'recap') {
            return $this->renderRecapRows($rows, $parentData);
        }
        if ($tab->id !== 'rows') {
            return parent::renderSubtable($tab, $rows, $parentData);
        }
        return $this->renderItemRows($rows, $parentData);
    }

    /**
     * Sada řádků **převzaté** rekapitulace: # · Sazba · % · Základ · Daň ·
     * Celkem, u cizí měny navíc trojice v domácí měně (ke čtení —
     * dopočítává je uložení z kurzu dokladu). Zešedivělé jsou částky, které
     * do součtů hlavičky nevstupují (`sum_*` z definice kódu — typicky
     * oddaňovací pár samovyměření), stejně jako v přehledu u přepočítané
     * rekapitulace.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed> $parentData
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, order_column: ?string}
     */
    protected function renderRecapRows(array $rows, array $parentData): array
    {
        $t = 'docs_core_vat_recap';
        $currency = strtolower((string) ($parentData['doc_currency'] ?? 'czk'));
        $homeCurrency = strtolower((string) ($parentData['home_currency'] ?? 'czk'));
        $hasExchange = $currency !== $homeCurrency && $homeCurrency !== '';

        $columns = [
            ['id' => 'order_pos', 'label' => '#', 'align' => 'right', 'width' => 44],
            ['id' => 'vat_code',  'label' => $this->subtableLabel($t, 'vat_code', 'Kód DPH'), 'grow' => true],
            ['id' => 'vat_pct',   'label' => $this->subtableLabel($t, 'vat_pct', 'DPH %'), 'align' => 'right'],
        ];
        // Datum sazby řádku jen při zdroji „vlastní datum na řádcích“ (#159 U10).
        $hasRateDates = $this->showsRowRateDates($parentData);
        if ($hasRateDates) {
            $columns[] = ['id' => VatRateDates::COLUMN, 'label' => $this->subtableLabel($t, VatRateDates::COLUMN, 'Datum sazby')];
        }
        $columns = [
            ...$columns,
            ['id' => 'base',      'label' => $this->subtableLabel($t, 'base', 'Základ'), 'align' => 'right'],
            ['id' => 'tax',       'label' => $this->subtableLabel($t, 'tax', 'Daň'), 'align' => 'right'],
            ['id' => 'total',     'label' => $this->subtableLabel($t, 'total', 'Celkem'), 'align' => 'right'],
        ];
        if ($hasExchange) {
            $home = strtoupper($homeCurrency);
            $columns[] = ['id' => 'base_dom',  'label' => "Základ ({$home})", 'align' => 'right'];
            $columns[] = ['id' => 'tax_dom',   'label' => "Daň ({$home})", 'align' => 'right'];
            $columns[] = ['id' => 'total_dom', 'label' => "Celkem ({$home})", 'align' => 'right'];
        }

        $out = [];
        foreach (array_values($rows) as $i => $row) {
            $cells = ['order_pos' => $this->rowNumber($row, $i)];
            $cells['vat_code'] = $this->vatCodeLabelWithSubject($row, $parentData);
            $this->putCell($cells, 'vat_pct', SubtableCellFormatter::trimmedNumber($row['vat_pct'] ?? null, 2));
            if ($hasRateDates) {
                $this->putCell(
                    $cells,
                    VatRateDates::COLUMN,
                    SubtableCellFormatter::date($row[VatRateDates::COLUMN] ?? null, $this->language),
                );
            }

            foreach (['base' => 'sum_base', 'tax' => 'sum_tax', 'total' => 'sum_total'] as $col => $flag) {
                $text = SubtableCellFormatter::money($row[$col] ?? null);
                if ($text === null) {
                    continue;
                }
                $cells[$col] = empty($row[$flag]) ? ['text' => $text, 'class' => 'muted'] : $text;
                if ($hasExchange) {
                    $domText = SubtableCellFormatter::money($row[$col . '_dom'] ?? null);
                    if ($domText !== null) {
                        $cells[$col . '_dom'] = empty($row[$flag])
                            ? ['text' => $domText, 'class' => 'muted']
                            : $domText;
                    }
                }
            }

            $out[] = ['id' => (int) ($row['id'] ?? 0), 'cells' => $cells];
        }

        return ['columns' => $columns, 'rows' => $out, 'order_column' => null];
    }

    /**
     * Položková sada: # · Popis · Množství · MJ · Cena/MJ · [Bez DPH · DPH % ·
     * DPH · Celkem s DPH] | [Cena celkem]. Textový řádek (`row_kind = 0`)
     * má jen popis tlumeně, žádné číselné buňky (množství/cena tam bývá
     * NULL nebo 0 — neukazujeme „0,00"). Částky bez měny (měna je
     * v hlavičce). Labely z definice `docs_core_rows` (lokalizované
     * TableLoaderem), fallback česky.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed> $parentData
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, order_column: ?string, title_column: string}
     */
    protected function renderItemRows(array $rows, array $parentData): array
    {
        $hasVat = (int) ($parentData['vat_mode'] ?? 1) !== 0;
        $t = 'docs_core_rows';

        $columns = [
            ['id' => 'order_pos',   'label' => '#', 'align' => 'right', 'width' => 44],
            ['id' => 'description', 'label' => $this->subtableLabel($t, 'description', 'Popis'), 'grow' => true],
            ['id' => 'quantity',    'label' => $this->subtableLabel($t, 'quantity', 'Množství'), 'align' => 'right'],
            ['id' => 'unit',        'label' => $this->subtableLabel($t, 'unit', 'Jednotka')],
            ['id' => 'unit_price',  'label' => $this->subtableLabel($t, 'unit_price', 'Cena/jednotka'), 'align' => 'right'],
        ];
        if ($hasVat) {
            $columns[] = ['id' => 'vat_base',   'label' => $this->subtableLabel($t, 'vat_base', 'Základ DPH'), 'align' => 'right'];
            $columns[] = ['id' => 'vat_pct',    'label' => $this->subtableLabel($t, 'vat_pct', 'DPH %'), 'align' => 'right'];
            // Datum sazby řádku jen při zdroji „vlastní datum na řádcích“
            // (#159 U10) — odchylka od běžné sazby má viditelnou stopu.
            if ($this->showsRowRateDates($parentData)) {
                $columns[] = ['id' => VatRateDates::COLUMN, 'label' => $this->subtableLabel($t, VatRateDates::COLUMN, 'Datum sazby')];
            }
            $columns[] = ['id' => 'vat_amount', 'label' => $this->subtableLabel($t, 'vat_amount', 'DPH'), 'align' => 'right'];
            $columns[] = ['id' => 'vat_total',  'label' => $this->subtableLabel($t, 'vat_total', 'Celkem s DPH'), 'align' => 'right'];
        } else {
            $columns[] = ['id' => 'total_price', 'label' => $this->subtableLabel($t, 'total_price', 'Cena celkem'), 'align' => 'right'];
        }
        // Předmět plnění tuzemského přenesení (#89 D14) — sloupec jen když ho
        // aspoň jeden řádek nese; doklady bez přenesení zůstávají beze změny.
        $subjectColumn = ReverseChargeSubjects::COLUMN;
        $hasSubject = $hasVat && array_filter(
            $rows,
            static fn (array $row): bool => ReverseChargeSubjects::value($row[$subjectColumn] ?? null) !== null,
        ) !== [];
        if ($hasSubject) {
            $columns[] = ['id' => $subjectColumn, 'label' => $this->subtableLabel($t, $subjectColumn, 'Předmět plnění')];
        }

        $hasRateDates = $hasVat && $this->showsRowRateDates($parentData);

        $units = $this->loadUnitShortcuts($rows);

        $out = [];
        foreach (array_values($rows) as $i => $row) {
            $cells = ['order_pos' => $this->rowNumber($row, $i)];
            $description = trim((string) ($row['description'] ?? ''));
            $isText = (int) ($row['row_kind'] ?? 1) === 0;

            if ($isText) {
                if ($description !== '') {
                    $cells['description'] = ['text' => $description, 'class' => 'muted'];
                }
                $out[] = ['id' => (int) ($row['id'] ?? 0), 'cells' => $cells];
                continue;
            }

            if ($description !== '') {
                $cells['description'] = $description;
            }
            $this->putCell($cells, 'quantity', SubtableCellFormatter::trimmedNumber($row['quantity'] ?? null, 4));
            $unitId = (int) ($row['unit'] ?? 0);
            if ($unitId > 0 && isset($units[$unitId])) {
                $cells['unit'] = $units[$unitId];
            }
            $this->putCell($cells, 'unit_price', SubtableCellFormatter::price($row['unit_price'] ?? null));
            if ($hasVat) {
                $this->putCell($cells, 'vat_base', SubtableCellFormatter::money($row['vat_base'] ?? null));
                $this->putCell($cells, 'vat_pct', SubtableCellFormatter::trimmedNumber($row['vat_pct'] ?? null, 2));
                if ($hasRateDates) {
                    $this->putCell(
                        $cells,
                        VatRateDates::COLUMN,
                        SubtableCellFormatter::date($row[VatRateDates::COLUMN] ?? null, $this->language),
                    );
                }
                $this->putCell($cells, 'vat_amount', SubtableCellFormatter::money($row['vat_amount'] ?? null));
                $this->putCell($cells, 'vat_total', SubtableCellFormatter::money($row['vat_total'] ?? null));
                if ($hasSubject) {
                    $this->putCell($cells, $subjectColumn, ReverseChargeSubjects::value($row[$subjectColumn] ?? null));
                }
            } else {
                $this->putCell($cells, 'total_price', SubtableCellFormatter::money($row['total_price'] ?? null));
            }

            $out[] = ['id' => (int) ($row['id'] ?? 0), 'cells' => $cells];
        }

        return ['columns' => $columns, 'rows' => $out, 'order_column' => null, 'title_column' => 'description'];
    }

    /**
     * Kontační sada (účetní doklad): # · Pohyb · Účet · Popis · Strana ·
     * Částka. Pohyb = `name` z `docs.core.rowOperations`; Účet = číslo
     * a název z `economy_accounting_accounts` (jen řádky s přímým účtem —
     * saldokontní operace mají účet implicitní z předpisu, buňka je
     * prázdná); Strana jen u operací s `rowSide: 1` (u `rowSide: 0`,
     * kurzové rozdíly, stranu nesou kroky předpisu — buňka prázdná).
     * Textový řádek jako v položkové sadě.
     *
     * @param list<array<string, mixed>> $rows
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, order_column: ?string, title_column: string}
     */
    protected function renderContationRows(array $rows): array
    {
        $t = 'docs_core_rows';
        $columns = [
            ['id' => 'order_pos',   'label' => '#', 'align' => 'right', 'width' => 44],
            ['id' => 'operation',   'label' => $this->subtableLabel($t, 'operation', 'Pohyb')],
            ['id' => 'account',     'label' => $this->subtableLabel($t, 'account', 'Účet')],
            ['id' => 'description', 'label' => $this->subtableLabel($t, 'description', 'Popis'), 'grow' => true],
            ['id' => 'acc_side',    'label' => $this->subtableLabel($t, 'acc_side', 'Strana')],
            ['id' => 'total_price', 'label' => 'Částka', 'align' => 'right'],
        ];

        $operations = $this->config?->cfgItem('docs.core.rowOperations');
        $operations = is_array($operations) ? $operations : [];
        $accounts = $this->loadAccountLabels($rows);

        // Dimenze deníku (majetek, …) — sloupec za Účet, jen když ji některý
        // řádek nese (běžný účetní doklad zůstává beze změny).
        $dimensions = $this->loadRowDimensionLabels($rows);
        if ($dimensions !== []) {
            $dimensionColumns = [];
            foreach ($dimensions as $dimensionId => $info) {
                $dimensionColumns[] = ['id' => 'dim_' . $dimensionId, 'label' => $info['name']];
            }
            array_splice($columns, 3, 0, $dimensionColumns);
        }

        $out = [];
        foreach (array_values($rows) as $i => $row) {
            $cells = ['order_pos' => $this->rowNumber($row, $i)];
            $description = trim((string) ($row['description'] ?? ''));
            $isText = (int) ($row['row_kind'] ?? 1) === 0;

            if ($isText) {
                if ($description !== '') {
                    $cells['description'] = ['text' => $description, 'class' => 'muted'];
                }
                $out[] = ['id' => (int) ($row['id'] ?? 0), 'cells' => $cells];
                continue;
            }

            $operation = (string) ($row['operation'] ?? '');
            $opAttrs = is_array($operations[$operation] ?? null) ? $operations[$operation] : [];
            if ($operation !== '') {
                $cells['operation'] = (string) ($opAttrs['name'] ?? $operation);
            }
            $accountId = (int) ($row['account'] ?? 0);
            if ($accountId > 0 && isset($accounts[$accountId])) {
                $cells['account'] = $accounts[$accountId];
            }
            foreach ($dimensions as $dimensionId => $info) {
                $label = $info['labels'][(int) ($row[$info['column']] ?? 0)] ?? null;
                $this->putCell($cells, 'dim_' . $dimensionId, $label);
            }
            if ($description !== '') {
                $cells['description'] = $description;
            }
            if (!empty($opAttrs['rowSide']) && isset($row['acc_side']) && $row['acc_side'] !== '') {
                $cells['acc_side'] = $this->cfgItemLabel('docs.core.accSides', $row['acc_side']);
            }
            $this->putCell($cells, 'total_price', SubtableCellFormatter::money($row['total_price'] ?? null));

            $out[] = ['id' => (int) ($row['id'] ?? 0), 'cells' => $cells];
        }

        return ['columns' => $columns, 'rows' => $out, 'order_column' => null, 'title_column' => 'description'];
    }

    /**
     * Číslo řádku pro sloupec #: `order_pos`, je-li > 0, jinak pořadí
     * v seřazeném seznamu (řádky přidané sub-formulářem mají dnes
     * `order_pos = 0` — automatické číslování řeší fáze 3).
     *
     * @param array<string, mixed> $row
     */
    private function rowNumber(array $row, int $index): string
    {
        $pos = (int) ($row['order_pos'] ?? 0);
        return (string) ($pos > 0 ? $pos : $index + 1);
    }

    /** @param array<string, mixed> $cells */
    private function putCell(array &$cells, string $id, ?string $text): void
    {
        if ($text !== null) {
            $cells[$id] = $text;
        }
    }

    /**
     * Zkratky jednotek jedním dotazem `IN` nad id z řádků (žádný N+1).
     *
     * @param list<array<string, mixed>> $rows
     * @return array<int, string> unit id → shortcut
     */
    private function loadUnitShortcuts(array $rows): array
    {
        $ids = $this->collectIds($rows, 'unit');
        if ($ids === [] || $this->db === null) {
            return [];
        }
        $out = [];
        foreach ($this->db->fetchAll('SELECT `id`, `shortcut`, `name` FROM `core_units` WHERE `id` IN %in', $ids) as $u) {
            $label = trim((string) ($u['shortcut'] ?? ''));
            if ($label === '') {
                $label = trim((string) ($u['name'] ?? ''));
            }
            if ($label !== '') {
                $out[(int) $u['id']] = $label;
            }
        }
        return $out;
    }

    /**
     * „číslo název" účtů jedním dotazem `IN` nad id z řádků.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<int, string> account id → label
     */
    private function loadAccountLabels(array $rows): array
    {
        $ids = $this->collectIds($rows, 'account');
        if ($ids === [] || $this->db === null) {
            return [];
        }
        $out = [];
        foreach ($this->db->fetchAll('SELECT `id`, `number`, `name` FROM `economy_accounting_accounts` WHERE `id` IN %in', $ids) as $a) {
            $label = trim(trim((string) ($a['number'] ?? '')) . ' ' . trim((string) ($a['name'] ?? '')));
            if ($label !== '') {
                $out[(int) $a['id']] = $label;
            }
        }
        return $out;
    }

    /**
     * Popisky dimenzí deníku použitých v řádcích dokladu (`rowColumn`
     * dimenze, `displayPattern` cílové tabulky) — jeden dotaz per dimenze.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, array{name: string, column: string, labels: array<int, string>}>
     */
    private function loadRowDimensionLabels(array $rows): array
    {
        $out = [];
        foreach (JournalDimensionSet::fromConfig($this->config) as $dimension) {
            $ids = $this->collectIds($rows, $dimension->rowColumn);
            if ($ids === [] || $this->db === null) {
                continue;
            }
            $columns = array_values(array_unique(['id', ...$dimension->labelColumns()]));
            $labels = [];
            foreach ($this->db->fetchAll(
                'SELECT `' . implode('`, `', $columns) . '` FROM `' . $dimension->table . '` WHERE `id` IN %in',
                $ids,
            ) as $record) {
                $values = [];
                foreach ($columns as $column) {
                    $values[$column] = $record[$column] ?? null;
                }
                $labels[(int) $record['id']] = $dimension->label($values) ?? '#' . (int) $record['id'];
            }
            $out[$dimension->id] = ['name' => $dimension->name, 'column' => $dimension->rowColumn, 'labels' => $labels];
        }
        return $out;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<int>
     */
    private function collectIds(array $rows, string $column): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $id = (int) ($row[$column] ?? 0);
            if ($id > 0) {
                $ids[$id] = true;
            }
        }
        return array_keys($ids);
    }

    /**
     * Tab „Rekapitulace DPH" má dvě podoby podle autority rekapitulace
     * (`vat_recap_source`, docs/vat-calculation.md § 5):
     *
     * - **přepočítaná** — přehled ke čtení: rekapitulace vzniká z řádků,
     *   editovat ji nemá smysl (uložení by změnu zahodilo). Dvouřádkový
     *   HTML rozpis umí ukázat i domácí měnu a zešedivělé částky, které
     *   do součtů hlavičky nevstupují;
     * - **převzatá** — sub-tabulka `docs_core_vat_recap` s vlastním
     *   formulářem (`docs.core.vatRecap`): účetní opisuje, co je na
     *   dokladu, a uložení jí to nepřepíše.
     *
     * Rozhoduje **uložený** zdroj ({@see storedRecapSource}), ne hodnota
     * přepínače — sub-tabulka pracuje s tím, co je v DB, a startovní
     * převzatá rekapitulace vzniká kopií přepočítané až při uložení (I3).
     *
     * @param array<string, mixed> $data
     */
    protected function buildRecapTab(array $data): FormTab
    {
        if ($this->storedRecapSource($data) === 1) {
            return $this->subtableTab(
                'recap',
                'Rekapitulace DPH',
                'docs_core_vat_recap',
                'doc_head',
                formId: 'docs.core.vatRecap',
                orderColumn: 'order_pos',
            );
        }

        // FormController::meta loads only the head row (SELECT * FROM heads),
        // so $data doesn't carry the recap from the docs_core_vat_recap child
        // table. Load it here — same pattern as DocDocument::resolveRowsForCompute.
        $recap = array_values(array_filter($this->resolveRecapForRender($data), 'is_array'));
        $col = $this->tab('recap', 'Rekapitulace DPH')->section()->col();

        // Prázdná rekapitulace = blok `empty` s textem z katalogu; jinak
        // sdílená tabulka rekapitulace v rozšířené podobě (#150 D86) —
        // formulář HTML neposílá.
        if ($recap === []) {
            return $col
                ->content([[
                    'type' => 'empty',
                    'text' => $this->formText(
                        'docs.core.formTexts',
                        'recap.empty',
                        'The document has no VAT recap yet — add rows and save the document to recalculate.',
                    ),
                ]])
                ->build();
        }
        return $col
            ->component('docVatRecap', $this->buildRecapParams($data, $recap))
            ->build();
    }

    /**
     * Zdroj rekapitulace tak, jak je **uložený**. Neuložená hodnota
     * z přepínače by tab přepnula dřív, než se v DB objeví jakákoli
     * převzatá rekapitulace: sub-tabulka by neměla co načíst (endpoint
     * `/subtable/recap/{id}` staví taby z uloženého záznamu) a přidané
     * řádky by přepsala kopie přepočítané rekapitulace při uložení.
     * U nového záznamu a bez DB padá na hodnotu z payloadu — sub-tabulka
     * u nového záznamu stejně jen vyzve k uložení.
     *
     * @param array<string, mixed> $data
     */
    protected function storedRecapSource(array $data): int
    {
        $payloadValue = (int) ($data['vat_recap_source'] ?? 0);
        if (empty($data['id']) || $this->db === null) {
            return $payloadValue;
        }
        $stored = $this->db->fetchSingle(
            'SELECT `vat_recap_source` FROM `docs_core_heads` WHERE `id` = %i',
            (int) $data['id'],
        );
        return $stored === null ? $payloadValue : (int) $stored;
    }

    /**
     * Get recap rows: prefer payload (server-computed during recalculate),
     * else load current state from DB.
     *
     * @return list<array<string, mixed>>
     */
    protected function resolveRecapForRender(array $data): array
    {
        if (isset($data['vatRecap']) && is_array($data['vatRecap'])) {
            return $data['vatRecap'];
        }
        if (empty($data['id']) || $this->db === null) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT * FROM `docs_core_vat_recap`'
            . ' WHERE `doc_head` = %i'
            . ' ORDER BY `order_pos` ASC',
            (int) $data['id'],
        );
        return $rows;
    }

    /** @param array<string, mixed> $data */
    protected function buildSnapshotsTab(array $data): FormTab
    {
        // Zmrazené snapshoty stran ve tvaru obsahu `document` detailu —
        // frontend je kreslí kartami strany `PartyCard` jako detail (#150
        // D85). Bez `person_id`: formulář ukazuje zmrazené údaje, jméno
        // není odkaz na živý záznam osoby.
        return $this->tab('snapshots', 'Fakturační údaje')
            ->section()
                ->col()
                    ->component('docParties', [
                        'supplier' => $this->snapshotParty($data['supplier_snapshot'] ?? null),
                        'customer' => $this->snapshotParty($data['customer_snapshot'] ?? null),
                    ])
            ->build();
    }

    /** @return array<string, mixed>|null strana dokladu ze snapshotu; prázdný nebo nečitelný → null */
    protected function snapshotParty(mixed $snapshot): ?array
    {
        $party = $this->decodeSnapshot($snapshot);
        if ($party === null || $party === []) {
            return null;
        }
        unset($party['person_id']);
        return $party;
    }

    protected function buildNotesTab(): FormTab
    {
        return $this->tab('notes', 'Poznámky')
            ->section()
                ->col()
                    ->textarea('notice', label: 'Interní poznámka',
                        hint: 'Vidíme jen my, netiskne se')
                    ->textarea('doc_notice', label: 'Poznámka na doklad',
                        hint: 'Bude na PDF dokladu')
            ->build();
    }

    public function recalculate(string $changedColumn, array $data): RecalculateResult
    {
        if ($changedColumn === 'partner') {
            // Cascading reset: změna partnera invaliduje dříve vybranou adresu
            // a bankovní účet — ty patřily bývalému partnerovi. Uživatel musí
            // vybrat znovu z dropdownu (který je už filtrovaný na nového partnera).
            $data['partner_address'] = null;
            $data['partner_bank'] = null;

            // Auto-fill due_date podle payment_term_days partnera (pouze pokud
            // je nový partner zadaný a due_date ještě není vyplněný).
            if (!empty($data['partner']) && $this->db !== null
                && !empty($data['issue_date']) && empty($data['due_date'])
            ) {
                $partner = $this->db->fetchRow(
                    'SELECT `payment_term_days` FROM `base_persons_persons` WHERE `id` = %i',
                    (int) $data['partner'],
                );
                $days = (int) ($partner['payment_term_days'] ?? 14);
                if ($days < 0) {
                    $days = 14;
                }
                $issue = (string) $data['issue_date'];
                try {
                    $data['due_date'] = (new \DateTimeImmutable($issue))
                        ->modify("+{$days} days")
                        ->format('Y-m-d');
                } catch (\Exception) {
                    // leave due_date alone if issue_date is unparseable
                }
            }
        }

        if ($changedColumn === 'issue_date' && !empty($data['issue_date'])) {
            // Nový doklad (bez id, stejně jako $isNew v FormController): Účetní
            // datum a DUZP jdou za Datem vystavení vždy — applyNewRecordDefaults
            // je předvyplnil dneškem, takže „jen prázdné“ by už nikdy nic
            // nezměnilo a zpětně datovaná faktura by chtěla tři ruční přepisy
            // (#24 B, D7). U uloženého dokladu se doplňují jen prázdná pole.
            $followIssueDate = empty($data['id']);
            $accountingDateMoved = false;
            if ($followIssueDate || empty($data['accounting_date'])) {
                $data['accounting_date'] = $data['issue_date'];
                $accountingDateMoved = true;
            }
            if (($followIssueDate || empty($data['vat_duzp'])) && $this->isTaxDocument($data)) {
                $data['vat_duzp'] = $data['issue_date'];
            }
            if ($accountingDateMoved) {
                // Posunuté účetní datum = jiný kurz (#121 D5, D6).
                $this->applyExchangeRate($data);
            }
        }

        if ($changedColumn === 'doc_currency' || $changedColumn === 'accounting_date') {
            // Kurz k účetnímu datu; přepnutí na domácí měnu dá kurz 1 (#121 D6, U3).
            $this->applyExchangeRate($data);
        }

        if ($changedColumn === 'corrected_doc') {
            // Původní doklad opravného dokladu (#92 U8): číslo, datum plnění, kurz.
            $this->applyCorrectedDoc($data);
        }

        if ($changedColumn === 'number_series') {
            $this->applySeriesDocKind($data);
        }

        if ($changedColumn === 'payment_method') {
            if ((int) ($data['payment_method'] ?? 1) === 0) {
                // Hotovost: předvyplnit výchozí pokladnu měny dokladu (is_default,
                // stav V pořádku); není-li, pole zůstane prázdné s hintem.
                if (empty($data['cash_desk'])) {
                    $data['cash_desk'] = $this->resolveDefaultCashDesk(
                        (string) ($data['doc_currency'] ?? $data['home_currency'] ?? 'czk'),
                    );
                }
            } else {
                // Jiná platba: pokladnu smazat, DocDocument::validate by ji
                // odmítl (cash_desk_requires_cash_payment).
                $data['cash_desk'] = null;
            }
        }

        if (in_array($changedColumn, self::PAYER_RECALC_COLUMNS, true)) {
            $this->applyPartnerBalancePreview($data);
        }

        // Zapnutá automatika drží mód podle způsobu úhrady, měny a země (#73
        // U7) — při každém přepočtu, aby uživatel viděl výsledek před uložením.
        $this->applyTotalRoundingAuto($data);

        $isNew = !isset($data['id']) || $data['id'] === null || $data['id'] === '';
        return new RecalculateResult(
            $this->buildFormDefinition($data, $isNew),
            $data,
        );
    }

    /** Sloupce, jejichž změna přepočítá náhled plátce (PartnerBalanceResolver). */
    protected const PAYER_RECALC_COLUMNS = [
        'payment_method', 'payment_terminal', 'transport', 'partner',
        'partner_balance_manual', 'cash_desk', 'number_series', 'cash_dir',
    ];

    // ── Prostředník platby a plátce (#72) ───────────────────────────────────

    /**
     * Terminál / brána (jen prodejní směr s kartou / bránou), způsob dopravy
     * (prodejní směr) a Plátce (`partner_balance`) s přepínačem ručního
     * zadání. Sdílené všemi hlavičkovými formuláři — každý per-typ
     * buildHeaderTab helper volá za pokladnou / způsobem úhrady, aby
     * viditelnost i filtry byly všude stejné. Odvozený plátce (terminál,
     * dopravce) je read-only a checkbox se schová: odvození má přednost
     * (D2); ruční plátce se zapíná checkboxem u převodu / zápočtu / FP.
     *
     * @param array<string, mixed> $data
     */
    protected function addPaymentIntermediaryElements(TabBuilder $tab, array $data): TabBuilder
    {
        $data = $this->intermediaryData($data);
        $sales = PartnerBalanceResolver::isSalesDirection($data, $this->config);
        $usesTerminal = PartnerBalanceResolver::usesTerminal($data, $this->config);
        $isGateway = (int) ($data['payment_method'] ?? 1) === PartnerBalanceResolver::METHOD_GATEWAY;
        $source = $this->partnerBalanceSource($data);
        $derived = PartnerBalanceResolver::isDerived($source);
        $manual = !empty($data['partner_balance_manual']);

        $terminalFilter = $isGateway
            ? ['kind' => PartnerBalanceResolver::KIND_GATEWAY]
            : ['kind' => PartnerBalanceResolver::KIND_TERMINAL]
                + (!empty($data['cash_desk']) ? ['cash_desk' => (int) $data['cash_desk']] : []);
        $terminalHint = null;
        if ($usesTerminal && empty($data['payment_terminal'])) {
            $terminalHint = $isGateway
                ? 'Platba bránou vyžaduje vybranou bránu — založ ji v číselníku Platební terminály a brány'
                : 'Bez terminálu s protistranou je plátcem partner dokladu';
        }
        $payerHint = match ($source) {
            PartnerBalanceResolver::SOURCE_TERMINAL  => 'Protistrana terminálu / brány — pohledávka vzniká za ní',
            PartnerBalanceResolver::SOURCE_TRANSPORT => 'Protistrana dopravce — pohledávka z dobírky vzniká za ní',
            default                                  => null,
        };

        return $tab
            ->lookup('payment_terminal',
                table: 'economy_codebooks_payment_terminals',
                filter: $terminalFilter,
                placeholder: $isGateway ? 'Hledat platební bránu…' : 'Hledat terminál…',
                hidden: !$usesTerminal,
                triggers: 'reload',
                hint: $terminalHint,
            )
            ->lookup('transport',
                table: 'economy_codebooks_transports',
                placeholder: 'Hledat způsob dopravy…',
                hidden: !$sales,
                triggers: 'reload',
            )
            ->lookup('partner_balance',
                table: 'base_persons_persons',
                placeholder: $manual && !$derived ? 'Hledat plátce…' : 'Odvozeno z dokladu',
                readOnly: $derived || !$manual,
                hint: $payerHint,
            )
            ->checkbox('partner_balance_manual', triggers: 'reload', hidden: $derived);
    }

    /**
     * Pole analytických dimenzí deníku na hlavičce (`journalDimensions[].forms`
     * modulu dimenze, assets D59): lookup do tabulky dimenze nad sloupcem
     * `headColumn`. Řádky bez vlastní hodnoty a hlavičkové kroky předpisu
     * hodnotu zdědí. Každý `buildHeaderTab` helper volá tam, kde má pole být;
     * typ dokladu a nastavení řeší `JournalDimensionSet::forForm`, takže
     * sdílený layout (FV / proforma) pole dostane jen u deklarovaného typu.
     *
     * @param array<string, mixed> $data
     */
    protected function addDimensionElements(TabBuilder $tab, array $data, ?string $separator = null): TabBuilder
    {
        $dimensions = $this->formDimensions((string) ($data['doc_type'] ?? ''), true);
        if ($dimensions !== [] && $separator !== null) {
            $tab->separator($separator);
        }
        foreach ($dimensions as $dimension) {
            $tab->lookup((string) $dimension->headColumn,
                table: $dimension->table,
                label: $dimension->name,
            );
        }
        return $tab;
    }

    /**
     * Dimenze, jejichž pole má formulář dokladu nabídnout (hlavička / řádek).
     *
     * @return list<\Shipard\Core\Accounting\JournalDimension>
     */
    protected function formDimensions(string $docType, bool $head): array
    {
        if ($docType === '') {
            return [];
        }
        return JournalDimensionSet::fromConfig($this->config)->forForm(
            $docType,
            $head,
            $this->db !== null ? new SettingsStore($this->db) : null,
        );
    }

    /**
     * Data pro odvození prostředníka — base vrací vstup; formuláře nad
     * pokladnou doplní `cash_desk` z řady (na uložení ji denormalizuje
     * DocDocument, ale náhled a filtr terminálu ji chtějí už teď).
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function intermediaryData(array $data): array
    {
        return $data;
    }

    /** Zdroj plátce (PartnerBalanceResolver::SOURCE_*) nad kopií dat — jen pro renderování. */
    protected function partnerBalanceSource(array $data): string
    {
        $copy = $data;
        return $this->partnerBalanceResolver()->resolve($copy);
    }

    /**
     * Živý náhled plátce po změně pole (recalculate): odvozená hodnota jde
     * do response `data`, stejnou logikou jako při uložení. Terminál mimo
     * kartu / bránu na prodejním dokladu se vyprázdní.
     *
     * @param array<string, mixed> $data
     */
    protected function applyPartnerBalancePreview(array &$data): void
    {
        $data = $this->intermediaryData($data);
        if (!PartnerBalanceResolver::usesTerminal($data, $this->config)) {
            $data['payment_terminal'] = null;
        }
        $this->partnerBalanceResolver()->resolve($data);
    }

    protected function partnerBalanceResolver(): PartnerBalanceResolver
    {
        return new PartnerBalanceResolver($this->db?->getDibiConnection(), $this->config);
    }

    /** Má typ dokladu řadu vázanou na entitu (`docTypes[].series_binding`)? */
    protected function isBoundDocType(string $docType): bool
    {
        $cfg = $this->config?->cfgItem('docs.core.docTypes');
        return is_array($cfg) && !empty($cfg[$docType]['series_binding']);
    }

    /**
     * Je doklad daňový (`docTypes[].tax_document`, #79 D1)? Nedaňový typ
     * (zálohová faktura) nemá DUZP/DPPD ani zařazení do tvrzení DPH —
     * formulář ta pole skrývá a nedoplňuje. Bez configu / neznámý typ =
     * daňový (dnešní chování). Jediná autorita: `DocTypes::isTaxDocument()`.
     *
     * @param array<string, mixed> $data
     */
    protected function isTaxDocument(array $data): bool
    {
        return DocTypes::isTaxDocument($this->config, (string) ($data['doc_type'] ?? ''));
    }

    /**
     * Přepínač „Sazby DPH podle“ (#159 D2) má jen daňový doklad s DPH —
     * nedaňový doklad a doklad bez DPH má vždy automatiku.
     *
     * @param array<string, mixed> $data
     */
    protected function showsVatRateSource(array $data): bool
    {
        return (int) ($data['vat_mode'] ?? 1) !== 0 && $this->isTaxDocument($data);
    }

    /**
     * Sloupec „Datum sazby“ v sub-tabulce řádků a rekapitulace (#159 U10)
     * jen při zdroji „vlastní datum na řádcích“.
     *
     * @param array<string, mixed> $head data hlavičky (rodič sub-tabulky)
     */
    protected function showsRowRateDates(array $head): bool
    {
        return VatRateDates::source($head, $this->config) === VatRateDates::SOURCE_ROWS;
    }

    /**
     * Pole vlastního data sazby dokladu (#159 D4) jen při zdroji „vlastní
     * datum dokladu“ ({@see VatRateDates::source()} — platný zdroj).
     *
     * @param array<string, mixed> $data
     */
    protected function showsVatRateDate(array $data): bool
    {
        return VatRateDates::source($data, $this->config) === VatRateDates::SOURCE_DOCUMENT;
    }

    /**
     * Typ dokladu, který jde označit jako opravný daňový doklad
     * (`docTypes[].corrective`, #92 D1 — faktura vydaná, zálohová ne).
     * Řídí zobrazení sekce Oprava v tabu Nastavení.
     *
     * @param array<string, mixed> $data
     */
    protected function isCorrectiveType(array $data): bool
    {
        return DocTypes::isCorrective($this->config, (string) ($data['doc_type'] ?? ''));
    }

    /**
     * Opravný doklad = typ s příznakem a zapnuté zaškrtávátko (bool
     * z klienta, 0/1 z DB — proto `!empty()`). Řídí viditelnost polí opravy.
     *
     * @param array<string, mixed> $data
     */
    protected function isCorrective(array $data): bool
    {
        return !empty($data['corrective']) && $this->isCorrectiveType($data);
    }

    /**
     * Filtr lookupu původního dokladu (#92 U9): doklady téhož typu, a je-li
     * partner vyplněný, jen jeho.
     *
     * @param array<string, mixed> $data
     * @return array<string, scalar>
     */
    protected function correctedDocLookupFilter(array $data): array
    {
        $filter = [DocsHeadsLookup::FILTER_DOC_TYPE => (string) ($data['doc_type'] ?? '')];
        if (!empty($data['partner'])) {
            $filter[DocsHeadsLookup::FILTER_PARTNER] = (int) $data['partner'];
        }
        return $filter;
    }

    /**
     * Výběr původního dokladu (#92 D3, D4, U8): doplní číslo a datum
     * plnění původního dokladu (DUZP, bez něj datum vystavení) a kurz —
     * ten jen při shodné měně, jinak ho zadá uživatel; partnera a měnu
     * jen když jsou na dokladu prázdné. Dokument při uložení číslo a datum
     * z původního dokladu přepíše znovu (`DocDocument::applyCorrectiveColumns`
     * je autorita), formulář je jen předvyplní, aby je uživatel viděl.
     * Zrušení odkazu hodnoty nechá a pole odemkne (readOnly řídí stavba
     * formuláře podle vyplněného odkazu).
     *
     * @param array<string, mixed> $data
     */
    protected function applyCorrectedDoc(array &$data): void
    {
        $id = (int) ($data['corrected_doc'] ?? 0);
        if ($id <= 0 || $this->db === null) {
            return;
        }
        $original = $this->db->fetchRow(
            'SELECT `doc_number`, `vat_duzp`, `issue_date`, `partner`, `doc_currency`, `exchange_rate`, `doc_kind`'
            . ' FROM `docs_core_heads` WHERE `id` = %i',
            $id,
        );
        if ($original === null) {
            return;
        }
        $number = trim((string) ($original['doc_number'] ?? ''));
        $data['corrected_doc_number'] = $number !== '' ? $number : null;
        $date = trim((string) ($original['vat_duzp'] ?? $original['issue_date'] ?? ''));
        $data['corrected_doc_date'] = $date !== '' ? substr($date, 0, 10) : null;
        // Opravný doklad přebírá druh původního dokladu (#197 U4); původní
        // doklad bez druhu nechává druh podle řady.
        if ((int) ($original['doc_kind'] ?? 0) > 0) {
            $data['doc_kind'] = (int) $original['doc_kind'];
        }

        if (empty($data['partner']) && !empty($original['partner'])) {
            $data['partner'] = (int) $original['partner'];
        }
        $originalCurrency = strtolower(trim((string) ($original['doc_currency'] ?? '')));
        if ($originalCurrency !== '' && empty($data['doc_currency'])) {
            $data['doc_currency'] = $originalCurrency;
        }
        $rate = $original['exchange_rate'] ?? null;
        if ($originalCurrency !== ''
            && strtolower((string) ($data['doc_currency'] ?? '')) === $originalCurrency
            && $rate !== null && (float) $rate > 0
        ) {
            $data['exchange_rate'] = (float) $rate;
        }
    }

    // ── Druh dokladu (#197 D7) ──────────────────────────────────────────────

    /**
     * Pole Druh za číselnou řadou — sdílené všemi stavbami hlavičky.
     *
     * Nabídka = živé druhy typu dokladu a aktuální hodnota dokladu (i
     * archivovaná). Viditelnost (U1): doklad druh nese, nebo typ dokladu má
     * aspoň jeden živý druh a řada není v režimu Bez druhu. Jen ke čtení
     * v režimu Pevný druh a Bez druhu (tam je vidět jen s hodnotou). Režim
     * řady řídí jen formulář — validace dokladu ho nevynucuje (U2).
     *
     * @param array<string, mixed> $data
     */
    protected function addDocKindElement(TabBuilder $tab, array $data): TabBuilder
    {
        $docType = (string) ($data['doc_type'] ?? '');
        $current = (int) ($data['doc_kind'] ?? 0);
        $mode = DocKinds::ofSeries($this->db, (int) ($data['number_series'] ?? 0))['mode'] ?? DocKinds::MODE_DEFAULT;
        $visible = $current > 0
            || ($mode !== DocKinds::MODE_NONE && DocKinds::hasLive($this->db, $docType));

        return $tab->select(
            'doc_kind',
            options: DocKinds::options($this->db, $docType, $current),
            readOnly: $mode !== DocKinds::MODE_CHOOSE,
            hidden: !$visible,
            placeholder: $this->formText('docs.core.formTexts', 'docKind.none', 'No kind'),
            hint: $mode === DocKinds::MODE_FIXED
                ? $this->formText('docs.core.formTexts', 'docKind.fixedHint', 'The kind is given by the number series.')
                : null,
        );
    }

    /**
     * Druh nového dokladu podle právě vybrané řady (U2) — opravný doklad
     * s původním dokladem drží jeho druh (U4). Řada je u uloženého dokladu
     * jen ke čtení, týká se tedy nového dokladu.
     *
     * @param array<string, mixed> $data
     */
    protected function applySeriesDocKind(array &$data): void
    {
        if (!empty($data['id'])) {
            return;
        }
        $data['doc_kind'] = DocKinds::defaultFor($this->db, $data);
    }

    /**
     * Položka Druh do hlavičky formuláře, je-li druh vyplněný.
     *
     * @param array<string, mixed> $data
     * @return list<array{label: string, value: string}>
     */
    protected function docKindHeaderInfo(array $data): array
    {
        $kind = DocKinds::find($this->db, (int) ($data['doc_kind'] ?? 0));
        return $kind !== null && $kind['name'] !== ''
            ? [['label' => 'Druh', 'value' => $kind['name']]]
            : [];
    }

    /**
     * Typ dokladu s automatickým zaokrouhlením celkové částky
     * (`docTypes[].total_rounding_auto`, #73 D2) — řídí výchozí hodnotu
     * příznaku nového dokladu. Zda automatika na dokladu skutečně platí
     * (u pokladního dokladu jen příjem), říká {@see appliesTotalRoundingAuto()}.
     *
     * @param array<string, mixed> $data
     */
    protected function hasTotalRoundingAuto(array $data): bool
    {
        return DocTypes::hasTotalRoundingAuto($this->config, (string) ($data['doc_type'] ?? ''));
    }

    /**
     * Automatika na dokladu platí (typ s příznakem, směr obchodu výstup) —
     * zaškrtávátko se zobrazuje. Jediná autorita: `TotalRoundingAuto::applies()`.
     *
     * @param array<string, mixed> $data
     */
    protected function appliesTotalRoundingAuto(array $data): bool
    {
        return TotalRoundingAuto::applies(
            $this->config,
            (string) ($data['doc_type'] ?? ''),
            (int) ($data['cash_dir'] ?? 0),
        );
    }

    /**
     * Automatika platí a je zapnutá → mód určuje doklad, select je jen ke
     * čtení. Hodnota zaškrtávátka přijde jako bool z klienta, 0/1 z DB nebo
     * ze schématu — proto `!empty()`.
     *
     * @param array<string, mixed> $data
     */
    protected function isTotalRoundingAuto(array $data): bool
    {
        return !empty($data['total_rounding_auto']) && $this->appliesTotalRoundingAuto($data);
    }

    /**
     * Při zapnuté automatice dopočítá `total_rounding_mode` stejným pravidlem
     * jako `DocDocument::computeAmounts()` (#73 D4), aby uživatel viděl mód
     * před uložením; bez konfigurace nebo země mód nemění. Po vypnutí
     * automatiky zůstává poslední mód a jde upravit. Volá se z obou
     * recalculate (base i CashDeskFormBase) a z applyNewRecordDefaults.
     *
     * @param array<string, mixed> $data
     */
    protected function applyTotalRoundingAuto(array &$data): void
    {
        if (!$this->isTotalRoundingAuto($data)) {
            return;
        }
        $currency = strtolower((string) ($data['doc_currency'] ?? ''));
        $mode = TotalRoundingAuto::modeFor(
            $this->config,
            (int) ($data['payment_method'] ?? 1),
            $currency !== '' ? $currency : strtolower($this->homeCurrency()),
            $this->dsConfig?->getCountry(),
        );
        if ($mode !== null) {
            $data['total_rounding_mode'] = $mode;
        }
    }

    /**
     * Pokladna (`cash_desk`) patří do hlavičky jen při platbě v hotovosti
     * (payment_method 0) — jinak ji DocDocument::validate odmítne. Default
     * doplňuje recalculate('payment_method'); bez výchozí pokladny měny
     * zůstane prázdná s nápovědou. Sdílené base + per-typ formuláři
     * (IssuedInvoiceForm / ReceivedInvoiceForm mají vlastní buildHeaderTab).
     */
    protected function isCashPayment(array $data): bool
    {
        return (int) ($data['payment_method'] ?? 1) === 0;
    }

    /**
     * Bankovní účet partnera a IBAN mají smysl jen při platbě převodem
     * (payment_method 1) — u hotovosti, karty, dobírky i zápočtu je formulář
     * skrývá (#62). Hodnoty se při skrytí NEMAžÍ (na rozdíl od `cash_desk`):
     * IBAN je informace o dodavateli (často z AI extrakce), ne o úhradě, a
     * žádné validační pravidlo ho na způsob platby neváže.
     */
    protected function isBankTransferPayment(array $data): bool
    {
        return (int) ($data['payment_method'] ?? 1) === 1;
    }

    protected function cashDeskHint(array $data, string $docCurrency): ?string
    {
        return $this->isCashPayment($data) && empty($data['cash_desk'])
            ? 'Pro měnu ' . strtoupper($docCurrency) . ' není výchozí pokladna — vyber ji ručně'
            : null;
    }

    /** Výchozí pokladna (`is_default`) měny ve stavu V pořádku; null bez ní. */
    protected function resolveDefaultCashDesk(string $currency): ?int
    {
        if ($this->db === null) {
            return null;
        }
        $row = $this->db->fetchRow(
            'SELECT `id` FROM `economy_codebooks_cash_desks`'
            . ' WHERE `currency` = %s AND `is_default` = 1 AND `docState` = 40'
            . ' ORDER BY `sort_order` ASC, `id` ASC LIMIT 1',
            strtolower(trim($currency)),
        );
        return $row !== null ? (int) $row['id'] : null;
    }

    // ── Options resolvers ───────────────────────────────────────────────────

    /**
     * Build options for the `number_series` select.
     *
     * When `$docType` is supplied (per-type form context, e.g. issued invoices),
     * the result is restricted to series of that type. Otherwise all active
     * series are listed (generic "Documents" form).
     *
     * @return list<array{value: int, label: string}>
     */
    protected function resolveNumberSeriesOptions(?string $docType = null): array
    {
        if ($this->db === null) {
            return [];
        }
        if ($docType !== null && $docType !== '') {
            $rows = $this->db->fetchAll(
                'SELECT `id`, `name`, `doc_type` FROM `docs_core_number_series`'
                . ' WHERE `doc_type` = %s AND `docState` IN (10, 40, 80)'
                . ' ORDER BY `name` ASC',
                $docType,
            );
        } else {
            $rows = $this->db->fetchAll(
                'SELECT `id`, `name`, `doc_type` FROM `docs_core_number_series`'
                . ' WHERE `docState` IN (10, 40, 80)'
                . ' ORDER BY `doc_type` ASC, `name` ASC',
            );
        }
        $options = [];
        foreach ($rows as $row) {
            $rowDocType = (string) ($row['doc_type'] ?? '');
            $label = (string) ($row['name'] ?? '');
            // For the generic form (no $docType filter) keep the type tag
            // in the label so users can tell series apart.
            if ($docType === null && $rowDocType !== '') {
                $label .= ' (' . $rowDocType . ')';
            }
            $options[] = ['value' => (int) $row['id'], 'label' => $label];
        }
        return $options;
    }

    /** @return list<array{value: int, label: string}> */
    /**
     * Instance daňových tvrzení registrace dokladu per typ (return/cs/rs) —
     * options selectů vat_period/cs_period/rs_period. Tabulka patří modulu
     * economy.vat (extension sloupců), docs.core na něm nezávisí: bez
     * tabulky (DS bez economy.vat) vrací prázdné options místo pádu.
     *
     * @return array{return: list<array{value: int, label: string}>, cs: list<array{value: int, label: string}>, rs: list<array{value: int, label: string}>}
     */
    protected function resolveReportPeriodOptions(int $vatRegistrationId): array
    {
        $options = ['return' => [], 'cs' => [], 'rs' => []];
        if ($this->db === null || $vatRegistrationId <= 0) {
            return $options;
        }
        try {
            $rows = $this->db->fetchAll(
                'SELECT `id`, `report_type`, `name`, `date_begin`, `date_end` FROM `economy_vat_report_periods`'
                . ' WHERE `vat_registration` = %i AND `docState` != 90'
                . ' ORDER BY `date_begin` DESC, `id` DESC',
                $vatRegistrationId,
            );
        } catch (\Dibi\Exception) {
            return $options;
        }
        foreach ($rows as $row) {
            $type = (string) $row['report_type'];
            if (!isset($options[$type])) {
                continue;
            }
            $begin = $this->formatDate($row['date_begin']) ?? '';
            $end = $this->formatDate($row['date_end']) ?? '';
            $options[$type][] = [
                'value' => (int) $row['id'],
                'label' => $row['name'] . ' (' . $begin . ' – ' . $end . ')',
            ];
        }
        return $options;
    }

    protected function resolveVatRegistrationOptions(): array
    {
        if ($this->db === null) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT `id`, `country`, `vat_id` FROM `economy_codebooks_vat_registrations`'
            . ' WHERE `docState` IN (10, 40, 80)'
            . ' ORDER BY `country` ASC, `id` ASC',
        );
        $options = [];
        foreach ($rows as $row) {
            $country = strtoupper((string) ($row['country'] ?? ''));
            $vatId = (string) ($row['vat_id'] ?? '');
            $label = $country;
            if ($vatId !== '') {
                $label = $label !== '' ? "{$country} — {$vatId}" : $vatId;
            }
            if ($label === '') {
                $label = '#' . $row['id'];
            }
            $options[] = ['value' => (int) $row['id'], 'label' => $label];
        }
        return $options;
    }

    /** @return list<array{value: int, label: string}> */
    protected function resolveBankAccountOptions(string $docCurrency): array
    {
        if ($this->db === null) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT `id`, `code`, `name`, `account_number`, `iban`, `currency`'
            . ' FROM `economy_codebooks_bank_accounts`'
            . ' WHERE `docState` IN (10, 40, 80)'
            . ' ORDER BY `code` ASC, `name` ASC',
        );
        $options = [];
        $docCurrencyLc = strtolower($docCurrency);
        foreach ($rows as $row) {
            $rowCurrency = strtolower((string) ($row['currency'] ?? ''));
            // Soft-filter: prefer matching currency, but include all so users
            // can still pick mismatched accounts manually if needed.
            $label = trim((string) ($row['code'] ?? '') . ' — ' . (string) ($row['name'] ?? ''), ' —');
            if ($rowCurrency !== '' && $rowCurrency !== $docCurrencyLc) {
                $label .= ' (' . strtoupper($rowCurrency) . ')';
            }
            $options[] = ['value' => (int) $row['id'], 'label' => $label];
        }
        return $options;
    }

    /** @return list<array{value: string, label: string}> */
    protected function resolveCurrencyOptions(): array
    {
        if ($this->config === null) {
            return [];
        }
        $cfg = $this->config->cfgItem('world.base.currencies');
        if (!is_array($cfg)) {
            return [];
        }
        return EnumOptionsHelper::fromCfgData($cfg, 'enumString', 'world.base.currencies');
    }

    /** @return list<array{value: int, label: string}> */
    protected function resolveCfgItemOptions(string $cfgItemId): array
    {
        if ($this->config === null) {
            return [];
        }
        $cfg = $this->config->cfgItem($cfgItemId);
        if (!is_array($cfg)) {
            return [];
        }
        $options = [];
        foreach ($cfg as $key => $entry) {
            if (is_array($entry) && isset($entry['name'])) {
                $options[] = ['value' => (int) $key, 'label' => (string) $entry['name']];
            }
        }
        return $options;
    }

    // ── Rekapitulace DPH a strany dokladu (#150 D85, D86) ───────────────────

    /**
     * Params formulářové komponenty `docVatRecap` — rozšířená podoba sdílené
     * tabulky rekapitulace (`VatRecapTable.svelte`): `{currency,
     * homeCurrency, rows, totals}`. Hodnoty jsou **hotové texty**, frontend
     * částky neformátuje. Řádek `{label, pct, base, tax, total, sum: {base,
     * tax, total}, dom}`: `label` = název kódu DPH (u tuzemského přenesení
     * s předmětem plnění), `sum` = sčítá se hodnota do součtu dokladu
     * (ne = šedě), `dom` = tytéž částky v domácí měně. Domácí měna
     * (`homeCurrency`, `dom`, kurz `totals.rate`) se posílá jen u dokladu
     * v cizí měně, jinak `null`. `totals` = řádek Celkem.
     *
     * @param array<string, mixed> $data hlavička
     * @param list<array<string, mixed>> $recap
     * @return array<string, mixed>
     */
    protected function buildRecapParams(array $data, array $recap): array
    {
        $currency = strtoupper((string) ($data['doc_currency'] ?? 'czk'));
        $homeCurrency = strtoupper((string) ($data['home_currency'] ?? 'czk'));
        $hasExchange = $homeCurrency !== '' && $currency !== $homeCurrency;

        $rows = [];
        foreach ($recap as $r) {
            $rows[] = [
                'label' => $this->vatCodeLabelWithSubject($r, $data),
                'pct'   => $this->formatPercent($r['vat_pct'] ?? 0),
                'base'  => $this->formatMoney($r['base'] ?? 0),
                'tax'   => $this->formatMoney($r['tax'] ?? 0),
                'total' => $this->formatMoney($r['total'] ?? 0),
                'sum'   => [
                    'base'  => !empty($r['sum_base']),
                    'tax'   => !empty($r['sum_tax']),
                    'total' => !empty($r['sum_total']),
                ],
                'dom'   => $hasExchange
                    ? [
                        'base'  => $this->formatMoney($r['base_dom'] ?? 0),
                        'tax'   => $this->formatMoney($r['tax_dom'] ?? 0),
                        'total' => $this->formatMoney($r['total_dom'] ?? 0),
                    ]
                    : null,
            ];
        }

        return [
            'currency'     => $currency,
            'homeCurrency' => $hasExchange ? $homeCurrency : null,
            'rows'         => $rows,
            'totals'       => [
                'base'  => $this->formatMoney($data['total_base'] ?? 0),
                'tax'   => $this->formatMoney($data['total_vat'] ?? 0),
                'total' => $this->formatMoney($data['total_amount'] ?? 0),
                'rate'  => $hasExchange ? $this->formatExchangeRate($data) : null,
                'dom'   => $hasExchange
                    ? [
                        'base'  => $this->formatMoney($data['total_base_dom'] ?? 0),
                        'tax'   => $this->formatMoney($data['total_vat_dom'] ?? 0),
                        'total' => $this->formatMoney($data['total_amount_dom'] ?? 0),
                    ]
                    : null,
            ],
        ];
    }

    /** @return array<string, mixed>|null */
    protected function decodeSnapshot(mixed $value): ?array
    {
        if (is_array($value)) {
            return $value;
        }
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? $decoded : null;
        }
        return null;
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    protected function formatMoney(mixed $amount): string
    {
        return number_format((float) ($amount ?? 0), 2, ',', ' ');
    }

    /** Sazba jako text „21 %“ — nejvýš dvě desetinná místa, koncové nuly pryč („12,5 %“). */
    protected function formatPercent(mixed $pct): string
    {
        $text = number_format((float) ($pct ?? 0), 2, ',', ' ');
        return rtrim(rtrim($text, '0'), ',') . ' %';
    }

    /** @param array<string, mixed> $data */
    protected function formatExchangeRate(array $data): string
    {
        $rate = (float) ($data['exchange_rate'] ?? 1.0);
        $doc = strtoupper((string) ($data['doc_currency'] ?? ''));
        $home = strtoupper((string) ($data['home_currency'] ?? ''));
        return "1 {$doc} = " . rtrim(rtrim(number_format($rate, 4, ',', ' '), '0'), ',') . " {$home}";
    }

    /**
     * Popisek kódu DPH řádku rekapitulace doplněný o předmět plnění
     * tuzemského přenesení (#89 D14) — dvě skupiny se stejným kódem a sazbou
     * se liší jen jím. Vzor textu je z katalogu `docs.core.formTexts`
     * (#150 D87).
     *
     * @param array<string, mixed> $recapRow
     * @param array<string, mixed> $data hlavička
     */
    protected function vatCodeLabelWithSubject(array $recapRow, array $data): string
    {
        $label = $this->vatCodeLabel((string) ($recapRow['vat_code'] ?? ''), $data);
        $subject = ReverseChargeSubjects::value($recapRow[ReverseChargeSubjects::COLUMN] ?? null);
        if ($subject === null) {
            return $label;
        }
        return $this->formText(
            'docs.core.formTexts',
            'recap.reverseChargeSubject',
            '{label} · subject {code}',
            ['label' => $label, 'code' => $subject],
        );
    }

    protected function vatCodeLabel(string $code, array $data): string
    {
        if ($code === '') {
            return $code;
        }
        $vatRegId = $data['vat_registration'] ?? null;
        if ($vatRegId === null || $this->db === null) {
            return $code;
        }
        $reg = $this->db->fetchRow(
            'SELECT `country` FROM `economy_codebooks_vat_registrations` WHERE `id` = %i',
            (int) $vatRegId,
        );
        if ($reg === null || empty($reg['country'])) {
            return $code;
        }
        $cfg = $this->config?->cfgItem('world.vat.' . (string) $reg['country']);
        if (!is_array($cfg) || !isset($cfg['vatCodes'][$code])) {
            return $code;
        }
        $codeDef = $cfg['vatCodes'][$code];
        return (string) ($codeDef['fullName'] ?? $codeDef['name'] ?? $code);
    }
}
